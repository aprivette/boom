<?php

use Boom\Booms\Boom;
use Boom\Booms\ComposeOverride;
use Boom\Booms\Creator;
use Boom\Booms\Destroyer;
use Boom\Booms\Docker;
use Boom\Booms\EnvFile;
use Boom\Booms\Worktree;
use Boom\Support\BoomException;
use Tests\Support\FakeShell;

it('names branches boom/<name>, <ticket> with only a ticket, or <ticket>-<name> with both', function () {
    expect(Boom::branchFor('login-fix', null))->toBe('boom/login-fix')
        ->and(Boom::branchFor(null, 'ABC-123'))->toBe('abc-123')
        ->and(Boom::branchFor('login-fix', 'ABC-123'))->toBe('abc-123-login-fix');
});

it('accepts only lowercase dns-safe boom names', function (string $name, bool $valid) {
    if (! $valid) {
        $this->expectException(BoomException::class);
    }

    expect(Boom::validateName($name))->toBe($name);
})->with([
    ['abc-123', true],
    ['a', true],
    ['ABC-123', false],
    ['-lead', false],
    ['has space', false],
    ['dots.not.ok', false],
    ["abc-123\n", false],
]);

it('keeps logs and the vite hot file out of the clone', function (string $entry, bool $cloned) {
    expect(Creator::shouldClone($entry))->toBe($cloned);
})->with([
    ['vendor/', true],
    ['node_modules/', true],
    ['.env', true],
    ['public/build/', true],
    ['storage/logs/', false],
    ['storage/logs/laravel.log', false],
    ['storage/logsy.txt', true],
    ['public/hot', false],
]);

it('renders the full override: no ports, labels on every service, volume and network', function () {
    $yaml = ComposeOverride::render('my-app', 'abc-123', 'abc-123.my-app.local', 'laravel.test', ['laravel.test', 'mariadb'], ['sail-mariadb'], ['sail']);

    expect($yaml)->toBe(<<<'YAML'
        # Compose override for boom my-app/abc-123. Written by `boom create`, removed by `boom destroy`.
        services:
          "laravel.test":
            ports: !reset []
            labels:
              dev.boom.project: "my-app"
              dev.boom.name: "abc-123"
              dev.orbstack.domains: "abc-123.my-app.local"
          "mariadb":
            ports: !reset []
            labels:
              dev.boom.project: "my-app"
              dev.boom.name: "abc-123"
        volumes:
          "sail-mariadb":
            labels:
              dev.boom.project: "my-app"
              dev.boom.name: "abc-123"
        networks:
          "sail":
            labels:
              dev.boom.project: "my-app"
              dev.boom.name: "abc-123"

        YAML);
});

it('omits the volumes and networks keys when there are none', function () {
    $yaml = ComposeOverride::render('demo', 'a', 'a.demo.local', 'laravel.test', ['laravel.test'], [], []);

    expect($yaml)->not->toContain('volumes:')
        ->not->toContain('networks:')
        ->toEndWith("      dev.orbstack.domains: \"a.demo.local\"\n");
});

it('puts skipped services in a profile nothing activates, so compose leaves them and their volumes out', function () {
    $dir = realpath(sys_get_temp_dir()).'/boom-compose-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/compose.yaml", <<<'YAML'
        services:
          laravel.test:
            image: nginx:alpine
          scheduler:
            image: nginx:alpine
            volumes: ['sail-scheduler:/data']
        volumes:
          sail-scheduler:
            driver: local
        YAML);
    file_put_contents("{$dir}/override.yaml", ComposeOverride::render('demo', 'a', 'a.demo.local', 'laravel.test', ['laravel.test', 'scheduler'], ['sail-scheduler'], [], ['scheduler']));

    exec(sprintf('docker compose --project-directory %1$s -p demo-a -f %1$s/compose.yaml -f %1$s/override.yaml config --format json 2>&1', escapeshellarg($dir)), $output, $code);
    exec('rm -rf '.escapeshellarg($dir));
    $config = json_decode(implode("\n", $output), true);

    expect($code)->toBe(0)
        ->and(array_keys($config['services']))->toBe(['laravel.test'])
        ->and($config['volumes'] ?? [])->toBe([]);
})->group('docker');

