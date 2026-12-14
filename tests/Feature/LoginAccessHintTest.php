<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoginAccessHintTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_registration_login_page_shows_concise_access_guidance(): void
    {
        DB::table('instance_settings')->updateOrInsert(
            ['id' => 1],
            ['registration_enabled' => false],
        );

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertDontSee('id="registerAccount"', false);
        $response->assertSee('id="loginAccessHint"', false);
        $response->assertSee('当前实例未开放自助注册', false);
        $response->assertSee('部署初始化时创建的管理员邮箱', false);
        $response->assertSee('http://127.0.0.1', false);
        $response->assertDontSee('style="', false);
    }

    public function test_open_registration_login_page_hides_closed_registration_hint(): void
    {
        DB::table('instance_settings')->updateOrInsert(
            ['id' => 1],
            ['registration_enabled' => true],
        );

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('id="registerAccount"', false);
        $response->assertDontSee('id="loginAccessHint"', false);
        $response->assertDontSee('当前实例未开放自助注册', false);
    }
}
