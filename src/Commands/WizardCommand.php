<?php

namespace Phpawcom\LaravelClone\Commands;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Asks step by step what to do, then runs the matching clone:* command.
 * It only collects answers: all the work stays in the clone:* commands.
 */
class WizardCommand extends CloneCommand
{
    protected $signature = 'clone';

    protected $description = 'Guided, interactive way to pull, back up, restore or list clone archives';

    /** @var array<string, string> */
    private const ACTIONS = [
        'pull' => 'Pull — copy a remote server into this app',
        'backup' => 'Backup — archive this app',
        'restore' => 'Restore — replace this app from an archive',
        'list' => 'List — show the archives',
    ];

    /** Actions that replace local data and therefore need confirmation. */
    private const DESTRUCTIVE = ['pull', 'restore'];

    private const OTHER_REMOTE = '__other__';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->components->error('The wizard needs an interactive terminal. Use the clone:* commands directly in scripts.');

            return self::FAILURE;
        }

        $action = (string) select('What do you want to do?', self::ACTIONS);

        $arguments = match ($action) {
            'pull' => $this->pullArguments(),
            'backup' => $this->backupArguments(),
            'restore' => $this->restoreArguments(),
            'list' => [],
        };

        if ($arguments === null) {
            return self::FAILURE;
        }

        $command = 'clone:'.$action;

        if ($action !== 'list') {
            note('Same as: php artisan '.$this->commandLine($command, $arguments));
        }

        if (in_array($action, self::DESTRUCTIVE, true)) {
            if (! $this->confirmReplace(! empty($arguments['--storage']))) {
                $this->components->warn('Cancelled.');

                return self::FAILURE;
            }

            $arguments['--force'] = true;
        }

        return $this->call($command, $arguments);
    }

    /** @return array<string, mixed> */
    private function pullArguments(): array
    {
        $remotes = $this->configuredRemotes();
        $remote = self::OTHER_REMOTE;

        if ($remotes !== []) {
            $choices = [];

            foreach ($remotes as $name => $config) {
                $choices[$name] = $name.'  ('.$this->remoteTarget($config).':'.($config['path'] ?? '?').')';
            }

            $remote = (string) select(
                'Pull from which server?',
                [...$choices, self::OTHER_REMOTE => 'Another server…'],
                default: $this->defaultRemoteName() ?? array_key_first($choices),
            );
        }

        if ($remote === self::OTHER_REMOTE) {
            $remote = text(
                'Server and app path',
                placeholder: 'user@server.example.com:/home/user/app',
                required: true,
                validate: fn (string $value) => preg_match(PullCommand::AD_HOC_REMOTE, $value) ? null : 'Use [user@]host:/absolute/path/to/app',
                hint: 'A Host alias from ~/.ssh/config works too, e.g. myserver:/home/user/app',
            );
        }

        return array_filter([
            'remote' => $remote,
            '--storage' => confirm('Include storage files?', default: false),
            '--ssh-prompt' => confirm(
                'Does SSH need a password or key passphrase?',
                default: filter_var($remotes[$remote]['ssh_prompt'] ?? false, FILTER_VALIDATE_BOOLEAN),
                hint: 'Answer no if you log in with an SSH key or ssh-agent.',
            ),
            ...$this->restoreChoices(),
            '--delete-archive' => ! confirm('Keep the downloaded archive afterwards?', default: true),
        ]);
    }

    /** @return array<string, mixed> */
    private function backupArguments(): array
    {
        return array_filter([
            '--storage' => confirm('Include storage files?', default: false),
            '--name' => text('Label for the file name (optional)', placeholder: 'before-upgrade'),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function restoreArguments(): ?array
    {
        $archives = $this->archives();

        if ($archives === []) {
            $this->components->error('No archives found in '.$this->clonesPath());

            return null;
        }

        $choices = [];

        foreach ($archives as $file) {
            $archive = $this->describeArchive($file);
            $choices[$file] = sprintf(
                '%s  (%s · %s · %s%s)',
                $archive['name'],
                $archive['source'],
                $archive['database'],
                $archive['size'],
                $archive['storage'] ? ' · with storage' : '',
            );
        }

        $file = (string) select('Restore which archive?', $choices, scroll: 10);
        $archive = $this->describeArchive($file);
        $storage = $archive['storage'] && confirm('Also restore storage files?', default: false);

        return array_filter([
            'archive' => $archive['name'],
            '--storage' => $storage,
            '--merge-storage' => $storage && confirm(
                'Keep local files that are not in the archive?',
                default: false,
                hint: 'No replaces the storage folders with the archive’s copy.',
            ),
            ...$this->restoreChoices(),
        ]);
    }

    /**
     * Questions shared by pull and restore, mapped to the options both commands accept.
     *
     * @return array<string, bool>
     */
    private function restoreChoices(): array
    {
        $choices = [];

        if ((array) config('clone.sanitize.sanitizers', []) !== []) {
            $enabled = (bool) config('clone.sanitize.enabled', false);
            $sanitize = confirm('Anonymise the data with the configured sanitizers?', default: $enabled);

            if ($sanitize !== $enabled) {
                $choices[$sanitize ? '--sanitize' : '--no-sanitize'] = true;
            }
        }

        $choices['--migrate'] = confirm('Run migrations afterwards?', default: false, hint: 'Yes when this app’s code is newer than the source.');
        $choices['--down'] = confirm('Put the app in maintenance mode while restoring?', default: false);

        if (config('clone.restore.safety_backup', true)) {
            $choices['--no-safety-backup'] = ! confirm('Back up the current database first (safety backup)?', default: true);
        }

        return $choices;
    }

    private function confirmReplace(bool $withStorage): bool
    {
        if (app()->isProduction()) {
            $this->components->alert('This is a PRODUCTION environment.');
        }

        return confirm(
            sprintf('This will REPLACE the local [%s] database%s. Continue?', $this->connectionName(), $withStorage ? ' and storage files' : ''),
            default: false,
        );
    }

    /** @param  array<string, mixed>  $arguments */
    private function commandLine(string $command, array $arguments): string
    {
        $parts = [$command];

        foreach ($arguments as $key => $value) {
            $parts[] = match (true) {
                ! str_starts_with($key, '--') => $this->quote((string) $value),
                $value === true => $key,
                default => $key.'='.$this->quote((string) $value),
            };
        }

        return implode(' ', $parts);
    }

    private function quote(string $value): string
    {
        return preg_match('/^[\w@%+=:,.\/~-]+$/', $value) ? $value : escapeshellarg($value);
    }
}
