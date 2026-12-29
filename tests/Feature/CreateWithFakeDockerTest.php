<?php

use Boom\Booms\Boom;
use Boom\Booms\Creator;
use Boom\Booms\Docker;
use Boom\Support\Shell;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeShell;

/*
 * Real git and cp against a throwaway repository; Docker and Sail are faked.
 */

beforeEach(function () {
    $this->root = realpath(sys_get_temp_dir()).'/boom-'.bin2hex(random_bytes(4));
    $this->project = 'boomfake-'.bin2hex(random_bytes(3));
    $this->repo = "{$this->root}/{$this->project}";
    $this->booms = "{$this->repo}.booms";
    $this->mainEnv = "APP_URL=http://localhost\nSESSION_DOMAIN=null\nDB_HOST=pgsql\n";

    put("{$this->repo}/.gitignore", "/vendor\n/node_modules\n.env\n/public/hot\n");
    put("{$this->repo}/compose.yaml", "services: {}\n");
    put("{$this->repo}/composer.lock", "{\"v\": 1}\n");
    put("{$this->repo}/package-lock.json", "{\"v\": 1}\n");
    put("{$this->repo}/storage/logs/.gitignore", "*\n!.gitignore\n");
    put("{$this->repo}/bootstrap/cache/.gitignore", "*\n!.gitignore\n");
    git($this->repo, 'init', '-q', '-b', 'main');
    git($this->repo, 'add', '.');
    git($this->repo, 'commit', '-qm', 'init');

    // Ignored files present in the main checkout.
    put("{$this->repo}/.env", $this->mainEnv);
    put("{$this->repo}/vendor/bin/sail", '');
    put("{$this->repo}/node_modules/pkg/index.js", 'x');
    put("{$this->repo}/storage/logs/laravel.log", 'log line');
    put("{$this->repo}/public/hot", 'http://localhost:5173');
    put("{$this->repo}/bootstrap/cache/config.php", '<?php return [];');
    put("{$this->repo}/bootstrap/cache/packages.php", '<?php return [];');

    $this->shell = new FakeShell;
    $this->shell->seed($this->project);
    $this->app->instance(Shell::class, $this->shell);
    $this->app->bind(Creator::class, fn ($app) => new class($app->make(Shell::class), $app->make(Docker::class)) extends Creator
    {
        protected function serving(Boom $boom): bool
        {
            return true;
        }
    });

    $this->cwd = getcwd();
    chdir($this->repo);
});

afterEach(function () {
    chdir($this->cwd);
    exec('rm -rf '.escapeshellarg($this->root));
    array_map('unlink', glob(sys_get_temp_dir()."/boom-{$this->project}*.lock") ?: []);
});

/**
 * @return array{0: int, 1: array<string, mixed>, 2: string} exit code, JSON result, raw output including progress
 */
function createBoom(array $args): array
{
    $code = Artisan::call('create', [...$args, '--json' => true]);
    $output = Artisan::output();

    return [$code, json_decode(substr($output, strpos($output, "{\n")), true), $output];
}

/**
 * @return list<string> the sail commands run in a boom that contain $needle
 */
function inBoom(string $name, string $needle): array
{
    return array_values(array_filter(
        test()->shell->commandsContaining($needle),
        fn (string $command) => str_starts_with($command, test()->booms."/{$name}/vendor/bin/sail "),
    ));
}

/**
 * @return list<string> the sail commands run in the main checkout that contain $needle
 */
function inMain(string $needle): array
{
    return array_values(array_filter(
        test()->shell->commandsContaining($needle),
        fn (string $command) => str_starts_with($command, test()->repo.'/vendor/bin/sail '),
    ));
}

it('wires the worktree, .env, override and cloned files', function () {
    [$code] = createBoom(['name' => 'web', '--ticket' => 'ABC-7']);
    $boom = "{$this->booms}/web";
    $override = "{$this->booms}/web.compose.yaml";
    $domain = "abc-7.{$this->project}.local";

    expect($code)->toBe(0);

    $env = file_get_contents("{$boom}/.env");
    expect($env)->toContain("APP_URL=https://{$domain}\n")
        ->toContain("COMPOSE_PROJECT_NAME={$this->project}-web\n")
        ->toContain("COMPOSE_FILE=compose.yaml:{$override}\n")
        ->toContain("BOOM_NAME=web\n")
        ->toContain("SESSION_DOMAIN={$domain}\n")
        ->not->toContain('SANCTUM_STATEFUL_DOMAINS')
        ->and(file_get_contents("{$this->repo}/.env"))->toBe($this->mainEnv);

    expect(file_exists("{$boom}/vendor/bin/sail"))->toBeTrue()
        ->and(file_exists("{$boom}/node_modules/pkg/index.js"))->toBeTrue()
        ->and(file_exists("{$boom}/storage/logs/laravel.log"))->toBeFalse()
        ->and(file_exists("{$boom}/public/hot"))->toBeFalse()
        ->and(file_exists("{$boom}/bootstrap/cache/config.php"))->toBeFalse()
        ->and(file_exists("{$boom}/bootstrap/cache/packages.php"))->toBeFalse()
        ->and(file_exists("{$boom}/bootstrap/cache/.gitignore"))->toBeTrue();

    expect(file_get_contents($override))
        ->toContain("  \"laravel.test\":\n    ports: !reset []")
        ->toContain("  \"pgsql\":\n    ports: !reset []")
        ->toContain("volumes:\n  \"sail-pgsql\":\n    labels:")
        ->toContain("networks:\n  \"sail\":\n    labels:")
        ->toContain("dev.orbstack.domains: \"{$domain}\"");

    expect(git($this->repo, 'config', '--get', 'branch.abc-7-web.boom'))->toBe('web');
});

