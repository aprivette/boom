<?php

use Illuminate\Support\Facades\Artisan;

/*
 * These tests run real git and a real Docker daemon against a throwaway
 * repository. Docker only gets empty volumes with a unique project label.
 */

pest()->group('docker');

beforeEach(function () {
    $this->root = realpath(sys_get_temp_dir()).'/boom-'.bin2hex(random_bytes(4));
    $this->project = 'boomtest-'.bin2hex(random_bytes(3));
    $this->repo = "{$this->root}/{$this->project}";
    $this->booms = "{$this->repo}.booms";

    mkdir("{$this->repo}/vendor/bin", 0755, true);
    touch("{$this->repo}/vendor/bin/sail");
    file_put_contents("{$this->repo}/.gitignore", "/vendor\n.env\n");
    file_put_contents("{$this->repo}/compose.yaml", "services: {}\n");

    git($this->repo, 'init', '-q', '-b', 'main');
    git($this->repo, 'add', '.');
    git($this->repo, 'commit', '-qm', 'init');

    // What `boom create` leaves behind, minus containers: worktree, branch marker,
    // .env, override, and one real (empty) labelled volume.
    $this->addBoom = function (string $name): string {
        git($this->repo, 'worktree', 'add', '-q', '-b', "boom/{$name}", "{$this->booms}/{$name}", 'main');
        git($this->repo, 'config', "branch.boom/{$name}.boom", $name);
        file_put_contents("{$this->booms}/{$name}/.env", "APP_URL=https://{$name}.{$this->project}.local\nDB_HOST=pgsql\n");
        file_put_contents("{$this->booms}/{$name}.compose.yaml", "services: {}\n");
        exec(sprintf(
            'docker volume create --label dev.boom.project=%1$s --label dev.boom.name=%2$s %1$s-%2$s_data 2>&1',
            escapeshellarg($this->project),
            escapeshellarg($name),
        ));

        return "{$this->booms}/{$name}";
    };

    $this->volumeExists = fn (string $name): bool => trim((string) shell_exec(sprintf(
        'docker volume ls -q --filter name=^%s$ 2>/dev/null',
        escapeshellarg("{$this->project}-{$name}_data"),
    ))) !== '';

    $this->cwd = getcwd();
    chdir($this->repo);
});

afterEach(function () {
    chdir($this->cwd);
    exec('rm -rf '.escapeshellarg($this->root));
    exec(sprintf('docker volume ls -q --filter label=dev.boom.project=%s | xargs docker volume rm >/dev/null 2>&1', escapeshellarg($this->project)));
});

it('lists booms from git worktrees with their URL, DB host and branch', function () {
    ($this->addBoom)('alpha');

    expect(Artisan::call('list', ['--json' => true]))->toBe(0);
    $result = json_decode(Artisan::output(), true);

    expect($result['project'])->toBe($this->project)
        ->and($result['booms'])->toHaveCount(1)
        ->and($result['booms'][0])->toMatchArray([
            'name' => 'alpha',
            'path' => "{$this->booms}/alpha",
            'url' => "https://alpha.{$this->project}.local",
            'db_host' => "pgsql.{$this->project}-alpha.orb.local",
            'branch' => 'boom/alpha',
            'status' => 'down',
        ]);
});

