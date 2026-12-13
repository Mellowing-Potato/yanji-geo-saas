<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Branding\BrandingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomBrandingTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG_16X16_B64 = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFsaXR5ID0gNzUK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAEAAQAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+f6KKKAP/9k=';

    private const WEBP_16X16_B64 = 'UklGRhYAAABXRUJQVlA4TAoAAAAvD8ADAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['app.tenant_domain' => 'geo.example.test']);
    }

    public function test_unconfigured_defaults_and_authentication_requirements(): void
    {
        $this->get('/brand/custom/instance-logo')->assertNotFound();
        $this->getJson('/api/v1/branding')->assertUnauthorized();
        $this->get('/api/v1/branding/workspace/logo')->assertUnauthorized();

        $login = $this->get('/login');
        $login->assertOk();
        $login->assertSee('<title>用户登录 · 言及</title>', false);
        $login->assertSee('/brand/yanji/v1/yanji-horizontal.svg', false);

        $home = $this->get('/');
        $home->assertOk();
        $home->assertSee('<title>工作台 · 言及</title>', false);
        $home->assertSee('/brand/yanji/v1/yanji-compact.svg', false);
    }

    public function test_platform_admin_can_update_and_reset_instance_branding_across_login_and_workbench(): void
    {
        [$tenant, $platformAdmin] = $this->createTenantUser('ops-brand', 'platform_admin');
        Sanctum::actingAs($platformAdmin, ['*']);

        $pngBytes = $this->makePng16();
        $upload = UploadedFile::fake()->createWithContent('yansen-logo.png', $pngBytes);

        $response = $this
            ->forTenant($tenant)
            ->post('/api/v1/platform/branding', [
                'brand_name' => '焱森',
                'logo' => $upload,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.instance.brand_name', '焱森')
            ->assertJsonPath('data.instance.has_custom_logo', true)
            ->assertJsonPath('data.instance.logo_mime', 'image/png')
            ->assertJsonPath('data.effective.brand_name', '焱森')
            ->assertJsonPath('data.effective.logo_source', 'instance')
            ->assertJsonPath('data.permissions.can_manage_instance', true)
            ->assertJsonPath('data.permissions.can_manage_workspace', true);

        // Never leak internal storage path in JSON response
        $this->assertStringNotContainsString('branding/instance/', (string) $response->getContent());

        $storedPath = (string) DB::table('instance_settings')->where('id', 1)->value('brand_logo_path');
        $this->assertStringStartsWith('branding/instance/', $storedPath);
        Storage::disk('local')->assertExists($storedPath);

        // Public instance logo endpoint serves exact bytes with nosniff even without auth
        $logoRes = $this->get('/brand/custom/instance-logo');
        $logoRes->assertOk();
        $logoRes->assertHeader('Content-Type', 'image/png');
        $logoRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($pngBytes, $logoRes->getContent());

        // Login page & workbench SSR immediately reflect custom brand name + custom instance logo
        $login = $this->get('/login');
        $login->assertOk();
        $login->assertSee('<title>用户登录 · 焱森</title>', false);
        $login->assertSee('登录焱森，管理项目、诊断报告与内容。', false);
        $login->assertSee('/brand/custom/instance-logo?v=', false);

        $home = $this->get('/');
        $home->assertOk();
        $home->assertSee('<title>工作台 · 焱森</title>', false);
        $home->assertSee('data-brand-name="焱森"', false);
        $home->assertSee('/brand/custom/instance-logo?v=', false);

        // Replacing logo cleans up old file
        $jpgUpload = UploadedFile::fake()->createWithContent('yansen-logo.jpg', base64_decode(self::JPEG_16X16_B64));
        $this->forTenant($tenant)
            ->post('/api/v1/platform/branding', ['logo' => $jpgUpload])
            ->assertOk()
            ->assertJsonPath('data.instance.logo_mime', 'image/jpeg');

        $newStoredPath = (string) DB::table('instance_settings')->where('id', 1)->value('brand_logo_path');
        $this->assertNotSame($storedPath, $newStoredPath);
        Storage::disk('local')->assertMissing($storedPath);
        Storage::disk('local')->assertExists($newStoredPath);

        // Reset restores defaults and deletes stored file
        $this->forTenant($tenant)
            ->deleteJson('/api/v1/platform/branding')
            ->assertOk()
            ->assertJsonPath('data.instance.brand_name', null)
            ->assertJsonPath('data.instance.has_custom_logo', false)
            ->assertJsonPath('data.effective.brand_name', '言及')
            ->assertJsonPath('data.effective.logo_source', 'default');

        Storage::disk('local')->assertMissing($newStoredPath);
        $this->get('/brand/custom/instance-logo')->assertNotFound();
    }

    public function test_workspace_branding_is_strictly_tenant_isolated_and_overrides_instance_default(): void
    {
        [$tenantPlatform, $platformAdmin] = $this->createTenantUser('platform-org', 'platform_admin');
        [$tenantA, $adminA] = $this->createTenantUser('tenant-brand-a', 'admin');
        [$tenantB, $adminB] = $this->createTenantUser('tenant-brand-b', 'admin');

        // 1. Platform admin sets instance-wide branding
        Sanctum::actingAs($platformAdmin, ['*']);
        $this->forTenant($tenantPlatform)
            ->post('/api/v1/platform/branding', [
                'brand_name' => '实例默认品牌',
                'logo' => UploadedFile::fake()->createWithContent('instance.png', $this->makePng16()),
            ])
            ->assertOk();

        // 2. Tenant A admin sets workspace-specific WebP logo + brand name
        Sanctum::actingAs($adminA, ['*']);
        $webpBytes = base64_decode(self::WEBP_16X16_B64);
        $resA = $this->forTenant($tenantA)
            ->post('/api/v1/branding/workspace', [
                'brand_name' => '甲方专属工作台',
                'logo' => UploadedFile::fake()->createWithContent('tenant-a.webp', $webpBytes),
            ]);

        $resA->assertOk()
            ->assertJsonPath('data.workspace.brand_name', '甲方专属工作台')
            ->assertJsonPath('data.workspace.has_custom_logo', true)
            ->assertJsonPath('data.workspace.logo_mime', 'image/webp')
            ->assertJsonPath('data.effective.brand_name', '甲方专属工作台')
            ->assertJsonPath('data.effective.logo_source', 'workspace')
            ->assertJsonPath('data.permissions.can_manage_workspace', true)
            ->assertJsonPath('data.permissions.can_manage_instance', false);

        // Tenant A can fetch its own workspace logo with private headers
        $logoA = $this->forTenant($tenantA)->get('/api/v1/branding/workspace/logo');
        $logoA->assertOk();
        $logoA->assertHeader('Content-Type', 'image/webp');
        $logoA->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $logoA->headers->get('Cache-Control'));
        $this->assertSame($webpBytes, $logoA->getContent());

        // 3. Tenant B cannot see Tenant A's branding; falls back cleanly to instance branding
        Sanctum::actingAs($adminB, ['*']);
        $this->forTenant($tenantB)
            ->getJson('/api/v1/branding')
            ->assertOk()
            ->assertJsonPath('data.workspace.brand_name', null)
            ->assertJsonPath('data.workspace.has_custom_logo', false)
            ->assertJsonPath('data.effective.brand_name', '实例默认品牌')
            ->assertJsonPath('data.effective.logo_source', 'instance');

        $this->forTenant($tenantB)
            ->get('/api/v1/branding/workspace/logo')
            ->assertNotFound();

        // Public /login never leaks Tenant A's private workspace brand name
        $login = $this->get('/login');
        $login->assertOk();
        $login->assertSee('实例默认品牌', false);
        $login->assertDontSee('甲方专属工作台', false);

        // 4. Tenant A resets workspace branding -> cleanly falls back to instance branding
        $tenantA->refresh();
        $storedTenantAPath = (string) $tenantA->brand_logo_path;
        Storage::disk('local')->assertExists($storedTenantAPath);

        Sanctum::actingAs($adminA, ['*']);
        $this->forTenant($tenantA)
            ->deleteJson('/api/v1/branding/workspace')
            ->assertOk()
            ->assertJsonPath('data.workspace.brand_name', null)
            ->assertJsonPath('data.workspace.has_custom_logo', false)
            ->assertJsonPath('data.effective.brand_name', '实例默认品牌')
            ->assertJsonPath('data.effective.logo_source', 'instance');

        Storage::disk('local')->assertMissing($storedTenantAPath);
    }

    public function test_role_authorization_blocks_unauthorized_instance_and_workspace_branding_writes(): void
    {
        [$tenant, $admin] = $this->createTenantUser('auth-brand', 'admin');
        $editor = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Editor',
            'email' => 'editor-brand@example.com',
            'password' => bcrypt('SecretPass123!'),
            'role' => 'editor',
        ]);
        $member = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Member',
            'email' => 'member-brand@example.com',
            'password' => bcrypt('SecretPass123!'),
            'role' => 'member',
        ]);

        // Tenant admin cannot modify or reset instance branding
        Sanctum::actingAs($admin, ['*']);
        $this->forTenant($tenant)
            ->post('/api/v1/platform/branding', ['brand_name' => '越权实例'])
            ->assertForbidden();
        $this->forTenant($tenant)
            ->deleteJson('/api/v1/platform/branding')
            ->assertForbidden();

        // Editor and member cannot modify or reset workspace branding
        foreach ([$editor, $member] as $lowPrivUser) {
            Sanctum::actingAs($lowPrivUser, ['*']);
            $this->forTenant($tenant)
                ->getJson('/api/v1/branding')
                ->assertOk()
                ->assertJsonPath('data.permissions.can_manage_workspace', false)
                ->assertJsonPath('data.permissions.can_manage_instance', false);

            $this->forTenant($tenant)
                ->post('/api/v1/branding/workspace', ['brand_name' => '无权修改'])
                ->assertForbidden();
            $this->forTenant($tenant)
                ->deleteJson('/api/v1/branding/workspace')
                ->assertForbidden();
        }
    }

    public function test_svg_spoofed_png_html_oversized_and_empty_uploads_are_strictly_rejected(): void
    {
        [$tenant, $platformAdmin] = $this->createTenantUser('validate-brand', 'platform_admin');
        Sanctum::actingAs($platformAdmin, ['*']);

        // 1. Raw SVG upload rejected
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->forTenant($tenant)
            ->post('/api/v1/platform/branding', [
                'logo' => UploadedFile::fake()->createWithContent('evil.svg', $svg),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        // 2. SVG disguised with .png filename rejected by magic bytes
        $this->forTenant($tenant)
            ->post('/api/v1/platform/branding', [
                'logo' => UploadedFile::fake()->createWithContent('disguised.png', $svg),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        // 3. HTML disguised with .jpg filename rejected
        $this->forTenant($tenant)
            ->post('/api/v1/branding/workspace', [
                'logo' => UploadedFile::fake()->createWithContent('fake.jpg', '<html><body>xss</body></html>'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        // 4. Oversized file (> 2MB) rejected
        $oversized = str_repeat('A', BrandingService::MAX_LOGO_BYTES + 1024);
        $this->forTenant($tenant)
            ->post('/api/v1/branding/workspace', [
                'logo' => UploadedFile::fake()->createWithContent('huge.png', $oversized),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        // 5. Overlong brand name (> 40 chars) rejected
        $this->forTenant($tenant)
            ->post('/api/v1/branding/workspace', [
                'brand_name' => str_repeat('焱', 41),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['brand_name']);

        // 6. Empty payload rejected
        $this->forTenant($tenant)
            ->post('/api/v1/branding/workspace', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        $this->assertSame([], Storage::disk('local')->allFiles('branding'));
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function createTenantUser(string $subdomain, string $role): array
    {
        $tenant = Tenant::create([
            'subdomain' => $subdomain,
            'name' => 'Workspace '.$subdomain,
            'status' => 'active',
            'settings' => [],
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'User '.$subdomain,
            'email' => $subdomain.'@example.com',
            'password' => bcrypt('SecretPass123!'),
            'role' => $role,
        ]);

        return [$tenant, $user];
    }

    private function forTenant(Tenant $tenant): static
    {
        return $this->withHeaders([
            'Host' => $tenant->subdomain.'.geo.example.test',
            'X-Tenant-Subdomain' => $tenant->subdomain,
        ]);
    }

    private function makePng16(): string
    {
        $w = 16;
        $h = 16;
        $raw = '';
        for ($y = 0; $y < $h; $y++) {
            $raw .= "\x00".str_repeat("\x2d\x5f\x4c\xff", $w);
        }
        $ihdr = pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0);
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', $ihdr).$chunk('IDAT', gzcompress($raw)).$chunk('IEND', '');
    }
}
