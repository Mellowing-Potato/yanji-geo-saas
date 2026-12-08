<?php

namespace Tests\Feature;

use App\Services\AI\AiProviderServiceImpl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\UsesWorkspaceModels;
use Tests\TestCase;

/** Caller token budgets are transmitted unchanged to the selected model. */
class OutputTokenCeilingTest extends TestCase
{
    use RefreshDatabase, UsesWorkspaceModels;

    public function test_requested_output_budget_is_not_capped_by_a_platform_tier(): void
    {
        $this->useWorkspaceModels();
        Http::fake(['*/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'test']]]])]);
        foreach ([16384, 99999, 999999] as $tokens) {
            $this->assertTrue(app(AiProviderServiceImpl::class)->generate('test', options: ['max_tokens' => $tokens])->success);
        }
        $this->assertSame([16384, 99999, 999999], Http::recorded()->map(fn ($pair) => $pair[0]['max_tokens'])->all());
        Http::assertSentCount(3);
        foreach (config('ai-providers') as $preset) {
            $this->assertArrayNotHasKey('model_max_tokens', $preset);
        }
    }

    public function test_direct_provider_400_on_max_tokens_or_temperature_retries_once_without_rejected_param(): void
    {
        $this->useWorkspaceModels();
        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'max_tokens exceeds model limit (must be <= 8192)']], 400)
                ->push(['choices' => [['message' => ['content' => 'unbounded-ok']]]], 200),
        ]);

        $result = app(AiProviderServiceImpl::class)->generate('test');
        $this->assertTrue($result->success);
        $this->assertSame('unbounded-ok', $result->content);
        Http::assertSentCount(2);
        $recorded = Http::recorded();
        $this->assertArrayHasKey('max_tokens', $recorded[0][0]->data());
        $this->assertArrayNotHasKey('max_tokens', $recorded[1][0]->data());
    }
}
