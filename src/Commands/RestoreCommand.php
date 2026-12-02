<?php

namespace Phpawcom\LaravelClone\Commands;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Phpawcom\LaravelClone\Contracts\Sanitizer;
use Phpawcom\LaravelClone\Database\DumperFactory;
use Phpawcom\LaravelClone\Exceptions\CloneException;
use Phpawcom\LaravelClone\Support\Archive;
use Phpawcom\LaravelClone\Support\StorageArchiver;
use Throwable;

class RestoreCommand extends CloneCommand
{
    protected $signature = 'clone:restore
        {archive? : Archive path or file name in the archive folder (default: latest)}
        {--storage : Also restore storage files (archive must include them)}
        {--merge-storage : Keep local files that are not in the archive instead of deleting them}
        {--connection= : Database connection to restore into}
        {--migrate : Run migrations after restoring}
        {--sanitize : Run the configured sanitizers}
        {--no-sanitize : Do not run sanitizers even if enabled in config}
        {--no-safety-backup : Skip the backup of the current state}
        {--skip-after : Skip the post-restore Artisan commands}
        {--down : Put the app in maintenance mode while restoring}
        {--force : Do not ask for confirmation}';

    protected $description = 'Restore the database (and optionally storage) from a clone archive';

    public function handle(): int
    {
        $archive = $this->resolveArchive($this->argument('archive'));

        if ($archive === null) {
            $this->components->error($this->argument('archive')
                ? "Archive not found: {$this->argument('archive')}"
                : 'No archives found in '.$this->clonesPath());

            return self::FAILURE;
        }

        try {
            $manifest = Archive::readManifest($archive);
            $connection = $this->connectionName();
            $dumper = DumperFactory::make($connection, $this->timeout());
            $withStorage = (bool) $this->option('storage');

            $this->summary($archive, $manifest, $connection);
            $this->preflight($manifest, $dumper->family(), $withStorage);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $this->confirmed($connection, $dumper->databaseName(), $withStorage)) {
            $this->components->warn('Restore cancelled.');

            return self::FAILURE;
        }

        $work = $this->makeWorkDir();
        $wentDown = false;

        try {
            $this->components->task('Unpacking archive', fn () => Archive::extract($archive, $work, $this->timeout()));

            if ($this->option('down') && ! app()->isDownForMaintenance()) {
                Artisan::call('down', ['--retry' => 60]);
                $wentDown = true;
            }

            if (! $this->option('no-safety-backup') && config('clone.restore.safety_backup', true)) {
                $this->components->info('Safety backup of the current state');

                $code = $this->call('clone:backup', array_filter([
                    '--name' => 'pre-restore',
                    '--connection' => $connection,
                    '--storage' => $withStorage,
                ]));

                if ($code !== self::SUCCESS) {
                    throw new CloneException('Safety backup failed — nothing was changed. Use --no-safety-backup to skip it.');
                }
            }

            $dbFile = $work.'/'.$manifest['database']['file'];

            $this->components->task('Wiping database ['.$connection.']', fn () => $dumper->wipe());
            $this->components->task('Importing database', fn () => $dumper->restore($dbFile));

            if ($withStorage) {
                $excludes = StorageArchiver::excludes([$archive]);
                $label = $this->option('merge-storage') ? 'Merging storage' : 'Replacing storage';

                $this->components->task($label.' ('.implode(', ', $manifest['storage']['paths']).')', fn () => StorageArchiver::restore(
                    $work.'/storage.tar.gz',
                    $manifest['storage']['paths'],
                    $excludes,
                    (bool) $this->option('merge-storage'),
                    $this->timeout(),
                ));
            }

            if ($this->option('migrate')) {
                $this->call('migrate', ['--database' => $connection, '--force' => true]);
            }

            $this->runSanitizers($connection);

            if (! $this->option('skip-after')) {
                $this->runAfterCommands();
            }
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());
            $this->line('  The safety backup (if taken) is in '.$this->clonesPath().' — restore it with clone:restore.');

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);

            if ($wentDown) {
                Artisan::call('up');
            }
        }

        $this->components->info('Restore complete.');

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $manifest */
    private function summary(string $archive, array $manifest, string $connection): void
    {
        $this->newLine();
        $this->components->twoColumnDetail('<fg=gray>Archive</>', basename($archive).' ('.$this->humanSize((int) filesize($archive)).')');
        $this->components->twoColumnDetail('<fg=gray>Created</>', (string) $manifest['created_at']);
        $this->components->twoColumnDetail('<fg=gray>Source</>', sprintf(
            '%s [%s] on %s',
            $manifest['app']['name'] ?? '?',
            $manifest['app']['env'] ?? '?',
            $manifest['app']['host'] ?? '?',
        ));
        $this->components->twoColumnDetail('<fg=gray>Source database</>', sprintf(
            '%s (%s)',
            $manifest['database']['name'] ?? '?',
            $manifest['database']['driver'] ?? '?',
        ));
        $this->components->twoColumnDetail('<fg=gray>Storage in archive</>', ($manifest['storage']['included'] ?? false)
            ? implode(', ', $manifest['storage']['paths'])
            : 'no');
        $this->components->twoColumnDetail('<fg=gray>Target</>', sprintf(
            '[%s] connection on this %s app',
            $connection,
            app()->environment(),
        ));
        $this->newLine();
    }

    /** @param  array<string, mixed>  $manifest */
    private function preflight(array $manifest, string $family, bool $withStorage): void
    {
        $sourceFamily = $manifest['database']['family'] ?? null;

        if ($sourceFamily !== $family) {
            throw new CloneException("The archive holds a {$sourceFamily} database but the target connection is {$family}.");
        }

        if ($withStorage && ! ($manifest['storage']['included'] ?? false)) {
            throw new CloneException('--storage was given but this archive has no storage. Re-create it with clone:backup --storage.');
        }

        if (($manifest['app']['key_fingerprint'] ?? null) !== $this->fingerprint(config('app.key'))) {
            $this->components->warn(
                'APP_KEY differs from the source app. Encrypted columns (encrypted casts, Crypt::) '.
                'and encrypted cookies from the source will not decrypt here. Copy the source APP_KEY if you need them.'
            );
        }
    }

    private function confirmed(string $connection, string $database, bool $withStorage): bool
    {
        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->components->error('Refusing to restore without confirmation. Use --force in non-interactive runs.');

            return false;
        }

        if (app()->isProduction()) {
            $this->components->alert('This is a PRODUCTION environment.');
        }

        $what = "database [{$database}] on connection [{$connection}]".($withStorage ? ' and storage files' : '');

        return $this->confirm("This will REPLACE the {$what}. Continue?", false);
    }

    private function runSanitizers(string $connection): void
    {
        $enabled = $this->option('sanitize')
            ? true
            : ($this->option('no-sanitize') ? false : (bool) config('clone.sanitize.enabled', false));

        if (! $enabled) {
            return;
        }

        foreach ((array) config('clone.sanitize.sanitizers', []) as $class) {
            $sanitizer = app($class);

            if (! $sanitizer instanceof Sanitizer) {
                throw new CloneException("{$class} must implement ".Sanitizer::class);
            }

            $this->components->task('Sanitizing: '.class_basename($class), fn () => $sanitizer->sanitize($connection, $this));
        }
    }

    private function runAfterCommands(): void
    {
        foreach ((array) config('clone.restore.after', []) as $command) {
            try {
                $this->components->task($command, fn () => Artisan::call($command) === 0);
            } catch (Throwable $e) {
                $this->components->warn("{$command} failed: {$e->getMessage()}");
            }
        }
    }
}
