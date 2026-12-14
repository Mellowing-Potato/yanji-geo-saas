<?php

namespace App\Support;

/** Keep a task's PHP timer from affecting the next job in a long-lived worker. */
final class ExecutionTimeLimit
{
    public static function scoped(int $seconds, callable $callback): mixed
    {
        $previous = (int) ini_get('max_execution_time');
        set_time_limit($seconds);

        try {
            return $callback();
        } finally {
            // Restoring 0 disarms the CLI timer. Preserve a caller's nonzero
            // setting too; do not make a bounded HTTP request unlimited.
            set_time_limit($previous);
        }
    }

    /** Raise a bounded PHP timer when a call's HTTP timeout exceeds it, without shortening CLI or higher limits. */
    public static function ensureAtLeast(int $seconds, callable $callback): mixed
    {
        $previous = (int) ini_get('max_execution_time');
        if ($seconds <= 0 || $previous <= 0 || $previous >= $seconds) {
            return $callback();
        }

        return self::scoped($seconds, $callback);
    }
}
