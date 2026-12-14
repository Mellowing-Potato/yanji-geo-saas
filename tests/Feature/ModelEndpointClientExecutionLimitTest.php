<?php

namespace Tests\Feature;

use App\Services\AI\ModelEndpointClient;
use App\Services\AI\ResolvedModelConnection;
use App\Contracts\Outbound\HostResolver;
use App\Services\Outbound\SecureHttpFactory;
use App\Support\ExecutionTimeLimit;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ModelEndpointClientExecutionLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(HostResolver::class, fn () => new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::swap($this->app->make(SecureHttpFactory::class));
        Http::preventStrayRequests();
    }

    public function test_chat_raises_bounded_http_php_timer_above_model_timeout_and_restores_it(): void
    {
        $seenLimit = null;

        Http::fake([
            'https://api.example.com/*' => function () use (&$seenLimit) {
                $seenLimit = (int) ini_get('max_execution_time');

                return Http::response([
                    'choices' => [['message' => ['content' => '{"facts":[]}']]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
                ], 200);
            },
        ]);

        $client = $this->app->make(ModelEndpointClient::class);
        $connection = new ResolvedModelConnection(
            tenantId: 1,
            slot: 'text',
            provider: 'openai',
            model: 'gpt-test',
            baseUrl: 'https://api.example.com/v1',
            fingerprint: hash('sha256', 'sk-test-timeout-budget'),
            apiKey: 'sk-test-timeout-budget',
        );

        $restoredLimit = null;
        $result = ExecutionTimeLimit::scoped(30, function () use ($client, $connection, &$restoredLimit): array {
            $res = $client->chat(
                $connection,
                ['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]],
                280,
            );
            $restoredLimit = (int) ini_get('max_execution_time');

            return $res;
        });

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(310, $seenLimit, 'Bounded 30s HTTP PHP timer must be raised to timeout + 30s during synchronous model call');
        $this->assertSame(30, $restoredLimit, 'Original 30s HTTP PHP timer must be restored after model call completes');
    }
}
