<?php

namespace Boom\Commands;

use Boom\Booms\Boom;
use Boom\Booms\Docker;
use Boom\Booms\PauseRecord;
use Boom\Booms\Project;
use Boom\Support\BoomException;
use Boom\Support\Shell;
use LaravelZero\Framework\Commands\Command;
use Throwable;

/**
 * Shared plumbing: project detection, --json output, progress on stderr and
 * failures reported as a message instead of a stack trace.
 */
abstract class BoomCommand extends Command
{
    /**
     * Do the work and return the result to print.
     *
     * @return array<string, mixed>
     */
    abstract protected function perform(Project $project): array;

    /**
     * Print the result for humans.
     *
     * @param  array<string, mixed>  $result
     */
    abstract protected function render(array $result): void;

    public function handle(Shell $shell): int
    {
        // A create that was killed outright may have left its source paused.
        PauseRecord::recover($this->docker(), $this->progress());

        try {
            $result = $this->perform(Project::detect($shell, (string) getcwd()));
        } catch (Throwable $e) {
            // Unexpected errors (not BoomException) keep their stack trace with -v.
            if (! $e instanceof BoomException && $this->output->isVerbose()) {
                throw $e;
            }

            if ($this->option('json')) {
                $this->line(json_encode(['error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->output->getErrorStyle()->writeln("<error>{$e->getMessage()}</error>");
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($result);
        }

        return self::SUCCESS;
    }

    protected function docker(): Docker
    {
        return app(Docker::class);
    }

    /** Progress goes to stderr so stdout stays clean for --json. */
    protected function progress(): \Closure
    {
        return fn (string $message) => $this->output->getErrorStyle()->writeln("<comment>-></comment> {$message}");
    }

    /**
     * @return array<string, mixed>
     */
    protected function describe(Boom $boom): array
    {
        $states = $this->docker()->boomStates($boom->project->name())[$boom->name] ?? [];

        return $boom->toArray(Docker::status($states));
    }

    /**
     * @param  array<string, mixed>  $boom
     */
    protected function renderBoom(array $boom): void
    {
        $this->table(['Field', 'Value'], collect($boom)->map(fn ($value, $key) => [$key, $value ?? '-'])->values()->all());
    }

    protected function requireWorktree(Boom $boom): void
    {
        if ($boom->worktree === null) {
            throw new BoomException("Boom \"{$boom->name}\" has no worktree, only leftover containers or volumes. Run `boom destroy {$boom->name}` to clean them up.");
        }
    }
}