it('shows the output of the long sail steps live and never cuts a volume copy short', function () {
    expect(createBoom(['name' => 'web'])[0])->toBe(0);

    $sail = "{$this->root}/{$this->project}.booms/web/vendor/bin/sail";

    expect($this->shell->live)->toContain("{$sail} create", "{$sail} up -d")
        ->and(array_filter($this->shell->live, fn (string $command) => str_contains($command, ' config ')))->toBe([])
        ->and($this->shell->unbounded)->toHaveCount(1)
        ->and($this->shell->unbounded[0])->toStartWith('docker run --rm');
});

it('never clones a nested git worktree or any other ignored directory whose .git points elsewhere', function () {
    file_put_contents("{$this->repo}/.git/info/exclude", "/.agents\n");

    // A registered worktree of this repository, two levels into an ignored directory.
    git($this->repo, 'worktree', 'add', '-q', '-b', 'side', "{$this->repo}/.agents/worktrees/side");
    put("{$this->repo}/.agents/worktrees/side/vendor/pkg/index.php", 'x');
    // A checkout boom knows nothing about, deeper still: its .git file points outside it.
    put("{$this->repo}/.agents/other/deep/copy/.git", "gitdir: {$this->repo}/.git/worktrees/side\n");
    put("{$this->repo}/.agents/other/deep/copy/file.txt", 'x');
    // Ordinary ignored files next to them.
    put("{$this->repo}/.agents/settings.json", '{}');
    put("{$this->repo}/.agents/other/deep/notes.txt", 'x');
    put("{$this->repo}/.agents/worktrees/readme.txt", 'x');

    expect(createBoom(['name' => 'web'])[0])->toBe(0);
    $boom = "{$this->booms}/web";

    expect(file_exists("{$boom}/.agents/worktrees/side"))->toBeFalse()
        ->and(file_exists("{$boom}/.agents/other/deep/copy"))->toBeFalse()
        ->and(file_exists("{$boom}/.agents/settings.json"))->toBeTrue()
        ->and(file_exists("{$boom}/.agents/other/deep/notes.txt"))->toBeTrue()
        ->and(file_exists("{$boom}/.agents/worktrees/readme.txt"))->toBeTrue();
});

it('still clones a dependency that is its own git repository', function () {
    put("{$this->repo}/vendor/acme/source-install/.git/HEAD", "ref: refs/heads/main\n");
    put("{$this->repo}/vendor/acme/source-install/src/Thing.php", '<?php');

    expect(createBoom(['name' => 'web'])[0])->toBe(0);

    expect(file_exists("{$this->booms}/web/vendor/acme/source-install/src/Thing.php"))->toBeTrue()
        ->and(file_exists("{$this->booms}/web/vendor/acme/source-install/.git/HEAD"))->toBeTrue();
});

it('clones the ignored files of one directory with a single cp', function () {
    put("{$this->repo}/storage/framework/views/.gitignore", "*\n!.gitignore\n");
    git($this->repo, 'add', 'storage/framework/views/.gitignore');
    git($this->repo, 'commit', '-qm', 'views');
    foreach (range(1, 40) as $i) {
        put("{$this->repo}/storage/framework/views/{$i}.php", "view {$i}");
    }

    expect(createBoom(['name' => 'web'])[0])->toBe(0);
    $views = "{$this->booms}/web/storage/framework/views";

    expect(glob("{$views}/*.php"))->toHaveCount(40)
        ->and(file_get_contents("{$views}/7.php"))->toBe('view 7')
        ->and(array_filter($this->shell->cp, fn (array $command) => end($command) === "{$views}/"))->toHaveCount(1);
});

