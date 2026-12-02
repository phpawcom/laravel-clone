<?php

namespace Phpawcom\LaravelClone\Commands;

use Phpawcom\LaravelClone\Support\Archive;
use Throwable;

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

        $rows = [];

        foreach ($archives as $file) {
            try {
                $m = Archive::readManifest($file);
                $rows[] = [
                    basename($file),
                    $m['created_at'] ?? '',
                    ($m['app']['env'] ?? '?').' @ '.($m['app']['host'] ?? '?'),
                    ($m['database']['name'] ?? '?').' ('.($m['database']['driver'] ?? '?').')',
                    ($m['storage']['included'] ?? false) ? 'yes' : 'no',
                    $this->humanSize((int) filesize($file)),
                ];
            } catch (Throwable) {
                $rows[] = [basename($file), '—', 'unreadable', '', '', $this->humanSize((int) filesize($file))];
            }
        }

        $this->table(['Archive', 'Created', 'Source', 'Database', 'Storage', 'Size'], $rows);
        $this->line('  <fg=gray>'.$this->clonesPath().'</>');

        return self::SUCCESS;
    }
}