it('refuses to create a boom whose domain another boom already uses, before creating anything', function () {
    $path = ($this->addBoom)('first');
    file_put_contents("{$path}/.env", "APP_URL=https://abc-1.{$this->project}.local\n");

    expect(Artisan::call('create', ['name' => 'second', '--ticket' => 'ABC-1', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error'])
        ->toBe("Domain abc-1.{$this->project}.local is already used by boom \"first\". Destroy that boom or use a different ticket or name.")
        ->and(is_dir("{$this->booms}/second"))->toBeFalse()
        ->and(branchExists($this->repo, 'abc-1-second'))->toBeFalse();
});

it('refuses a ticket-only boom when branch <ticket> already exists', function () {
    git($this->repo, 'branch', 'abc-1');

    expect(Artisan::call('create', ['--ticket' => 'ABC-1', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error'])->toStartWith('Branch abc-1 already exists.')
        ->and(is_dir("{$this->booms}/abc-1"))->toBeFalse();
});

it('reports an unknown boom as a JSON error', function () {
    expect(Artisan::call('info', ['name' => 'nope', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error'])->toContain('No boom named "nope"');
});

it('refuses to destroy a boom with uncommitted changes', function () {
    $path = ($this->addBoom)('dirty');
    file_put_contents("{$path}/new-file.txt", 'work in progress');

    expect(Artisan::call('destroy', ['name' => 'dirty']))->toBe(1)
        ->and(is_dir($path))->toBeTrue()
        ->and(($this->volumeExists)('dirty'))->toBeTrue()
        ->and(file_exists("{$this->booms}/dirty.compose.yaml"))->toBeTrue()
        ->and(branchExists($this->repo, 'boom/dirty'))->toBeTrue();
});

it('force-destroys a dirty boom and deletes its branch when it has no unique commits', function () {
    $path = ($this->addBoom)('dirty');
    file_put_contents("{$path}/new-file.txt", 'work in progress');

    expect(($this->volumeExists)('dirty'))->toBeTrue()
        ->and(Artisan::call('destroy', ['name' => 'dirty', '--force' => true]))->toBe(0)
        ->and(is_dir($path))->toBeFalse()
        ->and(($this->volumeExists)('dirty'))->toBeFalse()
        ->and(file_exists("{$this->booms}/dirty.compose.yaml"))->toBeFalse()
        ->and(is_dir($this->booms))->toBeFalse()
        ->and(branchExists($this->repo, 'boom/dirty'))->toBeFalse();
});

it('deletes a branch that was merged into the default branch', function () {
    $path = ($this->addBoom)('merged');
    commitFile($path, 'feature.txt', 'done');
    git($this->repo, 'merge', '-q', '--no-ff', '-m', 'merge', 'boom/merged');

    expect(Artisan::call('destroy', ['name' => 'merged']))->toBe(0)
        ->and(branchExists($this->repo, 'boom/merged'))->toBeFalse();
});

it('deletes a branch whose commits all landed upstream under other hashes', function () {
    $path = ($this->addBoom)('picked');
    commitFile($path, 'feature.txt', 'done');
    git($this->repo, 'cherry-pick', 'boom/picked');

    expect(Artisan::call('destroy', ['name' => 'picked']))->toBe(0)
        ->and(branchExists($this->repo, 'boom/picked'))->toBeFalse();
});

it('keeps a branch that has unmerged commits', function () {
    $path = ($this->addBoom)('wip');
    commitFile($path, 'feature.txt', 'unmerged work');

    expect(Artisan::call('destroy', ['name' => 'wip', '--json' => true]))->toBe(0)
        ->and(is_dir($path))->toBeFalse()
        ->and(branchExists($this->repo, 'boom/wip'))->toBeTrue()
        ->and(Artisan::output())->toContain('Kept branch boom/wip');

    // The kept branch is plain user work now: its boom marker is gone.
    expect(fn () => git($this->repo, 'config', '--get', 'branch.boom/wip.boom'))->toThrow(RuntimeException::class);
});

it('destroys one boom and leaves the other one alone', function () {
    ($this->addBoom)('one');
    $two = ($this->addBoom)('two');

    expect(Artisan::call('destroy', ['name' => 'one']))->toBe(0)
        ->and(is_dir("{$this->booms}/one"))->toBeFalse()
        ->and(($this->volumeExists)('one'))->toBeFalse()
        ->and(is_dir($two))->toBeTrue()
        ->and(file_exists("{$this->booms}/two.compose.yaml"))->toBeTrue()
        ->and(($this->volumeExists)('two'))->toBeTrue()
        ->and(branchExists($this->repo, 'boom/two'))->toBeTrue();
});

it('never deletes a branch the boom did not create, such as main checked out inside it', function () {
    $path = ($this->addBoom)('alpha');
    git($this->repo, 'checkout', '-q', '-b', 'elsewhere');
    git($path, 'checkout', '-q', 'main');

    expect(Artisan::call('destroy', ['name' => 'alpha', '--force' => true, '--json' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Left branch main untouched: it was not created by boom alpha.')
        ->and(branchExists($this->repo, 'main'))->toBeTrue()
        ->and(branchExists($this->repo, 'boom/alpha'))->toBeFalse()
        ->and(is_dir($path))->toBeFalse();
});

it('deletes the marked boom branch, not the branch the boom switched to', function () {
    $path = ($this->addBoom)('alpha');
    git($path, 'checkout', '-q', '-b', 'side');

    expect(Artisan::call('destroy', ['name' => 'alpha', '--force' => true, '--json' => true]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('"branch": "boom/alpha"')
        ->toContain('"branch_deleted": true')
        ->toContain('Left branch side untouched: it was not created by boom alpha.')
        ->and(branchExists($this->repo, 'boom/alpha'))->toBeFalse()
        ->and(branchExists($this->repo, 'side'))->toBeTrue();
});

it('keeps a marked boom branch with unique commits and the branch the boom switched to', function () {
    $path = ($this->addBoom)('alpha');
    commitFile($path, 'feature.txt', 'unmerged work');
    git($path, 'checkout', '-q', '-b', 'side');

    expect(Artisan::call('destroy', ['name' => 'alpha', '--force' => true, '--json' => true]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('"branch_deleted": false')
        ->toContain('Kept branch boom/alpha: it has commits that are not in main. Left branch side untouched: it was not created by boom alpha.')
        ->and(branchExists($this->repo, 'boom/alpha'))->toBeTrue()
        ->and(branchExists($this->repo, 'side'))->toBeTrue();
});

it('falls back to the local default branch when origin exists but origin/HEAD is not set', function () {
    git($this->root, 'clone', '-q', '--bare', $this->repo, "{$this->root}/origin.git");
    git($this->repo, 'remote', 'add', 'origin', "{$this->root}/origin.git");
    git($this->repo, 'fetch', '-q', 'origin');
    // git 2.48+ creates origin/HEAD on fetch; remove it to get the state left by `git remote add`.
    git($this->repo, 'remote', 'set-head', 'origin', '--delete');
    ($this->addBoom)('alpha');

    expect(Artisan::call('destroy', ['name' => 'alpha']))->toBe(0)
        ->and(branchExists($this->repo, 'boom/alpha'))->toBeFalse();
});

it('removes nothing when the default branch cannot be determined', function () {
    $path = ($this->addBoom)('alpha');
    git($this->repo, 'branch', '-q', '-m', 'main', 'trunk');

    expect(Artisan::call('destroy', ['name' => 'alpha', '--force' => true, '--json' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Cannot determine the default branch')
        ->and(is_dir($path))->toBeTrue()
        ->and(file_exists("{$this->booms}/alpha.compose.yaml"))->toBeTrue()
        ->and(($this->volumeExists)('alpha'))->toBeTrue()
        ->and(branchExists($this->repo, 'boom/alpha'))->toBeTrue();
});
