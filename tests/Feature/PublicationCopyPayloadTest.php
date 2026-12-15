<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ManualPublication;
use App\Models\ManualPublicationAccount;
use App\Models\ManualPublicationPersona;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Publishing\ManualPublicationService;
use App\Services\Publishing\PublicationCopyFormatter;
use App\Services\Publishing\PublicationPlatform;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicationCopyPayloadTest extends TestCase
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

    public function test_wechat_copy_payload_returns_inline_styled_html_without_side_effects(): void
    {
        [$tenant, , $article, , $publication] = $this->fixture('copy-wechat', 'wechat');

        $data = $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload?revision='.$publication->revision)
            ->assertOk()
            ->json('data');

        $this->assertSame(PublicationCopyFormatter::FORMAT_WECHAT_HTML, $data['format']);
        $this->assertSame('复制公众号排版正文', $data['copy_button_label']);
        $this->assertSame('已审核文章', $data['title']);
        $this->assertStringContainsString('data-geo-export="wechat-article"', $data['html']);
        $this->assertStringContainsString('style="', $data['html']);
        $this->assertStringNotContainsString('<h1', $data['html']);
        $this->assertStringContainsString('<strong', $data['html']);
        $this->assertStringContainsString('https://reference.example.test/guide', $data['plain_text']);
        $this->assertSame(1, $data['image_count']);
        $this->assertNull($data['markdown']);
        $this->assertFalse($data['automatic_remote_save']);
        $this->assertSame('in_progress', $publication->fresh()->status);
        $this->assertNull($publication->fresh()->completion_url);
        $this->assertSame('approved', $article->fresh()->status);
    }

    public function test_news_feed_platforms_return_clean_generic_rich_html_without_wechat_inline_styles(): void
    {
        foreach (['toutiao', 'baijiahao', 'sohu', 'netease'] as $platform) {
            [$tenant, , , , $publication] = $this->fixture('copy-rich-'.$platform, $platform);

            $data = $this->api($tenant)
                ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload?revision='.$publication->revision)
                ->assertOk()
                ->json('data');

            $this->assertSame(PublicationCopyFormatter::FORMAT_RICH_HTML, $data['format'], $platform);
            $this->assertSame('复制富文本正文', $data['copy_button_label'], $platform);
            $this->assertIsString($data['html'], $platform);
            $this->assertStringContainsString('<article>', $data['html'], $platform);
            $this->assertStringContainsString('<h2>核心要点</h2>', $data['html'], $platform);
            $this->assertStringContainsString('<strong>加粗正文</strong>', $data['html'], $platform);
            $this->assertStringContainsString('href="https://reference.example.test/guide"', $data['html'], $platform);
            $this->assertStringContainsString('rel="noopener noreferrer"', $data['html'], $platform);
            $this->assertStringContainsString('src="https://images.example.test/example.png"', $data['html'], $platform);
            $this->assertStringNotContainsString('data-geo-export', $data['html'], $platform);
            $this->assertStringNotContainsString('style="', $data['html'], $platform);
            $this->assertStringNotContainsString('<h1', $data['html'], $platform);
            $this->assertStringNotContainsString('<script>', $data['html'], $platform);
            $this->assertStringNotContainsString('javascript:', $data['html'], $platform);
            $this->assertNull($data['markdown'], $platform);
            $this->assertSame(1, $data['image_count'], $platform);
        }
    }

    public function test_developer_community_platforms_return_native_markdown_without_duplicate_h1(): void
    {
        foreach (['csdn', 'juejin', 'tencent_cloud'] as $platform) {
            [$tenant, , , , $publication] = $this->fixture('copy-md-'.str_replace('_', '-', $platform), $platform);

            $data = $this->api($tenant)
                ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload?revision='.$publication->revision)
                ->assertOk()
                ->json('data');

            $this->assertSame(PublicationCopyFormatter::FORMAT_MARKDOWN, $data['format'], $platform);
            $this->assertSame('复制 Markdown 正文', $data['copy_button_label'], $platform);
            $this->assertNull($data['html'], $platform);
            $this->assertIsString($data['markdown'], $platform);
            $this->assertStringStartsWith('## 核心要点', $data['markdown'], $platform);
            $this->assertStringNotContainsString('# 已审核文章', $data['markdown'], $platform);
            $this->assertStringContainsString('**加粗正文**', $data['markdown'], $platform);
            $this->assertStringContainsString("```php\necho 'ok';\n```", $data['markdown'], $platform);
            $this->assertStringContainsString('[参考](https://reference.example.test/guide)', $data['markdown'], $platform);
            $this->assertStringContainsString('![示例图](https://images.example.test/example.png)', $data['markdown'], $platform);
            $this->assertSame($data['markdown'], $data['plain_text'], $platform);
            $this->assertSame(1, $data['image_count'], $platform);
        }
    }

    public function test_markdown_copy_separates_bare_urls_from_cjk_punctuation_while_preserving_links_and_code(): void
    {
        [$tenant, $user, $article, $account] = $this->fixture('copy-cjk-url', 'juejin');
        $body = implode("\n\n", [
            '仓库地址为 https://github.com/example/yanji-geo-saas，适用对象包括自部署团队（详见 https://docs.example.test/guide）。',
            '已有空格 https://docs.example.test/ok ，规范链接 [文档](https://docs.example.test/doc)，尖括号 <https://docs.example.test/auto>，行内代码 `https://docs.example.test/inline，keep`。',
            "```text\nhttps://docs.example.test/fence，keep\n```",
        ]);
        TenantContext::set($tenant);
        $pub = app(ManualPublicationService::class)->create([
            'type' => 'post',
            'article_id' => $article->id,
            'persona_id' => $account->persona_id,
            'account_id' => $account->id,
            'assigned_user_id' => $user->id,
            'platform' => 'juejin',
            'content' => $body,
        ], $user);
        TenantContext::forget();

        $data = $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$pub->id.'/copy-payload?revision='.$pub->revision)
            ->assertOk()
            ->json('data');

        $md = (string) $data['markdown'];
        $this->assertStringContainsString('https://github.com/example/yanji-geo-saas ，适用对象包括自部署团队', $md);
        $this->assertStringContainsString('https://docs.example.test/guide ）。', $md);
        $this->assertStringContainsString('已有空格 https://docs.example.test/ok ，规范链接', $md);
        $this->assertStringNotContainsString('https://docs.example.test/ok  ，', $md);
        $this->assertStringContainsString('[文档](https://docs.example.test/doc)，尖括号', $md);
        $this->assertStringContainsString('<https://docs.example.test/auto>，行内代码', $md);
        $this->assertStringContainsString('`https://docs.example.test/inline，keep`', $md);
        $this->assertStringContainsString("```text\nhttps://docs.example.test/fence，keep\n```", $md);
    }

    public function test_comments_always_use_plain_text_even_on_rich_or_markdown_platforms(): void
    {
        foreach (['toutiao', 'csdn'] as $platform) {
            [$tenant, $user, , $account] = $this->fixture('copy-comment-'.$platform, $platform);
            TenantContext::set($tenant);
            $comment = app(ManualPublicationService::class)->create([
                'type' => 'comment',
                'persona_id' => $account->persona_id,
                'account_id' => $account->id,
                'assigned_user_id' => $user->id,
                'platform' => $platform,
                'target_url' => 'https://example.test/thread/1',
                'target_context' => '原文上下文',
                'content' => '一条**纯文本**评论内容',
            ], $user);
            TenantContext::forget();

            $data = $this->api($tenant)
                ->getJson('/api/v1/manual-publications/'.$comment->id.'/copy-payload')
                ->assertOk()
                ->json('data');

            $this->assertSame(PublicationCopyFormatter::FORMAT_PLAIN_TEXT, $data['format']);
            $this->assertNull($data['html']);
            $this->assertNull($data['markdown']);
            $this->assertSame('一条**纯文本**评论内容', $data['plain_text']);
        }
    }

    public function test_blocked_stale_cross_tenant_and_unauthorized_copy_requests_are_rejected(): void
    {
        [$tenant, , , , $publication] = $this->fixture('copy-guard', 'toutiao');

        $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload?revision=999')
            ->assertConflict();

        $publication->update(['risk_status' => 'blocked']);
        $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload')
            ->assertUnprocessable();
        $publication->update(['risk_status' => 'clean']);

        [$otherTenant] = $this->fixture('copy-foreign', 'toutiao');
        $this->api($otherTenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload')
            ->assertNotFound();

        $member = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'member']);
        Sanctum::actingAs($member, ['*']);
        $this->api($tenant)
            ->getJson('/api/v1/manual-publications/'.$publication->id.'/copy-payload')
            ->assertForbidden();
    }

    public function test_platform_copy_format_mapping_matches_frontend_registry(): void
    {
        $js = (string) file_get_contents(public_path('geo-publication-copy.js'));
        preg_match("/var RICH_HTML_PLATFORMS = \\[([^\\]]+)\\];/", $js, $richMatch);
        preg_match("/var MARKDOWN_PLATFORMS = \\[([^\\]]+)\\];/", $js, $mdMatch);

        $jsRich = [];
        preg_match_all("/'([a-z0-9_]+)'/", $richMatch[1] ?? '', $richItems);
        $jsRich = $richItems[1];

        $jsMd = [];
        preg_match_all("/'([a-z0-9_]+)'/", $mdMatch[1] ?? '', $mdItems);
        $jsMd = $mdItems[1];

        $map = PublicationCopyFormatter::platformFormatMap();
        $this->assertSame(PublicationPlatform::keys(), array_keys($map));
        $this->assertSame(
            ['toutiao', 'baijiahao', 'sohu', 'netease'],
            $jsRich,
        );
        $this->assertSame(
            ['csdn', 'juejin', 'tencent_cloud'],
            $jsMd,
        );
        foreach ($map as $platform => $format) {
            $expected = $platform === 'wechat'
                ? PublicationCopyFormatter::FORMAT_WECHAT_HTML
                : (in_array($platform, $jsRich, true)
                    ? PublicationCopyFormatter::FORMAT_RICH_HTML
                    : (in_array($platform, $jsMd, true)
                        ? PublicationCopyFormatter::FORMAT_MARKDOWN
                        : PublicationCopyFormatter::FORMAT_PLAIN_TEXT));
            $this->assertSame($expected, $format, $platform);
        }
    }

    private function fixture(string $name, string $platform): array
    {
        $tenant = Tenant::create(['subdomain' => $name, 'name' => $name, 'plan' => 'points', 'status' => 'active']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'admin']);
        TenantContext::set($tenant);
        $project = Project::create(['owner_id' => $user->id, 'name' => $name]);
        $content = "# 已审核文章\n\n## 核心要点\n\n**加粗正文**\n\n```php\necho 'ok';\n```\n\n<script>alert(1)</script>\n\n[坏链接](javascript:alert(1))\n\n[参考](https://reference.example.test/guide)\n\n![示例图](https://images.example.test/example.png)";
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
