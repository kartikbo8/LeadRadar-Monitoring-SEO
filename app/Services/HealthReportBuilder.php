<?php

namespace App\Services;

use App\Support\HealthIssueAdvice;

/**
 * Turns raw crawl, browser, link and certificate results into the report shown on the
 * Health Monitor page: responsive status, broken links, errors, security checks and fixes.
 */
class HealthReportBuilder
{
    public const VERSION = 3;

    private const SSL_WARNING_DAYS = 30;

    private const SSL_CRITICAL_DAYS = 14;

    /**
     * Analytics, advertising and session-recording hosts. Their scripts often refuse automated
     * browsers (rate limits, bot filters, corporate web filters), and a failure there does not
     * affect what visitors see, so it is reported separately instead of as a website problem.
     * Subdomains match too (www.clarity.ms matches clarity.ms).
     *
     * @var list<string>
     */
    private const TRACKING_HOSTS = [
        'clarity.ms',
        'google-analytics.com',
        'analytics.google.com',
        'googletagmanager.com',
        'doubleclick.net',
        'googlesyndication.com',
        'googleadservices.com',
        'connect.facebook.net',
        'hotjar.com',
        'hotjar.io',
        'bat.bing.com',
        'c.msn.com',
        'snap.licdn.com',
        'px.ads.linkedin.com',
        'ads-twitter.com',
        'analytics.tiktok.com',
        'mixpanel.com',
        'segment.io',
    ];

