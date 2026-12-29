<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use Boom\Support\Shell;

/**
 * Docker and Sail operations. Compose is always driven through the project's own
 * vendor/bin/sail so the environment (WWWUSER, WWWGROUP, .env) matches what a
 * developer gets by running Sail by hand.
 */
class Docker
{
    public const COPY_IMAGE = 'alpine:3.24';

    public function __construct(private readonly Shell $shell) {}

    /**
     * Run Sail in $dir. SAIL_SKIP_CHECKS stops Sail from running `compose down`
     * on a project whose app container has exited. With $live, its output is
     * shown as it arrives: these are the steps that pull, build and install.
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public function sail(string $dir, array $args, array $env = [], bool $live = true): string
    {
        return $this->shell->run(
            [$dir.'/vendor/bin/sail', ...$args],
            $dir,
            ['SAIL_SKIP_CHECKS' => '1', ...$env],
            live: $live,
        );
    }

    /**
     * The resolved Compose config of the project in $dir. With $files, only those
     * files are used instead of the COMPOSE_FILE from .env; with $projectName the
     * names are resolved as if the project were called that.
     *
     * @param  list<string>  $files
     * @return array{name: string, services: array<string, mixed>, volumes: array<string, string>, externalVolumes: array<string, string>, networks: list<string>}
     */
    public function config(string $dir, array $files = [], ?string $projectName = null): array
    {
        $args = $projectName === null ? [] : ['-p', $projectName];
        foreach ($files as $file) {
            array_push($args, '-f', $file);
        }

        $config = json_decode($this->sail($dir, [...$args, 'config', '--format', 'json'], live: false), true, flags: JSON_THROW_ON_ERROR);

        return [
            'name' => $config['name'],
            'services' => $config['services'] ?? [],
            // compose key (e.g. "sail-pgsql") => real Docker volume name
            'volumes' => array_map(fn (array $volume) => $volume['name'], self::owned($config['volumes'] ?? [])),
            // external volumes would be shared with whatever owns them, e.g. the main checkout
            'externalVolumes' => array_map(
                fn (array $volume) => $volume['name'],
                array_diff_key($config['volumes'] ?? [], self::owned($config['volumes'] ?? [])),
            ),
            'networks' => array_keys(self::owned($config['networks'] ?? [])),
        ];
    }

    /**
     * Volumes or networks the project creates itself, i.e. not external ones.
     *
     * @param  array<string, array<string, mixed>>  $resources
     * @return array<string, array<string, mixed>>
     */
    private static function owned(array $resources): array
    {
        return array_filter($resources, fn (array $resource) => ! ($resource['external'] ?? false));
    }

    /**
     * Names of all containers, in any state, of a Compose project.
     *
     * @return list<string>
     */
    public function containerNames(string $composeProject): array
    {
        return $this->ids(['docker', 'ps', '-a', '--filter', "label=com.docker.compose.project={$composeProject}", '--format', '{{.Names}}']);
    }

    /**
     * Container states of every boom of a project, keyed by boom name. Booms that
     * only have volumes left appear with no states.
     *
     * @return array<string, list<string>>
     */
    public function boomStates(string $project): array
    {
        $booms = [];
        $filter = "label=dev.boom.project={$project}";

        $containers = $this->shell->run(['docker', 'ps', '-a', '--filter', $filter, '--format', '{{.Label "dev.boom.name"}}	{{.State}}']);
        foreach (array_filter(explode("\n", $containers)) as $line) {
            [$name, $state] = explode("\t", $line);
            $booms[$name][] = $state;
        }

        $volumes = $this->shell->run(['docker', 'volume', 'ls', '--filter', $filter, '--format', '{{.Label "dev.boom.name"}}']);
        foreach (array_filter(explode("\n", $volumes)) as $name) {
            $booms[$name] ??= [];
        }

        return $booms;
    }

    /**
     * @param  list<string>  $states
     */
    public static function status(array $states): string
    {
        return match (true) {
            $states === [] => 'down',
            in_array('paused', $states, true) => 'paused',
            count(array_unique($states)) === 1 && $states[0] === 'running' => 'running',
            in_array('running', $states, true) => 'partial',
            default => 'stopped',
        };
    }

    /**
     * Running (not paused) containers of a Compose project, or of one of its services.
     *
     * @return list<string>
     */
    public function runningContainers(string $composeProject, ?string $service = null): array
    {
        return $this->ids([
            'docker', 'ps', '-q',
            '--filter', "label=com.docker.compose.project={$composeProject}",
            ...($service === null ? [] : ['--filter', "label=com.docker.compose.service={$service}"]),
            '--filter', 'status=running',
        ]);
    }

    /**
     * @param  list<string>  $ids
     */
    public function pause(array $ids): void
    {
        if ($ids !== []) {
            $this->shell->run(['docker', 'pause', ...$ids]);
        }
    }

    /**
     * Unpause whichever of $ids are still paused. Safe to call more than once.
     *
     * @param  list<string>  $ids
     */
    public function unpause(array $ids): void
    {
        $failures = [];

        foreach ($ids as $id) {
            try {
                if ($this->shell->run(['docker', 'inspect', '--format', '{{.State.Paused}}', $id]) === 'true') {
                    $this->shell->run(['docker', 'unpause', $id]);
                }
            } catch (BoomException $e) {
                $failures[] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            throw new BoomException("Could not unpause source containers. Run `docker unpause` on them by hand:\n".implode("\n", $failures));
        }
    }

    /**
     * Which of $ids are paused right now. Containers that no longer exist are
     * simply not among them.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function stillPaused(array $ids): array
    {
        return array_values(array_intersect($ids, $this->ids(['docker', 'ps', '-q', '--filter', 'status=paused'])));
    }

    public function volumeExists(string $volume): bool
    {
        return $this->shell->succeeds(['docker', 'volume', 'inspect', $volume]);
    }

    /** Raw-copy one volume into another (emptying the target first) with a throwaway container. */
    public function copyVolume(string $from, string $to): void
    {
        if ($from === $to) {
            throw new BoomException("Refusing to copy volume {$from} onto itself: that would empty it.");
        }

        // cp prints nothing however long it runs, and stopping a large copy halfway
        // would leave a broken boom: no idle timeout here.
        $this->shell->run([
            'docker', 'run', '--rm',
            '-v', "{$from}:/from:ro",
            '-v', "{$to}:/to",
            self::COPY_IMAGE,
            'sh', '-c', 'find /to -mindepth 1 -delete && cp -a /from/. /to/',
        ], idleTimeout: null);
    }

    /**
     * Remove the containers, volumes and networks labelled as this boom's. Nothing
     * without both dev.boom labels is touched, even if it shares the Compose project name.
     */
    public function removeBoom(string $project, string $name): void
    {
        $byBoom = ['--filter', "label=dev.boom.project={$project}", '--filter', "label=dev.boom.name={$name}"];

        $containers = $this->ids(['docker', 'ps', '-aq', ...$byBoom]);
        if ($containers !== []) {
            $this->shell->run(['docker', 'rm', '-f', '-v', ...$containers]);
        }

        $volumes = $this->ids(['docker', 'volume', 'ls', '-q', ...$byBoom]);
        if ($volumes !== []) {
            $this->shell->run(['docker', 'volume', 'rm', ...$volumes]);
        }

        $networks = $this->ids(['docker', 'network', 'ls', '-q', ...$byBoom]);
        if ($networks !== []) {
            $this->shell->run(['docker', 'network', 'rm', ...$networks]);
        }
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    private function ids(array $command): array
    {
        return array_values(array_filter(explode("\n", $this->shell->run($command))));
    }
}