it('does not start the services boom.json skips, and leaves the volumes it names empty', function () {
    $this->shell->services = ['laravel.test', 'pgsql', 'valkey', 'scheduler', 'worker'];
    $this->shell->volumeKeys = ['sail-pgsql', 'sail-valkey', 'sail-worker'];
    $this->shell->volumeOwners = ['sail-worker' => 'worker'];
    $this->shell->seed($this->project);
    commitFile($this->repo, 'boom.json', json_encode(['skip_services' => ['scheduler', 'worker'], 'empty_volumes' => ['sail-valkey']]));

    [$code, , $output] = createBoom(['name' => 'web']);
    $boom = "{$this->project}-web";

    expect($code)->toBe(0)
        ->and(file_get_contents("{$this->booms}/web.compose.yaml"))
        ->toContain("  \"scheduler\":\n    profiles: [\"boom-skipped\"]\n")
        ->toContain("  \"worker\":\n    profiles: [\"boom-skipped\"]\n")
        ->not->toContain("  \"valkey\":\n    profiles:");

    // Started: everything but the skipped services.
    expect(array_keys(array_filter($this->shell->containers, fn (array $c) => $c['labels']['com.docker.compose.project'] === $boom)))
        ->toEqualCanonicalizing(["{$boom}-laravel.test-1", "{$boom}-pgsql-1", "{$boom}-valkey-1"]);

    // Copied: only the database. The queue volume exists but starts empty, and the
    // volume only a skipped service mounts is never created or copied.
    expect(array_column($this->shell->copies, 'to'))->toBe(["{$boom}_sail-pgsql"])
        ->and($this->shell->volumes)->toHaveKey("{$boom}_sail-valkey")
        ->and($this->shell->volumes)->not->toHaveKey("{$boom}_sail-worker")
        ->and($output)->toContain('scheduler, worker')
        ->and($output)->toContain('sail-valkey');
});

it('refuses a boom.json it cannot follow and rolls back', function (string $json, string $error) {
    $this->shell->dependsOn = ['laravel.test' => ['pgsql']];
    commitFile($this->repo, 'boom.json', $json);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toContain($error)
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse()
        ->and(file_exists("{$this->booms}/web.compose.yaml"))->toBeFalse()
        ->and(git($this->repo, 'branch', '--list', 'boom/web'))->toBe('');
})->with([
    'unknown service' => ['{"skip_services": ["schedular"]}', 'skip_services names "schedular", which is not a service of this project (laravel.test, pgsql)'],
    'the app service' => ['{"skip_services": ["laravel.test"]}', 'skip_services names the app service "laravel.test"'],
    'a dependency of a started service' => ['{"skip_services": ["pgsql"]}', 'Service "laravel.test" depends on "pgsql", which boom.json says not to start'],
    'unknown volume' => ['{"empty_volumes": ["sail-redis"]}', 'empty_volumes names "sail-redis", which is not a volume of this project (sail-pgsql)'],
    'unknown key' => ['{"skip": ["pgsql"]}', 'boom.json has an unknown key "skip"'],
    'not a list of names' => ['{"skip_services": "scheduler"}', 'skip_services in boom.json must be a list of names'],
    'invalid json' => ['{oops', 'boom.json is not valid JSON'],
]);

it('copies every volume while all running source containers are paused, then unpauses them', function () {
    expect(createBoom(['name' => 'web'])[0])->toBe(0);

    $sourceContainers = ["{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"];

    expect($this->shell->copies)->toHaveCount(1)
        ->and($this->shell->copies[0]['from'])->toBe("{$this->project}_sail-pgsql")
        ->and($this->shell->copies[0]['to'])->toBe("{$this->project}-web_sail-pgsql");

    foreach ($sourceContainers as $container) {
        expect($this->shell->copies[0]['states'][$container])->toBe('paused')
            ->and($this->shell->containers[$container]['state'])->toBe('running');
    }
});

it('unpauses the source when the copy fails', function () {
    $this->shell->failWhen = fn (array $command) => $command[0] === 'docker' && $command[1] === 'run';

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toContain('Fake failure: docker run')
        ->and($result['error'])->toContain('boom destroy web --force')
        ->and($this->shell->containers["{$this->project}-pgsql-1"]['state'])->toBe('running')
        ->and($this->shell->containers["{$this->project}-laravel.test-1"]['state'])->toBe('running');
});

it('refuses, before creating anything, when the compose project already has containers', function () {
    // A sibling checkout named "<project>-web" owns this Compose project.
    $this->shell->seed("{$this->project}-web");

    [$code, $result, $output] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($output)->not->toContain('Pulling')
        ->and($output)->not->toContain('Creating worktree')
        ->and($result['error'])->toContain("Compose project {$this->project}-web already has containers")
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and($this->shell->copies)->toBe([])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse()
        ->and(git($this->repo, 'branch', '--list', 'boom/web'))->toBe('');
});

it('refuses, before creating anything, when a boom volume already exists', function () {
    $this->shell->volumes["{$this->project}-web_sail-pgsql"] = ['com.docker.compose.project' => "{$this->project}-web"];

    [$code, $result, $output] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($output)->not->toContain('Pulling')
        ->and($output)->not->toContain('Creating worktree')
        ->and($result['error'])->toContain("Volume {$this->project}-web_sail-pgsql already exists")
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse();
});

