<?php

namespace Phpawcom\LaravelClone\Contracts;

use Illuminate\Console\Command;

interface Sanitizer
{
    /**
     * Clean up freshly restored data (anonymise users, swap API keys, clear queues…).
     *
     * @param  string  $connection  The database connection that was restored.
     * @param  Command  $command  The running command, for output.
     */
    public function sanitize(string $connection, Command $command): void;
}
