<?php

namespace Tests\Support;

use Boom\Support\BoomException;
use Boom\Support\Shell;
use Closure;

/**
 * Runs git and cp for real, and answers docker and vendor/bin/sail from an
 * in-memory model so create and destroy can be tested without a daemon.
 */
class FakeShell extends Shell
{
    /** @var array<string, array{labels: array<string, string>, state: string}> container name => details */
    public array $containers = [];

    /** @var array<string, array<string, string>> volume name => labels */
    public array $volumes = [];

    /** @var array<string, array<string, string>> network name => labels */
    public array $networks = [];

    /** @var list<list<string>> every docker and sail command, in order */
    public array $log = [];

    /** @var list<string> commands run with their output shown live */
    public array $live = [];

    /** @var list<string> commands run without an idle timeout */
    public array $unbounded = [];

    /** @var list<list<string>> every cp command, in order */
    public array $cp = [];

    /** @var list<array{from: string, to: string, states: array<string, string>}> volume copies with all container states at that moment */
    public array $copies = [];

    /** @var list<string> */
    public array $services = ['laravel.test', 'pgsql'];

    /** @var list<string> */
    public array $volumeKeys = ['sail-pgsql'];

    /** @var list<string> volumes that only a boom worktree's compose file defines */
    public array $boomOnlyVolumeKeys = [];

    /** @var list<string> */
    public array $networkKeys = ['sail'];

    /** @var array<string, string> compose volume key => the only service that mounts it */
    public array $volumeOwners = [];

    /** @var array<string, list<string>> service => services it depends on */
    public array $dependsOn = [];

    /** @var array<string, string> compose key => hardcoded `name:` */
    public array $hardcodedVolumes = [];

    /** @var array<string, string> compose key => name of an `external: true` volume */
    public array $externalVolumes = [];

    /**
     * Checked before every command, git and cp included. Return true to fail
     * with a BoomException, or a Throwable to throw that instead.
     *
     * @var (Closure(list<string>): (bool|\Throwable))|null
     */
    public ?Closure $failWhen = null;

    public function run(array $command, ?string $cwd = null, array $env = [], bool $live = false, ?int $idleTimeout = self::IDLE_TIMEOUT): string
    {
        if ($live) {
            $this->live[] = implode(' ', $command);
        }
        if ($idleTimeout === null) {
            $this->unbounded[] = implode(' ', $command);
        }

        $failure = $this->failWhen === null ? false : ($this->failWhen)($command);
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
        if ($failure === true) {
            throw new BoomException('Fake failure: '.implode(' ', $command));
        }

        if (! $this->isDocker($command)) {
            if ($command[0] === 'cp') {
                $this->cp[] = $command;
            }

            return parent::run($command, $cwd, $env, $live, $idleTimeout);
        }

        $this->log[] = $command;

        return $command[0] === 'docker'
            ? $this->docker(array_slice($command, 1))
            : $this->sail(array_slice($command, 1), (string) $cwd);
    }

    public function succeeds(array $command, ?string $cwd = null): bool
    {
        if (! $this->isDocker($command)) {
            return parent::succeeds($command, $cwd);
        }

        try {
            $this->run($command, $cwd);

            return true;
        } catch (BoomException) {
            return false;
        }
    }

    /** Running containers, volumes and network of a Compose project, as `sail up` would leave them. */
    public function seed(string $composeProject, array $labels = [], string $state = 'running'): void
    {
        $labels = ['com.docker.compose.project' => $composeProject, ...$labels];

        foreach ($this->services as $service) {
            $this->containers["{$composeProject}-{$service}-1"] = ['labels' => [...$labels, 'com.docker.compose.service' => $service], 'state' => $state];
        }
        foreach ($this->volumeKeys as $key) {
            $this->volumes[$this->hardcodedVolumes[$key] ?? "{$composeProject}_{$key}"] = $labels;
        }
        foreach ($this->networkKeys as $key) {
            $this->networks["{$composeProject}_{$key}"] = $labels;
        }
    }

    /**
     * @return list<string>
     */
    public function commandsContaining(string $needle): array
    {
        return array_values(array_filter(
            array_map(fn (array $command) => implode(' ', $command), $this->log),
            fn (string $command) => str_contains($command, $needle),
        ));
    }

    /**
     * @param  list<string>  $command
     */
    private function isDocker(array $command): bool
    {
        return $command[0] === 'docker' || str_ends_with($command[0], '/vendor/bin/sail');
    }