it('refuses when the base compose file hardcodes volume names, and never copies a volume onto itself', function () {
    $this->shell = new FakeShell;
    $this->shell->hardcodedVolumes = ['sail-pgsql' => 'shared-pgsql'];
    $this->shell->seed($this->project);
    $this->app->instance(Shell::class, $this->shell);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toContain('hardcodes volume names')
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and($this->shell->copies)->toBe([])
        ->and(isset($this->shell->volumes['shared-pgsql']))->toBeTrue()
        ->and(is_dir("{$this->booms}/web"))->toBeFalse();
});

it('re-checks against the branch compose file and rolls back the worktree, branch and override', function () {
    $this->shell->boomOnlyVolumeKeys = ['extra'];
    $this->shell->volumes["{$this->project}-web_extra"] = [];

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toContain("Volume {$this->project}-web_extra already exists")
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse()
        ->and(file_exists("{$this->booms}/web.compose.yaml"))->toBeFalse()
        ->and(is_dir($this->booms))->toBeFalse()
        ->and(git($this->repo, 'branch', '--list', 'boom/web'))->toBe('');
});

it('destroys only resources carrying both boom labels', function () {
    expect(createBoom(['name' => 'web'])[0])->toBe(0);

    // Something else that happens to use the same Compose project name.
    $this->shell->containers['stranger-1'] = ['labels' => ['com.docker.compose.project' => "{$this->project}-web"], 'state' => 'running'];
    $this->shell->volumes['stranger-data'] = ['com.docker.compose.project' => "{$this->project}-web"];
    $this->shell->networks['stranger-net'] = ['com.docker.compose.project' => "{$this->project}-web"];

    expect(Artisan::call('destroy', ['name' => 'web', '--force' => true]))->toBe(0)
        ->and(array_keys($this->shell->containers))->toEqualCanonicalizing(['stranger-1', "{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"])
        ->and(array_keys($this->shell->volumes))->toEqualCanonicalizing(['stranger-data', "{$this->project}_sail-pgsql"])
        ->and(array_keys($this->shell->networks))->toEqualCanonicalizing(['stranger-net', "{$this->project}_sail"])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse();
});

it('installs in the boom only when its lockfile differs from the up to date main checkout', function (bool $composerDiffers, bool $npmDiffers) {
    git($this->repo, 'checkout', '-q', '-b', 'alt');
    if ($composerDiffers) {
        put("{$this->repo}/composer.lock", "{\"v\": 2}\n");
    }
    if ($npmDiffers) {
        put("{$this->repo}/package-lock.json", "{\"v\": 2}\n");
    }
    git($this->repo, 'commit', '-qam', 'locks', '--allow-empty');
    git($this->repo, 'checkout', '-q', 'main');

    expect(createBoom(['name' => 'web', '--from' => 'alt'])[0])->toBe(0)
        ->and(inBoom('web', 'composer install'))->toHaveCount($composerDiffers ? 1 : 0)
        ->and(inBoom('web', 'npm ci'))->toHaveCount($npmDiffers ? 1 : 0);
})->with([
    'neither differs' => [false, false],
    'composer.lock differs' => [true, false],
    'package-lock.json differs' => [false, true],
    'both differ' => [true, true],
]);

it('copies from the source boom with --from-boom, pausing only that boom', function () {
    expect(createBoom(['name' => 'src'])[0])->toBe(0);
    $this->shell->copies = [];

    expect(createBoom(['name' => 'dst', '--from-boom' => 'src'])[0])->toBe(0)
        ->and($this->shell->copies)->toHaveCount(1)
        ->and($this->shell->copies[0]['from'])->toBe("{$this->project}-src_sail-pgsql")
        ->and($this->shell->copies[0]['to'])->toBe("{$this->project}-dst_sail-pgsql");

    $states = $this->shell->copies[0]['states'];
    expect($states["{$this->project}-src-pgsql-1"])->toBe('paused')
        ->and($states["{$this->project}-src-laravel.test-1"])->toBe('paused')
        ->and($states["{$this->project}-pgsql-1"])->toBe('running')
        ->and($states["{$this->project}-laravel.test-1"])->toBe('running')
        ->and($this->shell->containers["{$this->project}-src-pgsql-1"]['state'])->toBe('running');
});

it('skips npm ci when the boom branch has no package-lock.json', function () {
    git($this->repo, 'checkout', '-q', '-b', 'no-npm-lock');
    git($this->repo, 'rm', '-q', 'package-lock.json');
    git($this->repo, 'commit', '-qm', 'drop npm lock');
    git($this->repo, 'checkout', '-q', 'main');

    expect(createBoom(['name' => 'web', '--from' => 'no-npm-lock'])[0])->toBe(0)
        ->and(file_exists("{$this->booms}/web/package-lock.json"))->toBeFalse()
        ->and(inBoom('web', 'npm ci'))->toBe([]);
});

