<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Application;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Throwable;

/**
 * 便携版无壳层调度器循环。
 *
 * 相比 Laravel 内置 `schedule:work` 每分钟经 `cmd.exe` / `/bin/sh` 二次套壳拉起
 * `schedule:run` 再拉起各命令，本命令在启动时立即写入首次调度器心跳（无需等待整分钟边界），
 * 并在每个整分钟直接通过 `proc_open(..., ['bypass_shell' => true])` 按参数数组拉起各到期
 * Artisan 命令，彻底消除 Windows 下 `cmd.exe` 嵌套执行被杀软/沙箱拦截报 `Access is denied.`
 * 的问题，同时完整保留 `YANJI_UPGRADE_HOLD` 与 `withoutOverlapping()` 约束。
 */
class PortableSchedulerCommand extends Command
{
    protected $signature = 'yanji:scheduler
        {--once : 仅执行一次当前到期任务后退出（供测试与诊断）}
        {--heartbeat-only : 仅记录一次调度器心跳后退出（供测试）}
        {--max-ticks=0 : 最多执行指定分钟轮次后退出（0 表示持续运行）}';

    protected $description = '便携版无壳层调度器循环（绕过 cmd.exe 嵌套并立即写入首次心跳）';

    private bool $stopping = false;

    public function handle(Schedule $schedule): int
    {
        $this->installSignalHandlers();

        $this->recordHeartbeat();

        if ($this->option('heartbeat-only')) {
            return self::SUCCESS;
        }

        if ($this->option('once')) {
            $this->runDueEvents($schedule);

            return self::SUCCESS;
        }

        $maxTicks = max(0, (int) $this->option('max-ticks'));
        $ticks = 0;
        $lastMinute = intdiv(time(), 60);

        while (! $this->shouldStop()) {
            $currentMinute = intdiv(time(), 60);
            if ($currentMinute > $lastMinute) {
                $lastMinute = $currentMinute;
                $this->runDueEvents($schedule);
                $ticks++;
                if ($maxTicks > 0 && $ticks >= $maxTicks) {
                    break;
                }
            }

            usleep(250_000);
        }

        return self::SUCCESS;
    }

    /**
     * 顺序执行当前所有到期且通过过滤条件（含 YANJI_UPGRADE_HOLD）的计划任务。
     *
     * @return list<string> 本轮实际执行的任务标识（供单元测试断言）
     */
    public function runDueEvents(Schedule $schedule): array
    {
        $executed = [];

        foreach ($schedule->dueEvents($this->laravel) as $event) {
            if ($this->shouldStop()) {
                break;
            }
            if (! $event->filtersPass($this->laravel)) {
                continue;
            }
            if ($this->runEvent($event)) {
                $executed[] = (string) ($event->description ?: $event->command ?: 'callback');
            }
        }

        return $executed;
    }

    /**
     * 从 Laravel Schedule::command() 生成的事件中提取 Artisan 参数数组。
     * 若为非 Artisan 命令或包含未引用的壳层操作符，返回 null 交由回退路径处理。
     *
     * @return list<string>|null
     */
    public static function extractArtisanArguments(Event $event): ?array
    {
        if ($event instanceof CallbackEvent) {
            return null;
        }

        $command = $event->command;
        if (! is_string($command) || trim($command) === '') {
            return null;
        }

        $prefix = Application::phpBinary().' '.Application::artisanBinary().' ';
        if (! str_starts_with($command, $prefix)) {
            return null;
        }

        $remainder = trim(substr($command, strlen($prefix)));
        if ($remainder === '') {
            return null;
        }

        return self::tokenizeCommandArguments($remainder);
    }

    /**
     * 将简单的 Artisan 参数串拆分为参数数组；遇到未引用的壳层控制符时返回 null。
     *
     * @return list<string>|null
     */
    public static function tokenizeCommandArguments(string $raw): ?array
    {
        $args = [];
        $current = '';
        $inToken = false;
        $quote = null;
        $length = strlen($raw);

        for ($i = 0; $i < $length; $i++) {
            $ch = $raw[$i];

            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null;
                    continue;
                }
                if ($quote === '"' && $ch === '\\' && $i + 1 < $length && in_array($raw[$i + 1], ['"', '\\'], true)) {
                    $current .= $raw[++$i];
                    continue;
                }
                $current .= $ch;
                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $inToken = true;
                continue;
            }

            if (in_array($ch, ['|', '&', ';', '>', '<', '`', "\r", "\n"], true)) {
                return null;
            }

            if (ctype_space($ch)) {
                if ($inToken) {
                    $args[] = $current;
                    $current = '';
                    $inToken = false;
                }
                continue;
            }