    /**
     * @param  list<string>  $args
     */
    private function sail(array $args, string $cwd): string
    {
        $projectName = null;
        $explicitFiles = false;
        while (in_array($args[0] ?? null, ['-p', '-f'], true)) {
            if ($args[0] === '-p') {
                $projectName = $args[1];
            } else {
                $explicitFiles = true;
            }
            $args = array_slice($args, 2);
        }

        // Like compose: a service whose profile is not active does not exist,
        // and neither does a volume that only such a service mounts.
        $skipped = $explicitFiles ? [] : $this->skippedServices($cwd);
        $services = array_values(array_diff($this->services, $skipped));

        $name = $projectName ?? $this->env($cwd, 'COMPOSE_PROJECT_NAME') ?? strtolower(basename($cwd));
        $isBoom = str_contains($cwd, '.booms/');
        $volumeKeys = array_values(array_filter(
            [...$this->volumeKeys, ...($isBoom ? $this->boomOnlyVolumeKeys : [])],
            fn (string $key) => ! in_array($this->volumeOwners[$key] ?? null, $skipped, true),
        ));

        foreach ($services as $service) {
            foreach (array_intersect($this->dependsOn[$service] ?? [], $skipped) as $missing) {
                throw new BoomException("service \"{$service}\" depends on undefined service \"{$missing}\": invalid compose project");
            }
        }

        switch ($args[0]) {
            case 'config':
                return json_encode([
                    'name' => $name,
                    'services' => array_combine($services, array_map(
                        fn (string $service) => ['image' => 'x', 'depends_on' => array_fill_keys($this->dependsOn[$service] ?? [], ['condition' => 'service_started'])],
                        $services,
                    )),
                    'volumes' => [
                        ...array_combine($volumeKeys, array_map(
                            fn ($key) => ['name' => $this->hardcodedVolumes[$key] ?? "{$name}_{$key}"],
                            $volumeKeys,
                        )),
                        ...array_map(fn ($volume) => ['name' => $volume, 'external' => true], $this->externalVolumes),
                    ],
                    'networks' => array_combine($this->networkKeys, array_map(fn ($key) => ['name' => "{$name}_{$key}"], $this->networkKeys)),
                ]);

            case 'create':
                $labels = ['com.docker.compose.project' => $name, ...$this->boomLabels($cwd)];
                foreach ($services as $service) {
                    $this->containers["{$name}-{$service}-1"] = ['labels' => [...$labels, 'com.docker.compose.service' => $service], 'state' => 'created'];
                }
                foreach ($volumeKeys as $key) {
                    $this->volumes[$this->hardcodedVolumes[$key] ?? "{$name}_{$key}"] = $labels;
                }
                foreach ($this->networkKeys as $key) {
                    $this->networks["{$name}_{$key}"] = $labels;
                }

                return '';

            case 'up':
                foreach ($this->containers as $id => $container) {
                    if (($container['labels']['com.docker.compose.project'] ?? null) === $name) {
                        $this->containers[$id]['state'] = 'running';
                    }
                }

                return '';

            default:
                return '';
        }
    }

    /**
     * @param  list<string>  $args
     */
    private function docker(array $args): string
    {
        $positional = $this->positional($args);

        return match ($args[0]) {
            'ps' => $this->list($this->containers, $args, fn ($name, $container) => $this->format($args, $name, $container['labels'], $container['state'])),
            'volume' => match ($args[1]) {
                'ls' => $this->list($this->volumes, $args, fn ($name, $labels) => $this->format($args, $name, $labels, null)),
                'inspect' => isset($this->volumes[$positional[1]]) ? '[]' : throw new BoomException("No such volume: {$positional[1]}"),
                'rm' => $this->remove('volumes', array_slice($positional, 1)),
            },
            'network' => match ($args[1]) {
                'ls' => $this->list($this->networks, $args, fn ($name) => $name),
                'rm' => $this->remove('networks', array_slice($positional, 1)),
            },
            'pause' => $this->pause($positional),
            'unpause' => $this->setState($positional, 'running'),
            'inspect' => ($this->containers[end($args)]['state'] ?? null) === 'paused' ? 'true' : 'false',
            'rm' => $this->remove('containers', $positional),
            'run' => $this->copy($args),
        };
    }

