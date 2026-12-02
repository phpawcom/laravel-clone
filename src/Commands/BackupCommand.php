<?php

namespace Phpawcom\LaravelClone\Commands;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Phpawcom\LaravelClone\Database\DumperFactory;
use Phpawcom\LaravelClone\Exceptions\CloneException;
use Phpawcom\LaravelClone\Support\Archive;
use Phpawcom\LaravelClone\Support\StorageArchiver;
use Throwable;

class BackupCommand extends CloneCommand
{
    protected $signature = 'clone:backup
        {--storage : Include storage files (clone.storage.paths)}
        {--name= : Label added to the archive file name}
        {--output= : Write the archive to this exact path instead of the archive folder}
        {--connection= : Database connection (default: clone.connection or database.default)}
        {--exclude-data=* : Extra tables to back up without their rows}
        {--keep= : How many archives to keep in the archive folder (0 = all)}';

    protected $description = 'Back up the database (and optionally storage) into a single clone archive';

    public function handle(): int
    {
        try {
            $output = $this->backup();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Archive created: %s (%s)', $output, $this->humanSize((int) filesize($output))));

        if (! $this->option('output')) {
            $this->prune();
        }

        return self::SUCCESS;
    }

    private function backup(): string
    {
        $connection = $this->connectionName();
        $dumper = DumperFactory::make($connection, $this->timeout());
        $withStorage = (bool) $this->option('storage');
        $output = $this->outputPath();
        $work = $this->makeWorkDir();

        $excludeData = array_values(array_unique([
            ...(array) config('clone.exclude_table_data', []),
            ...(array) $this->option('exclude-data'),
        ]));

        $this->components->info(sprintf(
            'Backing up [%s] (%s)%s',
            $connection,
            $dumper->family(),
            $withStorage ? ' with storage' : ' — database only',
        ));

        try {
            $members = [];
            $sizes = [];

            $this->components->task('Dumping database', function () use ($dumper, $work, $excludeData, &$members, &$sizes) {
                $file = $dumper->dump($work, $excludeData);
                $members[] = $file;
                $sizes[$file] = filesize($work.'/'.$file);
            });

            $storagePaths = [];

            if ($withStorage) {
                $storagePaths = StorageArchiver::paths();
                $excludes = StorageArchiver::excludes([$output]);

                $this->components->task('Archiving storage ('.implode(', ', $storagePaths).')', function () use ($work, $storagePaths, $excludes, &$members, &$sizes) {
                    StorageArchiver::pack($work.'/storage.tar.gz', $storagePaths, $excludes, $this->timeout());
                    $members[] = 'storage.tar.gz';
                    $sizes['storage.tar.gz'] = filesize($work.'/storage.tar.gz');
                });
            }

            $manifest = [
                'format' => 'laravel-clone',
                'version' => Archive::MANIFEST_VERSION,
                'created_at' => now()->toIso8601String(),
                'app' => [
                    'name' => config('app.name'),
                    'env' => app()->environment(),
                    'url' => config('app.url'),
                    'host' => gethostname() ?: null,
                    'laravel' => app()->version(),
                    'key_fingerprint' => $this->fingerprint(config('app.key')),
                ],
                'database' => [
                    'connection' => $connection,
                    'driver' => $this->laravel['config']["database.connections.{$connection}.driver"],
                    'family' => $dumper->family(),
                    'name' => $dumper->databaseName(),
                    'file' => $members[0],
                    'excluded_table_data' => $excludeData,
                    'last_migration' => $this->lastMigration($connection),
                ],
                'storage' => [
                    'included' => $withStorage,
                    'paths' => $storagePaths,
                ],
                'sizes' => $sizes,
            ];

            File::put($work.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $this->components->task('Writing archive', fn () => Archive::pack($work, ['manifest.json', ...$members], $output, $this->timeout()));
        } finally {
            File::deleteDirectory($work);
        }

        return $output;
    }

    private function outputPath(): string
    {
        if ($output = $this->option('output')) {
            $output = str_starts_with($output, '/') ? $output : base_path($output);
            File::ensureDirectoryExists(dirname($output));

            return $output;
        }

        $name = implode('_', array_filter([
            Str::slug((string) config('app.name')) ?: 'app',
            Str::slug(app()->environment()),
            now()->format('Ymd-His'),
            $this->option('name') ? Str::slug($this->option('name')) : null,
        ]));

        $path = $this->clonesPath().'/'.$name.Archive::EXTENSION;

        if (file_exists($path)) {
            throw new CloneException("{$path} already exists.");
        }

        return $path;
    }

    private function lastMigration(string $connection): ?string
    {
        try {
            $table = config('database.migrations');
            $table = is_array($table) ? ($table['table'] ?? 'migrations') : ($table ?: 'migrations');

            return $this->laravel['db']->connection($connection)->table($table)->orderByDesc('id')->value('migration');
        } catch (Throwable) {
            return null;
        }
    }

    private function prune(): void
    {
        $keep = $this->option('keep') !== null ? (int) $this->option('keep') : (int) config('clone.keep', 10);

        if ($keep <= 0) {
            return;
        }

        foreach (array_slice($this->archives(), $keep) as $old) {
            @unlink($old);
            $this->components->twoColumnDetail('Pruned old archive', basename($old));
        }
    }
}
