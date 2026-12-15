<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ManualPublicationConflictException;
use App\Http\Controllers\Controller;
use App\Models\ManualPublication;
use App\Services\Publishing\GraphicBrowserDraftService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GraphicBrowserDraftController extends Controller
{
    public function show(Request $request, int $id, GraphicBrowserDraftService $drafts): JsonResponse
    {
        return response()->json([
            'data' => $drafts->show(ManualPublication::query()->findOrFail($id), $request->user()),
        ]);
    }

    public function start(Request $request, int $id, GraphicBrowserDraftService $drafts): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'publication_title' => ['nullable', 'string', 'max:128'],
        ]);

        return $this->run(fn () => $drafts->start(
            ManualPublication::query()->findOrFail($id),
            (int) $data['revision'],
            $data['publication_title'] ?? null,
            $request->user(),
        ));
    }

    public function progress(Request $request, int $id, GraphicBrowserDraftService $drafts): JsonResponse
    {
        $data = $request->validate([
            'delivery_id' => ['required', 'integer', 'min:1'],
            'token' => ['required', 'uuid'],
            'stage' => ['required', 'in:filling,saving,saved,error'],
            'code' => ['sometimes', 'string', 'max:80', 'regex:/^[a-z_]+$/D'],
            'title' => ['sometimes', 'nullable', 'string', 'max:128'],
            'text_hash' => ['required_if:stage,saved', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'helper_version' => ['required_if:stage,saved', 'string', 'max:24'],
            'published' => ['sometimes', 'boolean'],
            'draft_label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'draft_url' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->run(fn () => $drafts->progress(
            ManualPublication::query()->findOrFail($id),
            $data,
            $request->user(),
        ));
    }

    private function run(callable $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action()]);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (ManualPublicationConflictException) {
            return response()->json(['message' => '发布单、审核版本或账号已变化，请停止写入并刷新核对。'], 409);
        }
    }
}