    /**
     * Filters (`--filter label=k=v`, `--filter status=s`) and the implicit
     * "running only" of `docker ps` without -a.
     *
     * @param  array<string, mixed>  $items
     * @param  list<string>  $args
     */
    private function list(array $items, array $args, Closure $format): string
    {
        $all = $args[0] !== 'ps' || in_array('-a', $args, true) || in_array('-aq', $args, true);
        $lines = [];

        foreach ($items as $name => $item) {
            $labels = $item['labels'] ?? $item;
            $state = $item['state'] ?? null;

            if (! $all && ! in_array($state, ['running', 'paused'], true)) {
                continue;
            }

            foreach ($args as $i => $arg) {
                if ($arg !== '--filter') {
                    continue;
                }
                [$type, $value] = explode('=', $args[$i + 1], 2);
                if ($type === 'status' && $state !== $value) {
                    continue 2;
                }
                if ($type === 'label') {
                    [$key, $expected] = explode('=', $value, 2);
                    if (($labels[$key] ?? null) !== $expected) {
                        continue 2;
                    }
                }
            }

            $lines[] = $format($name, $item);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $labels
     */
    private function format(array $args, string $name, array $labels, ?string $state): string
    {
        $format = $args[array_search('--format', $args, true) + 1] ?? '';

        return match (true) {
            str_contains($format, 'dev.boom.name') && $state !== null => ($labels['dev.boom.name'] ?? '')."\t{$state}",
            str_contains($format, 'dev.boom.name') => $labels['dev.boom.name'] ?? '',
            default => $name,
        };
    }

    /**
     * @param  list<string>  $args
     */
    private function copy(array $args): string
    {
        $mounts = [];
        foreach ($args as $i => $arg) {
            if ($arg === '-v') {
                $mounts[] = explode(':', $args[$i + 1])[0];
            }
        }

        $this->copies[] = [
            'from' => $mounts[0],
            'to' => $mounts[1],
            'states' => array_map(fn ($container) => $container['state'], $this->containers),
        ];

        return '';
    }

    /**
     * Like docker: pausing a container that is already paused is an error.
     *
     * @param  list<string>  $ids
     */
    private function pause(array $ids): string
    {
        foreach ($ids as $id) {
            if ($this->containers[$id]['state'] === 'paused') {
                throw new BoomException("Error response from daemon: container {$id} is already paused");
            }
        }

        return $this->setState($ids, 'paused');
    }

    /**
     * @param  list<string>  $ids
     */
    private function setState(array $ids, string $state): string
    {
        foreach ($ids as $id) {
            $this->containers[$id]['state'] = $state;
        }

        return '';
    }

    /**
     * @param  list<string>  $names
     */
    private function remove(string $property, array $names): string
    {
        foreach ($names as $name) {
            unset($this->{$property}[$name]);
        }

        return '';
    }

    /**
     * Arguments that are neither flags nor flag values, after the subcommand.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    private function positional(array $args): array
    {
        $positional = [];
        for ($i = 1; $i < count($args); $i++) {
            if (in_array($args[$i], ['--filter', '--format'], true)) {
                $i++;
            } elseif (! str_starts_with($args[$i], '-')) {
                $positional[] = $args[$i];
            }
        }

        return $positional;
    }

    private function env(string $dir, string $key): ?string
    {
        $file = "{$dir}/.env";
        if (! is_file($file)) {
            return null;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (str_starts_with($line, "{$key}=")) {
                return substr($line, strlen($key) + 1);
            }
        }

        return null;
    }

    /**
     * Services the override named in $dir's COMPOSE_FILE puts in a profile.
     *
     * @return list<string>
     */
    private function skippedServices(string $dir): array
    {
        $files = explode(':', (string) $this->env($dir, 'COMPOSE_FILE'));
        $override = end($files);
        if (! str_ends_with((string) $override, '.compose.yaml') || ! is_file($override)) {
            return [];
        }

        preg_match_all('/^  "([^"]+)":\n    profiles: /m', (string) file_get_contents($override), $matches);

        return $matches[1];
    }

    /**
     * The dev.boom labels from the override named in the boom's COMPOSE_FILE.
     *
     * @return array<string, string>
     */
    private function boomLabels(string $dir): array
    {
        $files = explode(':', (string) $this->env($dir, 'COMPOSE_FILE'));
        $override = end($files);
        if (! is_file($override)) {
            return [];
        }

        $yaml = (string) file_get_contents($override);
        preg_match('/dev\.boom\.project: "([^"]+)"/', $yaml, $project);
        preg_match('/dev\.boom\.name: "([^"]+)"/', $yaml, $name);

        return ['dev.boom.project' => $project[1], 'dev.boom.name' => $name[1]];
    }
}
