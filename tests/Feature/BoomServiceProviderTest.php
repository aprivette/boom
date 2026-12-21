<?php

use Boom\Laravel\BoomServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\VendorPublishCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/*
 * The provider runs inside the user's Laravel app. Here it runs in this app's
 * container with a config that has no `boom` key yet, like a project's, and a
 * trusted proxy the project already configured.
 */

beforeEach(function () {
    $this->app->instance('config', new Repository(['trustedproxy' => ['proxies' => '10.0.0.1']]));
});

afterEach(function () {
    putenv('BOOM_NAME');
});

function bootBoomProvider(Application $app, string $environment, ?string $boomName): void
{
    $app['env'] = $environment;
    putenv($boomName === null ? 'BOOM_NAME' : "BOOM_NAME={$boomName}");

    $provider = new BoomServiceProvider($app);
    $provider->register();
    $provider->boot();
}

it('trusts every proxy inside a boom in the local environment', function () {
    bootBoomProvider($this->app, 'local', 'web');

    expect(config('boom.name'))->toBe('web')
        ->and(config('trustedproxy.proxies'))->toBe('*');
});

it('leaves trusted proxies untouched when BOOM_NAME is not set', function (?string $boomName) {
    bootBoomProvider($this->app, 'local', $boomName);

    expect(config('trustedproxy.proxies'))->toBe('10.0.0.1');
})->with(['unset' => null, 'empty' => '']);

it('leaves trusted proxies untouched outside the local environment, even with BOOM_NAME set', function (string $environment) {
    bootBoomProvider($this->app, $environment, 'web');

    expect(config('boom.name'))->toBe('web')
        ->and(config('trustedproxy.proxies'))->toBe('10.0.0.1');
})->with(['production', 'staging', 'testing']);

/**
 * Run the real `vendor:publish` for the skill tag against an app rooted at $base.
 */
function publishSkill(Application $app, string $base, bool $force): void
{
    $original = $app->basePath();
    $app->setBasePath($base);

    try {
        bootBoomProvider($app, 'local', null);

        $command = new VendorPublishCommand(new Filesystem);
        $command->setLaravel($app);
        $command->run(
            new ArrayInput(['--tag' => [BoomServiceProvider::SKILL_TAG], '--force' => $force]),
            new NullOutput,
        );
    } finally {
        $app->setBasePath($original);
    }
}

describe('publishing the skill', function () {
    beforeEach(function () {
        $this->base = realpath(sys_get_temp_dir()).'/boom-publish-'.bin2hex(random_bytes(4));
        mkdir($this->base);
        $this->published = "{$this->base}/".BoomServiceProvider::SKILL_TARGET;
        $this->shipped = (string) file_get_contents(dirname(__DIR__, 2).'/resources/boost/skills/boom-environments/SKILL.md');
    });

    afterEach(function () {
        exec('rm -rf '.escapeshellarg($this->base));
    });

    it('writes the shipped skill into .claude/skills of the app', function () {
        publishSkill($this->app, $this->base, force: false);

        expect(file_get_contents($this->published))->toBe($this->shipped);
    });

    it('overwrites an older copy with --force, and only with --force', function () {
        put($this->published, 'an older copy, edited by hand');

        publishSkill($this->app, $this->base, force: false);
        expect(file_get_contents($this->published))->toBe('an older copy, edited by hand');

        publishSkill($this->app, $this->base, force: true);
        expect(file_get_contents($this->published))->toBe($this->shipped);
    });

    it('leaves every other skill and file in the directory alone', function () {
        put("{$this->base}/.claude/skills/deploy/SKILL.md", 'deploy skill');
        put("{$this->base}/.claude/skills/boom-environments/notes.md", 'my notes');

        publishSkill($this->app, $this->base, force: true);

        expect(file_get_contents("{$this->base}/.claude/skills/deploy/SKILL.md"))->toBe('deploy skill')
            ->and(file_get_contents("{$this->base}/.claude/skills/boom-environments/notes.md"))->toBe('my notes')
            ->and(array_values(array_diff(scandir("{$this->base}/.claude/skills"), ['.', '..'])))->toEqualCanonicalizing(['deploy', 'boom-environments']);
    });
});

it('ships a skill that keeps its frontmatter first and says how its copies are replaced', function () {
    $skill = (string) file_get_contents(dirname(__DIR__, 2).'/resources/boost/skills/boom-environments/SKILL.md');

    expect($skill)->toStartWith("---\nname: boom-environments\n")
        ->and($skill)->toContain('Do not edit this copy')
        ->and($skill)->toContain('php artisan vendor:publish --tag=boom-skill --force');
});

it('never tells an agent to read .env to find out whether it is in a boom', function (string $file) {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);

    expect($text)->not->toContain('BOOM_NAME')
        ->and($text)->not->toContain('.env')
        ->and($text)->toContain('.booms/<name>');
})->with(['resources/boost/skills/boom-environments/SKILL.md', 'resources/boost/guidelines/core.blade.php']);

it('is registered for package discovery in composer.json', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['extra']['laravel']['providers'])->toBe([BoomServiceProvider::class]);
});
