<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ManualPublication;
use App\Models\ManualPublicationAccount;
use App\Models\ManualPublicationPersona;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Geo\PublicationCheck\PublicationDriftCheckService;
use App\Services\Publishing\ManualPublicationService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicUrlBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.tenant_domain' => 'geo.example.test']);
    }

    protected function tearDown(): void
    {
        TenantContext::forget();
        parent::tearDown();
    }

    public function test_user_confirmed_backfill_completes_publication_and_links_into_geo08_drift_targets(): void
    {
        [$tenant, , $project, , , $publication] = $this->fixture('pub04-link', 'juejin');

        // Before backfill: in_progress publication is excluded from GEO-08 public drift targets.
        TenantContext::set($tenant);
        $before = app(PublicationDriftCheckService::class)->listTargets($project);
        $this->assertSame(0, count($before['targets']));
        $this->assertSame(1, $before['excluded_draft_count']);
        TenantContext::forget();

        $publicUrl = 'https://juejin.cn/post/7412345678901234567';
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                'public_url' => $publicUrl,
                'revision' => $publication->revision,
                'user_confirmed' => true,
                'source' => 'browser_extension',
                'helper_version' => '0.7.0',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completion_url', $publicUrl)
            ->assertJsonPath('linkage.geo08_drift_check_eligible', true)
            ->assertJsonPath('linkage.geo08b_backlink_stage', 'published_public_url');

        // After backfill: GEO-08 immediately picks up the real public URL as a verified target.
        TenantContext::set($tenant);
        $after = app(PublicationDriftCheckService::class)->listTargets($project);
        $this->assertSame(1, count($after['targets']));
        $this->assertSame(0, $after['excluded_draft_count']);
        $this->assertSame('manual_publication', $after['targets'][0]['source_type']);
        $this->assertSame('人工发布回执 · 稀土掘金', $after['targets'][0]['source_label']);
        $this->assertSame($publicUrl, $after['targets'][0]['url']);
        TenantContext::forget();
    }

    public function test_unconfirmed_editor_credentialed_and_wrong_platform_urls_never_mark_published(): void
    {
        [$tenant, , , , , $publication] = $this->fixture('pub04-guards', 'toutiao');

        // 1) Missing explicit user confirmation rejected.
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                'public_url' => 'https://www.toutiao.com/article/7412345678901234567/',
                'revision' => $publication->revision,
                'user_confirmed' => false,
            ])
            ->assertUnprocessable();

        // 2) Editor, homepage, credentialed query, and wrong-platform URLs rejected.
        foreach ([
            'https://mp.toutiao.com/profile_v4/graphic/publish',
            'https://www.toutiao.com/',
            'https://www.toutiao.com/article/7412345678901234567/?token=secret',
            'https://juejin.cn/post/7412345678901234567',
        ] as $badUrl) {
            $this->api($tenant)
                ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                    'public_url' => $badUrl,
                    'revision' => $publication->revision,
                    'user_confirmed' => true,
                ])
                ->assertUnprocessable();
        }

        $fresh = $publication->fresh();
        $this->assertSame('in_progress', $fresh->status);
        $this->assertNull($fresh->completion_url);
    }

    public function test_stale_revision_cross_tenant_and_unauthorized_backfill_are_rejected(): void
    {
        [$tenant, $user, , , , $publication] = $this->fixture('pub04-iso', 'csdn');
        [$otherTenant] = $this->fixture('pub04-other', 'csdn');

        $this->api($otherTenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                'public_url' => 'https://blog.csdn.net/demo_user/article/details/141234567',
                'revision' => $publication->revision,
                'user_confirmed' => true,
            ])
            ->assertNotFound();

        Sanctum::actingAs($user, ['*']);
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                'public_url' => 'https://blog.csdn.net/demo_user/article/details/141234567',
                'revision' => 999,
                'user_confirmed' => true,
            ])
            ->assertConflict();

        $member = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'member']);
        Sanctum::actingAs($member, ['*']);
        $this->api($tenant)
            ->postJson('/api/v1/manual-publications/'.$publication->id.'/backfill-public-url', [
                'public_url' => 'https://blog.csdn.net/demo_user/article/details/141234567',
                'revision' => $publication->revision,
                'user_confirmed' => true,
            ])
            ->assertForbidden();

        $this->assertSame('in_progress', $publication->fresh()->status);
    }

    private function fixture(string $name, string $platform): array
    {
        $tenant = Tenant::create(['subdomain' => $name, 'name' => $name, 'plan' => 'points', 'status' => 'active']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        TenantContext::set($tenant);
        $project = Project::create(['owner_id' => $user->id, 'name' => $name]);
        $content = "# 发布回链测试文章\n\n正文内容。";
        $article = Article::create([
            'project_id' => $project->id,
            'author_id' => $user->id,
            'title' => '发布回链测试文章',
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

        return [$tenant, $user, $project, $article, $account, $publication];
    }

    private function api(Tenant $tenant): self
    {
        return $this->withServerVariables(['HTTP_HOST' => $tenant->subdomain.'.geo.example.test'])
            ->withHeader('X-Tenant', $tenant->subdomain);
    }
}
