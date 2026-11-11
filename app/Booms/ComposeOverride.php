<?php

namespace Boom\Booms;

/**
 * Renders the per-boom compose override: no published host ports, boom labels on
 * every service, volume and network, and the OrbStack domain on the app service.
 */
class ComposeOverride
{
    /**
     * @param  list<string>  $services
     * @param  list<string>  $volumes
     * @param  list<string>  $networks
     */
    public static function render(string $project, string $name, string $domain, string $appService, array $services, array $volumes, array $networks): string
    {
        $labels = [
            '      dev.boom.project: '.self::quote($project),
            '      dev.boom.name: '.self::quote($name),
        ];

        $yaml = ["# Compose override for boom {$project}/{$name}. Written by `boom create`, removed by `boom destroy`.", 'services:'];

        foreach ($services as $service) {
            $yaml[] = '  '.self::quote($service).':';
            $yaml[] = '    ports: !reset []';
            $yaml[] = '    labels:';
            array_push($yaml, ...$labels);

            if ($service === $appService) {
                $yaml[] = '      dev.orbstack.domains: '.self::quote($domain);
            }
        }

        foreach (['volumes' => $volumes, 'networks' => $networks] as $section => $keys) {
            if ($keys === []) {
                continue;
            }

            $yaml[] = "{$section}:";
            foreach ($keys as $key) {
                $yaml[] = '  '.self::quote($key).':';
                $yaml[] = '    labels:';
                array_push($yaml, ...$labels);
            }
        }

        return implode("\n", $yaml)."\n";
    }

    /** A JSON string is a valid double-quoted YAML scalar. */
    private static function quote(string $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
