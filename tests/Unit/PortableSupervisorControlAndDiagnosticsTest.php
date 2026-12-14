<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yanji\Portable\Supervisor;

require_once __DIR__.'/../../portable/src/Instance.php';
require_once __DIR__.'/../../portable/src/JobClock.php';
require_once __DIR__.'/../../portable/src/Supervisor.php';

class PortableSupervisorControlAndDiagnosticsTest extends TestCase
{
    public function test_classify_control_reply_accepts_matching_identity(): void
    {
        $id = str_repeat('a', 64);
        $reply = Supervisor::classifyControlReply(
            'status',
            $id,
            json_encode(['instance' => $id, 'ready' => true, 'services' => []], JSON_THROW_ON_ERROR),
            false,
            60868,
        );

        self::assertIsArray($reply);
        self::assertTrue($reply['ready']);
    }

    public function test_classify_control_reply_separates_stop_timeout_from_identity_mismatch(): void
    {
        $id = str_repeat('b', 64);

        // status timeout still returns null so start() polling can keep waiting
        self::assertNull(Supervisor::classifyControlReply('status', $id, null, true, 60868));

        // EOF (supervisor already closed connection while exiting) returns null so stop() falls through to assertNoOrphans()
        self::assertNull(Supervisor::classifyControlReply('stop', $id, null, false, 60868));

        // stop timeout must report timeout on internal control port — never a misleading identity mismatch
        try {
            Supervisor::classifyControlReply('stop', $id, null, true, 60868);
            self::fail('Expected timeout exception on stop');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('超时', $e->getMessage());
            self::assertStringContainsString('内部控制端口 60868，非网页端口', $e->getMessage());
            self::assertStringNotContainsString('未确认本实例', $e->getMessage());
        }
    }

    public function test_classify_control_reply_rejects_wrong_identity_and_clarifies_control_json_semantics(): void
    {
        $expected = str_repeat('c', 64);
        $wrong = str_repeat('d', 64);

        try {
            Supervisor::classifyControlReply(
                'stop',
                $expected,
                json_encode(['instance' => $wrong, 'error' => 'identity'], JSON_THROW_ON_ERROR),
                false,
                60868,
            );
            self::fail('Expected identity mismatch exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('路径身份', $e->getMessage());
            self::assertStringContainsString('YANJI_INSTANCE_ID', $e->getMessage());
        }

        try {
            Supervisor::classifyControlReply('stop', $expected, '{not-json', false, 60868);
            self::fail('Expected invalid JSON exception');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('无效控制响应', $e->getMessage());
            self::assertStringContainsString('60868', $e->getMessage());
        }
    }

    public function test_format_failure_diagnostic_redacts_secrets_and_adds_windows_access_denied_hint(): void
    {
        $winHint = Supervisor::formatFailureDiagnostic(
            ['scheduler'],
            [
                'scheduler' => "Access is denied.\nAPP_KEY=base64:abcdef0123456789ABCDEF== Bearer tok_secret_12345 sk-test-fixture1234567890",
            ],
            isWindows: true,
        );

        self::assertStringContainsString('未就绪服务：调度器', $winHint);
        self::assertStringContainsString('Access is denied.', $winHint);
        self::assertStringContainsString('安全软件/Defender 或沙箱拦截', $winHint);
        self::assertStringNotContainsString('abcdef0123456789', $winHint);
        self::assertStringNotContainsString('tok_secret_12345', $winHint);
        self::assertStringNotContainsString('sk-test-fixture1234567890', $winHint);

        $unixHint = Supervisor::formatFailureDiagnostic(
            ['scheduler'],
            ['scheduler' => 'Access is denied.'],
            isWindows: false,
        );
        self::assertStringNotContainsString('Windows 日志出现拒绝访问', $unixHint);
    }

    public function test_supervisor_spawns_shell_less_yanji_scheduler_instead_of_schedule_work(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../portable/src/Supervisor.php');
        self::assertStringContainsString("'yanji:scheduler'", $source);
        self::assertStringNotContainsString("'schedule:work'", $source);
    }
}