it('updates the packages of the main checkout, under its lock, before cloning them', function () {
    $lockFile = sys_get_temp_dir()."/boom-{$this->project}.lock";
    $locked = [];
    $this->shell->failWhen = function (array $command) use (&$locked, $lockFile): bool {
        $line = implode(' ', $command);
        if (str_starts_with($line, "{$this->repo}/vendor/bin/sail exec") && str_ends_with($line, 'npm ci')) {
            put("{$this->repo}/node_modules/pkg/index.js", 'updated');
        }
        if ($command[0] === 'cp' || str_starts_with($line, "{$this->repo}/vendor/bin/sail exec")) {
            $lock = fopen($lockFile, 'c');
            $locked[] = ! flock($lock, LOCK_EX | LOCK_NB);
            fclose($lock);
        }

        return false;
    };

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and(inMain('composer install'))->toHaveCount(1)
        ->and(inMain('npm ci'))->toHaveCount(1)
        ->and(file_get_contents("{$this->booms}/web/node_modules/pkg/index.js"))->toBe('updated')
        ->and(count($locked))->toBeGreaterThan(2)
        ->and($locked)->not->toContain(false);
});

it('replaces node_modules in the main checkout only when it is older than package-lock.json', function (int $installedAt, int $runs) {
    put("{$this->repo}/node_modules/.package-lock.json", '{}');
    touch("{$this->repo}/package-lock.json", 1_700_000_000);
    touch("{$this->repo}/node_modules/.package-lock.json", $installedAt);

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and(inMain('npm ci'))->toHaveCount($runs);
})->with(['newer' => [1_700_000_001, 0], 'older' => [1_699_999_999, 1]]);

it('runs no install in a main checkout without lock files, which would write one', function () {
    git($this->repo, 'rm', '-q', 'composer.lock', 'package-lock.json');
    git($this->repo, 'commit', '-qm', 'drop locks');

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and($this->shell->commandsContaining('composer install'))->toBe([])
        ->and($this->shell->commandsContaining('npm ci'))->toBe([]);
});

it('installs everything in the boom, with a warning, when the main checkout could not be updated', function (bool $running, string $warning) {
    if (! $running) {
        $this->shell->containers = [];
    }
    $this->shell->failWhen = fn (array $command) => $command[0] === "{$this->repo}/vendor/bin/sail" && in_array('install', $command, true);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and(implode("\n", $result['warnings']))->toContain($warning)
        ->and(inBoom('web', 'composer install'))->toHaveCount(1)
        ->and(inBoom('web', 'npm ci'))->toHaveCount(1);
})->with([
    'not running' => [false, 'The main checkout is not running'],
    'install fails' => [true, "Could not update the main checkout's packages"],
]);

it('migrates the boom once its database is up, and never the main checkout', function () {
    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and($this->shell->commandsContaining('artisan migrate'))->toBe(inBoom('web', 'artisan migrate'))
        ->and(inBoom('web', 'artisan migrate'))->toHaveCount(1);

    $commands = array_map(fn (array $command) => implode(' ', array_slice($command, 1)), $this->shell->log);
    expect(array_search('up -d --wait pgsql', $commands, true))->toBeInt()
        ->toBeLessThan(array_search('exec -T -u sail laravel.test php artisan migrate --no-interaction', $commands, true));
});

it('only migrates a database that belongs to the boom', function (string $env, bool $migrates) {
    put("{$this->repo}/.env", $env);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and($this->shell->commandsContaining('artisan migrate'))->toHaveCount($migrates ? 1 : 0)
        ->and(str_contains(implode("\n", $result['warnings']), 'Migrations were not run'))->toBe(! $migrates);
})->with([
    'compose service' => ["DB_HOST=pgsql\n", true],
    'sqlite' => ["DB_CONNECTION=sqlite\n", true],
    'url to a compose service' => ["DB_URL=pgsql://u:p@pgsql:5432/app\n", true],
    'remote host' => ["DB_HOST=db.example.com\n", false],
    'remote url over a local host' => ["DB_HOST=pgsql\nDB_URL=pgsql://u:p@db.example.com/app\n", false],
    'remote url with sqlite' => ["DB_CONNECTION=sqlite\nDATABASE_URL=pgsql://u:p@db.example.com/app\n", false],
    'host on the machine' => ["DB_HOST=host.docker.internal\n", false],
    'unknown' => ["APP_NAME=x\n", false],
]);

it('keeps the boom, with a warning, when migrations fail', function () {
    $this->shell->failWhen = fn (array $command) => in_array('migrate', $command, true);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and(implode("\n", $result['warnings']))->toContain('Migrations failed')
        ->and(is_dir("{$this->booms}/web"))->toBeTrue();
});