    /**
     * @param  array<string, mixed>  $audit  WebsiteAuditService::audit() with health checks
     * @param  array<string, mixed>  $browser  PlaywrightResponsiveAuditService::scan()
     * @param  array<string, mixed>  $links  LinkHealthChecker::check()
     * @param  array<string, mixed>  $tls  TlsCertificateChecker::check()
     * @return array{issues: list<array<string, mixed>>, report: array<string, mixed>}
     */
    public function build(string $websiteUrl, array $audit, array $browser, array $links, array $tls): array
    {
        $issues = $audit['health_checks']['issues'];
        $responsive = [];
        $errors = [];
        $brokenResources = [];

        foreach ($browser['pages'] as $page) {
            $url = $page['url'];
            $device = $page['viewport'];
            $status = is_int($page['response_status'] ?? null) ? $page['response_status'] : null;

            if (($page['navigation_error'] ?? null) !== null) {
                $responsive[] = ['url' => $url, 'device' => $device, 'status' => 'failed', 'detail' => 'Did not load: '.$page['navigation_error'], 'elements' => []];
                $issues[] = $this->issue('browser_navigation_failed', 'error', $url, 'The page did not finish loading: '.$page['navigation_error'], $device);
            } elseif ($status !== null && $status >= 400) {
                $responsive[] = ['url' => $url, 'device' => $device, 'status' => 'failed', 'detail' => 'Returned HTTP '.$status, 'elements' => []];
                $issues[] = $this->issue('browser_http_error', 'error', $url, 'The page returned HTTP '.$status.'.', $device);
            } elseif ($page['horizontal_overflow'] ?? false) {
                $extra = max(0, (int) ($page['document_width'] ?? 0) - (int) ($page['viewport_width'] ?? 0));
                $elements = array_column($page['overflow_elements'] ?? [], 'element');
                $responsive[] = [
                    'url' => $url,
                    'device' => $device,
                    'status' => 'overflow',
                    'detail' => 'Content is '.$extra.'px wider than the '.($page['viewport_width'] ?? '?').'px screen, so the page scrolls sideways.',
                    'elements' => $elements,
                    'screen' => [
                        'width' => (int) ($page['viewport_width'] ?? 0),
                        'height' => (int) ($page['viewport_height'] ?? 0),
                        'page_width' => (int) ($page['document_width'] ?? 0),
                    ],
                    'element_sizes' => array_values(array_map(fn (array $element): array => [
                        'element' => (string) $element['element'],
                        'width' => (int) ($element['width'] ?? 0),
                        'height' => (int) ($element['height'] ?? 0),
                        'right' => (int) ($element['right'] ?? 0),
                    ], array_filter($page['overflow_elements'] ?? [], fn (mixed $element): bool => is_array($element) && isset($element['element'])))),
                    // Index of the saved screenshot file for this render (see RunMonitoredSiteHealthCheck).
                    'screenshot' => is_int($page['screenshot'] ?? null) ? $page['screenshot'] : null,
                ];
                $issues[] = $this->issue(
                    'horizontal_overflow',
                    'warning',
                    $url,
                    'Content is '.$extra.'px wider than the '.$device.' screen'.($elements !== [] ? ' (caused by: '.implode(', ', array_slice($elements, 0, 3)).')' : '').'.',
                    $device,
                );
            } else {
                $responsive[] = ['url' => $url, 'device' => $device, 'status' => 'ok', 'detail' => 'Fits the screen', 'elements' => []];
            }

            foreach (array_unique(array_merge($page['page_errors'] ?? [], $page['console_errors'] ?? [])) as $message) {
                $errors[$message] ??= ['message' => $message, 'pages' => [], 'devices' => []];
                $errors[$message]['pages'][$url] = $url;
                $errors[$message]['devices'][$device] = $device;
            }

            foreach ($page['broken_resources'] ?? [] as $resource) {
                $key = $resource['url'];
                $brokenResources[$key] ??= $resource + ['pages' => []];
                $brokenResources[$key]['pages'][$url] = $url;
            }
        }

        foreach ($errors as $error) {
            $issues[] = $this->issue('browser_javascript_error', 'warning', array_values($error['pages'])[0], 'JavaScript error: '.$error['message'], implode(', ', $error['devices']));
        }

        $trackingResources = array_filter($brokenResources, fn (array $resource): bool => $this->isTrackingUrl($resource['url']));
        $brokenResources = array_diff_key($brokenResources, $trackingResources);

        foreach ($brokenResources as $resource) {
            $reason = $resource['status'] !== null ? 'HTTP '.$resource['status'] : $resource['error'];
            $issues[] = $this->issue('browser_resource_failed', 'warning', array_values($resource['pages'])[0], 'A '.$resource['type'].' failed to load ('.$reason.'): '.$resource['url']);
        }

        foreach ($links['broken'] as $link) {
            $issues[] = $this->issue('broken_link', 'error', $link['found_on'], $link['reason'].' Link: '.$link['url']);
        }

        foreach ($browser['offsite_navigations'] ?? [] as $navigation) {
            $issues[] = $this->issue('offsite_redirect', 'error', $navigation['from'], 'The page tried to navigate the visitor to '.$navigation['to'].'.');
        }

        if (! $tls['valid']) {
            $issues[] = $this->issue('ssl_invalid', 'error', $websiteUrl, $tls['error']);
        } elseif ($tls['days_remaining'] !== null && $tls['days_remaining'] < self::SSL_WARNING_DAYS) {
            $issues[] = $this->issue('ssl_expiring', $tls['days_remaining'] < self::SSL_CRITICAL_DAYS ? 'error' : 'warning', $websiteUrl, 'The SSL certificate expires in '.$tls['days_remaining'].' day(s).');
        }

        $issues = array_map(fn (array $issue): array => $issue + ['fix' => HealthIssueAdvice::fix($issue['code'])], $issues);
        $security = $this->securityChecks($issues, $tls, $audit, $browser);
        $scanPages = array_values(array_map(
            static fn (array $page): array => $page + ['audits' => []],
            array_filter(
                $browser['pages'],
                static fn (array $page): bool => ($page['viewport'] ?? null) === 'desktop' && is_array($page['audits'] ?? null),
            ),
        ));
        $performancePages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['performance'] ?? []), $scanPages);
        $accessibilityPages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['accessibility'] ?? []), $scanPages);
        $schemaPages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['schema'] ?? []), $scanPages);
        $analyticsPages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['analytics'] ?? []), $scanPages);
        $qualityPages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['quality'] ?? []), $scanPages);
        $securityPages = array_map(static fn (array $page): array => ['url' => $page['url']] + ($page['audits']['security'] ?? []), $scanPages);
        $qualityBrokenResources = array_values(array_map(static fn (array $resource): array => [
            'url' => $resource['url'],
            'type' => $resource['type'],
            'status' => $resource['status'],
            'error' => $resource['error'],
            'pages' => array_values($resource['pages']),
        ], $brokenResources));
        $blockedTrackingResources = array_values(array_map(static fn (array $resource): array => [
            'url' => $resource['url'],
            'type' => $resource['type'],
            'status' => $resource['status'],
            'error' => $resource['error'],
            'pages' => array_values($resource['pages']),
        ], $trackingResources));
        $qualityPageErrors = array_values(array_map(static fn (array $error): array => [
            'message' => $error['message'],
            'pages' => array_values($error['pages']),
            'devices' => array_values($error['devices']),
        ], $errors));
        $canonicalCounts = array_count_values(array_filter(array_column($audit['pages'], 'canonical')));
        $titleCounts = array_count_values(array_column($audit['pages'], 'title'));
        $urlKeys = array_map(static function (array $page): string {
            $host = strtolower((string) parse_url($page['url'], PHP_URL_HOST));
            $path = rtrim(parse_url($page['url'], PHP_URL_PATH) ?: '/', '/') ?: '/';

            return $host.$path;
        }, $audit['pages']);
        $urlCounts = array_count_values($urlKeys);
        $technicalPages = array_map(static function (array $page) use ($audit, $canonicalCounts, $titleCounts, $urlCounts): array {
            $path = parse_url($page['url'], PHP_URL_PATH) ?: '/';
            $host = strtolower((string) parse_url($page['url'], PHP_URL_HOST));
            $pathKey = rtrim($path, '/') ?: '/';
            $urlKey = $host.$pathKey;
            $disallowed = array_filter(
                $audit['health_checks']['crawl_files']['robots']['disallow_paths'] ?? [],
                static function (string $rule) use ($path): bool {
                    if ($rule === '') {
                        return false;
                    }
                    $endAnchored = str_ends_with($rule, '$');
                    $pattern = '#^'.str_replace('\\*', '.*', preg_quote($endAnchored ? substr($rule, 0, -1) : $rule, '#')).($endAnchored ? '$' : '').'#';

                    return preg_match($pattern, $path) === 1;
                },
            );

            return [
                'url' => $page['url'],
                'title' => $page['title'],
                'duplicate_url' => ($urlCounts[$urlKey] ?? 0) > 1,
                'canonical' => $page['canonical'] ?? null,
                'canonical_duplicate' => is_string($page['canonical'] ?? null) && ($canonicalCounts[$page['canonical']] ?? 0) > 1,
                'duplicate_title' => ($titleCounts[$page['title']] ?? 0) > 1,
                'robots' => implode(' · ', array_filter([$page['robots'] ?? '', $page['x_robots_tag'] ?? ''])),
                'noindex' => str_contains(strtolower((string) ($page['robots'] ?? '').' '.($page['x_robots_tag'] ?? '')), 'noindex'),
                'h1_count' => $page['h1_count'] ?? 0,
                'robots_disallowed' => $disallowed !== [],
            ];
        }, $audit['pages']);
        $median = static function (array $values): int|float|null {
            $values = array_values(array_filter($values, static fn (mixed $value): bool => is_int($value) || is_float($value)));
            sort($values);

            if ($values === []) {
                return null;
            }

            $middle = intdiv(count($values), 2);

            $value = count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;

            return is_float($value) ? round($value, 3) : (int) $value;
        };
        $allGa4Ids = array_values(array_unique(array_merge(...array_map(static fn (array $page): array => $page['ga4_ids'] ?? [], $analyticsPages ?: [[]]))));
        $allGtmIds = array_values(array_unique(array_merge(...array_map(static fn (array $page): array => $page['gtm_ids'] ?? [], $analyticsPages ?: [[]]))));
        $mixedContentCount = array_sum(array_map(static fn (array $page): int => count($page['mixed_content'] ?? []), $securityPages));
        $sensitiveMarkerCount = array_sum(array_map(static fn (array $page): int => count($page['exposed_sensitive_markers'] ?? []), $securityPages));
        $insecureFormCount = array_sum(array_map(static fn (array $page): int => count(array_filter(
            $page['forms'] ?? [],
            static fn (array $form): bool => ! ($form['secure'] ?? false),
        )), $securityPages));
        $postFormsWithoutCsrf = array_sum(array_map(static fn (array $page): int => count(array_filter(
            $page['forms'] ?? [],
            static fn (array $form): bool => ($form['method'] ?? '') === 'POST'
                && ! ($form['csrf_token_present'] ?? false)
                && strtolower((string) parse_url($form['action'] ?? '', PHP_URL_HOST)) === strtolower((string) parse_url($page['url'], PHP_URL_HOST)),
        )), $securityPages));
        $security[] = [
            'label' => 'Mixed content',
            'status' => $mixedContentCount > 0 ? 'fail' : 'pass',
            'detail' => $mixedContentCount > 0 ? "{$mixedContentCount} HTTP resources load inside HTTPS pages." : 'No HTTP resources were found on HTTPS pages.',
            'fix' => $mixedContentCount > 0 ? 'Change each resource URL to HTTPS or remove it.' : null,
        ];
        $security[] = [
            'label' => 'Exposed secret patterns',
            'status' => $sensitiveMarkerCount > 0 ? 'fail' : 'pass',
            'detail' => $sensitiveMarkerCount > 0 ? "{$sensitiveMarkerCount} private-key or cloud access-key pattern(s) were found in page source." : 'No private-key or AWS access-key patterns were found in page source.',
            'fix' => $sensitiveMarkerCount > 0 ? 'Remove the exposed credential, rotate it immediately, and check access logs.' : null,
        ];
        $security[] = [
            'label' => 'Forms use HTTPS',
            'status' => $insecureFormCount > 0 ? 'fail' : 'pass',
            'detail' => $insecureFormCount > 0 ? "{$insecureFormCount} form(s) submit over HTTP." : 'All scanned forms submit over HTTPS or the page uses HTTPS.',
            'fix' => $insecureFormCount > 0 ? 'Set the form action to an HTTPS endpoint.' : null,
        ];
        $security[] = [
            'label' => 'POST forms include a CSRF token',
            'status' => $postFormsWithoutCsrf > 0 ? 'warn' : 'pass',
            'detail' => $postFormsWithoutCsrf > 0 ? "{$postFormsWithoutCsrf} same-site POST form(s) have no obvious CSRF token field." : 'No same-site POST form without an obvious CSRF token was found.',
            'fix' => $postFormsWithoutCsrf > 0 ? 'Protect state-changing forms with a CSRF token and validate it on the server.' : null,
        ];
        $okRenders = count(array_filter($responsive, fn (array $row): bool => $row['status'] === 'ok'));
        $pagesTested = array_unique(array_column($responsive, 'url'));
        $pagesWithProblems = array_unique(array_column(array_filter($responsive, fn (array $row): bool => $row['status'] !== 'ok'), 'url'));

        return [
            'issues' => $issues,
            'report' => [
                'version' => self::VERSION,
                'summary' => [
                    'responsive_ok' => $okRenders,
                    'responsive_total' => count($responsive),
                    'pages_tested' => count($pagesTested),
                    'pages_responsive' => count($pagesTested) - count($pagesWithProblems),
                    'broken_links' => count($links['broken']),
                    'links_checked' => $links['checked'],
                    'errors' => count($errors) + count($brokenResources),
                    'security_problems' => count(array_filter($security, fn (array $check): bool => in_array($check['status'], ['fail', 'warn'], true))),
                    'security_failures' => count(array_filter($security, fn (array $check): bool => $check['status'] === 'fail')),
                ],
                'responsive' => $responsive,
                'links' => $links,
                'errors' => $qualityPageErrors,
                'broken_resources' => $qualityBrokenResources,
                'tracking_resources' => $blockedTrackingResources,
                'security' => $security,
                'scans' => [
                    'technical-seo' => [
                        'pages' => $technicalPages,
                        'crawl_files' => $audit['health_checks']['crawl_files'] ?? null,
                        'links' => $links,
                    ],
                    'performance' => [
                        'pages' => $performancePages,
                        'median_ttfb_ms' => $median(array_column($performancePages, 'ttfb_ms')),
                        'median_fcp_ms' => $median(array_column($performancePages, 'fcp_ms')),
                        'median_lcp_ms' => $median(array_column($performancePages, 'lcp_ms')),
                        'median_inp_ms' => $median(array_column($performancePages, 'inp_ms')),
                        'median_cls' => $median(array_column($performancePages, 'cls')),
                        'interaction_sample_count' => count(array_filter(array_column($performancePages, 'inp_ms'), static fn (mixed $value): bool => is_int($value))),
                    ],
                    'accessibility' => ['pages' => $accessibilityPages],
                    'schema' => ['pages' => $schemaPages],
                    'security' => ['pages' => $securityPages, 'checks' => $security],
                    'analytics' => [
                        'pages' => $analyticsPages,
                        'ga4_ids' => $allGa4Ids,
                        'gtm_ids' => $allGtmIds,
                        'duplicate_ga4_tags' => array_sum(array_map(static fn (array $page): int => $page['duplicate_ga4_tags'] ?? 0, $analyticsPages)),
                        'duplicate_gtm_tags' => array_sum(array_map(static fn (array $page): int => $page['duplicate_gtm_tags'] ?? 0, $analyticsPages)),
                    ],
                    'quality' => [
                        'pages' => $qualityPages,
                        'broken_resources' => $qualityBrokenResources,
                        'javascript_errors' => $qualityPageErrors,
                        'broken_links' => $links['broken'],
                    ],
                ],
                'precautions' => $this->precautions($issues),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @param  array<string, mixed>  $tls
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>  $browser
     * @return list<array{label: string, status: string, detail: string, fix: string|null}>
     */
    private function securityChecks(array $issues, array $tls, array $audit, array $browser): array
    {
        $codes = array_count_values(array_column($issues, 'code'));
        $has = fn (string $code): bool => isset($codes[$code]);
        $check = fn (string $label, bool $problem, string $problemStatus, string $okDetail, string $problemDetail, string $code): array => [
            'label' => $label,
            'status' => $problem ? $problemStatus : 'pass',
            'detail' => $problem ? $problemDetail : $okDetail,
            'fix' => $problem ? HealthIssueAdvice::fix($code) : null,
        ];

        $sslStatus = match (true) {
            ! $tls['valid'] => 'fail',
            $tls['days_remaining'] < self::SSL_CRITICAL_DAYS => 'fail',
            $tls['days_remaining'] < self::SSL_WARNING_DAYS => 'warn',
            default => 'pass',
        };

        $checks = [
            $check('HTTPS everywhere', $has('https_not_used'), 'fail', 'All scanned pages use HTTPS.', 'Some pages load over plain HTTP.', 'https_not_used'),
            [
                'label' => 'SSL certificate',
                'status' => $sslStatus,
                'detail' => $tls['valid']
                    ? 'Valid until '.date('M j, Y', strtotime($tls['expires_at'])).' ('.$tls['days_remaining'].' days left)'.($tls['issuer'] ? ', issued by '.$tls['issuer'] : '').'.'
                    : $tls['error'],
                'fix' => match ($sslStatus) {
                    'pass' => null,
                    'warn' => HealthIssueAdvice::fix('ssl_expiring'),
                    default => HealthIssueAdvice::fix($tls['valid'] ? 'ssl_expiring' : 'ssl_invalid'),
                },
            ],
            $check('Hacked / defacement text', $has('possible_defacement_text'), 'fail', 'No "hacked by" style messages found.', 'Wording typical of a defaced site was found.', 'possible_defacement_text'),
            $check('Spam content (pharma, casino, etc.)', $has('spam_content'), 'fail', 'No spam keywords found in page text.', 'Spam keywords were found; see findings below.', 'spam_content'),
            $check('Hidden outbound links', $has('hidden_external_links'), 'fail', 'No hidden links to other sites found.', 'Hidden links to other sites were found.', 'hidden_external_links'),
            $check('Malicious redirects', $has('offsite_redirect'), 'fail', 'No page tried to send visitors to another site.', 'A page tried to redirect visitors to another site.', 'offsite_redirect'),
            $check('Encoded / packed scripts', $has('obfuscated_script'), 'warn', 'No obfuscated inline scripts found.', 'Inline scripts with encoded code were found.', 'obfuscated_script'),
            $check('HSTS (force HTTPS)', $has('missing_hsts'), 'warn', 'Strict-Transport-Security header is set.', 'Strict-Transport-Security header is missing.', 'missing_hsts'),
            $check('Clickjacking protection', $has('missing_frame_protection'), 'warn', 'Frame protection header is set.', 'No X-Frame-Options or frame-ancestors rule.', 'missing_frame_protection'),
            $check('Content-Security-Policy', $has('missing_csp'), 'warn', 'A Content-Security-Policy header is set.', 'No Content-Security-Policy header.', 'missing_csp'),
            $check('MIME sniffing protection', $has('missing_nosniff'), 'warn', 'X-Content-Type-Options: nosniff is set.', 'X-Content-Type-Options: nosniff is missing.', 'missing_nosniff'),
        ];

        $scriptHosts = $audit['health_checks']['script_hosts'] ?? [];

        foreach ($browser['external_hosts'] ?? [] as $external) {
            if (in_array('script', $external['types'], true)) {
                $scriptHosts[] = $external['host'];
            }
        }

        $scriptHosts = array_values(array_unique($scriptHosts));
        sort($scriptHosts);

        $checks[] = [
            'label' => 'Third-party scripts',
            'status' => 'info',
            'detail' => $scriptHosts === []
                ? 'No scripts are loaded from other domains.'
                : count($scriptHosts).' outside domain(s) run code on your site: '.implode(', ', $scriptHosts).'.',
            'fix' => $scriptHosts === [] ? null : 'Check that you recognise every domain in this list. An unknown script domain can mean injected code; remove anything your team did not add.',
        ];

        return $checks;
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @return list<array{code: string, title: string, fix: string, count: int, severity: string}>
     */
    private function precautions(array $issues): array
    {
        $grouped = [];

        foreach ($issues as $issue) {
            if ($issue['fix'] === null) {
                continue;
            }

            $grouped[$issue['code']] ??= [
                'code' => $issue['code'],
                'title' => HealthIssueAdvice::title($issue['code']),
                'fix' => $issue['fix'],
                'count' => 0,
                'severity' => 'warning',
            ];
            $grouped[$issue['code']]['count']++;

            if ($issue['severity'] === 'error') {
                $grouped[$issue['code']]['severity'] = 'error';
            }
        }

        usort($grouped, fn (array $a, array $b): int => [$a['severity'] === 'error' ? 0 : 1, -$a['count']] <=> [$b['severity'] === 'error' ? 0 : 1, -$b['count']]);

        return $grouped;
    }

    private function isTrackingUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach (self::TRACKING_HOSTS as $trackingHost) {
            if ($host === $trackingHost || str_ends_with($host, '.'.$trackingHost)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{code: string, severity: string, page: string, message: string, device?: string}
     */
    private function issue(string $code, string $severity, string $page, string $message, ?string $device = null): array
    {
        $issue = ['code' => $code, 'severity' => $severity, 'page' => $page, 'message' => $message];

        if ($device !== null) {
            $issue['device'] = $device;
        }

        return $issue;
    }
}
