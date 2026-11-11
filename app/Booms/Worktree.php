<?php

namespace Boom\Booms;

use Boom\Support\Shell;

/**
 * One entry of `git worktree list --porcelain`.
 */
class Worktree
{
    public function __construct(
        public readonly string $path,
        public readonly ?string $branch,
    ) {}

    /**
     * All worktrees of the repository containing $cwd. The main checkout is always first.
     *
     * @return list<self>
     */
    public static function all(Shell $shell, string $cwd): array
    {
        return self::parse($shell->run(['git', '-C', $cwd, 'worktree', 'list', '--porcelain']));
    }

    /**
     * @return list<self>
     */
    public static function parse(string $porcelain): array
    {
        $worktrees = [];

        foreach (preg_split('/\n\s*\n/', trim($porcelain)) as $block) {
            $path = null;
            $branch = null;

            foreach (explode("\n", $block) as $line) {
                if (str_starts_with($line, 'worktree ')) {
                    $path = substr($line, strlen('worktree '));
                } elseif (str_starts_with($line, 'branch refs/heads/')) {
                    $branch = substr($line, strlen('branch refs/heads/'));
                }
            }

            if ($path !== null) {
                $worktrees[] = new self($path, $branch);
            }
        }

        return $worktrees;
    }
}
