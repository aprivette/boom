<?php

namespace Boom\Commands;

use Boom\Booms\Project;

class DownCommand extends BoomCommand
{
    protected $signature = 'down {name : Boom name} {--json : Output JSON}';

    protected $description = 'Stop and remove a boom\'s containers, keeping its volumes';

    protected function perform(Project $project): array
    {
        $boom = $project->boom($this->docker(), $this->argument('name'));
        $this->requireWorktree($boom);

        ($this->progress())("Stopping {$boom->composeProject()}");
        $this->docker()->sail($boom->path(), ['down']);

        return $this->describe($boom);
    }

    protected function render(array $result): void
    {
        $this->renderBoom($result);
    }
}
