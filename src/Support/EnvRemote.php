<?php

namespace Phpawcom\LaravelClone\Support;

class EnvRemote
{
    /**
     * Map of remote setting => .env key suffix.
     *
     * @var array<string, string>
     */
    private const KEYS = [
        'host' => 'HOST',
        'user' => 'USER',
        'port' => 'PORT',
        'path' => 'PATH',
        'php' => 'PHP',
        'identity_file' => 'IDENTITY_FILE',
        'ssh_config' => 'SSH_CONFIG',
        'connection' => 'CONNECTION',
        'transfer' => 'TRANSFER',
        'ssh_options' => 'SSH_OPTIONS',
        'ssh_prompt' => 'SSH_PROMPT',
    ];

    /**
     * Build the remotes listed in CLONE_REMOTES from their CLONE_{NAME}_* variables.
     *
     * Called from config/clone.php, so the values end up in the config cache.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(?string $names): array
    {
        $remotes = [];

        foreach (explode(',', (string) $names) as $name) {
            $name = trim($name);

            if ($name !== '') {
                $remotes[$name] = self::read($name);
            }
        }

        return $remotes;
    }

    /**
     * Read one remote from CLONE_{NAME}_* variables. Unset variables are left out so defaults apply.
     *
     * @return array<string, mixed>
     */
    public static function read(string $name): array
    {
        $prefix = self::prefix($name);
        $remote = ['env_prefix' => $prefix];

        foreach (self::KEYS as $key => $suffix) {
            $value = env($prefix.$suffix);

            if ($value === null || $value === '') {
                continue;
            }

            $remote[$key] = match ($key) {
                'port' => (int) $value,
                'ssh_prompt' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                'ssh_options' => preg_split('/\s+/', trim((string) $value)) ?: [],
                default => (string) $value,
            };
        }

        return $remote;
    }

    public static function prefix(string $name): string
    {
        return 'CLONE_'.strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_')).'_';
    }
}
