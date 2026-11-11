<?php

use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/** Run git in $dir with a fixed identity; throws on failure. */
function git(string $dir, string ...$args): string
{
    $command = array_merge(['git', '-C', $dir, '-c', 'user.name=Boom Test', '-c', 'user.email=boom@test.invalid'], $args);
    exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $code);

    if ($code !== 0) {
        throw new RuntimeException(implode("\n", $output));
    }

    return implode("\n", $output);
}

function commitFile(string $dir, string $file, string $content): void
{
    file_put_contents("{$dir}/{$file}", $content);
    git($dir, 'add', $file);
    git($dir, 'commit', '-qm', "change {$file}");
}

function branchExists(string $repo, string $branch): bool
{
    exec('git -C '.escapeshellarg($repo).' show-ref --verify --quiet '.escapeshellarg("refs/heads/{$branch}"), $out, $code);

    return $code === 0;
}

function put(string $path, string $content): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $content);
}
