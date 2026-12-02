<?php

namespace Phpawcom\LaravelClone\Database;

use Phpawcom\LaravelClone\Support\Shell;

class MySqlDumper extends Dumper
{
    private const DUMP_OPTIONS = [
        '--single-transaction',   // consistent snapshot without locking InnoDB tables
        '--quick',
        '--routines',
        '--triggers',
        '--no-tablespaces',       // avoids the PROCESS privilege error on MySQL 8 / cPanel users
        '--hex-blob',
        '--default-character-set=utf8mb4',
    ];

    public function family(): string
    {
        return 'mysql';
    }

    public function dump(string $dir, array $excludeTableData): string
    {
        $file = 'database.sql.gz';
        $db = $this->databaseName();
        $bin = $this->binary('mysqldump', ['mysqldump', 'mariadb-dump']);
        $defaults = $this->writeDefaultsFile();

        try {
            $base = [
                $bin,
                '--defaults-extra-file='.$defaults,
                ...self::DUMP_OPTIONS,
                ...(array) config('clone.mysql.dump_options', []),
            ];

            $excluded = $this->existingTables($excludeTableData);
            $parts = [];

            if ($excluded !== []) {
                // Structure only for the excluded tables…
                $parts[] = Shell::join([...$base, '--no-data', $db, ...$excluded]);
            }

            // …then everything else with data.
            $parts[] = Shell::join([
                ...$base,
                $db,
                ...array_map(fn ($t) => "--ignore-table={$db}.{$t}", $excluded),
            ]);

            $script = '{ '.implode(' && ', $parts).'; }';

            if (config('clone.mysql.strip_definers', true)) {
                $script .= ' | sed -E '.escapeshellarg('s/DEFINER=`[^`]+`@`[^`]+`//g');
            }

            $script .= ' | gzip > '.escapeshellarg($dir.'/'.$file);

            Shell::pipeline($script, [], $this->timeout);
        } finally {
            @unlink($defaults);
        }

        return $file;
    }

    public function restore(string $file): void
    {
        $bin = $this->binary('mysql', ['mysql', 'mariadb']);
        $defaults = $this->writeDefaultsFile();

        try {
            $client = Shell::join([
                $bin,
                '--defaults-extra-file='.$defaults,
                '--default-character-set=utf8mb4',
                '--max-allowed-packet=1G',
                $this->databaseName(),
            ]);

            Shell::pipeline('gunzip -c '.escapeshellarg($file).' | '.$client, [], $this->timeout);
        } finally {
            @unlink($defaults);
        }
    }

    protected function tableNames(): array
    {
        return array_map(
            fn ($row) => (string) (((array) $row)['name'] ?? ''),
            $this->db()->select(
                "select table_name as name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'"
            ),
        );
    }

    /** @param  array<int, string>  $candidates */
    private function binary(string $key, array $candidates): string
    {
        // Prefer the MariaDB-named binaries for the mariadb driver (newer MariaDB drops the mysql* names).
        if (($this->config['driver'] ?? 'mysql') === 'mariadb') {
            $candidates = array_reverse($candidates);
        }

        return Shell::find($candidates, config("clone.binaries.{$key}"));
    }

    /**
     * Credentials go into a 0600 option file instead of the command line,
     * so the password never shows up in `ps` output.
     */
    private function writeDefaultsFile(): string
    {
        $c = $this->config;
        $quote = fn ($v) => '"'.addcslashes((string) $v, "\\\"").'"';

        $lines = ['[client]'];
        $lines[] = 'user='.$quote($c['username'] ?? '');
        $lines[] = 'password='.$quote($c['password'] ?? '');

        if (! empty($c['unix_socket'])) {
            $lines[] = 'socket='.$quote($c['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($this->host());
            $lines[] = 'port='.$this->port(3306);
        }

        // TLS / client certificates from the connection's PDO options.
        $options = (array) ($c['options'] ?? []);

        foreach ($this->sslOptionMap() as $attribute => $option) {
            if (! empty($options[$attribute]) && is_string($options[$attribute])) {
                $lines[] = $option.'='.$quote($options[$attribute]);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'clone-my-');
        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /** @return array<int, string> PDO attribute => mysql client option */
    private function sslOptionMap(): array
    {
        $map = [];

        foreach (['SSL_CA' => 'ssl-ca', 'SSL_CERT' => 'ssl-cert', 'SSL_KEY' => 'ssl-key', 'SSL_CAPATH' => 'ssl-capath', 'SSL_CIPHER' => 'ssl-cipher'] as $const => $option) {
            foreach (["Pdo\\Mysql::ATTR_{$const}", "PDO::MYSQL_ATTR_{$const}"] as $name) {
                if (defined($name)) {
                    $map[constant($name)] = $option;
                    break;
                }
            }
        }

        return $map;
    }
}
