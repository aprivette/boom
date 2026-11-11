<?php

namespace Boom\Support;

use Symfony\Component\Process\Process;

/**
 * Runs external commands (git, docker, cp) and turns failures into BoomException.
 */
class Shell
{
    /**
     * Variables that would make Compose or Sail target a different project than the
     * directory we run in. They are stripped from every child process so the .env
     * file of that directory is the only source of truth.
     */
    private const SCRUBBED_ENV = ['COMPOSE_FILE', 'COMPOSE_PROJECT_NAME', 'APP_ENV'];

    /**
     * Run a command and return its trimmed stdout. Throws when it exits non-zero.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public function run(array $command, ?string $cwd = null, array $env = []): string
    {
        $process = $this->process($command, $cwd, $env);
        $process->run();

        if (! $process->isSuccessful()) {
            throw BoomException::commandFailed($command, $process);
        }

        return trim($process->getOutput());
    }

    /**
     * Run a command and report whether it succeeded, without throwing.
     *
     * @param  list<string>  $command
     */
    public function succeeds(array $command, ?string $cwd = null): bool
    {
        $process = $this->process($command, $cwd, []);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function process(array $command, ?string $cwd, array $env): Process
    {
        $scrubbed = array_fill_keys(self::SCRUBBED_ENV, false);

        return new Process($command, $cwd, array_merge($scrubbed, $env), null, null);
    }
}
