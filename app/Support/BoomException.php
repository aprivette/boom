<?php

namespace Boom\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A failure that is reported to the user as a plain message, without a stack trace.
 */
class BoomException extends RuntimeException
{
    /**
     * @param  list<string>  $command
     */
    public static function commandFailed(array $command, Process $process): self
    {
        $output = trim($process->getErrorOutput()."\n".$process->getOutput());
        $lines = array_slice(explode("\n", $output), -20);

        return new self(sprintf(
            "Command failed (exit %d): %s\n%s",
            $process->getExitCode(),
            implode(' ', $command),
            implode("\n", $lines),
        ));
    }

    /**
     * @param  list<string>  $command
     */
    public static function commandStalled(array $command, int $seconds): self
    {
        return new self(sprintf(
            'Command printed nothing for %d seconds and was stopped: %s',
            $seconds,
            implode(' ', $command),
        ));
    }
}
