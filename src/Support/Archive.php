<?php

namespace Phpawcom\LaravelClone\Support;

use Phpawcom\LaravelClone\Exceptions\CloneException;

/**
 * A clone archive is a plain (uncompressed) tar holding already-compressed parts:
 *
 *   manifest.json        always first, so it can be read without unpacking
 *   database.sql.gz      mysql / pgsql   (or database.sqlite.gz for sqlite)
 *   storage.tar.gz       only when --storage was used
 */
class Archive
{
    public const EXTENSION = '.clone.tar';

    public const MANIFEST_VERSION = 1;

    /** @param  array<int, string>  $members */
    public static function pack(string $workDir, array $members, string $output, ?float $timeout = null): void
    {
        $tar = Shell::find(['tar'], config('clone.binaries.tar'));
        $partial = $output.'.part';

        @unlink($partial);

        Shell::run([$tar, '-cf', $partial, '-C', $workDir, ...$members], ['COPYFILE_DISABLE' => '1'], $timeout);

        if (! @rename($partial, $output)) {
            @unlink($partial);

            throw new CloneException("Could not write archive to {$output}");
        }
    }

    public static function extract(string $archive, string $dir, ?float $timeout = null): void
    {
        $tar = Shell::find(['tar'], config('clone.binaries.tar'));

        Shell::run([$tar, '-xf', $archive, '-C', $dir, '--no-same-owner'], [], $timeout);
    }

    /** @return array<string, mixed> */
    public static function readManifest(string $archive): array
    {
        if (! is_file($archive)) {
            throw new CloneException("Archive not found: {$archive}");
        }

        $json = self::readFirstMember($archive);

        if ($json === null) {
            // Unusual tar flavour: fall back to the tar binary.
            $tar = Shell::find(['tar'], config('clone.binaries.tar'));
            $json = Shell::run([$tar, '-xOf', $archive, 'manifest.json'])->getOutput();
        }

        $manifest = json_decode($json, true);

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== 'laravel-clone') {
            throw new CloneException("{$archive} is not a laravel-clone archive.");
        }

        if (($manifest['version'] ?? 0) > self::MANIFEST_VERSION) {
            throw new CloneException('This archive was made by a newer version of laravel-clone. Update the package.');
        }

        return $manifest;
    }

    /** Read manifest.json straight from the first tar header — no extraction needed. */
    private static function readFirstMember(string $archive): ?string
    {
        $handle = fopen($archive, 'rb');

        if (! $handle) {
            return null;
        }

        try {
            $header = fread($handle, 512);

            if ($header === false || strlen($header) < 512) {
                return null;
            }

            $name = rtrim(substr($header, 0, 100), "\0");

            if ($name !== 'manifest.json' && $name !== './manifest.json') {
                return null;
            }

            $size = octdec(trim(substr($header, 124, 12), "\0 "));

            if ($size <= 0 || $size > 1024 * 1024) {
                return null;
            }

            $data = fread($handle, (int) $size);

            return $data === false ? null : $data;
        } finally {
            fclose($handle);
        }
    }
}
