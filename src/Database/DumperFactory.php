<?php

namespace Phpawcom\LaravelClone\Database;

use Phpawcom\LaravelClone\Exceptions\CloneException;

class DumperFactory
{
    public static function make(string $connection, ?float $timeout = null): Dumper
    {
        $config = config("database.connections.{$connection}");

        if (! is_array($config)) {
            throw new CloneException("Database connection [{$connection}] is not configured.");
        }

        return match ($config['driver'] ?? null) {
            'mysql', 'mariadb' => new MySqlDumper($connection, $config, $timeout),
            'pgsql' => new PostgresDumper($connection, $config, $timeout),
            'sqlite' => new SqliteDumper($connection, $config, $timeout),
            default => throw new CloneException("Driver [{$config['driver']}] is not supported (mysql, mariadb, pgsql, sqlite)."),
        };
    }
}
