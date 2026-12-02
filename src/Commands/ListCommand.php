<?php

namespace Phpawcom\LaravelClone\Commands;

class ListCommand extends CloneCommand
{
    protected $signature = 'clone:list';

    protected $description = 'List clone archives in the archive folder';

    public function handle(): int
    {
        $archives = $this->archives();

        if ($archives === []) {
            $this->components->info('No archives in '.$this->clonesPath());

            return self::SUCCESS;
        }

        $rows = array_map(function (string $file) {
            $archive = $this->describeArchive($file);

            return [
                $archive['name'],
                $archive['created'],
                $archive['source'],
                $archive['database'],
                $archive['readable'] ? ($archive['storage'] ? 'yes' : 'no') : '',
                $archive['size'],
            ];
        }, $archives);

        $this->table(['Archive', 'Created', 'Source', 'Database', 'Storage', 'Size'], $rows);
        $this->line('  <fg=gray>'.$this->clonesPath().'</>');

        return self::SUCCESS;
    }
}