it('holds an exclusive per-source lock while it pauses and copies', function () {
    $lockFile = sys_get_temp_dir()."/boom-{$this->project}.lock";
    $lockedDuringCopy = null;
    $this->shell->failWhen = function (array $command) use ($lockFile, &$lockedDuringCopy) {
        if ($command[0] === 'docker' && $command[1] === 'run') {
            $handle = fopen($lockFile, 'c');
            $lockedDuringCopy = ! flock($handle, LOCK_EX | LOCK_NB);
            fclose($handle);
        }

        return false;
    };

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and($lockedDuringCopy)->toBeTrue();

    $handle = fopen($lockFile, 'c');
    expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
    fclose($handle);
});

it('records the containers it is about to pause before pausing them, and clears the record once they run again', function () {
    $lockFile = sys_get_temp_dir()."/boom-{$this->project}.lock";
    $recordedBeforePause = null;
    $this->shell->failWhen = function (array $command) use ($lockFile, &$recordedBeforePause) {
        if ($command[0] === 'docker' && $command[1] === 'pause') {
            $recordedBeforePause = file($lockFile, FILE_IGNORE_NEW_LINES);
        }

        return false;
    };

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and($recordedBeforePause)->toEqualCanonicalizing(["{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"])
        ->and(file_get_contents($lockFile))->toBe('');
});

it('keeps the record when the source could not be unpaused', function () {
    $lockFile = sys_get_temp_dir()."/boom-{$this->project}.lock";
    $this->shell->failWhen = fn (array $command) => $command[0] === 'docker' && $command[1] === 'unpause';

    expect(createBoom(['name' => 'web'])[0])->toBe(1)
        ->and(file($lockFile, FILE_IGNORE_NEW_LINES))->toEqualCanonicalizing(["{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"]);
});

/** What a `boom create` killed with SIGKILL during the copy leaves behind. */
function killedDuringCopy(FakeShell $shell, string $project, array $extraRecorded = []): string
{
    $paused = ["{$project}-laravel.test-1", "{$project}-pgsql-1"];
    foreach ($paused as $id) {
        $shell->containers[$id]['state'] = 'paused';
    }

    $lockFile = sys_get_temp_dir()."/boom-{$project}.lock";
    file_put_contents($lockFile, implode("\n", [...$paused, ...$extraRecorded])."\n");

    return $lockFile;
}

it('unpauses, on the next command, the containers a killed create left paused', function () {
    $lockFile = killedDuringCopy($this->shell, $this->project, ['gone-since-then']);
    // Paused by someone else: not in the record, so not boom's to unpause.
    $this->shell->containers['bystander'] = ['labels' => [], 'state' => 'paused'];

    $code = Artisan::call('list', ['--json' => true]);
    $output = Artisan::output();

    expect($code)->toBe(0)
        ->and($this->shell->containers["{$this->project}-laravel.test-1"]['state'])->toBe('running')
        ->and($this->shell->containers["{$this->project}-pgsql-1"]['state'])->toBe('running')
        ->and($this->shell->containers['bystander']['state'])->toBe('paused')
        ->and($this->shell->commandsContaining('unpause gone-since-then'))->toBe([])
        ->and(file_get_contents($lockFile))->toBe('')
        ->and($output)->toContain('Unpaused 2 container(s) that an interrupted `boom create` left paused');
});

it('recovers after the process holding the record is killed with SIGKILL', function () {
    $lockFile = sys_get_temp_dir()."/boom-{$this->project}.lock";
    foreach (["{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"] as $id) {
        $this->shell->containers[$id]['state'] = 'paused';
    }

    // A stand-in for `boom create` mid-copy: holds the lock, has written its record.
    $script = sprintf(
        'require %s; $lock = fopen(%s, "c+"); flock($lock, LOCK_EX); Boom\\Booms\\PauseRecord::write($lock, [%s, %s]); echo "ready\n"; sleep(60);',
        var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
        var_export($lockFile, true),
        var_export("{$this->project}-laravel.test-1", true),
        var_export("{$this->project}-pgsql-1", true),
    );
    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
    expect(fgets($pipes[1]))->toBe("ready\n");

    // While it lives, its containers are its own business.
    expect(Artisan::call('list', ['--json' => true]))->toBe(0)
        ->and($this->shell->commandsContaining('docker unpause'))->toBe([]);

    posix_kill(proc_get_status($process)['pid'], SIGKILL);
    proc_close($process);

    expect(Artisan::call('list', ['--json' => true]))->toBe(0)
        ->and($this->shell->containers["{$this->project}-laravel.test-1"]['state'])->toBe('running')
        ->and($this->shell->containers["{$this->project}-pgsql-1"]['state'])->toBe('running')
        ->and(file_get_contents($lockFile))->toBe('');
});

it('leaves the record of a copy that is still running alone', function () {
    $lockFile = killedDuringCopy($this->shell, $this->project);
    $running = fopen($lockFile, 'c');
    flock($running, LOCK_EX);

    expect(Artisan::call('list', ['--json' => true]))->toBe(0)
        ->and($this->shell->commandsContaining('docker unpause'))->toBe([])
        ->and($this->shell->containers["{$this->project}-pgsql-1"]['state'])->toBe('paused')
        ->and(file_get_contents($lockFile))->not->toBe('');

    fclose($running);
});

