<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use Closure;

/**
 * The per-source lock file of a volume copy, which also records the containers
 * paused for that copy. The record is written before pausing and emptied after
 * unpausing, so it only outlives a copy whose process was killed outright
 * (SIGKILL), with no chance to unpause. A record nobody holds the lock on is
 * therefore stale, and the next boom command unpauses what it lists.
 *
 * This is a crash record of one running command, not state about booms.
 */
class PauseRecord
{
    public static function path(string $source): string
    {
        return sys_get_temp_dir()."/boom-{$source}.lock";
    }

    /**
     * @param  resource  $lock  the open, locked file
     * @param  list<string>  $ids
     */
    public static function write($lock, array $ids): void
    {
        ftruncate($lock, 0);
        rewind($lock);
        fwrite($lock, implode("\n", $ids)."\n");
        fflush($lock);
    }

    /**
     * @param  resource  $lock
     */
    public static function clear($lock): void
    {
        if (is_resource($lock)) {
            ftruncate($lock, 0);
        }
    }

    /**
     * Unpause the containers of every stale record. Never throws: a command
     * must still run when this cannot, so the user is told what to run instead.
     *
     * @param  Closure(string): void  $report
     */
    public static function recover(Docker $docker, Closure $report): void
    {
        foreach (glob(self::path('*')) ?: [] as $file) {
            $lock = @fopen($file, 'c+');
            if ($lock === false) {
                continue;
            }

            try {
                // Locked: a copy is running and will unpause its own containers.
                if (! flock($lock, LOCK_EX | LOCK_NB)) {
                    continue;
                }

                $paused = array_values(array_filter(explode("\n", (string) stream_get_contents($lock))));
                if ($paused === []) {
                    continue;
                }

                try {
                    $paused = $docker->stillPaused($paused);
                    $docker->unpause($paused);
                } catch (BoomException) {
                    $report('Warning: an interrupted `boom create` left containers paused and they could not be unpaused. Run: docker unpause '.implode(' ', $paused));

                    continue;
                }

                self::clear($lock);
                if ($paused !== []) {
                    $report(sprintf('Unpaused %d container(s) that an interrupted `boom create` left paused: %s', count($paused), implode(', ', $paused)));
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