it('produces an override docker compose accepts, with every published port gone', function () {
    $dir = realpath(sys_get_temp_dir()).'/boom-compose-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/compose.yaml", <<<'YAML'
        services:
          laravel.test:
            image: nginx:alpine
            ports: ['8099:80', '5173:5173']
            networks: [sail]
          pgsql:
            image: postgres:18-alpine
            ports: ['5432:5432']
            volumes: ['sail-pgsql:/var/lib/postgresql']
            networks: [sail]
        networks:
          sail:
            driver: bridge
        volumes:
          sail-pgsql:
            driver: local
        YAML);
    file_put_contents("{$dir}/override.yaml", ComposeOverride::render('demo', 'a', 'a.demo.local', 'laravel.test', ['laravel.test', 'pgsql'], ['sail-pgsql'], ['sail']));

    exec(sprintf('docker compose --project-directory %1$s -p demo-a -f %1$s/compose.yaml -f %1$s/override.yaml config --format json 2>&1', escapeshellarg($dir)), $output, $code);
    exec('rm -rf '.escapeshellarg($dir));
    $config = json_decode(implode("\n", $output), true);

    expect($code)->toBe(0)
        ->and($config['services']['laravel.test'])->not->toHaveKey('ports')
        ->and($config['services']['pgsql'])->not->toHaveKey('ports')
        ->and($config['services']['laravel.test']['labels'])->toBe(['dev.boom.name' => 'a', 'dev.boom.project' => 'demo', 'dev.orbstack.domains' => 'a.demo.local'])
        ->and($config['volumes']['sail-pgsql']['labels'])->toBe(['dev.boom.name' => 'a', 'dev.boom.project' => 'demo'])
        ->and($config['networks']['sail']['labels'])->toBe(['dev.boom.name' => 'a', 'dev.boom.project' => 'demo']);
})->group('docker');

it('rewrites existing env keys in place and appends missing ones', function () {
    $path = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($path, "APP_NAME=Demo\nAPP_URL=http://localhost\n# comment\nSESSION_DOMAIN=null\n");

    $env = new EnvFile($path);
    $env->set('APP_URL', 'https://abc-1.demo.local');
    $env->set('COMPOSE_PROJECT_NAME', 'demo-abc-1');

    expect(file_get_contents($path))->toBe("APP_NAME=Demo\nAPP_URL=https://abc-1.demo.local\n# comment\nSESSION_DOMAIN=null\nCOMPOSE_PROJECT_NAME=demo-abc-1\n")
        ->and($env->has('SESSION_DOMAIN'))->toBeTrue()
        ->and($env->has('SANCTUM_STATEFUL_DOMAINS'))->toBeFalse()
        ->and($env->get('APP_NAME'))->toBe('Demo');

    unlink($path);
});

it('reads quoted values without their quotes', function () {
    $path = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($path, "APP_NAME=\"My App\"\nAPP_KEY='base64:abc'\nPLAIN=value\n");
    $env = new EnvFile($path);

    expect($env->get('APP_NAME'))->toBe('My App')
        ->and($env->get('APP_KEY'))->toBe('base64:abc')
        ->and($env->get('PLAIN'))->toBe('value');

    unlink($path);
});

it('does not treat a commented-out key as present', function () {
    $path = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($path, "# SESSION_DOMAIN=example.test\n#SANCTUM_STATEFUL_DOMAINS=x\n");
    $env = new EnvFile($path);

    expect($env->has('SESSION_DOMAIN'))->toBeFalse()
        ->and($env->has('SANCTUM_STATEFUL_DOMAINS'))->toBeFalse()
        ->and($env->get('SESSION_DOMAIN'))->toBeNull();

    unlink($path);
});

it('parses git worktree porcelain output', function () {
    $worktrees = Worktree::parse("worktree /p/app\nHEAD abc\nbranch refs/heads/main\n\nworktree /p/app.booms/x\nHEAD def\nbranch refs/heads/boom/x\n\nworktree /p/detached\nHEAD 123\ndetached\n");

    expect($worktrees)->toHaveCount(3)
        ->and($worktrees[0]->path)->toBe('/p/app')
        ->and($worktrees[1]->branch)->toBe('boom/x')
        ->and($worktrees[2]->branch)->toBeNull();
});

