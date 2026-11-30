<?php

namespace App\Services\ArbeitsagenturDe;

use App\Contracts\ArbeitsagenturDeHttpClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class LaravelArbeitsagenturDeHttpClient implements ArbeitsagenturDeHttpClient
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function get(string $url, array $options = []): string
    {
        $headers = $this->headersForUrl($url);
        $timeout = max(5, (int) config('joinera.sites.adapters.arbeitsagentur_de.http_timeout', 60));
        $connectTimeout = max(5, (int) config('joinera.sites.adapters.arbeitsagentur_de.http_connect_timeout', 20));
        $attempts = max(1, (int) config('joinera.sites.adapters.arbeitsagentur_de.http_retries', 3));
        $proxyOptions = $this->proxyOptions();

        $last = null;
        for ($try = 1; $try <= $attempts; $try += 1) {
            try {
                return Http::timeout($timeout)
                    ->connectTimeout($connectTimeout)
                    ->withHeaders(array_merge([
                        'User-Agent' => 'Mozilla/5.0 (compatible; JoineraIntake/1.0; +https://joinera.local)',
                        'Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8',
                    ], $headers))
                    ->withOptions(array_merge([
                        // BA REST often closes empty on HTTP/2 from PHP/curl in kiri.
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

        throw $last ?? new ConnectionException('Arbeitsagentur.de HTTP GET failed.');
    }

    /**
     * @return array<string, string>
     */
    private function headersForUrl(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        $headers = [];

        if (str_contains($path, '/infosysbub/absuche') || str_contains($path, '/ausbildungsangebot')) {
            $headers['X-API-Key'] = (string) config(
                'joinera.sites.adapters.arbeitsagentur_de.ausbildung_api_key',
                'infosysbub-absuche',
            );
            $headers['Accept'] = str_contains($path, '/ausbildungsangebot/')
                ? 'application/json'
                : 'application/hal+json';
        } else {
            $headers['X-API-Key'] = (string) config(
                'joinera.sites.adapters.arbeitsagentur_de.jobs_api_key',
                'jobboerse-jobsuche',
            );
            $headers['Accept'] = 'application/json';
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function proxyOptions(): array
    {
        $httpProxy = $this->proxyString(config('joinera.sites.adapters.arbeitsagentur_de.http_proxy'));
        $httpsProxy = $this->proxyString(config('joinera.sites.adapters.arbeitsagentur_de.https_proxy'));
        $noProxy = $this->proxyString(config('joinera.sites.adapters.arbeitsagentur_de.no_proxy'));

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
