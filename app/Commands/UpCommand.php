<?php

namespace Boom\Commands;

use Boom\Booms\Project;

class UpCommand extends BoomCommand
{
    protected $signature = 'up {name : Boom name} {--json : Output JSON}';

    protected $description = 'Start a boom\'s containers';

    protected function perform(Project $project): array
    {
        $boom = $project->boom($this->docker(), $this->argument('name'));
        $this->requireWorktree($boom);

        ($this->progress())("Starting {$boom->composeProject()}");
        $this->docker()->sail($boom->path(), ['up', '-d']);

        ($this->progress())("Waiting for {$boom->url()} to answer");
        if (! $boom->waitUntilServing()) {
            ($this->progress())("Warning: {$boom->url()} did not answer within 60 seconds. Check `./vendor/bin/sail logs` in {$boom->path()}.");
        }

        return $this->describe($boom);
    }

    protected function render(array $result): void
    {
        $this->renderBoom($result);
    }
}
