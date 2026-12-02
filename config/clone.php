<?php

use Phpawcom\LaravelClone\Support\EnvRemote;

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
    | (key-based auth, or a key loaded in ssh-agent), unless 'ssh_prompt' is
    | on: then SSH asks for the password or key passphrase once per pull.
    |
    | Your own ~/.ssh is used as normal: ~/.ssh/config, its keys and
    | known_hosts. Leave 'user', 'port' and 'identity_file' out (null) to
    | let ~/.ssh/config decide them, and 'host' can be a Host alias from it.
    |
    | Remotes can also come from .env without editing this file: list their
    | names in CLONE_REMOTES and set CLONE_{NAME}_* for each, e.g.
    |
    |   CLONE_REMOTES=production
    |   CLONE_PRODUCTION_HOST=server.example.com    # or a ~/.ssh/config alias
    |   CLONE_PRODUCTION_PATH=/home/cpuser/app
    |   CLONE_PRODUCTION_USER=cpuser                # optional
    |   CLONE_PRODUCTION_PORT=22                    # optional
    |   CLONE_PRODUCTION_PHP=/opt/cpanel/ea-php83/root/usr/bin/php
    |   CLONE_PRODUCTION_IDENTITY_FILE=~/.ssh/id_ed25519
    |   CLONE_PRODUCTION_SSH_CONFIG=~/.ssh/config   # optional -F file
    |   CLONE_PRODUCTION_CONNECTION=mysql           # remote DB connection
    |   CLONE_PRODUCTION_TRANSFER=scp               # scp | rsync
    |   CLONE_PRODUCTION_SSH_OPTIONS="-o StrictHostKeyChecking=accept-new"
    |   CLONE_PRODUCTION_SSH_PROMPT=false           # true: SSH may ask for a password
    |
    | Remotes defined in the array below win over .env remotes of the
    | same name. 'default_remote' (CLONE_REMOTE) is the one clone:pull uses
    | when you don't name one; with a single remote, that one is used.
    |
    */

    'default_remote' => env('CLONE_REMOTE'),

    'remotes' => [
        ...EnvRemote::all(env('CLONE_REMOTES')),

        // 'production' => [
        //     'host' => 'server.example.com',            // or a Host alias from ~/.ssh/config
        //     'user' => 'cpuser',                        // null: from ~/.ssh/config or your local user
        //     'port' => 22,                              // null: from ~/.ssh/config or 22
        //     'path' => '/home/cpuser/app',              // remote Laravel root
        //     'php' => '/opt/cpanel/ea-php83/root/usr/bin/php',
        //     'identity_file' => null,                   // null: ~/.ssh/config or your default keys
        //     'ssh_config' => null,                      // another ssh config file (-F)
        //     'connection' => null,                      // remote DB connection
        //     'ssh_options' => [],                       // e.g. ['-o', 'StrictHostKeyChecking=accept-new']
        //     'ssh_prompt' => false,                     // true: ask for a password/passphrase once per pull
        //     'transfer' => 'scp',                       // scp | rsync
        // ],
    ],

];