it('says exactly what to run, keeps the record and carries on when it cannot unpause', function () {
    $lockFile = killedDuringCopy($this->shell, $this->project);
    $this->shell->failWhen = fn (array $command) => $command[0] === 'docker' && $command[1] === 'unpause';

    $code = Artisan::call('list', ['--json' => true]);
    $output = Artisan::output();

    expect($code)->toBe(0)
        ->and($output)->toContain("docker unpause {$this->project}-laravel.test-1 {$this->project}-pgsql-1")
        ->and(file($lockFile, FILE_IGNORE_NEW_LINES))->toBe(["{$this->project}-laravel.test-1", "{$this->project}-pgsql-1"])
        ->and(json_decode(substr($output, strpos($output, "{\n")), true))->toHaveKey('booms');
});

it('neither pauses nor unpauses source containers that were already paused', function () {
    foreach (array_keys($this->shell->containers) as $id) {
        $this->shell->containers[$id]['state'] = 'paused';
    }

    [$code, , $output] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and($output)->not->toContain('Pausing')
        ->and($this->shell->commandsContaining('docker pause'))->toBe([])
        ->and($this->shell->commandsContaining('docker unpause'))->toBe([])
        ->and($this->shell->copies)->toHaveCount(1)
        ->and($this->shell->containers["{$this->project}-pgsql-1"]['state'])->toBe('paused');
});

it('refuses, before creating anything, when the compose file uses external volumes', function () {
    $this->shell->externalVolumes = ['shared-db' => 'company-shared-db'];

    [$code, $result, $output] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toContain('external volumes (company-shared-db)')
        ->and($output)->not->toContain('Creating worktree')
        ->and($this->shell->commandsContaining('sail create'))->toBe([])
        ->and(is_dir("{$this->booms}/web"))->toBeFalse();
});

it('replaces a symlinked .env in the boom instead of writing through it', function () {
    $shared = "{$this->root}/shared.env";
    put($shared, $this->mainEnv);
    unlink("{$this->repo}/.env");
    symlink($shared, "{$this->repo}/.env");

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and(file_get_contents($shared))->toBe($this->mainEnv)
        ->and(is_link("{$this->booms}/web/.env"))->toBeFalse()
        ->and(file_get_contents("{$this->booms}/web/.env"))->toContain("APP_URL=https://web.{$this->project}.local");
});

it('rolls back the worktree and branch when writing the branch marker fails, reporting the original error', function () {
    $this->shell->failWhen = fn (array $command) => in_array('branch.boom/web.boom', $command, true);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toStartWith('Fake failure: git -C')
        ->and($result['error'])->toContain('branch.boom/web.boom')
        ->and($result['error'])->not->toContain('Cleaning up also failed')
        ->and(is_dir("{$this->booms}/web"))->toBeFalse()
        ->and(branchExists($this->repo, 'boom/web'))->toBeFalse();
});

it('attempts every rollback step and appends their failures to the original error', function () {
    // Fail late (the override already exists) and make the first undo step fail too.
    $this->shell->boomOnlyVolumeKeys = ['extra'];
    $this->shell->volumes["{$this->project}-web_extra"] = [];
    $this->shell->failWhen = fn (array $command) => in_array('worktree', $command, true) && in_array('remove', $command, true);

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(1)
        ->and($result['error'])->toStartWith("Volume {$this->project}-web_extra already exists")
        ->and($result['error'])->toContain("Cleaning up also failed:\nFake failure: git -C {$this->repo} worktree remove --force")
        // the branch step still ran, and failed only because the worktree still uses the branch
        ->and($result['error'])->toContain("cannot delete branch 'boom/web' used by worktree")
        // and the override step still ran
        ->and(file_exists("{$this->booms}/web.compose.yaml"))->toBeFalse();
});

