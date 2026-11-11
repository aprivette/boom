<?php

namespace Boom\Commands;

use Boom\Booms\Boom;
use Boom\Booms\Creator;
use Boom\Booms\Project;
use Boom\Support\BoomException;

class CreateCommand extends BoomCommand
{
    protected $signature = 'create
        {name? : Boom name (lowercase letters, digits, dashes). Defaults to the ticket ID}
        {--ticket= : Ticket ID, e.g. ABC-123. Branch becomes <ticket> (or <ticket>-<name> with a name), domain <ticket>.<project>.local}
        {--from= : Git ref to branch from. Defaults to the freshly pulled default branch}
        {--from-boom= : Copy volumes from this boom instead of the main checkout}
        {--json : Output JSON}';

    protected $description = 'Create a boom: worktree, containers, volumes, domain and copied data';

    protected function perform(Project $project): array
    {
        $ticket = $this->option('ticket');
        $name = $this->argument('name');

        if ($name === null && $ticket === null) {
            throw new BoomException('Give a boom name or a --ticket, e.g. `boom create --ticket ABC-123`.');
        }
        if ($ticket !== null) {
            Boom::validateName(strtolower($ticket));
        }

        [$boom, $warnings] = app(Creator::class)->create(
            $project,
            $name === null ? null : Boom::validateName($name),
            $ticket,
            $this->option('from'),
            $this->option('from-boom'),
            $this->progress(),
        );

        return [...$this->describe($boom), 'warnings' => $warnings];
    }

    protected function render(array $result): void
    {
        $warnings = $result['warnings'];
        unset($result['warnings']);

        $this->renderBoom($result);
        foreach ($warnings as $warning) {
            $this->warn($warning);
        }
        $this->info("Boom {$result['name']} is up at {$result['url']}");
    }
}
