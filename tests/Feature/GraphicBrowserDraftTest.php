<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\BrowserDraftDelivery;
use App\Models\ManualPublication;
use App\Models\ManualPublicationAccount;
use App\Models\ManualPublicationPersona;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Publishing\GraphicBrowserDraftService;
use App\Services\Publishing\ManualPublicationService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GraphicBrowserDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.tenant_domain' => 'geo.example.test']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_all_five_first_batch_graphic_platforms_complete_draft_only_stage_flow(): void
    {
        foreach (GraphicBrowserDraftService::PLATFORMS as $platform) {
            [$tenant, $user, $article, , $publication] = $this->fixture('pub02-'.$platform, $platform);

            $show = $this->api($tenant)
                ->getJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft')
                ->assertOk()
                ->json('data');
            $this->assertTrue($show['supported'], $platform);
            $this->assertNull($show['delivery'], $platform);
            $this->assertSame('0.6.0', $show['min_helper_version'], $platform);

            $started = $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                    'revision' => $publication->revision,
                    'publication_title' => '测试草稿标题',
                ])
                ->assertOk()
                ->json('data');

            $payload = $started['payload'];
            $this->assertSame($platform, $payload['platform']);
            $this->assertSame('测试草稿标题', $payload['title']);
            if ($platform === 'wechat') {
                $this->assertStringContainsString('data-geo-export="wechat-article"', $payload['html']);
            } else {
                $this->assertStringContainsString('<article>', $payload['html']);
                $this->assertStringNotContainsString('data-geo-export', $payload['html']);
            }

            foreach (['filling', 'saving'] as $stage) {
                $this->api($tenant)
                    ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                        'delivery_id' => $payload['deliveryId'],
                        'token' => $started['request_token'],
                        'stage' => $stage,
                    ])
                    ->assertOk()
                    ->assertJsonPath('data.status', $stage);
            }

            $saved = $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                    'delivery_id' => $payload['deliveryId'],
                    'token' => $started['request_token'],
                    'stage' => 'saved',
                    'title' => $payload['title'],
                    'text_hash' => $payload['textHash'],
                    'helper_version' => '0.6.0',
                    'published' => false,
                    'draft_label' => '草稿箱已保存',
                ])
                ->assertOk()
                ->assertJsonPath('data.status', 'saved')
                ->assertJsonPath('data.draft_label', '草稿箱已保存')
                ->json('data');

            $this->assertNotNull($saved['verified_at']);
            // Saving a draft NEVER marks publication as completed or article as published.
            $this->assertSame('in_progress', $publication->fresh()->status, $platform);
            $this->assertNull($publication->fresh()->completion_url, $platform);
            $this->assertSame('approved', $article->fresh()->status, $platform);
            $this->assertDatabaseHas('manual_publication_transitions', [
                'manual_publication_id' => $publication->id,
                'changed_by_user_id' => $user->id,
                'from_status' => 'in_progress',
                'to_status' => 'in_progress',
            ]);

            // Duplicate start after saved is blocked so no duplicate draft is created.
            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                    'revision' => $publication->revision,
                    'publication_title' => '测试草稿标题',
                ])
                ->assertUnprocessable();
        }
    }

    public function test_title_limits_unknown_failure_lock_and_credentialed_draft_labels_are_enforced(): void
    {
        [$tenant, , , , $publication] = $this->fixture('pub02-toutiao-guards', 'toutiao');

        // Toutiao title max is 30 UTF-16 chars; never silently truncates.
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => str_repeat('字', 31),
            ])
            ->assertUnprocessable();

        $started = $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => str_repeat('字', 30),
            ])
            ->assertOk()
            ->json('data');

        // Failure before any DOM write stays retryable ('failed').
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $started['payload']['deliveryId'],
                'token' => $started['request_token'],
                'stage' => 'error',
                'code' => 'login_required',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        // Retry after pre-write failure is allowed.
        $retry = $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => str_repeat('字', 30),
            ])
            ->assertOk()
            ->json('data');

        // Move into filling -> saving, then test rejecting credentialed draft_label & old helper_version & published=true.
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $retry['payload']['deliveryId'],
                'token' => $retry['request_token'],
                'stage' => 'filling',
            ])->assertOk();
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $retry['payload']['deliveryId'],
                'token' => $retry['request_token'],
                'stage' => 'saving',
            ])->assertOk();

        // Reject published=true, old version 0.5.0, credentialed draft_label
        foreach ([
            ['published' => true, 'helper_version' => '0.6.0', 'draft_label' => '草稿箱'],
            ['published' => false, 'helper_version' => '0.5.0', 'draft_label' => '草稿箱'],
            ['published' => false, 'helper_version' => '0.6.0', 'draft_label' => 'https://mp.weixin.qq.com/cgi-bin/appmsg?token=secret'],
        ] as $bad) {
            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                    'delivery_id' => $retry['payload']['deliveryId'],
                    'token' => $retry['request_token'],
                    'stage' => 'saved',
                    'title' => $retry['payload']['title'],
                    'text_hash' => $retry['payload']['textHash'],
                ] + $bad)
                ->assertUnprocessable();
        }

        // Error during saving freezes as 'unknown' and blocks automatic re-creation.
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $retry['payload']['deliveryId'],
                'token' => $retry['request_token'],
                'stage' => 'error',
                'code' => 'filled_unconfirmed',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'unknown');

        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => str_repeat('字', 30),
            ])
            ->assertUnprocessable();
    }

    public function test_cross_tenant_non_pub02_platforms_and_stale_revisions_are_blocked(): void
    {
        [$tenant, $user, $article, , $publication] = $this->fixture('pub02-iso', 'sohu');
        [$otherTenant] = $this->fixture('pub02-other', 'sohu');

        $this->api($otherTenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft')
            ->assertNotFound();

        Sanctum::actingAs($user, ['*']);
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => 999,
                'publication_title' => '标题',
            ])
            ->assertConflict();

        $article->update(['version' => 2]);
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => '标题',
            ])
            ->assertUnprocessable();

        [$redditTenant, , , , $redditPub] = $this->fixture('pub02-reddit', 'reddit');
        $this->api($redditTenant)
            ->getJson('/api/v1/manual-publications/'.$redditPub->id.'/browser-draft')
            ->assertOk()
            ->assertJsonPath('data.supported', false);
        $this->api($redditTenant)
            ->postJson('/api/v1/manual-publications/'.$redditPub->id.'/browser-draft/start', [
                'revision' => $redditPub->revision,
                'publication_title' => 'Reddit 标题',
            ])
            ->assertUnprocessable();

        $this->assertSame(0, BrowserDraftDelivery::withoutGlobalScopes()->where('platform', 'reddit')->count());
    }

    public function test_pub03_vertical_channels_support_markdown_xiaohongshu_note_and_zhihu_answer_drafts(): void
    {
        // 1) CSDN / Juejin / Tencent Cloud: native Markdown drafts requiring helper >= 0.7.0
        foreach (['csdn', 'juejin', 'tencent_cloud'] as $platform) {
            [$tenant, , , , $publication] = $this->fixture('pub03-'.str_replace('_', '-', $platform), $platform);
            $show = $this->api($tenant)
                ->getJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft')
                ->assertOk()
                ->json('data');
            $this->assertTrue($show['supported'], $platform);
            $this->assertSame('markdown', $show['mode'], $platform);
            $this->assertSame('0.7.0', $show['min_helper_version'], $platform);

            $started = $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                    'revision' => $publication->revision,
                    'publication_title' => '技术实践指南',
                ])
                ->assertOk()
                ->json('data');
            $payload = $started['payload'];
            $this->assertSame('markdown', $payload['mode'], $platform);
            $this->assertNull($payload['html'], $platform);
            $this->assertStringContainsString('**加粗正文**', $payload['markdown'], $platform);

            foreach (['filling', 'saving'] as $stage) {
                $this->api($tenant)
                    ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                        'delivery_id' => $payload['deliveryId'],
                        'token' => $started['request_token'],
                        'stage' => $stage,
                    ])->assertOk();
            }

            // Helper 0.6.0 rejected for PUB-03 channels; 0.7.0 accepted.
            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                    'delivery_id' => $payload['deliveryId'],
                    'token' => $started['request_token'],
                    'stage' => 'saved',
                    'title' => $payload['title'],
                    'text_hash' => $payload['textHash'],
                    'helper_version' => '0.6.0',
                    'published' => false,
                ])->assertUnprocessable();

            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                    'delivery_id' => $payload['deliveryId'],
                    'token' => $started['request_token'],
                    'stage' => 'saved',
                    'title' => $payload['title'],
                    'text_hash' => $payload['textHash'],
                    'helper_version' => '0.7.0',
                    'published' => false,
                    'draft_label' => '草稿已保存',
                ])->assertOk()->assertJsonPath('data.status', 'saved');
            $this->assertSame('in_progress', $publication->fresh()->status, $platform);
        }

        // 2) Xiaohongshu image-note: title <= 20 chars, body <= 1000 chars, target=image
        [$xhsTenant, , , , $xhsPub] = $this->fixture('pub03-xhs', 'xiaohongshu');
        $this->api($xhsTenant)
            ->postJson('/api/v1/manual-publications/'.$xhsPub->id.'/browser-draft/start', [
                'revision' => $xhsPub->revision,
                'publication_title' => str_repeat('字', 21),
            ])->assertUnprocessable();
        $xhsStarted = $this->api($xhsTenant)
            ->postJson('/api/v1/manual-publications/'.$xhsPub->id.'/browser-draft/start', [
                'revision' => $xhsPub->revision,
                'publication_title' => '小红书图文笔记标题',
            ])->assertOk()->json('data');
        $this->assertSame('https://creator.xiaohongshu.com/publish/publish?from=menu&target=image', $xhsStarted['payload']['editorUrl']);
        $this->assertSame('plain_text', $xhsStarted['payload']['mode']);

        // 3) Zhihu answer draft: comment publication with valid Zhihu question URL
        [$zhTenant, $zhUser, , $zhAccount] = $this->fixture('pub03-zh-ans', 'zhihu');
        TenantContext::set($zhTenant);
        $answerPub = app(ManualPublicationService::class)->create([
            'type' => 'comment',
            'persona_id' => $zhAccount->persona_id,
            'account_id' => $zhAccount->id,
            'assigned_user_id' => $zhUser->id,
            'platform' => 'zhihu',
            'target_url' => 'https://www.zhihu.com/question/123456789?utm_source=test',
            'target_context' => 'GEO 如何做信源建设？',
            'content' => '这是一条结构化知乎回答草稿内容。',
        ], $zhUser);
        $answerPub->update(['status' => 'in_progress', 'revision' => 2]);
        TenantContext::forget();

        $zhShow = $this->api($zhTenant)
            ->getJson('/api/v1/manual-publications/'.$answerPub->id.'/browser-draft')
            ->assertOk()
            ->json('data');
        $this->assertTrue($zhShow['supported']);
        $this->assertSame('zhihu_answer', $zhShow['channel']);
        $this->assertFalse($zhShow['requires_title']);
        $this->assertSame('https://www.zhihu.com/question/123456789', $zhShow['editor_url']);

        $zhStarted = $this->api($zhTenant)
            ->postJson('/api/v1/manual-publications/'.$answerPub->id.'/browser-draft/start', [
                'revision' => $answerPub->revision,
            ])->assertOk()->json('data');
        $this->assertSame('zhihu_answer', $zhStarted['payload']['platform']);
        $this->assertFalse($zhStarted['payload']['requiresTitle']);
        $this->assertSame('https://www.zhihu.com/question/123456789', $zhStarted['payload']['editorUrl']);
    }

    public function test_markdown_channel_exposes_rendered_text_hash_drafts_box_and_persists_sanitized_draft_url(): void
    {
        [$tenant, , , , $publication] = $this->fixture('pub03-juejin-url', 'juejin');

        $show = $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft')
            ->assertOk()
            ->json('data');
        $this->assertSame('https://juejin.cn/creator/content/drafts', $show['drafts_box_url']);

        $started = $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => '掘金草稿回读测试',
            ])->assertOk()->json('data');

        $payload = $started['payload'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($payload['renderedTextHash'] ?? ''));
        $this->assertNotSame($payload['textHash'], $payload['renderedTextHash']);

        foreach (['filling', 'saving'] as $stage) {
            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                    'delivery_id' => $payload['deliveryId'],
                    'token' => $started['request_token'],
                    'stage' => $stage,
                ])->assertOk();
        }

        // Foreign host draft_url is rejected.
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $payload['deliveryId'],
                'token' => $started['request_token'],
                'stage' => 'saved',
                'title' => $payload['title'],
                'text_hash' => $payload['textHash'],
                'helper_version' => '0.7.0',
                'published' => false,
                'draft_label' => '保存成功',
                'draft_url' => 'https://evil.example.com/editor/drafts/123',
            ])->assertUnprocessable();

        // Legitimate Juejin draft URL (with query stripped) is persisted and returned.
        $saved = $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/progress', [
                'delivery_id' => $payload['deliveryId'],
                'token' => $started['request_token'],
                'stage' => 'saved',
                'title' => $payload['title'],
                'text_hash' => $payload['textHash'],
                'helper_version' => '0.7.0',
                'published' => false,
                'draft_label' => '保存成功',
                'draft_url' => 'https://juejin.cn/editor/drafts/7719096262658965544?v=2',
            ])->assertOk()->json('data');

        $this->assertSame('saved', $saved['status']);
        $this->assertSame('https://juejin.cn/editor/drafts/7719096262658965544', $saved['draft_url']);
    }

    public function test_in_progress_publication_without_account_returns_specific_account_binding_message(): void
    {
        [$tenant, , , , $publication] = $this->fixture('pub02-missing-acct', 'juejin');
        $publication->update(['account_id' => null]);

        $missingRes = $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/browser-draft/start', [
                'revision' => $publication->revision,
                'publication_title' => '未绑账号测试标题',
            ])
            ->assertUnprocessable();
        $missingMsg = (string) ($missingRes->json('message') ?? $missingRes->json('error') ?? '');
        $this->assertStringContainsString('尚未绑定有效的平台账号', $missingMsg);
        $this->assertStringNotContainsString('推进到进行中', $missingMsg);
        $this->assertStringNotContainsString('推进到「进行中」', $missingMsg);

        [$tenant2, , , , $readyPub] = $this->fixture('pub02-ready-acct', 'juejin');
        $readyPub->update(['status' => 'ready']);
        $readyRes = $this->api($tenant2)
            ->postJson('/api/v1/manual-publications/'.$readyPub->id.'/browser-draft/start', [
                'revision' => $readyPub->revision,
                'publication_title' => '待发状态测试标题',
            ])
            ->assertUnprocessable();
        $readyMsg = (string) ($readyRes->json('message') ?? $readyRes->json('error') ?? '');
        $this->assertStringContainsString('进行中', $readyMsg);
    }

    private function fixture(string $name, string $platform): array
    {
        $tenant = Tenant::create(['subdomain' => $name, 'name' => $name, 'plan' => 'points', 'status' => 'active']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        TenantContext::set($tenant);
        $project = Project::create(['owner_id' => $user->id, 'name' => $name]);
        $content = "# 已审核文章\n\n**加粗正文**\n\n[参考](https://example.com/guide)\n\n![示例图](https://images.example.com/example.png)";
        $article = Article::create([
            'project_id' => $project->id,
            'author_id' => $user->id,
            'title' => '已审核文章',
            'body_markdown' => $content,
            'status' => 'approved',
            'version' => 1,
        ]);
        $persona = ManualPublicationPersona::create(['name' => $name, 'created_by_user_id' => $user->id]);
        $account = ManualPublicationAccount::create([
            'persona_id' => $persona->id,
            'platform' => $platform,
            'account_name' => '账号'.$name,
            'created_by_user_id' => $user->id,
        ]);
        $publication = app(ManualPublicationService::class)->create([
            'type' => 'post',
            'article_id' => $article->id,
            'persona_id' => $persona->id,
            'account_id' => $account->id,
            'assigned_user_id' => $user->id,
            'platform' => $platform,
            'content' => $content,
        ], $user);
        $publication->update(['status' => 'in_progress', 'revision' => 3]);
        TenantContext::forget();
        Sanctum::actingAs($user, ['*']);

        return [$tenant, $user, $article, $account, $publication];
    }

    private function api(Tenant $tenant): self
    {
        return $this->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
