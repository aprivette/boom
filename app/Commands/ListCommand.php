<?php

namespace Boom\Commands;

use Boom\Booms\Project;

class ListCommand extends BoomCommand
{
    protected $signature = 'list {--json : Output JSON}';

    protected $description = 'List the booms of the current project';

    protected function perform(Project $project): array
    {
        return [
            'project' => $project->name(),
            'booms' => array_values(array_map(fn ($boom) => $this->describe($boom), $project->booms($this->docker()))),
        ];
    }

    protected function render(array $result): void
    {
        if ($result['booms'] === []) {
            $this->line("No booms for {$result['project']} yet. Create one with `boom create <name>` or `boom create --ticket ABC-123`.");

            return;
        }

        $this->table(
            ['Name', 'Branch', 'Status', 'URL'],
            array_map(fn ($boom) => [$boom['name'], $boom['branch'] ?? '-', $boom['status'], $boom['url'] ?? '-'], $result['booms']),
        );
    }
}
