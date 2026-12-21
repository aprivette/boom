<?php

namespace Boom\Commands;

use Boom\Booms\Project;
use Boom\Booms\Skill;
use Boom\Support\Shell;

class SkillCommand extends BoomCommand
{
    protected $signature = 'skill {--json : Output JSON}';

    protected $description = 'Write the boom-environments agent skill into .claude/skills of the current checkout';

    protected function perform(Project $project): array
    {
        // The checkout boom is run from: the main one, or a boom's own worktree.
        $root = app(Shell::class)->run(['git', 'rev-parse', '--show-toplevel'], (string) getcwd());

        return ['path' => Skill::publish($root)];
    }

    protected function render(array $result): void
    {
        $this->line("Wrote {$result['path']}. Run this again after `composer update aprivette/boom`.");
    }
}
