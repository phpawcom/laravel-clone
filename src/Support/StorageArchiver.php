<?php

namespace Phpawcom\LaravelClone\Support;

use Illuminate\Support\Facades\File;
use Phpawcom\LaravelClone\Exceptions\CloneException;

class StorageArchiver
{
    /**
     * Configured storage paths that exist, relative to the app root.
     *
     * @return array<int, string>
     */
    public static function paths(): array
    {
        $paths = [];

        foreach ((array) config('clone.storage.paths', []) as $path) {
            $relative = self::relative($path);

            if ($relative !== null && file_exists(base_path($relative))) {
                $paths[] = $relative;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Excluded paths relative to the app root (configured ones + the archive folder).
     *
     * @param  array<int, string>  $extraAbsolute
     * @return array<int, string>
     */
    public static function excludes(array $extraAbsolute = []): array
    {
        $excludes = [];

        foreach ((array) config('clone.storage.exclude', []) as $path) {
            if (($relative = self::relative($path)) !== null) {
                $excludes[] = $relative;
            }
        }

        $absolute = [config('clone.path') ?: storage_path('app/clones'), ...$extraAbsolute];

        foreach ($absolute as $path) {
            if (($relative = self::relative($path)) !== null) {
                $excludes[] = $relative;
            }
        }

        return array_values(array_unique($excludes));
    }

    /**
     * @param  array<int, string>  $paths
     * @param  array<int, string>  $excludes
     */
    public static function pack(string $target, array $paths, array $excludes, ?float $timeout = null): void
    {
        if ($paths === []) {
            throw new CloneException('None of the configured storage paths exist (clone.storage.paths).');
        }

        $tar = Shell::find(['tar'], config('clone.binaries.tar'));
        $gnu = Shell::isGnuTar($tar);

        $command = [$tar, '-czf', $target, '-C', base_path()];

        foreach ($excludes as $exclude) {
            $command[] = '--exclude='.$exclude;
        }

        if ($gnu) {
            $command[] = '--warning=no-file-changed';
        }

        // GNU tar exits 1 when a file changed while being read (e.g. an upload in progress).
        // That is not fatal for a live-site backup.
        Shell::run([...$command, ...$paths], ['COPYFILE_DISABLE' => '1'], $timeout, null, $gnu ? [0, 1] : [0]);
    }

    /**
     * Replace the given paths with the archive's content (or merge when $merge = true).
     *
     * @param  array<int, string>  $paths
     * @param  array<int, string>  $excludes
     */
    public static function restore(string $archive, array $paths, array $excludes, bool $merge, ?float $timeout = null): void
    {
        foreach ($paths as $path) {
            if (self::relative($path) !== $path) {
                throw new CloneException("Refusing to restore unsafe storage path from archive: {$path}");
            }
        }

        if (! $merge) {
            $excludeAbs = array_map(fn ($e) => base_path($e), $excludes);

            foreach ($paths as $path) {
                $absolute = base_path($path);

                if (is_dir($absolute) && ! is_link($absolute)) {
                    self::clean($absolute, $excludeAbs);
                }
            }
        }

        $tar = Shell::find(['tar'], config('clone.binaries.tar'));

        Shell::run([$tar, '-xzf', $archive, '-C', base_path(), '--no-same-owner'], [], $timeout);
    }

    /**
     * Delete a directory's content while keeping excluded paths (and their parents).
     *
     * @param  array<int, string>  $excludeAbs
     */
    private static function clean(string $dir, array $excludeAbs): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.DIRECTORY_SEPARATOR.$entry;

            if (in_array($path, $excludeAbs, true)) {
                continue;
            }

            if (is_dir($path) && ! is_link($path)) {
                $holdsExcluded = false;

                foreach ($excludeAbs as $exclude) {
                    if (str_starts_with($exclude, $path.DIRECTORY_SEPARATOR)) {
                        $holdsExcluded = true;
                        break;
                    }
                }

                $holdsExcluded ? self::clean($path, $excludeAbs) : File::deleteDirectory($path);

                continue;
            }

            @unlink($path);
        }
    }

    /** Normalise to a clean path relative to the app root, or null if outside it. */
    public static function relative(string $path): ?string
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR);
        $path = rtrim(str_replace('\\', '/', $path), '/');

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path)) {
            $realBase = realpath($base) ?: $base;
            $realPath = realpath($path) ?: $path;

            foreach ([[$base, $path], [$realBase, $realPath]] as [$b, $p]) {
                if (str_starts_with($p, $b.'/')) {
                    return substr($p, strlen($b) + 1);
                }
            }

            return null;
        }

        $path = preg_replace('#^\./#', '', $path);

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                return null;
            }
        }

        return $path === '' ? null : $path;
    }
}
