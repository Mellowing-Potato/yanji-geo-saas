<?php

declare(strict_types=1);

namespace Yanji\Portable;

use RuntimeException;

/** Terminal-aware CLI formatter for portable Yanji commands (zero Emoji, NO_COLOR-safe). */
final class CliOutput
{
    public const SYNOPSIS = 'yanji start | stop | restart | open | entry | onboarding | status | logs | doctor | backup --output FILE | restore --from FILE --instance DIR --port N | upgrade --manifest FILE --manifest-sha256 SHA | reset-password --email EMAIL | magpie --tenant=ID';

    public static function isStdoutTty(): bool
    {
        return defined('STDOUT') && function_exists('stream_isatty') && @stream_isatty(STDOUT);
    }

    /**
     * Decide whether to print human-readable output instead of raw JSON.
     * Non-TTY pipes always default to raw JSON unless --pretty is explicitly passed.
     */
    public static function shouldUsePretty(array $options, ?bool $isTty = null): bool
    {
        $wantJson = isset($options['json']);
        $wantPretty = isset($options['pretty']);
        if ($wantJson && $wantPretty) {
            throw new RuntimeException('不能同时指定 --json 与 --pretty。');
        }
        if ($wantJson) {
            return false;
        }
        if ($wantPretty) {
            return true;
        }

        return $isTty ?? self::isStdoutTty();
    }

    public static function supportsColor(?bool $isTty = null, ?array $env = null): bool
    {
        $tty = $isTty ?? self::isStdoutTty();
        if (!$tty) {
            return false;
        }
        $noColor = $env !== null ? ($env['NO_COLOR'] ?? null) : getenv('NO_COLOR');
        if ($noColor !== false && $noColor !== null && (string) $noColor !== '') {
            return false;
        }
        $term = $env !== null ? ($env['TERM'] ?? '') : (string) (getenv('TERM') ?: '');
        if (strtolower((string) $term) === 'dumb') {
            return false;
        }
        if (Platform::isWindows()) {
            return function_exists('sapi_windows_vt100_support') && defined('STDOUT') && @sapi_windows_vt100_support(STDOUT);
        }

        return true;
    }

    public static function help(bool $color = false): string
    {
        $lines = [
            self::SYNOPSIS,
            '',
            self::heading('常用运行', $color),
            '  start                                  启动本机服务并打开工作台',
            '  stop                                   停止全部本机后台进程',
            '  restart                                重启本机服务',
            '  open                                   打开工作台页面（未启动时自动拉起）',
            '  entry                                  重建桌面或快捷方式打开入口',
            '',
            self::heading('状态与诊断', $color),
            '  status [--json | --pretty]             查看服务运行与组件健康状态',
            '  doctor [--json | --pretty]             自检运行时、权限、数据库与技能资产',
            '  onboarding                             输出本机初始化状态（JSON）',
            '  logs                                   查看最近 100 行生命周期日志',
            '',
            self::heading('备份与维护', $color),
            '  backup --output FILE                   停服创建完整实例备份并恢复运行',
            '  restore --from FILE --instance DIR --port N',
            '                                         从备份恢复到新目录与指定端口',
            '  upgrade --manifest FILE --manifest-sha256 SHA',
            '                                         按校验清单平滑升级程序版本',
            '  reset-password --email EMAIL           重置指定管理员账号密码',
            '  magpie --tenant=ID [--probe] [--authorize]',
            '                                         同步或探测鹊桥外部渠道状态',
            '',
            self::heading('通用选项', $color),
            '  --instance DIR                         指定言及实例目录',
            '  --no-browser                           跳过自动打开浏览器（保留登录校验）',
            '  --json                                 强制输出机器可读 JSON（管道自动启用）',
            '  --pretty                               强制输出可读终端视图',
            '',
            self::dim('--no-browser skips opening a desktop browser; authentication stays enabled.', $color),
        ];

        return implode("\n", $lines)."\n";
    }

