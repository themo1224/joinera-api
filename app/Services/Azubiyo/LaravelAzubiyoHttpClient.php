<?php

namespace App\Services\Azubiyo;

use App\Contracts\AzubiyoHttpClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class LaravelAzubiyoHttpClient implements AzubiyoHttpClient
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function get(string $url, array $options = []): string
    {
        $timeout = max(5, (int) config('joinera.sites.adapters.azubiyo.http_timeout', 60));
        $connectTimeout = max(5, (int) config('joinera.sites.adapters.azubiyo.http_connect_timeout', 20));
        $attempts = max(1, (int) config('joinera.sites.adapters.azubiyo.http_retries', 3));
        $proxyOptions = $this->proxyOptions();

        $last = null;
        for ($try = 1; $try <= $attempts; $try += 1) {
            try {
                return Http::timeout($timeout)
                    ->connectTimeout($connectTimeout)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (compatible; JoineraIntake/1.0; +https://joinera.local)',
                        'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                        'Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8',
                    ])
                    ->withOptions(array_merge([
                        // Some ATS edges reset HTTP/2 from PHP/curl inside kiri.
                        'version' => 1.1,
                        'force_ip_resolve' => 'v4',
                    ], $proxyOptions, $options))
                    ->get($url)
                    ->throw()
                    ->body();
            } catch (ConnectionException|RequestException $exception) {
                $last = $exception;
                if ($try >= $attempts) {
                    break;
                }
                usleep(250_000 * $try);
            }
        }

        throw $last ?? new ConnectionException('Azubiyo HTTP GET failed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function proxyOptions(): array
    {
        $httpProxy = $this->proxyString(config('joinera.sites.adapters.azubiyo.http_proxy'));
        $httpsProxy = $this->proxyString(config('joinera.sites.adapters.azubiyo.https_proxy'));
        $noProxy = $this->proxyString(config('joinera.sites.adapters.azubiyo.no_proxy'));

        if ($httpProxy === null && $httpsProxy === null && $noProxy === null) {
            return [];
        }

        $proxy = [];

        if ($httpProxy !== null) {
            $proxy['http'] = $httpProxy;
        }

        if ($httpsProxy !== null) {
            $proxy['https'] = $httpsProxy;
        }

        if ($noProxy !== null) {
            $proxy['no'] = array_values(array_filter(array_map(
                static fn (string $host): string => trim($host),
                explode(',', $noProxy),
            )));
        }

        return $proxy === [] ? [] : ['proxy' => $proxy];
    }

    private function proxyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
