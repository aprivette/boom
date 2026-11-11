<?php

namespace Boom\Commands;

use Boom\Booms\Destroyer;
use Boom\Booms\Project;

class DestroyCommand extends BoomCommand
{
    protected $signature = 'destroy
        {name : Boom name}
        {--force : Destroy even when the worktree has uncommitted changes}
        {--json : Output JSON}';

    protected $description = 'Remove a boom\'s containers, volumes and worktree, and its branch when merged';

    protected function perform(Project $project): array
    {
        $boom = $project->boom($this->docker(), $this->argument('name'));
        $branch = app(Destroyer::class)->destroy($boom, (bool) $this->option('force'), $this->progress());

        return ['name' => $boom->name, 'destroyed' => true, ...$branch];
    }

    protected function render(array $result): void
    {
        $this->info("Destroyed boom {$result['name']}.");

        if ($result['branch_deleted']) {
            $this->line("Deleted branch {$result['branch']}.");
        } elseif ($result['branch_note'] !== null) {
            $this->warn($result['branch_note']);
        }
    }
}
