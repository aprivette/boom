<?php

namespace Boom\Support;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs external commands (git, docker, cp) and turns failures into BoomException.
 */
class Shell
{
    /**
     * Seconds a command may stay silent before it is stopped. Long steps keep
     * printing (image pulls, dependency installs), so silence this long means a
     * stalled daemon, network or prompt rather than slow work.
     */
    public const IDLE_TIMEOUT = 600;

    /**
     * Variables that would make Compose or Sail target a different project than the
     * directory we run in. They are stripped from every child process so the .env
     * file of that directory is the only source of truth.
     */
    private const SCRUBBED_ENV = ['COMPOSE_FILE', 'COMPOSE_PROJECT_NAME', 'APP_ENV'];

    /**
     * @param  resource  $stderr  where the output of live commands is forwarded
     */
    public function __construct(private $stderr = STDERR) {}

    /**
     * Run a command and return its trimmed stdout. Throws when it exits non-zero
     * or prints nothing for $idleTimeout seconds (null: no limit).
     *
     * With $live, everything the command prints is also forwarded to stderr as it
     * arrives, so a step that takes minutes shows that it is working.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public function run(array $command, ?string $cwd = null, array $env = [], bool $live = false, ?int $idleTimeout = self::IDLE_TIMEOUT): string
    {
        $process = $this->process($command, $cwd, $env, $idleTimeout);
        $this->wait($process, $command, $live ? fn (string $type, string $output) => fwrite($this->stderr, $output) : null);

        if (! $process->isSuccessful()) {
            throw BoomException::commandFailed($command, $process);
        }

        return trim($process->getOutput());
    }

    /**
     * Run a command and report whether it succeeded, without throwing. A command
     * that stalls still throws: that is not an answer.
     *
     * @param  list<string>  $command
     */
    public function succeeds(array $command, ?string $cwd = null): bool
    {
        $process = $this->process($command, $cwd, [], self::IDLE_TIMEOUT);
        $this->wait($process, $command, null);

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $command
     */
    private function wait(Process $process, array $command, ?callable $forward): void
    {
        try {
            $process->run($forward);
        } catch (ProcessTimedOutException) {
            throw BoomException::commandStalled($command, (int) $process->getIdleTimeout());
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function process(array $command, ?string $cwd, array $env, ?int $idleTimeout): Process
    {
        $scrubbed = array_fill_keys(self::SCRUBBED_ENV, false);

        return (new Process($command, $cwd, array_merge($scrubbed, $env), null, null))->setIdleTimeout($idleTimeout);
    }
}
