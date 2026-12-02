<?php

namespace Phpawcom\LaravelClone\Database;

use Illuminate\Support\Facades\Artisan;
use Phpawcom\LaravelClone\Support\Shell;

class PostgresDumper extends Dumper
{
    public function family(): string
    {
        return 'pgsql';
    }

    public function dump(string $dir, array $excludeTableData): string
    {
        $file = 'database.sql.gz';
        $bin = Shell::find(['pg_dump'], config('clone.binaries.pg_dump'));

        $command = [$bin, '--no-owner', '--no-privileges', '--format=plain'];

        foreach ($this->existingTables($excludeTableData) as $table) {
            $command[] = '--exclude-table-data='.$table;
        }

        $command = [...$command, ...(array) config('clone.pgsql.dump_options', [])];

        // Drop lines that break imports as a non-superuser or into an older server:
        //  - COMMENT ON EXTENSION  (needs extension ownership, e.g. pgvector)
        //  - SET transaction_timeout (pg_dump 17+, unknown to older servers)
        $filter = " | sed -E '/^COMMENT ON EXTENSION /d; /^SET transaction_timeout/d'";

        Shell::pipeline(
            Shell::join($command).$filter.' | gzip > '.escapeshellarg($dir.'/'.$file),
            $this->env(),
            $this->timeout,
        );

        return $file;
    }

    public function restore(string $file): void
    {
        $bin = Shell::find(['psql'], config('clone.binaries.psql'));

        $command = [$bin, '-X', '--quiet', '--single-transaction'];

        if (config('clone.pgsql.stop_on_error', true)) {
            $command = [...$command, '-v', 'ON_ERROR_STOP=1'];
        }

        Shell::pipeline(
            'gunzip -c '.escapeshellarg($file).' | '.Shell::join($command).' > /dev/null',
            $this->env(),
            $this->timeout,
        );
    }

    public function wipe(): void
    {
        Artisan::call('db:wipe', [
            '--database' => $this->connection,
            '--drop-views' => true,
            '--drop-types' => true,
            '--force' => true,
        ]);
    }

    protected function tableNames(): array
    {
        return array_map(
            fn ($row) => (string) (((array) $row)['name'] ?? ''),
            $this->db()->select(
                "select tablename as name from pg_catalog.pg_tables where schemaname not in ('pg_catalog', 'information_schema')"
            ),
        );
    }

    /**
     * Connection details via libpq environment variables — keeps the password off the command line.
     *
     * @return array<string, string>
     */
    private function env(): array
    {
        $c = $this->config;

        $env = [
            'PGHOST' => $this->host(),
            'PGPORT' => (string) $this->port(5432),
            'PGUSER' => (string) ($c['username'] ?? ''),
            'PGPASSWORD' => (string) ($c['password'] ?? ''),
            'PGDATABASE' => $this->databaseName(),
        ];

        foreach (['sslmode' => 'PGSSLMODE', 'sslrootcert' => 'PGSSLROOTCERT', 'sslcert' => 'PGSSLCERT', 'sslkey' => 'PGSSLKEY'] as $key => $var) {
            if (! empty($c[$key])) {
                $env[$var] = (string) $c[$key];
            }
        }

        return $env;
    }
}
