<?php

namespace Phpawcom\LaravelClone\Support;

use Phpawcom\LaravelClone\Exceptions\CloneException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class Shell
{
    /**
     * Run a command (no shell) and throw when the exit code is not accepted.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $env
     * @param  array<int, int>  $okCodes
     */
    public static function run(
        array $command,
        array $env = [],
        ?float $timeout = null,
        ?callable $onOutput = null,
        array $okCodes = [0],
        ?string $cwd = null,
    ): Process {
        $process = new Process($command, $cwd, $env ?: null, null, $timeout);

        $process->run($onOutput
            ? function (string $type, string $buffer) use ($onOutput) {
                $onOutput($buffer, $type);
            }
            : null);

        if (! in_array($process->getExitCode(), $okCodes, true)) {
            $details = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new CloneException(sprintf(
                'Command failed (exit %s): %s%s',
                $process->getExitCode(),
                self::display($command),
                $details !== '' ? "\n".self::tail($details) : '',
            ));
        }

        return $process;
    }

    /**
     * Run a command attached to the user's terminal, so it can prompt (e.g. for an SSH password).
     *
     * @param  array<int, string>  $command
     */
    public static function interactive(array $command, ?float $timeout = null): void
    {
        if (! Process::isTtySupported()) {
            throw new CloneException('This needs an interactive terminal (TTY), e.g. for SSH password prompts.');
        }

        $process = new Process($command, null, null, null, $timeout);
        $process->setTty(true);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new CloneException(sprintf('Command failed (exit %s): %s', $process->getExitCode(), self::display($command)));
        }
    }

    /**
     * Run a bash pipeline with pipefail so a failure anywhere in the pipe fails the whole thing.
     *
     * @param  array<string, string>  $env
     */
    public static function pipeline(string $script, array $env = [], ?float $timeout = null): Process
    {
        return self::run(['bash', '-o', 'pipefail', '-c', $script], $env, $timeout);
    }

    /**
     * Turn an argument list into a safely quoted shell string.
     *
     * @param  array<int, string>  $parts
     */
    public static function join(array $parts): string
    {
        return implode(' ', array_map('escapeshellarg', $parts));
    }

    /**
     * Find the first available binary among candidates (configured path wins).
     *
     * @param  array<int, string>  $candidates
     */
    public static function find(array $candidates, ?string $configured = null): string
    {
        if ($configured) {
            return $configured;
        }

        $finder = new ExecutableFinder;

        foreach ($candidates as $name) {
            if ($path = $finder->find($name, null, ['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin'])) {
                return $path;
            }
        }

        throw new CloneException(sprintf(
            'Could not find %s on this server. Install it or set its path in config/clone.php (binaries).',
            implode(' / ', $candidates),
        ));
    }

    public static function isGnuTar(string $tar): bool
    {
        static $cache = [];

        if (! array_key_exists($tar, $cache)) {
            $process = new Process([$tar, '--version']);
            $process->run();
            $cache[$tar] = str_contains($process->getOutput(), 'GNU tar');
        }

        return $cache[$tar];
    }

    /** @param  array<int, string>  $command */
    private static function display(array $command): string
    {
        $line = implode(' ', $command);

        return strlen($line) > 300 ? substr($line, 0, 300).'…' : $line;
    }

    private static function tail(string $text, int $lines = 15): string
    {
        $all = preg_split('/\R/', $text) ?: [];

        return implode("\n", array_slice($all, -$lines));
    }
}