it('summarises container states', function (array $states, string $status) {
    expect(Docker::status($states))->toBe($status);
})->with([
    [[], 'down'],
    [['running', 'running'], 'running'],
    [['running', 'exited'], 'partial'],
    [['running', 'paused'], 'paused'],
    [['exited', 'created'], 'stopped'],
]);

it('reads unique commits from git cherry output', function () {
    expect(Destroyer::hasUniqueCommits(''))->toBeFalse()
        ->and(Destroyer::hasUniqueCommits("- abc\n- def"))->toBeFalse()
        ->and(Destroyer::hasUniqueCommits("- abc\n+ def"))->toBeTrue();
});

it('refuses to copy a volume onto itself and runs no container', function () {
    $shell = new FakeShell;

    expect(fn () => (new Docker($shell))->copyVolume('app_sail-pgsql', 'app_sail-pgsql'))
        ->toThrow(BoomException::class, 'Refusing to copy volume app_sail-pgsql onto itself')
        ->and($shell->log)->toBe([]);
});

it('copies volumes with a pinned image, so every copy runs the same cp', function () {
    $shell = new FakeShell;
    (new Docker($shell))->copyVolume('app_sail-pgsql', 'app-web_sail-pgsql');

    expect($shell->log[0])->toContain('alpine:3.24')
        ->and(Docker::COPY_IMAGE)->toMatch('/^alpine:\d+\.\d+$/');
});

it('quotes a value with spaces so bash, phpdotenv and docker compose all read it back exactly', function () {
    $dir = realpath(sys_get_temp_dir()).'/boom env '.bin2hex(random_bytes(4));
    mkdir($dir);
    $override = "{$dir}/boom override.yaml";
    file_put_contents("{$dir}/compose.yaml", "services:\n  web:\n    image: nginx:alpine\n    ports: ['8099:80']\n");
    file_put_contents($override, ComposeOverride::render('demo', 'a', 'a.demo.local', 'web', ['web'], [], []));
    file_put_contents("{$dir}/.env", "APP_NAME=Demo\n");

    $env = new EnvFile("{$dir}/.env");
    $env->set('COMPOSE_PROJECT_NAME', 'demo-a');
    $env->set('COMPOSE_FILE', "compose.yaml:{$override}");
    $expected = "compose.yaml:{$override}";

    $bash = shell_exec(sprintf('cd %s && bash -c %s 2>&1', escapeshellarg($dir), escapeshellarg('source ./.env && printf %s "$COMPOSE_FILE"')));
    $dotenv = Dotenv\Dotenv::parse((string) file_get_contents("{$dir}/.env"));
    exec(sprintf('cd %s && env -u COMPOSE_FILE -u COMPOSE_PROJECT_NAME docker compose config --format json 2>&1', escapeshellarg($dir)), $output, $code);
    $config = json_decode(implode("\n", $output), true);
    $line = trim((string) shell_exec('grep ^COMPOSE_FILE= '.escapeshellarg("{$dir}/.env")));
    $read = $env->get('COMPOSE_FILE');
    exec('rm -rf '.escapeshellarg($dir));

    expect($line)->toBe("COMPOSE_FILE='{$expected}'")
        ->and($read)->toBe($expected)
        ->and($bash)->toBe($expected)
        ->and($dotenv['COMPOSE_FILE'])->toBe($expected)
        ->and($code)->toBe(0)
        ->and($config['name'])->toBe('demo-a')
        ->and($config['services']['web'])->not->toHaveKey('ports')
        ->and($config['services']['web']['labels']['dev.boom.name'])->toBe('a');
})->group('docker');

it('writes plain values unquoted and refuses values containing a single quote', function () {
    $path = tempnam(sys_get_temp_dir(), 'env');
    $env = new EnvFile($path);
    $env->set('COMPOSE_FILE', 'compose.yaml:/Users/me/Projects/app.booms/x.compose.yaml');

    expect(file_get_contents($path))->toBe("COMPOSE_FILE=compose.yaml:/Users/me/Projects/app.booms/x.compose.yaml\n")
        ->and(fn () => $env->set('APP_URL', "https://o'neil.local"))->toThrow(BoomException::class, 'single quote');

    unlink($path);
});
