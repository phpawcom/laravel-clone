<?php

namespace Phpawcom\LaravelClone\Commands;

use Illuminate\Support\Str;
use Phpawcom\LaravelClone\Exceptions\CloneException;
use Phpawcom\LaravelClone\Support\Archive;
use Phpawcom\LaravelClone\Support\Shell;
use Throwable;

class PullCommand extends CloneCommand
{
    protected $signature = 'clone:pull
        {remote? : A remote name from clone.remotes, or [user@]host:/path/to/app (default: clone.default_remote)}
        {--storage : Include storage files}
        {--connection= : Local database connection to restore into}
        {--remote-connection= : Database connection to back up on the remote}
        {--port= : SSH port (overrides the configured one)}
        {--php= : PHP binary on the remote}
        {--identity= : SSH private key file}
        {--ssh-config= : SSH config file to use instead of ~/.ssh/config}
        {--migrate : Run migrations after restoring}
        {--sanitize : Run the configured sanitizers}
        {--no-sanitize : Do not run sanitizers even if enabled in config}
        {--no-safety-backup : Skip the backup of the local state}
        {--skip-after : Skip the post-restore Artisan commands}
        {--down : Put the app in maintenance mode while restoring}
        {--delete-archive : Delete the downloaded archive after restoring}
        {--force : Do not ask for confirmation}';

    protected $description = 'Back up a remote server over SSH, download the archive and restore it here';

    public function handle(): int
    {
        try {
            $remote = $this->remote();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $withStorage = (bool) $this->option('storage');
        $target = $this->destination($remote).':'.$remote['path'];

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Refusing to pull without confirmation. Use --force in non-interactive runs.');

                return self::FAILURE;
            }

            if (app()->isProduction()) {
                $this->components->alert('This is a PRODUCTION environment.');
            }

            $question = sprintf(
                'Pull from %s and REPLACE the local [%s] database%s?',
                $target,
                $this->connectionName(),
                $withStorage ? ' and storage files' : '',
            );

            if (! $this->confirm($question, false)) {
                $this->components->warn('Pull cancelled.');

                return self::FAILURE;
            }
        }

        $remoteFile = 'storage/app/clones/_pull_'.Str::lower(Str::random(12)).Archive::EXTENSION;
        $remoteAbsolute = rtrim($remote['path'], '/').'/'.$remoteFile;
        $local = $this->clonesPath().'/'.implode('_', [
            'pulled',
            Str::slug($remote['label']),
            now()->format('Ymd-His'),
        ]).Archive::EXTENSION;

        try {
            $this->components->info("Creating archive on {$target}");
            $this->remoteBackup($remote, $remoteFile, $withStorage);

            $this->components->task('Downloading archive', fn () => $this->download($remote, $remoteAbsolute, $local));
            $this->components->twoColumnDetail('Downloaded', basename($local).' ('.$this->humanSize((int) filesize($local)).')');
        } catch (Throwable $e) {
            @unlink($local);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $this->removeRemote($remote, $remoteAbsolute);
        }

        $code = $this->call('clone:restore', array_filter([
            'archive' => $local,
            '--storage' => $withStorage,
            '--connection' => $this->option('connection'),
            '--migrate' => $this->option('migrate'),
            '--sanitize' => $this->option('sanitize'),
            '--no-sanitize' => $this->option('no-sanitize'),
            '--no-safety-backup' => $this->option('no-safety-backup'),
            '--skip-after' => $this->option('skip-after'),
            '--down' => $this->option('down'),
            '--force' => true,
        ]));

        if ($this->option('delete-archive')) {
            @unlink($local);
        }

