<?php

namespace Phpawcom\LaravelClone\Database;

use Illuminate\Support\Facades\DB;
use PDO;
use Phpawcom\LaravelClone\Exceptions\CloneException;

class SqliteDumper extends Dumper
{
    public function family(): string
    {
        return 'sqlite';
    }

    public function dump(string $dir, array $excludeTableData): string
    {
        $file = 'database.sqlite.gz';
        $copy = $dir.'/database.sqlite';

        // VACUUM INTO makes a consistent copy even while the app is writing.
        $pdo = $this->db()->getPdo();
        $pdo->exec('VACUUM INTO '.$pdo->quote($copy));

        $excluded = $this->existingTables($excludeTableData);

        if ($excluded !== []) {
            $target = new PDO('sqlite:'.$copy);

            foreach ($excluded as $table) {
                $target->exec('DELETE FROM "'.str_replace('"', '""', $table).'"');
            }

            $target->exec('VACUUM');
            $target = null;
        }

        if (! copy($copy, 'compress.zlib://'.$dir.'/'.$file)) {
            throw new CloneException('Could not compress the SQLite database copy.');
        }

        @unlink($copy);

        return $file;
    }

    public function restore(string $file): void
    {
        $path = $this->path();

        DB::purge($this->connection);

        $temp = $path.'.restoring';

        if (! copy('compress.zlib://'.$file, $temp)) {
            @unlink($temp);

            throw new CloneException("Could not write {$temp}");
        }

        @unlink($path.'-wal');
        @unlink($path.'-shm');

        if (! rename($temp, $path)) {
            throw new CloneException("Could not replace {$path}");
        }
    }

    public function wipe(): void
    {
        // The database file is replaced as a whole.
    }

    public function databaseName(): string
    {
        return basename($this->path());
    }

    protected function tableNames(): array
    {
        return array_map(
            fn ($row) => (string) (((array) $row)['name'] ?? ''),
            $this->db()->select("select name from sqlite_master where type = 'table'"),
        );
    }

    private function path(): string
    {
        $path = (string) ($this->config['database'] ?? '');

        if ($path === '' || $path === ':memory:') {
            throw new CloneException('In-memory SQLite databases cannot be cloned.');
        }

        return $path;
    }
}
