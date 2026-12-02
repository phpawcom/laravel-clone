<?php

namespace Phpawcom\LaravelClone\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Phpawcom\LaravelClone\Support\Archive;
use Throwable;

abstract class CloneCommand extends Command
{
    protected function clonesPath(): string
    {
        $path = rtrim((string) (config('clone.path') ?: storage_path('app/clones')), '/');

        if (! is_dir($path)) {
            File::ensureDirectoryExists($path, 0750);
        }

        if (! file_exists($path.'/.gitignore')) {
            @file_put_contents($path.'/.gitignore', "*\n!.gitignore\n");
        }

        return $path;
    }

    protected function connectionName(): string
    {
        $option = $this->hasOption('connection') ? $this->option('connection') : null;

        return (string) ($option ?: config('clone.connection') ?: config('database.default'));
    }

    protected function timeout(): ?float
    {
        $timeout = config('clone.timeout', 3600);

        return $timeout ? (float) $timeout : null;
    }

    protected function makeWorkDir(): string
    {
        $dir = $this->clonesPath().'/.work-'.Str::lower(Str::random(10));
        File::ensureDirectoryExists($dir, 0700);

        return $dir;
    }

    /** @return array<int, string> newest first */
    protected function archives(): array
    {
        $files = glob($this->clonesPath().'/*'.Archive::EXTENSION) ?: [];

        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));

        return $files;
    }

    /** Accepts a full path, a path relative to the app root, or a file name inside the archive folder. */
    protected function resolveArchive(?string $archive): ?string
    {
        if ($archive === null || $archive === '') {
            return $this->archives()[0] ?? null;
        }

        foreach ([$archive, base_path($archive), $this->clonesPath().'/'.$archive, $this->clonesPath().'/'.$archive.Archive::EXTENSION] as $candidate) {
            if (is_file($candidate)) {
                return realpath($candidate) ?: $candidate;
            }
        }

        return null;
    }

    /**
     * A short description of an archive, read from its manifest.
     *
     * @return array{name: string, created: string, source: string, database: string, storage: bool, size: string, readable: bool}
     */
    protected function describeArchive(string $file): array
    {
        $details = [
            'name' => basename($file),
            'created' => '—',
            'source' => 'unreadable',
            'database' => '',
            'storage' => false,
            'size' => $this->humanSize((int) filesize($file)),
            'readable' => false,
        ];

        try {
            $m = Archive::readManifest($file);
        } catch (Throwable) {
            return $details;
        }

        return [
            ...$details,
            'created' => (string) ($m['created_at'] ?? ''),
            'source' => ($m['app']['env'] ?? '?').' @ '.($m['app']['host'] ?? '?'),
            'database' => ($m['database']['name'] ?? '?').' ('.($m['database']['driver'] ?? '?').')',
            'storage' => (bool) ($m['storage']['included'] ?? false),
            'readable' => true,
        ];
    }

    /**
     * Remotes from clone.remotes (config and .env), keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function configuredRemotes(): array
    {
        return array_map(fn ($remote) => (array) $remote, (array) config('clone.remotes', []));
    }

    /** The remote used when none is named: clone.default_remote, or the only configured remote. */
    protected function defaultRemoteName(): ?string
    {
        $remotes = $this->configuredRemotes();
        $default = config('clone.default_remote');

        if ($default) {
            return (string) $default;
        }

        return count($remotes) === 1 ? (string) array_key_first($remotes) : null;
    }

    /** @param  array<string, mixed>  $remote */
    protected function remoteTarget(array $remote): string
    {
        return (! empty($remote['user']) ? $remote['user'].'@' : '').($remote['host'] ?? '?');
    }

    protected function humanSize(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, $i === 0 ? 0 : 1).' '.$units[$i];
    }

    protected function fingerprint(?string $key): string
    {
        return substr(hash('sha256', (string) $key), 0, 16);
    }
}