            $current .= $ch;
            $inToken = true;
        }

        if ($quote !== null) {
            return null;
        }

        if ($inToken) {
            $args[] = $current;
        }

        return $args === [] ? null : $args;
    }

    /**
     * 构建与当前父 PHP 进程配置一致的子进程启动参数，兼容 Windows 中文路径无 php.ini (-n) 场景。
     *
     * @return list<string>
     */
    public static function phpChildArgs(): array
    {
        $loadedIni = php_ini_loaded_file();
        if (is_string($loadedIni) && $loadedIni !== '') {
            $scanned = php_ini_scanned_files();
            if (is_string($scanned) && trim($scanned) !== '' && getenv('PHP_INI_SCAN_DIR') === false) {
                return [];
            }

            return ['-c', $loadedIni];
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }

        $args = [
            '-n',
            '-d', 'upload_max_filesize='.(ini_get('upload_max_filesize') ?: '10M'),
            '-d', 'post_max_size='.(ini_get('post_max_size') ?: '20M'),
            '-d', 'memory_limit='.(ini_get('memory_limit') ?: '512M'),
            '-d', 'display_errors=Off',
            '-d', 'log_errors=On',
            '-d', 'expose_php=Off',
            '-d', 'variables_order=EGPCS',
        ];

        foreach (['curl.cainfo', 'openssl.cafile', 'extension_dir'] as $setting) {
            $val = ini_get($setting);
            if (is_string($val) && $val !== '') {
                $args[] = '-d';
                $args[] = $setting.'="'.$val.'"';
            }
        }

        foreach (['curl', 'fileinfo', 'gd', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'zip'] as $ext) {
            if (extension_loaded($ext)) {
                $args[] = '-d';
                $args[] = 'extension='.$ext;
            }
        }

        return $args;
    }

    private function runEvent(Event $event): bool
    {
        $acquiredMutex = false;
        if ($event->withoutOverlapping) {
            if (! $event->mutex->create($event)) {
                return false;
            }
            $acquiredMutex = true;
        }

        try {
            $event->callBeforeCallbacks($this->laravel);

            $argv = self::extractArtisanArguments($event);
            if ($argv === ['ops:heartbeat']) {
                $this->recordHeartbeat();
            } elseif ($argv !== null) {
                $this->runArtisanSubprocess($argv);
            } else {
                $event->run($this->laravel);
            }
        } catch (Throwable $e) {
            $label = (string) ($event->description ?: $event->command ?: 'scheduled-event');
            fwrite(STDERR, gmdate('c').' [yanji:scheduler] '.$label.' failed: '.$e->getMessage()."\n");
        } finally {
            try {
                $event->callAfterCallbacks($this->laravel);
            } catch (Throwable) {
            }
            if ($acquiredMutex) {
                try {
                    $event->mutex->forget($event);
                } catch (Throwable) {
                }
            }
        }

        return true;
    }

    /**
     * @param list<string> $argv
     */
    private function runArtisanSubprocess(array $argv): void
    {
        if (! in_array('--no-interaction', $argv, true) && ! in_array('-n', $argv, true)) {
            $argv[] = '--no-interaction';
        }

        $cmd = [PHP_BINARY, ...self::phpChildArgs(), base_path('artisan'), ...$argv];
        $nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDev, 'r'],
            1 => ['file', $nullDev, 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes, base_path(), null, ['bypass_shell' => true]);
        if (! is_resource($proc)) {
            fwrite(STDERR, gmdate('c').' [yanji:scheduler] 无法启动计划任务子进程：'.implode(' ', $argv)."\n");

            return;
        }

        $stderr = '';
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            $stderr = trim((string) stream_get_contents($pipes[2], 4096));
            fclose($pipes[2]);
        }

        $exitCode = proc_close($proc);
        if ($exitCode !== 0) {
            $detail = $stderr !== '' ? ' | '.$stderr : '';
            fwrite(STDERR, gmdate('c').' [yanji:scheduler] '.implode(' ', $argv).' exited '.$exitCode.$detail."\n");
        }
    }

    private function recordHeartbeat(): void
    {
        try {
            $this->callSilent('ops:heartbeat');
        } catch (Throwable $e) {
            fwrite(STDERR, gmdate('c').' [yanji:scheduler] ops:heartbeat failed: '.$e->getMessage()."\n");
        }
    }

    private function installSignalHandlers(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }
    }

    private function shouldStop(): bool
    {
        if ($this->stopping) {
            return true;
        }

        $stopFile = getenv('YANJI_STOP_FILE');

        return is_string($stopFile) && $stopFile !== '' && is_file($stopFile);
    }
}
