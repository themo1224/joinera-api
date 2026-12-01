<?php

namespace App\Support;

/**
 * Parse and normalize provider:model task chains from config / env.
 */
final class AiTaskChain
{
    /**
     * @param  list<array{provider: string, model: string}>|string|null  $value
     * @param  list<array{provider: string, model: string}>  $default
     * @return list<array{provider: string, model: string}>
     */
    public static function parse(mixed $value, array $default = []): array
    {
        if (is_array($value)) {
            $hops = [];
            foreach ($value as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $provider = strtolower(trim((string) ($item['provider'] ?? '')));
                $model = trim((string) ($item['model'] ?? ''));
                if ($provider === '' || $model === '') {
                    continue;
                }
                $hops[] = ['provider' => $provider, 'model' => $model];
            }

            return $hops !== [] ? $hops : $default;
        }

        if (! is_string($value) || trim($value) === '') {
            return $default;
        }

        $hops = [];
        foreach (explode(',', $value) as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $parts = explode(':', $chunk, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $provider = strtolower(trim($parts[0]));
            $model = trim($parts[1]);
            if ($provider === '' || $model === '') {
                continue;
            }
            $hops[] = ['provider' => $provider, 'model' => $model];
        }

        return $hops !== [] ? $hops : $default;
    }

    /**
     * @param  list<array{provider: string, model: string}>  $default
     * @return list<array{provider: string, model: string}>
     */
    public static function fromEnv(string $envKey, array $default): array
    {
        $raw = env($envKey);
        if ($raw === null || $raw === false) {
            return $default;
        }

        return self::parse((string) $raw, $default);
    }
}
