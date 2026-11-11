<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use Boom\Support\Shell;
use Closure;

/**
 * Removes a boom's containers, volumes, network, worktree and override, and its
 * branch when boom created it and it holds no work missing from the default branch.
 */
class Destroyer
{
    public function __construct(
        private readonly Shell $shell,
        private readonly Docker $docker,
    ) {}

    /**
     * @param  Closure(string): void  $progress
     * @return array{branch: ?string, branch_deleted: bool, branch_note: ?string}
     */
    public function destroy(Boom $boom, bool $force, Closure $progress): array
    {
        $project = $boom->project;
        $path = $boom->path();
        // Resolved first: if it fails, nothing has been removed yet.
        $base = $project->defaultRef($project->defaultBranch());

        if ($boom->worktree !== null && ! $force) {
            $changes = $this->shell->run(['git', '-C', $path, 'status', '--porcelain']);

            if ($changes !== '') {
                throw new BoomException("Boom \"{$boom->name}\" has uncommitted changes:\n{$changes}\n\nCommit or discard them, or run `boom destroy {$boom->name} --force` to lose them.");
            }
        }

        $progress('Removing containers, volumes and network');
        $this->docker->removeBoom($project->name(), $boom->name);

        if ($boom->worktree !== null) {
            $progress("Removing worktree {$path}");
            $project->git(...['worktree', 'remove', ...($force ? ['--force'] : []), $path]);
        }

        $boom->removeOverride();

        return $this->deleteBranch($project, $boom->name, $boom->worktree?->branch, $base, $progress);
    }

    /**
     * Delete the branch `boom create` made for this boom, found by its marker
     * (branch.<branch>.boom = <name>), when it has no commits missing from $base
     * (origin/<default> when origin exists, else the local default branch). Whatever the worktree has checked out is never deleted
     * unless it is that branch.
     *
     * @param  Closure(string): void  $progress
     * @return array{branch: ?string, branch_deleted: bool, branch_note: ?string}
     */
    private function deleteBranch(Project $project, string $name, ?string $checkedOut, string $base, Closure $progress): array
    {
        $marked = $this->markedBranch($project, $name);
        $notes = [];
        $deleted = false;

        if ($marked !== null) {
            if (self::hasUniqueCommits($project->git('cherry', $base, $marked))) {
                // The boom is gone; the kept branch is now plain user work.
                $project->git('config', '--unset', "branch.{$marked}.boom");
                $notes[] = "Kept branch {$marked}: it has commits that are not in {$base}.";
            } else {
                $progress("Deleting branch {$marked}");
                $project->git('branch', '-D', $marked);
                $deleted = true;
            }
        }

        if ($checkedOut !== null && $checkedOut !== $marked) {
            $notes[] = "Left branch {$checkedOut} untouched: it was not created by boom {$name}.";
        }

        return [
            'branch' => $marked ?? $checkedOut,
            'branch_deleted' => $deleted,
            'branch_note' => $notes === [] ? null : implode(' ', $notes),
        ];
    }

    /** The branch whose `boom` marker is exactly $name, if any. */
    private function markedBranch(Project $project, string $name): ?string
    {
        try {
            $markers = $project->git('config', '--get-regexp', '^branch\..*\.boom$');
        } catch (BoomException) {
            return null; // git exits 1 when no key matches
        }

        foreach (array_filter(explode("\n", $markers)) as $line) {
            [$key, $value] = explode(' ', $line, 2) + [1 => ''];

            if ($value === $name) {
                return substr($key, strlen('branch.'), -strlen('.boom'));
            }
        }

        return null;
    }

    /** `git cherry` marks commits with no equivalent upstream with "+". */
    public static function hasUniqueCommits(string $cherry): bool
    {
        foreach (explode("\n", $cherry) as $line) {
            if (str_starts_with($line, '+')) {
                return true;
            }
        }

        return false;
    }
}
