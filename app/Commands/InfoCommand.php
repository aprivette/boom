<?php

namespace Boom\Commands;

use Boom\Booms\Project;

class InfoCommand extends BoomCommand
{
    protected $signature = 'info {name : Boom name} {--json : Output JSON}';

    protected $description = 'Show a boom\'s path, URL, DB host, branch and status';

    protected function perform(Project $project): array
    {
        return $this->describe($project->boom($this->docker(), $this->argument('name')));
    }

    protected function render(array $result): void
    {
        $this->renderBoom($result);
    }
}
