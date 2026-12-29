<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use Boom\Support\Shell;

/**
 * A Sail project: its main checkout and the sibling directory that holds its booms.
 */
class Project
{
    /** Compose's own lookup order for the default file. */
    private const COMPOSE_FILES = ['compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'];

    public function __construct(
        private readonly Shell $shell,
        public readonly string $path,
    ) {}

    /**
     * Detect the project from any directory inside its main checkout or one of its booms.
     */
    public static function detect(Shell $shell, string $cwd): self
    {
        if (! $shell->succeeds(['git', 'rev-parse', '--is-inside-work-tree'], $cwd)) {
            throw new BoomException("Not inside a git repository: {$cwd}. Run boom from a Sail project.");
        }

        $worktrees = Worktree::all($shell, $cwd);
        $project = new self($shell, $worktrees[0]->path);

        // The name becomes a Compose project name and a .local domain label.
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\z/', $project->name())) {
            throw new BoomException(sprintf(
                'The project directory name "%s" cannot be used: boom uses it as a Compose project name and a .local domain label, so it may only contain letters, digits and dashes, must start and end with a letter or digit, and be at most 63 characters.',
                basename($project->path),
            ));
        }

        if (! is_file($project->path.'/vendor/bin/sail')) {
            throw new BoomException("{$project->path} is not a Sail project: vendor/bin/sail is missing. Run composer install there first.");
        }

        $project->baseComposeFiles();

        return $project;
    }

    /** Lowercased directory name of the main checkout, e.g. "my-app". */
    public function name(): string
    {
        return strtolower(basename($this->path));
    }

    /** e.g. ~/Projects/my-app.booms */
    public function boomsPath(): string
    {
        return dirname($this->path).'/'.basename($this->path).'.booms';
    }

    public function env(): EnvFile
    {
        return new EnvFile($this->path.'/.env');
    }

    public function git(string ...$args): string
    {
        return $this->shell->run(['git', '-C', $this->path, ...$args]);
    }

    public function defaultBranch(): string
    {
        // origin/HEAD is only set by clone or `git remote set-head`; fall back when it is missing.
        if ($this->hasOrigin() && $this->shell->succeeds(['git', '-C', $this->path, 'symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD'])) {
            $ref = $this->git('symbolic-ref', '--quiet', '--short', 'refs/remotes/origin/HEAD');

            return substr($ref, strlen('origin/'));
        }

        foreach (['main', 'master'] as $branch) {
            if ($this->branchExists($branch)) {
                return $branch;
            }
        }

        throw new BoomException('Cannot determine the default branch: no origin/HEAD and no main or master branch.');
    }

    public function hasOrigin(): bool
    {
        return in_array('origin', explode("\n", $this->git('remote')), true);
    }

    public function branchExists(string $branch): bool
    {
        return $this->shell->succeeds(['git', '-C', $this->path, 'show-ref', '--verify', '--quiet', "refs/heads/{$branch}"]);
    }

    /**
     * Fetch the default branch from origin. Only remote-tracking refs change: no
     * local branch or checked-out files are touched.
     */
    public function fetchDefaultBranch(string $default): void
    {
        if ($this->hasOrigin()) {
            $this->git('fetch', 'origin', $default);
        }
    }

    /** origin/<default> when origin has it, else the local default branch. */
    public function defaultRef(string $default): string
    {
        $remote = "refs/remotes/origin/{$default}";

        return $this->hasOrigin() && $this->shell->succeeds(['git', '-C', $this->path, 'show-ref', '--verify', '--quiet', $remote])
            ? "origin/{$default}"
            : $default;
    }

    /**
     * The compose files the main checkout uses, relative to the project root.
     *
     * @return list<string>
     */
    public function baseComposeFiles(): array
    {
        $configured = $this->env()->get('COMPOSE_FILE');

        if ($configured !== null && $configured !== '') {
            return explode(':', $configured);
        }

        foreach (self::COMPOSE_FILES as $file) {
            if (is_file("{$this->path}/{$file}")) {
                return [$file];
            }
        }

        throw new BoomException("No compose file found in {$this->path}.");
    }

    public function appService(): string
    {
        return $this->env()->get('APP_SERVICE') ?: 'laravel.test';
    }

    /**
     * Every boom of this project: worktrees inside the booms directory plus any
     * containers labelled for this project whose worktree is gone.
     *
     * @return array<string, Boom>
     */
    public function booms(Docker $docker): array
    {
        $booms = [];

        foreach (Worktree::all($this->shell, $this->path) as $worktree) {
            if (dirname($worktree->path) === $this->boomsPath()) {
                $name = basename($worktree->path);
                $booms[$name] = new Boom($this, $name, $worktree);
            }
        }

        foreach (array_keys($docker->boomStates($this->name())) as $name) {
            $booms[$name] ??= new Boom($this, $name, null);
        }

        ksort($booms);

        return $booms;
    }

    public function boom(Docker $docker, string $name): Boom
    {
        return $this->booms($docker)[$name]
            ?? throw new BoomException("No boom named \"{$name}\" in {$this->name()}. Run `boom list` to see the booms that exist.");
    }
}
