<?php

use Boom\Support\BoomException;
use Boom\Support\Shell;

beforeEach(function () {
    $this->stderr = fopen('php://memory', 'w+');
    $this->shell = new Shell($this->stderr);
    $this->forwarded = function (): string {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    };
});

it('forwards everything a live command prints to stderr and still returns its stdout', function () {
    $output = $this->shell->run(['sh', '-c', 'echo pulled; echo progress >&2'], live: true);

    expect($output)->toBe('pulled')
        ->and(($this->forwarded)())->toContain('pulled')->toContain('progress');
});

it('keeps the output of other commands to itself', function () {
    expect($this->shell->run(['sh', '-c', 'echo data; echo noise >&2']))->toBe('data')
        ->and(($this->forwarded)())->toBe('');
});

it('stops a command that prints nothing for the idle timeout', function () {
    $started = microtime(true);

    expect(fn () => $this->shell->run(['sleep', '30'], idleTimeout: 1))
        ->toThrow(BoomException::class, 'Command printed nothing for 1 seconds and was stopped: sleep 30');

    expect(microtime(true) - $started)->toBeLessThan(10);
});

it('lets a command that keeps printing run past the idle timeout', function () {
    $command = ['sh', '-c', 'for i in 1 2 3 4; do echo tick; sleep 0.5; done'];

    expect($this->shell->run($command, idleTimeout: 1))->toBe("tick\ntick\ntick\ntick");
});
