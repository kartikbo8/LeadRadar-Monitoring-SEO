<?php

namespace App\Services;

use App\Exceptions\WebsiteAuditException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks page links and follows a small number of individually validated, pinned redirects.
 */
class LinkHealthChecker
{
    public const MAX_INTERNAL_LINKS = 60;

    public const MAX_EXTERNAL_LINKS = 40;

    private const BATCH_SIZE = 10;

    private const MAX_REDIRECT_CHAIN_REQUESTS = 15;

    /** Statuses that sites send to bots; the link may work fine in a real browser. */
    private const UNVERIFIABLE_STATUSES = [401, 403, 405, 406, 429, 451, 999];

    private int $redirectRequests = 0;

    public function __construct(private PublicHostResolver $hostResolver) {}

    /**
     * @param  list<array{url: string, found_on: string, internal: bool}>  $links
     * @return array{
     *     checked: int,
     *     ok: int,
     *     broken: list<array{url: string, found_on: string, internal: bool, status: int|null, reason: string}>,
     *     unverified: list<array{url: string, found_on: string, internal: bool, status: int|null, reason: string}>,
     *     redirects: list<array{url: string, found_on: string, internal: bool, status: int, location: string, chain: list<array{status: int, location: string}>, chain_hops: int, final_status: int|null}>,
     *     truncated: bool
     * }
     */
    public function check(array $links): array
    {
        $this->redirectRequests = 0;
        $internal = array_values(array_filter($links, fn (array $link): bool => $link['internal']));
        $external = array_values(array_filter($links, fn (array $link): bool => ! $link['internal']));
        $selected = array_merge(
            array_slice($internal, 0, self::MAX_INTERNAL_LINKS),
            array_slice($external, 0, self::MAX_EXTERNAL_LINKS),
        );
        $truncated = count($selected) < count($links);

        $broken = [];
        $unverified = [];
        $redirects = [];
        $ok = 0;
        $resolvedHosts = [];
        $requests = [];

        foreach ($selected as $link) {
            $parts = parse_url($link['url']);
            $host = is_array($parts) ? strtolower(rtrim($parts['host'] ?? '', '.')) : '';
            $scheme = strtolower($parts['scheme'] ?? '');

            if ($host === '' || ! in_array($scheme, ['http', 'https'], true) || isset($parts['port']) || isset($parts['user'])) {
                continue;
            }

            if (! array_key_exists($host, $resolvedHosts)) {
                try {
                    $resolvedHosts[$host] = $this->hostResolver->resolve($host);
                } catch (WebsiteAuditException $exception) {
                    $resolvedHosts[$host] = $exception;
                }
            }

            if ($resolvedHosts[$host] instanceof WebsiteAuditException) {
                $message = $resolvedHosts[$host]->getMessage();

                // A private-network target is skipped silently; a domain that no longer exists is a broken link.
                if (! str_contains($message, 'publicly accessible')) {
                    $broken[] = $link + ['status' => null, 'reason' => 'The domain does not exist or has no DNS records.'];
                }

                continue;
            }

            $address = $resolvedHosts[$host];
            $requests[] = $link + [
                'host' => $host,
                'port' => $scheme === 'https' ? 443 : 80,
                'address' => str_contains($address, ':') ? '['.$address.']' : $address,
            ];
        }

        foreach (array_chunk($requests, self::BATCH_SIZE) as $batch) {
            $responses = Http::pool(function (Pool $pool) use ($batch): array {
                $pending = [];

                foreach ($batch as $index => $request) {
                    $pending[] = $this->pinnedRequest($pool->as((string) $index), $request)->head($request['url']);
                }

                return $pending;
            });

            foreach ($batch as $index => $request) {
                $link = ['url' => $request['url'], 'found_on' => $request['found_on'], 'internal' => $request['internal']];
                $response = $responses[(string) $index] ?? null;

                // Some servers reject HEAD; confirm with a one-byte GET before judging the link.
                if ($response instanceof Response && in_array($response->status(), [403, 405, 501], true)) {
                    try {
                        $response = $this->pinnedRequest(Http::withHeaders(['Range' => 'bytes=0-0']), $request)->get($request['url']);
                    } catch (Throwable $exception) {
                        $response = $exception;
                    }
                }

                if (! $response instanceof Response) {
                    $broken[] = $link + ['status' => null, 'reason' => $this->connectionReason($response)];

                    continue;
                }

                $status = $response->status();

                if ($status >= 300 && $status < 400) {
                    $location = (string) $response->header('Location');
                    $chainResult = $this->followRedirects($request, $response);
                    $redirects[] = $link + [
                        'status' => $status,
                        'location' => mb_substr($location, 0, 500),
                        'chain' => $chainResult['chain'],
                        'chain_hops' => count($chainResult['chain']),
                        'final_status' => $chainResult['final_status'],
                    ];

                    if ($chainResult['final_status'] !== null && $chainResult['final_status'] < 300) {
                        $ok++;
                    } elseif ($chainResult['final_status'] === null) {
                        $unverified[] = $link + ['status' => null, 'reason' => 'The redirect destination could not be verified safely or did not finish within the scan budget.'];
                    } elseif ($chainResult['final_status'] !== null && in_array($chainResult['final_status'], self::UNVERIFIABLE_STATUSES, true)) {
                        $unverified[] = $link + ['status' => $chainResult['final_status'], 'reason' => 'The redirect destination refused the automated check (HTTP '.$chainResult['final_status'].').'];
                    } else {
                        $finalStatus = $chainResult['final_status'];
                        $broken[] = $link + ['status' => $finalStatus, 'reason' => $this->statusReason($finalStatus)];
                    }
                } elseif ($status < 300) {
                    $ok++;
                } elseif (in_array($status, self::UNVERIFIABLE_STATUSES, true)) {
                    $unverified[] = $link + ['status' => $status, 'reason' => 'The site refused the automated check (HTTP '.$status.'). Open it in a browser to confirm.'];
                } else {
                    $broken[] = $link + ['status' => $status, 'reason' => $this->statusReason($status)];
                }
            }
        }

        return [
            'checked' => $ok + count($broken) + count($unverified),
            'ok' => $ok,
            'broken' => $broken,
            'unverified' => $unverified,
            'redirects' => $redirects,
            'found' => count($links),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  array{host: string, port: int, address: string}  $request
     */
    private function pinnedRequest(PendingRequest $pending, array $request): PendingRequest
    {
        return $pending
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; LeadRadarHealthCheck/1.0)'])
            ->connectTimeout(4)
            ->timeout(8)
            ->withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => ["{$request['host']}:{$request['port']}:{$request['address']}"]],
            ]);
    }

    /**
     * Follow at most five redirects, resolving and pinning every destination independently.
     *
     * @param  array{host: string, port: int, address: string, url: string}  $request
     * @return array{chain: list<array{status: int, location: string}>, final_status: int|null}
     */
    private function followRedirects(array $request, Response $firstResponse): array
    {
        $chain = [];
        $response = $firstResponse;
        $currentUrl = $request['url'];
        $seen = [$currentUrl => true];

        for ($hop = 0; $hop < 5 && $response->redirect(); $hop++) {
            $location = trim((string) $response->header('Location'));
            $chain[] = ['status' => $response->status(), 'location' => mb_substr($location, 0, 500)];
            $nextUrl = $this->redirectTarget($currentUrl, $location);

            if ($nextUrl === null || isset($seen[$nextUrl])) {
                return ['chain' => $chain, 'final_status' => null];
            }
            $seen[$nextUrl] = true;

            $parts = parse_url($nextUrl);
            $host = strtolower(rtrim($parts['host'] ?? '', '.'));
            $scheme = strtolower($parts['scheme'] ?? '');

            try {
                $address = $this->hostResolver->resolve($host);
            } catch (WebsiteAuditException) {
                return ['chain' => $chain, 'final_status' => null];
            }

            $target = [
                'url' => $nextUrl,
                'host' => $host,
                'port' => $scheme === 'https' ? 443 : 80,
                'address' => str_contains($address, ':') ? '['.$address.']' : $address,
            ];

            if ($this->redirectRequests >= self::MAX_REDIRECT_CHAIN_REQUESTS) {
                return ['chain' => $chain, 'final_status' => null];
            }
            $this->redirectRequests++;

            try {
                $response = $this->pinnedRequest(Http::withHeaders(['Range' => 'bytes=0-0'])->connectTimeout(1)->timeout(2), $target)->head($nextUrl);

                if (in_array($response->status(), [403, 405, 501], true)) {
                    $response = $this->pinnedRequest(Http::withHeaders(['Range' => 'bytes=0-0'])->connectTimeout(1)->timeout(2), $target)->get($nextUrl);
                }
            } catch (Throwable) {
                return ['chain' => $chain, 'final_status' => null];
            }

            $currentUrl = $nextUrl;
        }

        if ($response->redirect()) {
            $chain[] = ['status' => $response->status(), 'location' => mb_substr((string) $response->header('Location'), 0, 500)];
        }

        return ['chain' => $chain, 'final_status' => $response->status()];
    }

    private function redirectTarget(string $currentUrl, string $location): ?string
    {
        if ($location === '' || preg_match('/[\r\n]/', $location) === 1) {
            return null;
        }

        $current = parse_url($currentUrl);
        if (! is_array($current) || ! isset($current['scheme'], $current['host'])) {
            return null;
        }

        if (str_starts_with($location, '//')) {
            $target = $current['scheme'].':'.$location;
        } elseif (parse_url($location, PHP_URL_SCHEME) !== null) {
            $target = $location;
        } else {
            $origin = $current['scheme'].'://'.$current['host'];
            $path = $current['path'] ?? '/';
            $target = str_starts_with($location, '/')
                ? $origin.$location
                : $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
        }

        $parts = parse_url($target);
        if (! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) && $parts['port'] !== (strtolower($parts['scheme']) === 'https' ? 443 : 80)) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.strtolower(rtrim($parts['host'], '.')).($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function statusReason(int $status): string
    {
        return match (true) {
            $status === 404 => 'Page not found (HTTP 404).',
            $status === 410 => 'Page was permanently removed (HTTP 410).',
            $status >= 500 => 'The server returned an error (HTTP '.$status.').',
            default => 'The link returned HTTP '.$status.'.',
        };
    }

    private function connectionReason(mixed $failure): string
    {
        $message = $failure instanceof Throwable ? strtolower($failure->getMessage()) : '';

        return match (true) {
            str_contains($message, 'timed out') || str_contains($message, 'timeout') => 'The link did not respond in time.',
            str_contains($message, 'ssl') || str_contains($message, 'certificate') => 'The link has an SSL/HTTPS certificate problem.',
            $failure instanceof ConnectionException || $failure instanceof TransferException => 'Could not connect to the link.',
            default => 'Could not connect to the link.',
        };
    }
}
