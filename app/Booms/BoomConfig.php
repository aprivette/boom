<?php

namespace Boom\Booms;

use Boom\Support\BoomException;
use JsonException;

/**
 * A project's committed boom.json: what a boom of it must not start or copy.
 *
 *     {
 *         "skip_services": ["scheduler", "horizon"],
 *         "empty_volumes": ["sail-valkey"]
 *     }
 */
class BoomConfig
{
    public const FILE = 'boom.json';

    /**
     * @param  list<string>  $skipServices  compose services a boom never starts
     * @param  list<string>  $emptyVolumes  compose volume keys that start empty instead of being copied
     */
    public function __construct(
        public readonly array $skipServices = [],
        public readonly array $emptyVolumes = [],
    ) {}

    /** Read boom.json from $dir. A project without one skips nothing. */
    public static function load(string $dir): self
    {
        $file = $dir.'/'.self::FILE;
        if (! is_file($file)) {
            return new self;
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BoomException(self::FILE." is not valid JSON: {$e->getMessage()}.");
        }

        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new BoomException(self::FILE.' must be a JSON object.');
        }

        $lists = ['skip_services' => [], 'empty_volumes' => []];
        foreach ($data as $key => $value) {
            if (! array_key_exists($key, $lists)) {
                throw new BoomException(self::FILE." has an unknown key \"{$key}\". Known keys: ".implode(', ', array_keys($lists)).'.');
            }
            if (! is_array($value) || ! array_is_list($value) || array_filter($value, 'is_string') !== $value) {
                throw new BoomException("{$key} in ".self::FILE.' must be a list of names.');
            }
            $lists[$key] = $value;
        }

        return new self($lists['skip_services'], $lists['empty_volumes']);
    }

    /**
     * Refuse names the project does not have: a typo here would silently start
     * the service, or copy the volume, that the project meant to keep out.
     *
     * @param  array<string, array<string, mixed>>  $services  the project's resolved compose services
     * @param  list<string>  $volumes  its compose volume keys
     */
    public function assertFits(array $services, array $volumes, string $appService): void
    {
        foreach ($this->skipServices as $service) {
            if (! isset($services[$service])) {
                throw new BoomException("skip_services names \"{$service}\", which is not a service of this project (".implode(', ', array_keys($services)).').');
            }
            if ($service === $appService) {
                throw new BoomException("skip_services names the app service \"{$service}\". A boom cannot run without it.");
            }
        }

        foreach (array_diff_key($services, array_flip($this->skipServices)) as $name => $service) {
            foreach (array_intersect(array_keys($service['depends_on'] ?? []), $this->skipServices) as $dependency) {
                throw new BoomException("Service \"{$name}\" depends on \"{$dependency}\", which ".self::FILE." says not to start. Add \"{$name}\" to skip_services too, or start \"{$dependency}\".");
            }
        }

        foreach ($this->emptyVolumes as $volume) {
            if (! in_array($volume, $volumes, true)) {
                throw new BoomException("empty_volumes names \"{$volume}\", which is not a volume of this project (".implode(', ', $volumes).').');
            }
        }
    }
}
