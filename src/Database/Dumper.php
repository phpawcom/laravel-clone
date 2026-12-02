<?php

namespace Phpawcom\LaravelClone\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

abstract class Dumper
{
    /** @param  array<string, mixed>  $config */
    public function __construct(
        protected string $connection,
        protected array $config,
        protected ?float $timeout = null,
    ) {
    }

    /** mysql | pgsql | sqlite — archives can only be restored into the same family. */
    abstract public function family(): string;

    /**
     * Dump the database into $dir.
     *
     * @param  array<int, string>  $excludeTableData  tables to dump without rows
     * @return string the file name created inside $dir
     */
    abstract public function dump(string $dir, array $excludeTableData): string;

    /** Import a file produced by dump(). */
    abstract public function restore(string $file): void;

    /** @return array<int, string> */
    abstract protected function tableNames(): array;

    /** Drop everything in the target database before importing. */
    public function wipe(): void
    {
        Artisan::call('db:wipe', [
            '--database' => $this->connection,
            '--drop-views' => true,
            '--force' => true,
        ]);
    }

    public function databaseName(): string
    {
        return (string) ($this->config['database'] ?? '');
    }

    /**
     * Keep only tables that exist, so default exclusions never break a dump.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    protected function existingTables(array $names): array
    {
        if ($names === []) {
            return [];
        }

        return array_values(array_intersect($names, $this->tableNames()));
    }

    protected function db(): \Illuminate\Database\Connection
    {
        return DB::connection($this->connection);
    }

    protected function host(): string
    {
        $host = $this->config['write']['host'] ?? $this->config['host'] ?? '127.0.0.1';

        return (string) (is_array($host) ? reset($host) : $host);
    }

    protected function port(int $default): int
    {
        $port = $this->config['write']['port'] ?? $this->config['port'] ?? $default;

        return (int) ($port ?: $default);
    }
}