it('reports unexpected errors as a JSON error without a stack trace, and rethrows them with -v', function () {
    $this->shell->failWhen = fn (array $command) => $command[0] === 'docker' && $command[1] === 'ps'
        ? new ErrorException('Undefined array key 1')
        : false;

    expect(Artisan::call('list', ['--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true))->toBe(['error' => 'Undefined array key 1'])
        ->and(fn () => Artisan::call('list', ['--json' => true, '--verbose' => true]))->toThrow(ErrorException::class);
});

/** A bare "origin" with main pushed, plus a commit on origin that the main checkout has not fetched. */
function originAhead(string $root, string $repo): string
{
    git($root, 'clone', '-q', '--bare', $repo, "{$root}/origin.git");
    git($repo, 'remote', 'add', 'origin', "{$root}/origin.git");
    git($repo, 'fetch', '-q', 'origin');
    git($root, 'clone', '-q', "{$root}/origin.git", "{$root}/other");
    commitFile("{$root}/other", 'upstream.txt', 'from origin');
    git("{$root}/other", 'push', '-q', 'origin', 'main');

    return git("{$root}/other", 'rev-parse', 'HEAD');
}

it('fetches instead of pulling: branches from origin/<default> without touching the main checkout', function () {
    $originTip = originAhead($this->root, $this->repo);
    $localMain = git($this->repo, 'rev-parse', 'main');
    $status = git($this->repo, 'status', '--porcelain');

    expect(createBoom(['name' => 'web'])[0])->toBe(0)
        ->and(git($this->repo, 'rev-parse', 'main'))->toBe($localMain)
        ->and(git($this->repo, 'status', '--porcelain'))->toBe($status)
        ->and(file_exists("{$this->repo}/upstream.txt"))->toBeFalse()
        ->and(git("{$this->booms}/web", 'rev-parse', 'HEAD'))->toBe($originTip)
        ->and(file_exists("{$this->booms}/web/upstream.txt"))->toBeTrue()
        ->and(fn () => git($this->repo, 'rev-parse', '--abbrev-ref', 'boom/web@{upstream}'))->toThrow(RuntimeException::class);
});

it('compares against origin/<default> when deciding whether the boom branch has unique commits', function () {
    originAhead($this->root, $this->repo);
    expect(createBoom(['name' => 'web'])[0])->toBe(0);

    // The boom branch holds origin's new commit, which local main lacks but origin/main has.
    expect(Artisan::call('destroy', ['name' => 'web', '--force' => true]))->toBe(0)
        ->and(branchExists($this->repo, 'boom/web'))->toBeFalse();
});

it('warns, and still creates the boom, when the project does not have aprivette/boom installed', function (?array $packages) {
    if ($packages !== null) {
        put("{$this->repo}/vendor/composer/installed.json", json_encode([
            'packages' => array_map(fn (string $name) => ['name' => $name], $packages),
        ]));
    }

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and(is_dir("{$this->booms}/web"))->toBeTrue()
        ->and($result['warnings'])->toHaveCount(1)
        ->and($result['warnings'][0])->toContain('aprivette/boom is not installed')
        ->toContain('pages will render blank over HTTPS')
        ->toContain('`composer require --dev aprivette/boom`');
})->with([
    'other packages only' => [['laravel/sail', 'aprivette/boom-extras']],
    'no installed.json' => [null],
]);

it('does not warn about the package when the project has aprivette/boom installed', function () {
    put("{$this->repo}/vendor/composer/installed.json", json_encode([
        'packages' => [['name' => 'laravel/sail'], ['name' => 'aprivette/boom']],
    ]));

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and($result['warnings'])->toBe([]);
});

it('warns that the CLI is the last release when the package is installed from a development branch', function (string $version) {
    put("{$this->repo}/vendor/composer/installed.json", json_encode([
        'packages' => [['name' => 'aprivette/boom', 'version' => $version]],
    ]));

    [$code, $result] = createBoom(['name' => 'web']);

    expect($code)->toBe(0)
        ->and($result['warnings'])->toHaveCount(1)
        ->and($result['warnings'][0])->toContain("installed from a development branch ({$version})")
        ->toContain('last released build');
})->with(['dev-main', 'dev-feature/x', '1.x-dev']);

it('does not warn about the CLI version on a tagged release', function (string $version) {
    put("{$this->repo}/vendor/composer/installed.json", json_encode([
        'packages' => [['name' => 'aprivette/boom', 'version' => $version]],
    ]));

    expect(createBoom(['name' => 'web'])[1]['warnings'])->toBe([]);
})->with(['1.0.0', 'v1.2.3', '2.0.0-beta.1', '1.0.0-dev.1']);

it('refuses a project whose directory name is not a valid compose project name and domain label', function (string $dirName) {
    $repo = "{$this->root}/{$dirName}";
    put("{$repo}/vendor/bin/sail", '');
    put("{$repo}/compose.yaml", "services: {}\n");
    git($repo, 'init', '-q', '-b', 'main');
    chdir($repo);

    expect(Artisan::call('list', ['--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error'])
        ->toBe("The project directory name \"{$dirName}\" cannot be used: boom uses it as a Compose project name and a .local domain label, so it may only contain letters, digits and dashes, must start and end with a letter or digit, and be at most 63 characters.");
})->with(['site.com', 'My Project', 'snake_case', 'trailing-', '64 characters' => str_repeat('a', 64)]);

it('accepts a project directory name of exactly 63 characters', function () {
    $dirName = str_repeat('a', 63);
    $repo = "{$this->root}/{$dirName}";
    put("{$repo}/vendor/bin/sail", '');
    put("{$repo}/compose.yaml", "services: {}\n");
    git($repo, 'init', '-q', '-b', 'main');
    chdir($repo);

    expect(Artisan::call('list', ['--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toBe(['project' => $dirName, 'booms' => []]);
});