        return $code;
    }

    /** @return array<string, mixed> */
    private function remote(): array
    {
        $remotes = (array) config('clone.remotes', []);
        $name = (string) ($this->argument('remote') ?: $this->defaultRemote($remotes));

        if (isset($remotes[$name])) {
            $remote = (array) $remotes[$name] + ['label' => $name];
        } elseif (preg_match('/^(?:(?<user>[^@\s]+)@)?(?<host>[^@:\s]+):(?<path>\/.+)$/', $name, $m)) {
            $remote = ['user' => $m['user'] ?: null, 'host' => $m['host'], 'path' => $m['path'], 'label' => $m['host']];
        } else {
            $known = $remotes ? implode(', ', array_keys($remotes)) : 'none configured';

            throw new CloneException("Unknown remote [{$name}] ({$known}). Use a name from clone.remotes or [user@]host:/path/to/app.");
        }

        foreach (['host' => 'HOST', 'path' => 'PATH'] as $key => $suffix) {
            if (empty($remote[$key])) {
                $hint = isset($remote['env_prefix']) ? " Set {$remote['env_prefix']}{$suffix} in .env." : '';

                throw new CloneException("Remote [{$name}] is missing '{$key}'.{$hint}");
            }
        }

        $port = $this->option('port') ?: ($remote['port'] ?? null);

        return [
            'host' => $remote['host'],
            'user' => ($remote['user'] ?? null) ?: null,
            'path' => rtrim($remote['path'], '/'),
            'label' => $remote['label'],
            'port' => $port ? (int) $port : null,
            'php' => $this->option('php') ?: ($remote['php'] ?? null) ?: 'php',
            'identity_file' => $this->option('identity') ?: ($remote['identity_file'] ?? null) ?: null,
            'ssh_config' => $this->option('ssh-config') ?: ($remote['ssh_config'] ?? null) ?: null,
            'connection' => $this->option('remote-connection') ?: ($remote['connection'] ?? null),
            'ssh_options' => (array) ($remote['ssh_options'] ?? []),
            'transfer' => ($remote['transfer'] ?? null) ?: 'scp',
        ];
    }

    /** @param  array<string, mixed>  $remotes */
    private function defaultRemote(array $remotes): string
    {
        if ($default = config('clone.default_remote')) {
            return (string) $default;
        }

        if (count($remotes) === 1) {
            return (string) array_key_first($remotes);
        }

        throw new CloneException($remotes
            ? 'Several remotes are configured ('.implode(', ', array_keys($remotes)).'): name one, or set CLONE_REMOTE in .env.'
            : 'No remote given and none configured. Pass [user@]host:/path/to/app, or set CLONE_REMOTES in .env (see config/clone.php).');
    }

    /** @param  array<string, mixed>  $remote */
    private function remoteBackup(array $remote, string $remoteFile, bool $withStorage): void
    {
        $command = 'cd '.escapeshellarg($remote['path']).' && '.$remote['php'].' artisan clone:backup --no-interaction --no-ansi'
            .' --output='.escapeshellarg($remoteFile)
            .($withStorage ? ' --storage' : '')
            .($remote['connection'] ? ' --connection='.escapeshellarg($remote['connection']) : '');

        $pending = '';
        $print = function (string $line) {
            if (trim($line) !== '') {
                $this->line('  <fg=gray>remote ›</> '.trim($line));
            }
        };

        Shell::run(
            [...$this->ssh($remote), $command],
            [],
            $this->timeout(),
            function (string $buffer) use (&$pending, $print) {
                // Output arrives in arbitrary chunks: only print complete lines.
                $lines = preg_split('/\R/', $pending.$buffer) ?: [];
                $pending = (string) array_pop($lines);
                array_walk($lines, fn ($line) => $print($line));
            },
        );

        $print($pending);
    }

    /** @param  array<string, mixed>  $remote */
    private function download(array $remote, string $remoteAbsolute, string $local): void
    {
        $source = $this->destination($remote).':'.$remoteAbsolute;

        if ($remote['transfer'] === 'rsync') {
            $rsync = Shell::find(['rsync'], config('clone.binaries.rsync'));
            $sshCommand = Shell::join($this->ssh($remote, false));

            Shell::run([$rsync, '-a', '--partial', '-e', $sshCommand, $source, $local], [], $this->timeout());

            return;
        }

        $scp = Shell::find(['scp'], config('clone.binaries.scp'));
        $command = [$scp, '-q', ...$this->sshFlags($remote, '-P')];

        Shell::run([...$command, $source, $local], [], $this->timeout());
    }

    /** @param  array<string, mixed>  $remote */
    private function removeRemote(array $remote, string $remoteAbsolute): void
    {
        try {
            Shell::run([...$this->ssh($remote), 'rm -f '.escapeshellarg($remoteAbsolute)], [], 60);
        } catch (Throwable $e) {
            $this->components->warn("Could not delete the temporary archive on the remote ({$remoteAbsolute}): {$e->getMessage()}");
        }
    }

    /**
     * @param  array<string, mixed>  $remote
     * @return array<int, string>
     */
    private function ssh(array $remote, bool $withDestination = true): array
    {
        $command = [
            Shell::find(['ssh'], config('clone.binaries.ssh')),
            ...$this->sshFlags($remote, '-p'),
        ];

        return $withDestination ? [...$command, $this->destination($remote)] : $command;
    }

    /**
     * Options shared by ssh and scp. Anything left null falls back to ~/.ssh/config and ssh's defaults.
     *
     * @param  array<string, mixed>  $remote
     * @return array<int, string>
     */
    private function sshFlags(array $remote, string $portFlag): array
    {
        $flags = ['-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20'];

        if ($remote['ssh_config']) {
            $flags = [...$flags, '-F', $this->expandHome($remote['ssh_config'])];
        }

        if ($remote['port']) {
            $flags = [...$flags, $portFlag, (string) $remote['port']];
        }

        if ($remote['identity_file']) {
            $flags = [...$flags, '-i', $this->expandHome($remote['identity_file'])];
        }

        return [...$flags, ...array_map('strval', $remote['ssh_options'])];
    }

    /** @param  array<string, mixed>  $remote */
    private function destination(array $remote): string
    {
        return ($remote['user'] ? $remote['user'].'@' : '').$remote['host'];
    }

    private function expandHome(string $path): string
    {
        if (str_starts_with($path, '~/') && ($home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null))) {
            return rtrim($home, '/').substr($path, 1);
        }

        return $path;
    }
}