    public static function status(array $status, bool $color = false): string
    {
        $ready = (bool) ($status['ready'] ?? false);
        $state = (string) ($status['state'] ?? ($ready ? 'running' : 'degraded'));
        $stopped = $state === 'stopped' && empty($status['services']);

        $lines = [self::heading('言及本机服务状态', $color)];

        if ($stopped) {
            $lines[] = '  '.self::mark('idle', $color).' 状态      已停止';
            $lines[] = '  '.self::dim('↳ 启动服务：yanji start    原始 JSON：yanji status --json', $color);

            return implode("\n", $lines)."\n";
        }

        $stateLabel = $ready ? '运行中（已就绪）' : '未就绪（部分组件异常）';
        $lines[] = '  '.self::mark($ready ? 'ok' : 'fail', $color).' 状态      '.$stateLabel;

        if (array_key_exists('writes_enabled', $status)) {
            $writes = (bool) $status['writes_enabled'];
            $lines[] = '  '.self::mark($writes ? 'ok' : 'fail', $color).' 写入门控  '.($writes ? '正常' : '升级维护锁定中');
        }
        if (isset($status['manager_pid'])) {
            $lines[] = '  '.self::mark('bullet', $color).' 守护进程  PID '.(int) $status['manager_pid'];
        }

        $services = is_array($status['services'] ?? null) ? $status['services'] : [];
        if ($services !== []) {
            $parts = [];
            foreach ($services as $role => $info) {
                $healthy = is_array($info) && !empty($info['healthy']);
                $pid = is_array($info) && isset($info['pid']) ? ' (PID '.(int) $info['pid'].')' : '';
                $parts[] = self::mark($healthy ? 'ok' : 'fail', $color).' '.$role.$pid;
            }
            $lines[] = '  '.self::mark('bullet', $color).' 后台组件  '.implode('  ', $parts);
        }

        $lines[] = '  '.self::dim('↳ 原始 JSON：yanji status --json', $color);

        return implode("\n", $lines)."\n";
    }

    public static function doctor(array $report, bool $color = false): string
    {
        $missing = is_array($report['missing_extensions'] ?? null) ? $report['missing_extensions'] : [];
        $permissions = !empty($report['permissions']);
        $ready = !empty($report['database_key_admin_ready']);
        $skill = !empty($report['skill_assets_ready']);
        $python = is_array($report['python'] ?? null) ? $report['python'] : [];
        $pythonBasic = !empty($python['basic']);
        $allOk = $ready && $missing === [] && $permissions && $skill && $pythonBasic;

        $lines = [
            self::heading('言及本机环境自检', $color),
            '  '.self::mark($allOk ? 'ok' : 'fail', $color).' 整体结论      '.($allOk ? '通过' : '存在异常（请检查下方 × 项）'),
            '  '.self::mark('bullet', $color).' 实例目录      '.(string) ($report['instance'] ?? '-'),
            '  '.self::mark('bullet', $color).' 程序版本      '.(string) ($report['release'] ?? '-'),
            '  '.self::mark('bullet', $color).' PHP 运行时    '.(string) ($report['php'] ?? PHP_VERSION),
            '  '.self::mark($missing === [] ? 'ok' : 'fail', $color).' PHP 扩展      '.($missing === [] ? '全部就绪' : '缺失：'.implode(', ', $missing)),
            '  '.self::mark($permissions ? 'ok' : 'fail', $color).' 目录权限      '.($permissions ? '仅当前用户可读写' : '存在过宽权限或符号链接风险'),
            '  '.self::mark($ready ? 'ok' : 'fail', $color).' 数据库与账号  '.($ready ? '已就绪' : '未就绪'),
            '  '.self::mark($skill ? 'ok' : 'fail', $color).' 技能资产      '.($skill ? '校验通过' : '校验未通过'),
        ];

        $pyVersion = isset($python['version']) ? (string) $python['version'] : '未探测到版本';
        $optional = [];
        if (!empty($python['weasyprint'])) {
            $optional[] = 'WeasyPrint';
        }
        if (!empty($python['reportlab'])) {
            $optional[] = 'ReportLab';
        }
        $pyDetail = $pythonBasic
            ? ($pyVersion.($optional !== [] ? '（基础就绪，可选 PDF：'.implode('/', $optional).'）' : '（基础就绪，PDF 可选引擎未安装）'))
            : ($pyVersion.'（基础排版依赖缺失）');
        $lines[] = '  '.self::mark($pythonBasic ? 'ok' : 'fail', $color).' Python 环境   '.$pyDetail;

        $svc = $report['services'] ?? null;
        if (!is_array($svc)) {
            $lines[] = '  '.self::mark('idle', $color).' 后台服务      未运行';
        } else {
            $svcReady = !empty($svc['ready']);
            $roles = is_array($svc['services'] ?? null) ? array_keys($svc['services']) : [];
            $lines[] = '  '.self::mark($svcReady ? 'ok' : 'fail', $color).' 后台服务      '.($svcReady ? '运行中' : '未完全就绪').($roles !== [] ? '（'.implode(' / ', $roles).'）' : '');
        }

        $lines[] = '  '.self::dim('↳ 完整诊断 JSON：yanji doctor --json', $color);

        return implode("\n", $lines)."\n";
    }

    private static function heading(string $text, bool $color): string
    {
        return $color ? "\033[1m".$text."\033[0m" : $text;
    }

    private static function dim(string $text, bool $color): string
    {
        return $color ? "\033[2m".$text."\033[0m" : $text;
    }

    private static function mark(string $kind, bool $color): string
    {
        return match ($kind) {
            'ok' => $color ? "\033[32m✓\033[0m" : '✓',
            'fail' => $color ? "\033[31m×\033[0m" : '×',
            'idle' => $color ? "\033[2m○\033[0m" : '○',
            default => $color ? "\033[2m•\033[0m" : '•',
        };
    }
}
