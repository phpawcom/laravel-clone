<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Archive folder
    |--------------------------------------------------------------------------
    |
    | Where clone archives (*.clone.tar) are written and looked up. A
    | .gitignore is created inside it automatically. This folder is always
    | excluded from storage backups.
    |
    */

    'path' => env('CLONE_PATH', storage_path('app/clones')),

    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | The connection to back up / restore. null = database.default.
    | Supported drivers: mysql, mariadb, pgsql, sqlite.
    |
    */

    'connection' => env('CLONE_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Tables backed up without their rows
    |--------------------------------------------------------------------------
    |
    | The table structure is kept, only the data is skipped. Useful for big
    | log/monitoring tables. Tables that don't exist are ignored, so these
    | defaults are safe for every app.
    |
    */

    'exclude_table_data' => [
        'telescope_entries',
        'telescope_entries_tags',
        'telescope_monitoring',
        'pulse_entries',
        'pulse_aggregates',
        'pulse_values',
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Paths (relative to the app root) included when --storage is used.
    | storage/framework and storage/logs are deliberately not included:
    | caches, sessions, compiled views and logs belong to each server.
    |
    */

    'storage' => [
        'paths' => [
            'storage/app',
        ],

        'exclude' => [
            'storage/app/livewire-tmp',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How many archives to keep in the archive folder after each backup.
    | 0 = keep everything.
    |
    */

    'keep' => (int) env('CLONE_KEEP', 10),

    /*
    |--------------------------------------------------------------------------
    | Process timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | Max time for a single dump / import / transfer. null = no limit.
    |
    */

    'timeout' => env('CLONE_TIMEOUT', 3600),

    /*
    |--------------------------------------------------------------------------
    | Binaries
    |--------------------------------------------------------------------------
    |
    | Leave null to auto-detect from PATH. Set a full path when the binary
    | lives somewhere unusual (e.g. a specific PostgreSQL version).
    |
    */

    'binaries' => [
        'mysqldump' => env('CLONE_MYSQLDUMP'),   // mysqldump or mariadb-dump
        'mysql' => env('CLONE_MYSQL'),           // mysql or mariadb
        'pg_dump' => env('CLONE_PG_DUMP'),
        'psql' => env('CLONE_PSQL'),
        'tar' => env('CLONE_TAR'),
        'ssh' => env('CLONE_SSH'),
        'scp' => env('CLONE_SCP'),
        'rsync' => env('CLONE_RSYNC'),
    ],

    'mysql' => [
        // Remove DEFINER=`user`@`host` from views/triggers/routines so the
        // dump imports under a different DB user (typical on cPanel).
        'strip_definers' => true,

        // Extra mysqldump options, e.g. ['--column-statistics=0'] when using
        // mysqldump 8.x against a MariaDB server, or ['--set-gtid-purged=OFF'].
        'dump_options' => [],
    ],

    'pgsql' => [
        // Abort the import (and roll it back) on the first SQL error.
        'stop_on_error' => true,

        // Extra pg_dump options.
        'dump_options' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Restore
    |--------------------------------------------------------------------------
    */

    'restore' => [
        // Take a backup of the current state before overwriting it.
        'safety_backup' => true,

        // Artisan commands run after every restore (skip with --skip-after).
        'after' => [
            'storage:link',
            'optimize:clear',
            'queue:restart',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sanitizers
    |--------------------------------------------------------------------------
    |
    | Classes implementing Phpawcom\LaravelClone\Contracts\Sanitizer that run
    | after a restore, e.g. to anonymise users or swap payment keys when
    | cloning production into staging. Off by default so a production
    | restore is never anonymised by accident: enable it per server with
    | CLONE_SANITIZE=true, or per run with --sanitize / --no-sanitize.
    |
    */

    'sanitize' => [
        'enabled' => (bool) env('CLONE_SANITIZE', false),
        'sanitizers' => [
            // App\Clone\AnonymiseUsers::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Remotes (for clone:pull)
    |--------------------------------------------------------------------------
    |
    | Servers you can pull a fresh copy from. The package must be installed
    | in the remote app as well. SSH must work without a password prompt
    | (key-based auth).
    |
    */

    'remotes' => [
        // 'production' => [
        //     'host' => 'server.example.com',
        //     'user' => 'cpuser',
        //     'port' => 22,
        //     'path' => '/home/cpuser/app',              // remote Laravel root
        //     'php' => '/opt/cpanel/ea-php83/root/usr/bin/php',
        //     'identity_file' => null,                   // e.g. ~/.ssh/id_ed25519
        //     'connection' => null,                      // remote DB connection
        //     'ssh_options' => [],                       // e.g. ['-o', 'StrictHostKeyChecking=accept-new']
        //     'transfer' => 'scp',                       // scp | rsync
        // ],
    ],

];
