<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use Boom\Support\Shell;
use Closure;
use Throwable;

/**
 * Builds a new boom: worktree, cloned ignored files, compose override, rewritten
 * .env, copied volumes, running containers and refreshed dependencies.
 */
class Creator
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var Closure(string): void */
    private Closure $progress;

    public function __construct(
        private readonly Shell $shell,
        private readonly Docker $docker,
    ) {}

    /**
     * @param  Closure(string): void  $progress
     * @return array{0: Boom, 1: list<string>} the boom and any warnings
     */
    public function create(Project $project, ?string $name, ?string $ticket, ?string $from, ?string $fromBoom, Closure $progress): array
    {
        $this->progress = $progress;
        $this->warnings = [];

        $branch = Boom::branchFor($name, $ticket);
        $name = Boom::validateName($name ?? strtolower((string) $ticket));
        $domain = Boom::domainFor($project, $name, $ticket);
        $path = $project->boomsPath().'/'.$name;
        $booms = $project->booms($this->docker);

        if (file_exists($path) || isset($booms[$name])) {
            throw new BoomException("A boom named \"{$name}\" already exists at {$path}. Pick another name or run `boom destroy {$name}`.");
        }
        if ($project->branchExists($branch)) {
            throw new BoomException("Branch {$branch} already exists. Pick another name, or delete the branch first.");
        }
        foreach ($booms as $other) {
            if ($other->domain() === $domain) {
                throw new BoomException("Domain {$domain} is already used by boom \"{$other->name}\". Destroy that boom or use a different ticket or name.");
            }
        }

        $source = $fromBoom === null ? null : $project->boom($this->docker, $fromBoom);
        if ($source !== null && $source->worktree === null) {
            throw new BoomException("Boom \"{$fromBoom}\" has no worktree, so its volumes cannot be located.");
        }

        // Resolve the boom's Compose project from the main checkout's compose files
        // and refuse before anything is created if it would collide.
        $mainConfig = $this->docker->config($project->path);
        $sourceConfig = $source === null ? $mainConfig : $this->docker->config($source->path());
        $planned = new Boom($project, $name, null);
        $this->assertIsolated(
            $planned,
            $this->docker->config($project->path, $project->baseComposeFiles(), $planned->composeProject()),
            $sourceConfig['volumes'],
        );

        if ($from === null) {
            $default = $project->defaultBranch();
            $this->step("Fetching {$default} from origin");
            $project->fetchDefaultBranch($default);
            $from = $project->defaultRef($default);
        }

        $this->step("Creating worktree {$path} on branch {$branch} from {$from}");
        // --no-track: the boom branch is new work, not a copy of origin's branch.
        $project->git('worktree', 'add', '--no-track', '-b', $branch, $path, $from);
        $boom = new Boom($project, $name, new Worktree($path, $branch));

        // Nothing exists in Docker yet: on failure, remove the worktree, branch and override.
        try {
            // Marks the branch as this boom's, so destroy never deletes a branch it did not create.
            $project->git('config', "branch.{$branch}.boom", $name);
            $mainIsCurrent = $this->prepare($project, $boom, $domain, $mainConfig['name']);
            // The branch may define different volumes than the main checkout: check again.
            $this->assertIsolated($boom, $this->docker->config($boom->path()), $sourceConfig['volumes']);
        } catch (Throwable $e) {
            $undoFailures = $this->rollback($boom, $branch);

            if ($undoFailures === []) {
                throw $e;
            }

            throw new BoomException($e->getMessage()."\n\nCleaning up also failed:\n".implode("\n", $undoFailures), previous: $e);
        }

        try {
            $this->launch($project, $boom, $sourceConfig, $mainIsCurrent);
        } catch (Throwable $e) {
            throw new BoomException($e->getMessage()."\n\nThe partial boom was left in place. Remove it with `boom destroy {$name} --force`.", previous: $e);
        }

        return [$boom, $this->warnings];
    }

    /**
     * Refuse when the boom would share data with something else: external volumes,
     * volumes with hardcoded names, or a Compose project or volume that already exists.
     *
     * @param  array{volumes: array<string, string>, externalVolumes: array<string, string>}  $config  the boom's resolved config
     * @param  array<string, string>  $sourceVolumes
     */
    private function assertIsolated(Boom $boom, array $config, array $sourceVolumes): void
    {
        $volumes = $config['volumes'];

        if ($config['externalVolumes'] !== []) {
            throw new BoomException('The compose file uses external volumes ('.implode(', ', $config['externalVolumes']).'). A boom would mount the same live volumes as the main checkout, so boom cannot isolate this project.');
        }

        foreach ($volumes as $key => $volume) {
            if (in_array($volume, $sourceVolumes, true)) {
                throw new BoomException("Volume \"{$key}\" resolves to {$volume} for both the source and the boom: the base compose file hardcodes volume names (`name:`), so boom cannot give this boom its own data.");
            }
        }

        $containers = $this->docker->containerNames($boom->composeProject());
        if ($containers !== []) {
            throw new BoomException("Compose project {$boom->composeProject()} already has containers (".implode(', ', $containers).'). It belongs to something else, probably a sibling project. Pick another boom name.');
        }

        foreach ($volumes as $volume) {
            if ($this->docker->volumeExists($volume)) {
                throw new BoomException("Volume {$volume} already exists and belongs to something else. Pick another boom name.");
            }
        }
    }

    /**
     * Undo the worktree, branch and override. Every step is attempted; failures
     * are returned so they can be reported next to the original error.
     *
     * @return list<string>
     */
    private function rollback(Boom $boom, string $branch): array
    {
        $this->step('Removing the worktree, branch and override created so far');
        $failures = [];

        foreach ([
            fn () => $boom->project->git('worktree', 'remove', '--force', $boom->path()),
            fn () => $boom->project->git('branch', '-D', $branch),
            fn () => $boom->removeOverride(),
        ] as $undo) {
            try {
                $undo();
            } catch (Throwable $e) {
                $failures[] = $e->getMessage();
            }
        }

        return $failures;
    }

    /**
     * @return bool whether the cloned packages match the main checkout's lock files
     */
    private function prepare(Project $project, Boom $boom, string $domain, string $mainComposeProject): bool
    {
        // One create at a time: another must not clone packages while they are being
        // replaced, or pause the container that is installing them.
        $lock = $this->lock($mainComposeProject);
        try {
            $mainIsCurrent = $this->updateMainPackages($project, $mainComposeProject);
            $this->step('Cloning gitignored files from the main checkout');
            $this->cloneIgnored($project->path, $boom->path());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->step('Writing compose override and .env');
        $baseFiles = $project->baseComposeFiles();
        $config = $this->docker->config($boom->path(), $baseFiles);

        // From the boom's own checkout, like its compose file: the branch decides.
        $settings = BoomConfig::load($boom->path());
        $settings->assertFits($config['services'], array_keys($config['volumes']), $project->appService());
        if ($settings->skipServices !== []) {
            $this->step('Not starting ('.BoomConfig::FILE.'): '.implode(', ', $settings->skipServices));
        }

        file_put_contents($boom->overridePath(), ComposeOverride::render(
            $project->name(),
            $boom->name,
            $domain,
            $project->appService(),
            array_keys($config['services']),
            array_keys($config['volumes']),
            $config['networks'],
            $settings->skipServices,
        ));

        $env = $boom->env();
        $env->set('APP_URL', "https://{$domain}");
        $env->set('COMPOSE_PROJECT_NAME', $boom->composeProject());
        $env->set('COMPOSE_FILE', implode(':', [...$baseFiles, $boom->overridePath()]));
        // Read by the package's service provider: it makes the app trust OrbStack's proxy.
        $env->set('BOOM_NAME', $boom->name);
        foreach (['SESSION_DOMAIN', 'SANCTUM_STATEFUL_DOMAINS'] as $key) {
            if ($env->has($key)) {
                $env->set($key, $domain);
            }
        }

        return $mainIsCurrent;
    }

    /**
     * @param  array{name: string, volumes: array<string, string>}  $source
     */
    private function launch(Project $project, Boom $boom, array $source, bool $mainIsCurrent): void
    {
        $this->step('Creating containers and volumes');
        $this->docker->sail($boom->path(), ['create']);

        $this->copyData($source, $boom);

        $this->step('Starting containers');
        $this->docker->sail($boom->path(), ['up', '-d']);

        $this->installDependencies($project, $boom, $mainIsCurrent);
        $this->migrate($project, $boom);

        $version = self::packageVersion($boom->path());
        if ($version !== null && (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev'))) {
            $this->warn("aprivette/boom is installed from a development branch ({$version}), but `vendor/bin/boom` is always the last released build: changes made on that branch since the last release are not in this CLI. See `boom --version`.");
        }

        if ($version === null) {
            $this->warn('aprivette/boom is not installed in this project, so pages will render blank over HTTPS unless the app already trusts proxies: Laravel generates http:// URLs that the browser blocks. Install it with `composer require --dev aprivette/boom` (the boom README has the repository entry it needs).');
        }

        $this->step("Waiting for {$boom->url()} to answer");
        if (! $this->serving($boom)) {
            $this->warn("{$boom->url()} did not answer within 60 seconds. Check `./vendor/bin/sail logs` in {$boom->path()}.");
        }
    }

    /** Separate so tests can skip the real network wait. */
    protected function serving(Boom $boom): bool
    {
        return $boom->waitUntilServing();
    }

    /**
     * Never cloned: logs; public/hot, which would point the boom at the main
     * checkout's Vite; and bootstrap/cache, whose cached config would make the boom
     * ignore its own .env (Laravel rebuilds what it needs on boot).
     */
    private const NOT_CLONED = ['storage/logs', 'public/hot', 'bootstrap/cache'];

    /** Paths handed to one cp, well under the argument size limit. */
    private const CP_BATCH = 500;

    /**
     * APFS-clone every gitignored file and directory of the main checkout into the boom.
     */
    private function cloneIgnored(string $from, string $to): void
    {
        $entries = $this->shell->run(['git', '-C', $from, 'ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--directory']);

        // Grouped by parent directory: one cp per directory, not one per file.
        $sources = [];
        foreach (array_filter(explode("\0", $entries)) as $entry) {
            foreach (self::clonable($from, rtrim($entry, '/')) as $path) {
                $sources[dirname($path)][] = "{$from}/{$path}";
            }
        }

        foreach ($sources as $parent => $paths) {
            $target = $parent === '.' ? $to : "{$to}/{$parent}";
            if (! is_dir($target)) {
                mkdir($target, 0755, true);
            }

            foreach (array_chunk($paths, self::CP_BATCH) as $batch) {
                $this->shell->run(['cp', '-c', '-R', '-p', ...$batch, "{$target}/"]);
            }
        }
    }

    /**
     * What to clone of $entry, relative to $from: the entry itself, or, when
     * something inside it must stay behind, everything else inside it.
     *
     * A directory with a `.git` file is a checkout whose repository data lives
     * somewhere else: a git worktree or a submodule. A copy of it would still
     * point at the original's index and HEAD, so git commands run in the copy
     * would act on the original. It is never cloned, at any depth. A directory
     * with a `.git` directory is a self-contained repository (a dependency
     * installed from source) and is cloned like anything else.
     *
     * @return list<string>
     */
    private static function clonable(string $from, string $entry): array
    {
        if (! self::shouldClone($entry)) {
            return [];
        }

        $source = "{$from}/{$entry}";
        if (! is_dir($source) || is_link($source)) {
            return [$entry];
        }
        if (is_file("{$source}/.git")) {
            return [];
        }

        $paths = [];
        $whole = true;
        foreach (array_diff(scandir($source), ['.', '..']) as $child) {
            $inside = self::clonable($from, "{$entry}/{$child}");
            $whole = $whole && $inside === ["{$entry}/{$child}"];
            array_push($paths, ...$inside);
        }

        return $whole ? [$entry] : $paths;
    }

    /** Booms serve built assets only and start with empty logs. */
    public static function shouldClone(string $entry): bool
    {
        $entry = rtrim($entry, '/');

        foreach (self::NOT_CLONED as $excluded) {
            if ($entry === $excluded || str_starts_with($entry, "{$excluded}/")) {
                return false;
            }
        }

        return true;
    }

    /**
     * Raw-copy every named volume from the source into the boom, with the source's
     * running containers paused. They are unpaused on every exit path.
     *
     * @param  array{name: string, volumes: array<string, string>}  $source
     */
    private function copyData(array $source, Boom $boom): void
    {
        $targets = $this->docker->config($boom->path())['volumes'];
        $empty = BoomConfig::load($boom->path())->emptyVolumes;
        $copies = [];

        foreach ($targets as $key => $target) {
            $from = $source['volumes'][$key] ?? null;

            if (in_array($key, $empty, true)) {
                $this->step("Leaving volume \"{$key}\" empty (".BoomConfig::FILE.')');
            } elseif ($from === null || ! $this->docker->volumeExists($from)) {
                $this->warn("Source volume for \"{$key}\" (".($from ?? 'not defined').') does not exist. The boom starts with an empty volume.');
            } else {
                $copies[$from] = $target;
            }
        }

        if ($copies === []) {
            return;
        }

        // One copy per source at a time: a concurrent create from the same source
        // must not see our pause as its own, or lift it while we copy.
        $lock = $this->lock($source['name']);

        try {
            // Read inside the lock. Containers someone else already paused stay
            // as they are: neither paused nor unpaused by us.
            $paused = $this->docker->runningContainers($source['name']);
            $unpaused = false;
            $unpause = function () use ($paused, &$unpaused, $lock): void {
                if (! $unpaused) {
                    $this->docker->unpause($paused);
                    PauseRecord::clear($lock);
                    $unpaused = true;
                }
            };

            $previous = $this->trapSignals($unpause, "Interrupted. {$source['name']} was unpaused. Remove the partial boom with `boom destroy {$boom->name} --force`.");
            // Last resort for an exit() elsewhere. Nothing can catch what a shutdown
            // function throws, so a failure is printed, not thrown.
            register_shutdown_function(function () use ($unpause): void {
                try {
                    $unpause();
                } catch (Throwable $e) {
                    fwrite(STDERR, $e->getMessage().PHP_EOL);
                }
            });

            try {
                if ($paused !== []) {
                    $this->step('Pausing '.count($paused)." running container(s) of {$source['name']}");
                    // Written first: if this process is killed outright, the next
                    // boom command finds the record and unpauses them.
                    PauseRecord::write($lock, $paused);
                    $this->docker->pause($paused);
                }

                foreach ($copies as $from => $to) {
                    $this->step("Copying volume {$from} -> {$to}");
                    $this->docker->copyVolume($from, $to);
                }
            } finally {
                if ($paused !== []) {
                    $this->step("Unpausing {$source['name']}");
                }
                $unpause();
                $this->restoreSignals($previous);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Take the exclusive lock of a source Compose project, waiting for it if needed.
     *
     * @return resource
     */
    private function lock(string $source)
    {
        $lock = fopen(PauseRecord::path($source), 'c+');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->step("Waiting for another boom being created from {$source}");
            flock($lock, LOCK_EX);
        }

        return $lock;
    }

    /**
     * Unpause the source when the user interrupts the copy, then exit.
     *
     * @return array<int, mixed> the handlers that were replaced
     */
    private function trapSignals(Closure $unpause, string $message): array
    {
        $previous = [];

        if (! function_exists('pcntl_signal')) {
            return $previous;
        }

        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $signal) use ($unpause, $message): void {
                $unpause();
                fwrite(STDERR, PHP_EOL.$message.PHP_EOL);
                exit(128 + $signal);
            });
        }

        return $previous;
    }

    /**
     * @param  array<int, mixed>  $previous
     */
    private function restoreSignals(array $previous): void
    {
        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
    }

    /**
     * Bring the main checkout's vendor and node_modules in line with its lock
     * files, so the boom never clones stale packages. Only ignored files change:
     * neither command writes a lock file that exists. A main checkout that cannot
     * be updated does not stop the boom, which then installs its own packages.
     *
     * @return bool whether the main checkout's packages now match its lock files
     */
    private function updateMainPackages(Project $project, string $composeProject): bool
    {
        if ($this->docker->runningContainers($composeProject, $project->appService()) === []) {
            $this->warn('The main checkout is not running, so its packages were not updated. The boom installs its own instead.');

            return false;
        }

        $user = $project->env()->get('APP_USER') ?: 'sail';

        try {
            // Without a lock file, composer install would write one.
            if (is_file("{$project->path}/composer.lock")) {
                $this->step('Running composer install in the main checkout');
                $this->composerInstall($project->path, $user, $project->appService());
            }
            if (self::nodeModulesOutdated($project->path)) {
                $this->step('node_modules is older than package-lock.json: running npm ci in the main checkout');
                $this->npmCi($project->path, $user, $project->appService());
            }
        } catch (BoomException $e) {
            $this->warn("Could not update the main checkout's packages. The boom installs its own instead. {$e->getMessage()}");

            return false;
        }

        return true;
    }

    /**
     * npm writes node_modules/.package-lock.json at the end of every install.
     * npm ci deletes node_modules first, which breaks a running dev server, so it
     * only runs in the main checkout when that file is missing or older than the lock.
     */
    private static function nodeModulesOutdated(string $dir): bool
    {
        $lock = "{$dir}/package-lock.json";
        $installed = "{$dir}/node_modules/.package-lock.json";

        return is_file($lock) && (! is_file($installed) || filemtime($installed) < filemtime($lock));
    }

    /** The boom has the main checkout's packages: install only what may differ from its own lock files. */
    private function installDependencies(Project $project, Boom $boom, bool $mainIsCurrent): void
    {
        $user = $boom->env()->get('APP_USER') ?: 'sail';

        foreach (['composer.lock' => $this->composerInstall(...), 'package-lock.json' => $this->npmCi(...)] as $lock => $install) {
            if (is_file("{$boom->path()}/{$lock}") && (! $mainIsCurrent || self::differs("{$project->path}/{$lock}", "{$boom->path()}/{$lock}"))) {
                $this->step("Installing the packages of {$lock} in the boom");
                $install($boom->path(), $user, $project->appService());
            }
        }
    }

    private function composerInstall(string $dir, string $user, string $service): void
    {
        $authFile = ($_SERVER['HOME'] ?? getenv('HOME')).'/.composer/auth.json';
        $auth = is_file($authFile) ? ['COMPOSER_AUTH' => (string) file_get_contents($authFile)] : [];

        $this->docker->sail(
            $dir,
            ['exec', '-T', '-u', $user, ...($auth ? ['-e', 'COMPOSER_AUTH'] : []), $service, 'composer', 'install', '--no-interaction'],
            $auth,
        );
    }

    private function npmCi(string $dir, string $user, string $service): void
    {
        $this->docker->sail($dir, ['exec', '-T', '-u', $user, $service, 'npm', 'ci']);
    }

    /**
     * Migrate the boom's copy of the database, never the main checkout's. The boom
     * has the main checkout's .env, so this only runs when the database is
     * the boom's own: SQLite, or a host that is one of its Compose services.
     */
    private function migrate(Project $project, Boom $boom): void
    {
        $env = $boom->env();
        $urls = array_filter([$env->get('DB_URL'), $env->get('DATABASE_URL')]);
        $services = array_keys($this->docker->config($boom->path())['services']);

        // A URL takes precedence over DB_HOST in Laravel's database config.
        $hosts = $urls === []
            ? [$env->get('DB_HOST')]
            : array_map(fn (string $url) => parse_url($url, PHP_URL_HOST), array_values($urls));
        $sqlite = $urls === [] && $env->get('DB_CONNECTION') === 'sqlite';

        foreach ($sqlite ? [] : $hosts as $host) {
            if (! in_array($host, $services, true)) {
                $this->warn('Migrations were not run: the database host in .env is not one of the services this boom runs, so it may be shared. Run `./vendor/bin/sail artisan migrate` in the boom if that is safe.');

                return;
            }
        }

        try {
            if (! $sqlite) {
                // A copied database first recovers from having been paused mid-write.
                $this->step('Waiting for the database');
                $this->docker->sail($boom->path(), ['up', '-d', '--wait', ...array_unique($hosts)]);
            }

            $this->step('Running migrations in the boom');
            // No --force: an app whose environment is production must not migrate unasked.
            $this->docker->sail($boom->path(), ['exec', '-T', '-u', $env->get('APP_USER') ?: 'sail', $project->appService(), 'php', 'artisan', 'migrate', '--no-interaction']);
        } catch (BoomException $e) {
            $this->warn("Migrations failed, so the boom's database may not match its code. Run `./vendor/bin/sail artisan migrate` in {$boom->path()}. {$e->getMessage()}");
        }
    }

    /**
     * The version Composer installed aprivette/boom (and so its service provider)
     * at in $dir, e.g. "1.0.0" or "dev-main"; null when it is not installed.
     */
    private static function packageVersion(string $dir): ?string
    {
        $file = "{$dir}/vendor/composer/installed.json";
        $installed = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        foreach ($installed['packages'] ?? [] as $package) {
            if (($package['name'] ?? null) === 'aprivette/boom') {
                return (string) ($package['version'] ?? '');
            }
        }

        return null;
    }

    /** True when the boom has the file and its content differs from the main checkout's. */
    private static function differs(string $main, string $boom): bool
    {
        return is_file($boom) && (! is_file($main) || md5_file($main) !== md5_file($boom));
    }

    private function step(string $message): void
    {
        ($this->progress)($message);
    }

    private function warn(string $message): void
    {
        $this->warnings[] = $message;
        ($this->progress)("Warning: {$message}");
    }
}
