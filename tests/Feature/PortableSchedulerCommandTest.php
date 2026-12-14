<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\PortableSchedulerCommand;
use App\Models\WorkerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PortableSchedulerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_heartbeat_only_writes_scheduler_heartbeat_immediately_with_service_generation(): void
    {
        $generation = bin2hex(random_bytes(16));
        $previous = getenv('YANJI_SERVICE_GENERATION');
        putenv('YANJI_SERVICE_GENERATION='.$generation);

        try {
            $this->artisan('yanji:scheduler', ['--heartbeat-only' => true])
                ->assertSuccessful();
        } finally {
            if ($previous === false) {
                putenv('YANJI_SERVICE_GENERATION');
            } else {
                putenv('YANJI_SERVICE_GENERATION='.$previous);
            }
        }

        $row = WorkerHeartbeat::query()->where('worker_id', 'scheduler')->first();
        $this->assertNotNull($row);
        $this->assertSame('running', $row->status);
        $this->assertSame($generation, $row->meta['generation'] ?? null);
    }

    public function test_extract_artisan_arguments_parses_all_registered_schedule_commands_and_rejects_shell_operators(): void
    {
        $schedule = app(Schedule::class);
        $events = $schedule->events();
        $this->assertNotEmpty($events);

        $extracted = [];
        foreach ($events as $event) {
            $argv = PortableSchedulerCommand::extractArtisanArguments($event);
            $this->assertIsArray($argv, 'Every Schedule::command() in routes/console.php must extract cleanly without shell fallback');
            $extracted[] = $argv;
        }

        $this->assertContains(['ops:heartbeat'], $extracted);
        $this->assertContains(['tasks:tick'], $extracted);
        $this->assertContains(['geo:projects-purge', '--apply'], $extracted);

        // Tokenizer safety guards
        $this->assertSame(['geo:monitoring-tick', '--flag=value'], PortableSchedulerCommand::tokenizeCommandArguments('geo:monitoring-tick --flag="value"'));
        $this->assertNull(PortableSchedulerCommand::tokenizeCommandArguments('ops:heartbeat && whoami'));
        $this->assertNull(PortableSchedulerCommand::tokenizeCommandArguments('ops:heartbeat | cat'));
        $this->assertNull(PortableSchedulerCommand::tokenizeCommandArguments('ops:heartbeat > /tmp/out'));
        $this->assertNull(PortableSchedulerCommand::tokenizeCommandArguments('ops:heartbeat "unclosed'));
    }

    public function test_upgrade_hold_allows_only_ops_heartbeat_during_portable_scheduler_run(): void
    {
        $hold = tempnam(sys_get_temp_dir(), 'yanji-sched-hold-');
        $this->assertNotFalse($hold);

        try {
            $script = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
$passing = [];
foreach ($schedule->events() as $event) {
    if ($event->filtersPass($app)) {
        $passing[] = App\Console\Commands\PortableSchedulerCommand::extractArtisanArguments($event);
    }
}
echo json_encode($passing, JSON_THROW_ON_ERROR);
PHP;
            $process = new Process(
                [PHP_BINARY, '-r', $script, base_path()],
                env: [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => ':memory:',
                    'YANJI_UPGRADE_HOLD' => $hold,
                ],
            );
            $process->mustRun();
            $passing = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame([['ops:heartbeat']], $passing, '升级维护门存在时调度器只应放行 ops:heartbeat，阻塞所有业务定时任务');
        } finally {
            @unlink($hold);
        }
    }

    public function test_without_overlapping_mutex_blocks_reentry_and_is_released_after_run(): void
    {
        $schedule = app(Schedule::class);
        $event = $schedule->command('ops:heartbeat')->everyMinute()->withoutOverlapping();

        // Pre-acquire mutex -> filtersPass() should block execution
        $this->assertTrue($event->mutex->create($event));
        try {
            $this->assertFalse($event->filtersPass($this->app));
        } finally {
            $event->mutex->forget($event);
        }

        // After releasing mutex -> filtersPass() passes and mutex is clean after --once
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('yanji:scheduler', ['--once' => true])->assertSuccessful();
        $this->assertFalse($event->mutex->exists($event), 'Mutex must be released after scheduled event completes');
    }
}
