<?php

namespace App\Services\Content;

use App\Models\ApiIdempotencyKey;
use App\Services\Api\IdempotencyService;
use App\Services\DTOs\AiProviderCallResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * M3：文章轻改付费模型调用持久检查点。
 * 先落 prepared 标记再发上游请求；超时/断连或重试重入时直接返回已存状态，绝不二次触发上游扣费调用。
 */
final class ArticlePolishCheckpoint
{
    /**
     * @param  callable(): array<string, mixed>  $execute
     * @return array<string, mixed>
     */
    public function run(Request $request, callable $execute): array
    {
        [$row, $send] = DB::transaction(function () use ($request): array {
            $row = ApiIdempotencyKey::query()
                ->where('tenant_id', IdempotencyService::currentTenantId())
                ->where('user_id', IdempotencyService::currentUserId())
                ->where('route_key', $request->path())
                ->where('idempotency_key', IdempotencyService::requestKey($request))
                ->where('request_hash', IdempotencyService::requestHash($request->all()))
                ->lockForUpdate()
                ->firstOrFail();

            if ($row->model_checkpoint !== null || ! $request->attributes->get('polish_first_attempt', false)) {
                return [$row, false];
            }

            $row->forceFill(['model_checkpoint' => ['state' => 'prepared']])->save();

            return [$row, true];
        });

        if (! $send) {
            $saved = $row->model_checkpoint;
            if (is_array($saved) && ($saved['state'] ?? null) === 'result' && is_array($saved['result'] ?? null)) {
                $result = $saved['result'];
                $result['call_result'] = is_array($result['call_result'] ?? null)
                    ? new AiProviderCallResult(...$result['call_result'])
                    : null;
                $result['replayed'] = true;

                return $result;
            }

            return [
                'pending' => true,
                'replayed' => true,
                'call_result' => null,
            ];
        }

        $result = $execute();
        $saved = $result;
        $saved['call_result'] = ($result['call_result'] ?? null) instanceof AiProviderCallResult
            ? get_object_vars($result['call_result'])
            : null;

        $row->forceFill([
            'model_checkpoint' => [
                'state' => 'result',
                'result' => $saved,
            ],
        ])->save();

        $result['replayed'] = false;

        return $result;
    }
}
