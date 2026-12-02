# Laravel Clone

Back up, restore and clone a Laravel app's **database** — and optionally its **storage files** — between servers, with four Artisan commands.

> **Written by Claude.** This package, including all of its code and documentation, was written entirely by [Claude](https://www.anthropic.com/claude), Anthropic's AI model. Review it as you would any third-party code, and test backups and restores on a non-production copy before you rely on them.

```bash
php artisan clone:backup --storage            # archive DB + storage/app
php artisan clone:restore --storage           # restore the latest archive
php artisan clone:pull production --storage   # copy production into this server over SSH
php artisan clone:list                        # see what you have
```

- **MySQL / MariaDB, PostgreSQL and SQLite**
- **One file per backup**: `*.clone.tar` holds a manifest, the compressed dump and (optionally) the compressed storage
- **Safe by default**: asks for confirmation, takes a safety backup before overwriting, refuses to mix database drivers
- **Built for shared hosting / cPanel**: strips `DEFINER`s, avoids the `PROCESS` privilege error, keeps passwords off the command line
- **Big-table friendly**: keep the structure of log tables (Telescope, Pulse, …) but skip their rows
- **Sanitizers** to anonymise data when cloning production into staging

Requires PHP 8.2+, Laravel 11, 12 or 13, and `bash`, `tar` and `gzip` on the server (any Linux or macOS host). It also needs the client tools for your database: `mysqldump`/`mysql` (or `mariadb-dump`/`mariadb`), or `pg_dump`/`psql`. SQLite needs nothing extra.

## Installation

Install it in **every app you want to clone from or to**: `clone:pull` runs `clone:backup` on the remote server, so the package must be there too.

### 1. Add the GitHub repository

The package is installed straight from GitHub (it is not on Packagist yet). In your app's root folder:

```bash
composer config repositories.laravel-clone vcs https://github.com/phpawcom/laravel-clone
```

This adds the following to your `composer.json`:

```json
"repositories": {
    "laravel-clone": {
        "type": "vcs",
        "url": "https://github.com/phpawcom/laravel-clone"
    }
}
```

If the repository is private, Composer needs a GitHub token with read access to it. Create one at <https://github.com/settings/tokens> and register it once per machine (on a server, run this as the user that runs Composer):

```bash
composer config --global github-oauth.github.com <your-token>
```

### 2. Require the package

```bash
composer require phpawcom/laravel-clone:^1.0
```

Laravel discovers the service provider automatically; there is nothing to register.

### 3. Publish the config (optional)

```bash
php artisan vendor:publish --tag=clone-config
```

This creates `config/clone.php`, where you define remotes for `clone:pull`, tables whose rows to skip, storage paths, retention and sanitizers. The defaults work without it.

### 4. Check it works

```bash
php artisan list clone     # shows clone:backup, clone:restore, clone:pull, clone:list
php artisan clone:backup   # creates your first archive in storage/app/clones
```

### Updating

```bash
composer update phpawcom/laravel-clone
```

Releases are listed on the [GitHub releases page](https://github.com/phpawcom/laravel-clone/releases).

## Commands

### `clone:backup`

```bash
php artisan clone:backup                           # database only
php artisan clone:backup --storage                 # database + storage/app
php artisan clone:backup --name=before-upgrade     # label in the file name
php artisan clone:backup --exclude-data=audits     # keep the table, skip its rows
php artisan clone:backup --output=/backups/app.clone.tar
php artisan clone:backup --keep=5                  # retention for this run
```

Archives are written to `storage/app/clones` as `{app}_{env}_{Ymd-His}[_label].clone.tar`. The folder gets its own `.gitignore` and is never included in storage backups.

### `clone:restore`

```bash
php artisan clone:restore                          # latest archive
php artisan clone:restore myapp_production_20261202-101500.clone.tar --storage
php artisan clone:restore /path/to/file.clone.tar --migrate --down
```

| Option | |
|---|---|
| `--storage` | Also restore storage files (the archive must contain them) |
| `--merge-storage` | Keep local files that aren't in the archive (default: replace the folders) |
| `--migrate` | Run `migrate --force` afterwards (destination code is newer than the source) |
| `--down` | Maintenance mode while restoring |
| `--sanitize` / `--no-sanitize` | Override `clone.sanitize.enabled` |
| `--no-safety-backup` | Skip the backup of the current state |
| `--skip-after` | Skip `storage:link`, `optimize:clear`, `queue:restart` |
| `--connection=` | Restore into another connection |
| `--force` | No confirmation (required in non-interactive runs) |

What happens:

1. It shows the archive's source (app, env, host, database) and asks for confirmation.
2. It backs up the current state as `…_pre-restore.clone.tar`. If something goes wrong, `php artisan clone:restore` with no argument restores that backup.
3. It wipes the database (`db:wipe`, including views/types) and imports the dump.
4. It replaces (or merges) the storage paths stored in the archive.
5. It runs migrations, sanitizers and the post-restore commands.

### `clone:pull`

Creates a backup on a remote server over SSH, downloads it, removes the temporary file from the remote and restores it locally.

```php
// config/clone.php
'remotes' => [
    'production' => [
        'host' => 'server.example.com',
        'user' => 'cpuser',
        'port' => 22,
        'path' => '/home/cpuser/app',
        'php' => '/opt/cpanel/ea-php83/root/usr/bin/php',
        'identity_file' => '~/.ssh/id_ed25519',
        'transfer' => 'scp', // or 'rsync' (resumable; needs rsync on both ends)
    ],
],
```

```bash
php artisan clone:pull production --storage --sanitize
php artisan clone:pull cpuser@server.example.com:/home/cpuser/app --port=2222 --php=php8.3   # ad-hoc
```

It accepts the same restore options as `clone:restore`, plus `--remote-connection=` and `--delete-archive`. SSH runs with `BatchMode=yes`, so set up key-based auth first. Run `ssh cpuser@server.example.com` once by hand to accept the host key.

### `clone:list`

Lists archives with their creation date, source, database, whether storage is included, and size.

## Configuration highlights

```php
'exclude_table_data' => ['telescope_entries', 'pulse_entries', /* … */], // tables that don't exist are ignored
'storage' => [
    'paths' => ['storage/app'],                 // add e.g. 'public/uploads'
    'exclude' => ['storage/app/livewire-tmp'],
],
'keep' => 10,                                    // archives kept after each backup
'mysql' => [
    'strip_definers' => true,
    'dump_options' => [],                        // e.g. ['--column-statistics=0']
],
```

`storage/framework` and `storage/logs` are deliberately left out, because caches, sessions, compiled views and logs belong to each server.

## Sanitizers (production → staging)

```php
namespace App\Clone;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Phpawcom\LaravelClone\Contracts\Sanitizer;

class AnonymiseUsers implements Sanitizer
{
    public function sanitize(string $connection, Command $command): void
    {
        $db = DB::connection($connection);

        $db->table('users')->where('is_admin', false)
            ->update(['email' => DB::raw("concat('user', id, '@example.test')")]);

        $db->table('jobs')->delete();
        $db->table('failed_jobs')->delete();
    }
}
```

```php
'sanitize' => [
    'enabled' => env('CLONE_SANITIZE', false),
    'sanitizers' => [App\Clone\AnonymiseUsers::class],
],
```

Set `CLONE_SANITIZE=true` only in the staging/local `.env`. Sanitizing is off by default, so a production restore is never anonymised by accident.

## Things to know

- **APP_KEY**: encrypted casts and `Crypt::` values only decrypt with the source app's key. A restore warns you when the keys differ. Copy the source `APP_KEY` if you need that data.
- **Same driver only**: a MySQL archive restores into MySQL or MariaDB, and PostgreSQL into PostgreSQL. Cross-driver conversion isn't supported.
- **PostgreSQL**: `pg_dump` must be the same major version as the server or newer. The dump runs with `--no-owner --no-privileges`. `COMMENT ON EXTENSION` lines are removed so non-superusers can restore databases that use extensions like pgvector. The extension itself must already be available on the destination server.
- **MySQL TLS**: `PDO::MYSQL_ATTR_SSL_CA/CERT/KEY` from your connection's `options` are passed to `mysqldump`/`mysql`, so client-certificate connections work.
- **Credentials** go into a temporary `0600` option file (MySQL) or libpq environment variables (PostgreSQL). They never appear in `ps` output.
- **Disk space**: a backup or restore temporarily needs roughly twice the archive size in the archive folder.
- **Windows**: not supported for MySQL/PostgreSQL, because the dump pipeline uses `bash`.

## Credits

Written entirely by [Claude](https://www.anthropic.com/claude) (Anthropic), for [phpawcom](https://github.com/phpawcom).

## License

MIT
