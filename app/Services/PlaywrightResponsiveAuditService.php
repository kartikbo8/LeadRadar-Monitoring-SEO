<?php

namespace App\Services;

use App\Exceptions\WebsiteAuditException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use JsonException;
use RuntimeException;

class PlaywrightResponsiveAuditService
{
    public const MAX_PAGES = WebsiteAuditService::MAX_HEALTH_CHECK_PAGES;

    /** Two short discovery passes plus up to 25 pages × 3 viewports rendered in parallel. */
    public const PROCESS_TIMEOUT_SECONDS = 240;

    /** One page at one viewport, rendered twice in parallel (with and without the fix). */
    public const PREVIEW_TIMEOUT_SECONDS = 90;

    public function __construct(private PublicHostResolver $hostResolver) {}

    /**
     * @param  list<string>  $urls
     * @return array{pages: list<array<string, mixed>>, blocked_external_requests: int, unchecked_pages: int, external_hosts: list<array{host: string, types: list<string>}>, offsite_navigations: list<array{from: string, to: string}>}
     */
    public function scan(string $host, array $urls): array
    {
        $host = $this->validatedHost($host);

        $safeUrls = array_values(array_filter(
            array_unique(array_slice($urls, 0, self::MAX_PAGES)),
            fn (mixed $url): bool => is_string($url) && $this->isSameHostHttpUrl($url, $host),
        ));

        if ($safeUrls === []) {
            throw new WebsiteAuditException('No safe same-domain pages were available for the browser check.');
        }

        $input = json_encode([
            'host' => $host,
            'address' => $this->hostResolver->resolve($host),
            'urls' => $safeUrls,
        ], JSON_THROW_ON_ERROR);

        try {
            $process = Process::path(base_path())
                ->timeout(self::PROCESS_TIMEOUT_SECONDS)
                ->input($input)
                ->run(['node', base_path('scripts/health-audit.mjs')]);
        } catch (ProcessTimedOutException $exception) {
            Log::warning('The Playwright website health check timed out.', ['host' => $host]);

            throw new RuntimeException(
                'The browser check took longer than '.(self::PROCESS_TIMEOUT_SECONDS / 60).' minutes and was stopped. The website may be slow right now. Try again later.',
                previous: $exception,
            );
        }

        if (! $process->successful()) {
            Log::warning('The Playwright website health check process failed.', [
                'host' => $host,
                'exit_code' => $process->exitCode(),
                'error' => $process->errorOutput(),
            ]);

            throw new RuntimeException(
                'The browser-based check could not run. Confirm Node.js and the Playwright Chromium browser are installed.',
            );
        }

        try {
            $result = json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The browser-based check returned invalid data.', previous: $exception);
        }

        if (! is_array($result) || ! is_array($result['pages'] ?? null)) {
            throw new RuntimeException('The browser-based check returned an unexpected result.');
        }

        return [
            'pages' => $result['pages'],
            'blocked_external_requests' => (int) ($result['blocked_external_requests'] ?? 0),
            'unchecked_pages' => (int) ($result['unchecked_pages'] ?? 0),
            'external_hosts' => is_array($result['external_hosts'] ?? null) ? $result['external_hosts'] : [],
            'offsite_navigations' => is_array($result['offsite_navigations'] ?? null) ? $result['offsite_navigations'] : [],
        ];
    }

