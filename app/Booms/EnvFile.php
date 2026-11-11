<?php

namespace Boom\Booms;

use Boom\Support\BoomException;

/**
 * Minimal reader/writer for KEY=value lines in a .env file. Untouched lines keep
 * their exact formatting.
 */
class EnvFile
{
    public function __construct(public readonly string $path) {}

    public function has(string $key): bool
    {
        return $this->lineIndex($this->lines(), $key) !== null;
    }

    public function get(string $key): ?string
    {
        $lines = $this->lines();
        $index = $this->lineIndex($lines, $key);

        if ($index === null) {
            return null;
        }

        $value = trim(substr($lines[$index], strpos($lines[$index], '=') + 1));

        return trim($value, '"\'');
    }

    /** Replace the key's line, or append it when the key is absent. */
    public function set(string $key, string $value): void
    {
        $lines = $this->lines();
        $line = "{$key}=".self::quote($value);
        $index = $this->lineIndex($lines, $key);

        if ($index === null) {
            if ($lines !== [] && end($lines) === '') {
                array_pop($lines);
            }
            $lines[] = $line;
            $lines[] = '';
        } else {
            $lines[$index] = $line;
        }

        $this->write(implode("\n", $lines));
    }

    /**
     * Write via a temp file and rename() over the path. A cloned .env can be a
     * symlink into the main checkout; rename replaces the link itself instead of
     * writing through it.
     */
    private function write(string $contents): void
    {
        $temp = tempnam(dirname($this->path), '.env.boom');
        file_put_contents($temp, $contents);
        chmod($temp, is_file($this->path) ? fileperms($this->path) & 0777 : 0644);

        if (! rename($temp, $this->path)) {
            @unlink($temp);

            throw new BoomException("Could not write {$this->path}.");
        }
    }

    /**
     * Single-quote a value that is not plain. Single quotes are literal for every
     * reader of .env: Sail's `source ./.env`, Laravel's phpdotenv and Compose.
     */
    private static function quote(string $value): string
    {
        if (preg_match('#^[A-Za-z0-9_.,:/@+=-]*\z#', $value)) {
            return $value;
        }

        if (str_contains($value, "'")) {
            throw new BoomException("Cannot write \"{$value}\" to .env safely: it contains a single quote.");
        }

        return "'{$value}'";
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        return is_file($this->path) ? explode("\n", (string) file_get_contents($this->path)) : [];
    }

    /**
     * @param  list<string>  $lines
     */
    private function lineIndex(array $lines, string $key): ?int
    {
        foreach ($lines as $index => $line) {
            if (str_starts_with(ltrim($line), "{$key}=")) {
                return $index;
            }
        }

        return null;
    }
}
