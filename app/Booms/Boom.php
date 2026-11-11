<?php

namespace Boom\Booms;

use Boom\Support\BoomException;

/**
 * An isolated Sail instance: a worktree in the project's booms directory plus the
 * Compose project "<project>-<name>" that runs it.
 */
class Boom
{
    public function __construct(
        public readonly Project $project,
        public readonly string $name,
        public readonly ?Worktree $worktree,
    ) {}

    public static function validateName(string $name): string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]*\z/', $name)) {
            throw new BoomException("Invalid boom name \"{$name}\": use lowercase letters, digits and dashes, starting with a letter or digit.");
        }

        return $name;
    }

    /**
     * boom/<name> without a ticket, <ticket> with only a ticket, <ticket>-<name> with both.
     * $name is null when the user gave no name.
     */
    public static function branchFor(?string $name, ?string $ticket): string
    {
        return match (true) {
            $ticket === null => "boom/{$name}",
            $name === null => strtolower($ticket),
            default => strtolower($ticket)."-{$name}",
        };
    }

    /** <ticket-or-name>.<project>.local */
    public static function domainFor(Project $project, string $name, ?string $ticket): string
    {
        return strtolower($ticket ?? $name).'.'.$project->name().'.local';
    }

    public function path(): string
    {
        return $this->project->boomsPath().'/'.$this->name;
    }

    public function composeProject(): string
    {
        return $this->project->name().'-'.$this->name;
    }

    /** Lives beside the worktree, not in it, so it can never be committed by accident. */
    public function overridePath(): string
    {
        return $this->project->boomsPath().'/'.$this->name.'.compose.yaml';
    }

    /** Delete the override, and the booms directory once it holds nothing else. */
    public function removeOverride(): void
    {
        if (is_file($this->overridePath())) {
            unlink($this->overridePath());
        }

        $dir = $this->project->boomsPath();
        if (is_dir($dir) && count(scandir($dir)) === 2) {
            rmdir($dir);
        }
    }

    public function env(): EnvFile
    {
        return new EnvFile($this->path().'/.env');
    }

    public function url(): ?string
    {
        return $this->worktree ? $this->env()->get('APP_URL') : null;
    }

    /** Host part of APP_URL, e.g. abc-123.my-app.local. */
    public function domain(): ?string
    {
        $url = $this->url();

        return $url === null ? null : parse_url($url, PHP_URL_HOST);
    }

    /** The database service, reached through OrbStack's container domain. */
    public function dbHost(): ?string
    {
        $service = $this->worktree ? $this->env()->get('DB_HOST') : null;

        return $service ? "{$service}.{$this->composeProject()}.orb.local" : null;
    }

    /**
     * Wait until the boom's URL answers with any HTTP status. OrbStack starts routing
     * the domain a few seconds after the container comes up. Only reachability is
     * checked here, so certificate trust is not verified.
     */
    public function waitUntilServing(int $seconds = 60): bool
    {
        $url = $this->url();
        if ($url === null) {
            return false;
        }

        $context = stream_context_create([
            'http' => ['method' => 'HEAD', 'timeout' => 2, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $deadline = time() + $seconds;

        do {
            if (@file_get_contents($url, false, $context) !== false) {
                return true;
            }
            usleep(250_000);
        } while (time() < $deadline);

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $status): array
    {
        return [
            'name' => $this->name,
            'project' => $this->project->name(),
            'path' => $this->worktree ? $this->path() : null,
            'url' => $this->url(),
            'db_host' => $this->dbHost(),
            'branch' => $this->worktree?->branch,
            'status' => $status,
            'compose_project' => $this->composeProject(),
        ];
    }
}