    /**
     * Render one page at one viewport as-is and with the given CSS/JS injected, then compare them.
     * Nothing is changed on the website; the fix only exists inside the temporary browser.
     *
     * @param  'mobile'|'tablet'|'desktop'  $viewport
     * @param  'load'|'start'  $jsTiming  Run the JS after the page loads, or before the page's own scripts.
     * @return array{before: array<string, mixed>, after: array<string, mixed>, resolved_errors: list<string>, new_errors: list<string>, verdict: 'works'|'partial'|'no_change'|'breaks'|'clean'}
     */
    public function previewFix(string $host, string $url, string $viewport, string $css, string $js, string $jsTiming): array
    {
        $host = $this->validatedHost($host);

        if (! $this->isSameHostHttpUrl($url, $host)) {
            throw new WebsiteAuditException('Only pages on the monitored website can be tested.');
        }

        $input = json_encode([
            'host' => $host,
            'address' => $this->hostResolver->resolve($host),
            'urls' => [$url],
            'preview' => [
                'viewport' => $viewport,
                'css' => $css,
                'js' => $js,
                'js_timing' => $jsTiming,
            ],
        ], JSON_THROW_ON_ERROR);

        try {
            $process = Process::path(base_path())
                ->timeout(self::PREVIEW_TIMEOUT_SECONDS)
                ->input($input)
                ->run(['node', base_path('scripts/health-audit.mjs')]);
        } catch (ProcessTimedOutException $exception) {
            Log::warning('The Playwright fix preview timed out.', ['host' => $host]);

            throw new RuntimeException('The page took too long to load in the test browser. Try again in a minute.', previous: $exception);
        }

        if (! $process->successful()) {
            Log::warning('The Playwright fix preview process failed.', [
                'host' => $host,
                'exit_code' => $process->exitCode(),
                'error' => $process->errorOutput(),
            ]);

            throw new RuntimeException('The browser could not run the test. Try again in a minute.');
        }

        try {
            $result = json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The browser test returned invalid data.', previous: $exception);
        }

        if (! is_array($result['before'] ?? null) || ! is_array($result['after'] ?? null)) {
            throw new RuntimeException('The browser test returned an unexpected result.');
        }

        $before = $this->previewRender($result['before']);
        $after = $this->previewRender($result['after']);

        if ($before['navigation_error'] !== null) {
            throw new RuntimeException('The page did not load in the test browser: '.$before['navigation_error']);
        }

        $newErrors = array_values(array_diff($after['errors'], $before['errors']));
        $problemsBefore = ($before['horizontal_overflow'] ? 1 : 0) + count($before['errors']);
        $problemsAfter = ($after['horizontal_overflow'] ? 1 : 0) + count($after['errors']);

        $verdict = match (true) {
            $newErrors !== [] || $after['navigation_error'] !== null => 'breaks',
            $problemsBefore === 0 && $problemsAfter === 0 => 'clean',
            $problemsAfter === 0 => 'works',
            $problemsAfter < $problemsBefore || $after['document_width'] < $before['document_width'] => 'partial',
            default => 'no_change',
        };

        return [
            'before' => $before,
            'after' => $after,
            'resolved_errors' => array_values(array_diff($before['errors'], $after['errors'])),
            'new_errors' => $newErrors,
            'verdict' => $verdict,
        ];
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{navigation_error: ?string, viewport_width: int, document_width: int, horizontal_overflow: bool, overflow_elements: list<array{element: string, width: int, height: int}>, errors: list<string>, broken_resources: int, screenshot: ?string}
     */
    private function previewRender(array $page): array
    {
        $screenshot = $page['screenshot'] ?? null;
        $errors = array_merge(
            is_array($page['page_errors'] ?? null) ? $page['page_errors'] : [],
            is_array($page['console_errors'] ?? null) ? $page['console_errors'] : [],
        );

        return [
            'navigation_error' => is_string($page['navigation_error'] ?? null) ? $page['navigation_error'] : null,
            'viewport_width' => (int) ($page['viewport_width'] ?? 0),
            'document_width' => (int) ($page['document_width'] ?? 0),
            // Wider content that overflow-x: hidden clips (a common fix) no longer makes the page scroll sideways.
            'horizontal_overflow' => (bool) ($page['horizontal_overflow'] ?? false) && (bool) ($page['scrolls_sideways'] ?? true),
            'overflow_elements' => array_values(array_map(fn (array $element): array => [
                'element' => (string) $element['element'],
                'width' => (int) ($element['width'] ?? 0),
                'height' => (int) ($element['height'] ?? 0),
            ], array_filter(
                is_array($page['overflow_elements'] ?? null) ? $page['overflow_elements'] : [],
                fn (mixed $element): bool => is_array($element) && is_string($element['element'] ?? null),
            ))),
            'errors' => array_values(array_unique(array_filter($errors, 'is_string'))),
            'broken_resources' => is_array($page['broken_resources'] ?? null) ? count($page['broken_resources']) : 0,
            // Only plain base64 is passed on, because the page shows it as a data: URL.
            'screenshot' => is_string($screenshot) && preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $screenshot) === 1 ? $screenshot : null,
        ];
    }

    private function validatedHost(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));

        if (
            filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || ! str_contains($host, '.')
        ) {
            throw new WebsiteAuditException('The monitored website has an invalid domain.');
        }

        return $host;
    }

    private function isSameHostHttpUrl(string $url, string $host): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && strtolower(rtrim($parts['host'] ?? '', '.')) === $host
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }
}
