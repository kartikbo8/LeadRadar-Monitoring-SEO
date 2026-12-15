<?php

namespace App\Http\Controllers;

use App\Exceptions\SearchConsoleException;
use App\Exceptions\WebsiteAuditException;
use App\Services\GoogleSearchConsoleService;
use App\Services\WebsiteAuditService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use JsonException;

class SearchConsoleController extends Controller
{
    private const TOKEN_SESSION_KEY = 'google_search_console_token';

    private const STATE_SESSION_KEY = 'google_search_console_oauth_state';

    private const RANKING_TARGET_SESSION_KEY = 'google_search_console_ranking_target';

    /**
     * Selectable report lengths in days. Google keeps about 16 months of Search Console data.
     */
    public const RANGES = [
        '7' => 'Last 7 days',
        '28' => 'Last 28 days',
        '90' => 'Last 3 months',
        '180' => 'Last 6 months',
        '365' => 'Last 12 months',
        '480' => 'Last 16 months',
    ];

    /**
     * Query table filters: minimum impressions => label. Queries seen only a handful of times
     * often show a top rank with no real search volume, so they are hidden by default.
     */
    public const MIN_IMPRESSIONS = [
        '0' => 'All',
        '10' => '10+',
        '50' => '50+',
        '100' => '100+',
    ];

    public const DEFAULT_MIN_IMPRESSIONS = '10';

    /**
     * Query table groups by rounded Google rank: highest rank in the group => label and advice.
     *
     * @var array<int, array{label: string, hint: string}>
     */
    private const RANK_GROUPS = [
        10 => ['label' => 'Rank 1–10 · Google page 1', 'hint' => 'On the first page. Most clicks come from here: keep these pages up to date.'],
        20 => ['label' => 'Rank 11–20 · Google page 2', 'hint' => 'Close to page 1. The quickest wins: improve the content, title and internal links of these pages.'],
        30 => ['label' => 'Rank 21–30 · Google page 3', 'hint' => 'Google sees these as relevant, but they need clearly stronger pages to reach page 1.'],
        PHP_INT_MAX => ['label' => 'Rank 31+ · page 4 and beyond', 'hint' => 'Rarely seen by searchers. Only worth work if the keyword matters to your business.'],
    ];

    /** How long the SEO keywords read from a website are reused before it is crawled again. */
    private const SEO_KEYWORD_CACHE_SECONDS = 3600;

    private const SEO_KEYWORD_SCAN_TIME_LIMIT_SECONDS = 90;

    /** Plot area inside the 800x220 chart view box. */
    private const CHART_LEFT = 56;

    private const CHART_RIGHT = 760;

    private const CHART_TOP = 25;

    private const CHART_BOTTOM = 155;

    public function index(Request $request, GoogleSearchConsoleService $searchConsoleService, WebsiteAuditService $websiteAuditService): View
    {
        $rankingTarget = $this->validatedRankingTarget($request);
        $configured = $searchConsoleService->isConfigured();
        $sites = [];
        $selectedSite = '';
        $selectedQuery = $rankingTarget['query'] ?? '';
        $selectedPage = $rankingTarget['page'] ?? '';
        $range = '28';
        $minImpressions = self::DEFAULT_MIN_IMPRESSIONS;
        $summary = null;
        $rows = [];
        $allRowCount = 0;
        $rankGroups = [];
        $seoKeywords = null;
        $seoKeywordPagesScanned = 0;
        $seoKeywordError = null;
        $trend = [];
        $trendCharts = null;
        $trendHover = [];
        $searchError = $request->session()->get('search_console_error');
        $token = null;

        try {
            $token = $this->storedToken($request);
        } catch (SearchConsoleException $exception) {
            $request->session()->forget(self::TOKEN_SESSION_KEY);
            $searchError = $exception->getMessage();
        }

        if ($configured && $token !== null) {
            try {
                $siteList = $searchConsoleService->listSites($token);
                $token = $siteList['token'];
                $sites = $siteList['sites'];
                $this->storeToken($request, $token);

                if ($request->query->has('site')) {
                    $validated = $request->validate([
                        'site' => ['required', 'string', Rule::in(array_column($sites, 'site_url'))],
                        'range' => ['required', Rule::in(array_map('strval', array_keys(self::RANGES)))],
                        'min_impressions' => ['nullable', Rule::in(array_map('strval', array_keys(self::MIN_IMPRESSIONS)))],
                    ]);

                    $selectedSite = $validated['site'];
                    $range = $validated['range'];
                    $minImpressions = $validated['min_impressions'] ?? self::DEFAULT_MIN_IMPRESSIONS;
                    // Yesterday in the display time zone (India), so the report reaches the day users call yesterday.
                    // Search Console counts days in Pacific time, which is up to 13.5 hours behind: that day can
                    // still be today there, and Google then returns the hours it has so far as fresh data.
                    $endDate = now(config('app.display_timezone'))->subDay();
                    $startDate = $endDate->copy()->subDays((int) $range - 1);
                    $report = $searchConsoleService->searchAnalytics(
                        $token,
                        $selectedSite,
                        $startDate->toDateString(),
                        $endDate->toDateString(),
                        $selectedQuery !== '' ? $selectedQuery : null,
                        $selectedPage !== '' ? $selectedPage : null,
                    );

                    $this->storeToken($request, $report['token']);
                    $summary = $report['summary'];
                    $keywordRows = $this->keywordRows($report['queries'], $report['rows']);
                    $allRowCount = count($keywordRows);
                    $rows = $this->sortedByRank(array_values(array_filter(
                        $keywordRows,
                        fn (array $row): bool => $row['impressions'] >= (int) $minImpressions,
                    )));
                    $rankGroups = $this->rankGroups($rows);

                    // The website is read only on request, as it crawls up to 30 pages; the result is then reused.
                    if ($selectedQuery === '') {
                        $seoKeywordCacheKey = 'seo-meta-keywords:v1:'.sha1($this->websiteForProperty($selectedSite, $report['rows']));

                        if ($request->boolean('seo_keywords') || Cache::has($seoKeywordCacheKey)) {
                            try {
                                set_time_limit(self::SEO_KEYWORD_SCAN_TIME_LIMIT_SECONDS);
                                $keywordPages = Cache::remember(
                                    $seoKeywordCacheKey,
                                    self::SEO_KEYWORD_CACHE_SECONDS,
                                    fn (): array => $this->metaKeywordPages($websiteAuditService->audit($this->websiteForProperty($selectedSite, $report['rows']))),
                                );
                                $seoKeywordPagesScanned = $keywordPages['pages_scanned'];
                                $seoKeywords = $this->seoKeywordReport($keywordPages['keywords'], $report['queries']);
                            } catch (WebsiteAuditException $exception) {
                                $seoKeywordError = $exception->getMessage();
                            }
                        }
                    }
                    // A day without impressions has no ranking; Google reports its position as 0.
                    $trend = array_values(array_filter(
                        $report['trend'] ?? [],
                        fn (array $day): bool => $day['impressions'] > 0,
                    ));
                    $trendCharts = [
                        'position' => $this->trendChart($trend, 'position'),
                        'clicks' => $this->trendChart($trend, 'clicks'),
                        'impressions' => $this->trendChart($trend, 'impressions'),
                    ];
                    $trendHover = $this->trendHoverPoints($trend, $trendCharts);
                }
            } catch (SearchConsoleException $exception) {
                $searchError = $exception->getMessage();
            }
        }

        return view('companies.search-console', compact(
            'configured',
            'sites',
            'selectedSite',
            'selectedQuery',
            'selectedPage',
            'rankingTarget',
            'range',
            'minImpressions',
            'summary',
            'rows',
            'allRowCount',
            'rankGroups',
            'seoKeywords',
            'seoKeywordPagesScanned',
            'seoKeywordError',
            'trend',
            'trendCharts',
            'trendHover',
            'searchError',
            'token',
        ));
    }

    public function connect(Request $request, GoogleSearchConsoleService $searchConsoleService): RedirectResponse
    {
        $rankingTarget = $this->validatedRankingTarget($request);

        if (! $searchConsoleService->isConfigured()) {
            return redirect()
                ->route('search-console.index', $rankingTarget)
                ->with('search_console_error', 'Google Search Console is not configured. Set GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, and GOOGLE_REDIRECT_URI on the server.');
        }

        $callbackOrigin = $this->origin((string) config('services.google.redirect_uri'));

        // The OAuth state lives in this host's session cookie, so start on the host Google returns to (e.g. 127.0.0.1 vs localhost).
        if ($callbackOrigin !== null && $callbackOrigin !== $this->origin($request->getSchemeAndHttpHost())) {
            return redirect()->away($callbackOrigin.$request->getRequestUri());
        }

        if ($rankingTarget === []) {
            $request->session()->forget(self::RANKING_TARGET_SESSION_KEY);
        } else {
            $request->session()->put(self::RANKING_TARGET_SESSION_KEY, $rankingTarget);
        }

        $state = Str::random(64);
        $request->session()->put(self::STATE_SESSION_KEY, $state);

        return redirect()->away($searchConsoleService->authorizationUrl($state));
    }

    public function callback(Request $request, GoogleSearchConsoleService $searchConsoleService): RedirectResponse
    {
        $expectedState = $request->session()->pull(self::STATE_SESSION_KEY);
        $state = $request->query('state');

        abort_unless(
            is_string($expectedState) && is_string($state) && hash_equals($expectedState, $state),
            403,
        );

        $rankingTarget = $request->session()->pull(self::RANKING_TARGET_SESSION_KEY, []);
        $dashboardUrl = route('search-console.index', is_array($rankingTarget) ? $rankingTarget : []);

        if ($request->query->has('error')) {
            return redirect()
                ->to($dashboardUrl)
                ->with('search_console_error', 'Google Search Console access was not granted.');
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            return redirect()
                ->to($dashboardUrl)
                ->with('search_console_error', 'Google did not return an authorization code. Please connect again.');
        }

        try {
            $this->storeToken($request, $searchConsoleService->exchangeAuthorizationCode($code));
        } catch (SearchConsoleException $exception) {
            return redirect()
                ->to($dashboardUrl)
                ->with('search_console_error', $exception->getMessage());
        }

        return redirect()
            ->to($dashboardUrl)
            ->with('status', 'Google Search Console is connected.');
    }

    public function disconnect(Request $request, GoogleSearchConsoleService $searchConsoleService): RedirectResponse
    {
        try {
            $token = $this->storedToken($request);
        } catch (SearchConsoleException) {
            $token = null;
        }

        // The session copy is removed even if Google cannot be reached, so this browser is disconnected either way.
        $revoked = $token === null || $searchConsoleService->revokeToken($token);

        $request->session()->forget([
            self::TOKEN_SESSION_KEY,
            self::RANKING_TARGET_SESSION_KEY,
        ]);

        return redirect()
            ->route('search-console.index')
            ->with('status', $revoked
                ? 'Google Search Console has been disconnected and LeadRadar\'s access was removed at Google.'
                : 'Google Search Console has been disconnected from this browser. Google could not be reached to remove LeadRadar\'s access: remove it at myaccount.google.com/permissions.');
    }

    /**
     * The website address to read SEO keywords from. A URL-prefix property is the address itself;
     * a domain property (sc-domain:example.com) uses the host Google shows most often for it.
     *
     * @param  list<array{query: string, page: string, clicks: float, impressions: float, ctr: float, position: float}>  $pageRows
     */
    private function websiteForProperty(string $siteUrl, array $pageRows): string
    {
        if (! str_starts_with($siteUrl, 'sc-domain:')) {
            return $siteUrl;
        }

        $domain = substr($siteUrl, strlen('sc-domain:'));
        $hostImpressions = [];

        foreach ($pageRows as $row) {
            $host = parse_url($row['page'], PHP_URL_HOST);

            if (is_string($host) && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                $hostImpressions[$host] = ($hostImpressions[$host] ?? 0) + $row['impressions'];
            }
        }

        arsort($hostImpressions);

        return 'https://'.(array_key_first($hostImpressions) ?? $domain).'/';
    }

    /**
     * Groups the keywords in the meta keywords tags of a scanned website by keyword.
     *
     * @param  array{pages_scanned: int, pages: list<array{url: string, title: string, meta_keywords?: list<string>}>}  $audit
     * @return array{pages_scanned: int, keywords: array<string, list<array{url: string, title: string}>>}
     */
    private function metaKeywordPages(array $audit): array
    {
        $keywords = [];

        foreach ($audit['pages'] as $page) {
            foreach ($page['meta_keywords'] ?? [] as $keyword) {
                $keywords[$keyword][] = ['url' => $page['url'], 'title' => $page['title']];
            }
        }

        return ['pages_scanned' => $audit['pages_scanned'], 'keywords' => $keywords];
    }

    /**
     * Matches each SEO keyword against the searches Google reports for the site. A search
     * matches when it contains every word of the keyword, as a word or the start of one
     * ("table" matches "conference tables"), so all the ways people search for it are counted.
     *
     * @param  array<string, list<array{url: string, title: string}>>  $keywordPages
     * @param  list<array{query: string, clicks: float, impressions: float, ctr: float, position: float}>  $queries
     * @return list<array{
     *     keyword: string,
     *     pages: list<array{url: string, title: string}>,
     *     exact: array{query: string, clicks: float, impressions: float, ctr: float, position: float}|null,
     *     impressions: int,
     *     clicks: int,
     *     best_position: float|null,
     *     matches: list<array{query: string, clicks: float, impressions: float, ctr: float, position: float}>
     * }>
     */
    private function seoKeywordReport(array $keywordPages, array $queries): array
    {
        $report = [];

        foreach ($keywordPages as $keyword => $pages) {
            $keyword = (string) $keyword;
            $patterns = array_map(
                static fn (string $word): string => '/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'/u',
                explode(' ', $keyword),
            );
            $matches = array_values(array_filter($queries, static function (array $query) use ($patterns): bool {
                $searchText = mb_strtolower($query['query']);

                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $searchText) !== 1) {
                        return false;
                    }
                }

                return true;
            }));

            usort($matches, static fn (array $first, array $second): int => ($second['impressions'] <=> $first['impressions'])
                ?: ($first['position'] <=> $second['position']));

            $exactMatches = array_values(array_filter(
                $matches,
                static fn (array $query): bool => mb_strtolower($query['query']) === $keyword,
            ));

            $report[] = [
                'keyword' => $keyword,
                'pages' => $pages,
                'exact' => $exactMatches[0] ?? null,
                'impressions' => (int) array_sum(array_column($matches, 'impressions')),
                'clicks' => (int) array_sum(array_column($matches, 'clicks')),
                'best_position' => $matches === [] ? null : (float) min(array_column($matches, 'position')),
                'matches' => $matches,
            ];
        }

        usort($report, static fn (array $first, array $second): int => ($second['impressions'] <=> $first['impressions'])
            ?: strcmp($first['keyword'], $second['keyword']));

        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function storedToken(Request $request): ?array
    {
        $encryptedToken = $request->session()->get(self::TOKEN_SESSION_KEY);

        if (! is_string($encryptedToken)) {
            return null;
        }

        try {
            $token = json_decode(Crypt::decryptString($encryptedToken), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $exception) {
            throw new SearchConsoleException('The saved Google connection could not be read. Please reconnect your account.', previous: $exception);
        }

        if (! is_array($token) || ! is_string($token['access_token'] ?? null)) {
            throw new SearchConsoleException('The saved Google connection is invalid. Please reconnect your account.');
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $token
     */
    private function storeToken(Request $request, array $token): void
    {
        $request->session()->put(
            self::TOKEN_SESSION_KEY,
            Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * Normalized scheme, host and port of a URL, such as "http://localhost:8000".
     */
    private function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $defaultPort = $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.strtolower($parts['host']).($port === $defaultPort ? '' : ':'.$port);
    }

    /**
     * @return array{query: string, page: string}|array{}
     */
    private function validatedRankingTarget(Request $request): array
    {
        if (! $request->query->has('query') && ! $request->query->has('page')) {
            return [];
        }

        return $request->validate([
            'query' => ['required', 'string', 'max:500'],
            'page' => ['required', 'url:http,https', 'max:2048'],
        ]);
    }

    /**
     * Every day's numbers with its spot on each chart, read by the hover tooltip script.
     *
     * @param  list<array{date: string, clicks: float, impressions: float, ctr: float, position: float}>  $trend
     * @param  array<string, array{points: list<array{x: float, y: float, date: string}>}>  $charts
     * @return list<array{x: float, y: array<string, float>, date: string, position: string, clicks: string, impressions: string, ctr: string}>
     */
    private function trendHoverPoints(array $trend, array $charts): array
    {
        $byDate = array_column($trend, null, 'date');
        $hoverPoints = [];

        foreach ($charts['position']['points'] as $index => $point) {
            $day = $byDate[$point['date']];
            $hoverPoints[] = [
                'x' => $point['x'],
                'y' => array_map(static fn (array $chart): float => $chart['points'][$index]['y'], $charts),
                'date' => Carbon::parse($point['date'])->format('D, j M Y'),
                'position' => number_format((float) $day['position'], 1),
                'clicks' => number_format((float) $day['clicks']),
                'impressions' => number_format((float) $day['impressions']),
                'ctr' => number_format((float) $day['ctr'] * 100, 1).'%',
            ];
        }

        return $hoverPoints;
    }

    /**
     * One row per keyword with the position Google reports for the keyword as a whole, as the
     * Queries tab of Search Console does, plus the page shown most often for it.
     *
     * @param  list<array{query: string, clicks: float, impressions: float, ctr: float, position: float}>  $queries
     * @param  list<array{query: string, page: string, clicks: float, impressions: float, ctr: float, position: float}>  $pageRows
     * @return list<array{query: string, page: string, other_pages: int, clicks: float, impressions: float, ctr: float, position: float}>
     */
    private function keywordRows(array $queries, array $pageRows): array
    {
        $pagesByQuery = [];

        foreach ($pageRows as $pageRow) {
            $pagesByQuery[$pageRow['query']][] = $pageRow;
        }

        return array_map(function (array $query) use ($pagesByQuery): array {
            $pages = $pagesByQuery[$query['query']] ?? [];
            usort($pages, fn (array $first, array $second): int => $second['impressions'] <=> $first['impressions']);

            return [
                'query' => $query['query'],
                'page' => $pages[0]['page'] ?? '',
                'other_pages' => max(0, count($pages) - 1),
            ] + $query;
        }, $queries);
    }

    /**
     * Split rank-sorted rows into Google page groups (1–10, 11–20, 21–30, 31+), keeping empty groups
     * so the page can show a zero count for them.
     *
     * @param  list<array{query: string, page: string, other_pages: int, clicks: float, impressions: float, ctr: float, position: float}>  $rows
     * @return list<array{key: string, label: string, hint: string, clicks: int, rows: list<array{query: string, page: string, other_pages: int, clicks: float, impressions: float, ctr: float, position: float}>}>
     */
    private function rankGroups(array $rows): array
    {
        $groups = [];
        $lowestRank = 1;

        foreach (self::RANK_GROUPS as $highestRank => $group) {
            $groupRows = array_values(array_filter($rows, function (array $row) use ($lowestRank, $highestRank): bool {
                $rank = max(1, (int) round($row['position']));

                return $rank >= $lowestRank && $rank <= $highestRank;
            }));
            $groups[] = $group + [
                'key' => $highestRank === PHP_INT_MAX ? "rank-{$lowestRank}-plus" : "rank-{$lowestRank}-{$highestRank}",
                'clicks' => (int) array_sum(array_column($groupRows, 'clicks')),
                'rows' => $groupRows,
            ];
            $lowestRank = $highestRank + 1;
        }

        return $groups;
    }

    /**
     * Order query/page rows the way they rank on Google: best average position first,
     * and among equal positions the one seen most often first.
     *
     * @param  list<array{query: string, page: string, other_pages: int, clicks: float, impressions: float, ctr: float, position: float}>  $rows
     * @return list<array{query: string, page: string, other_pages: int, clicks: float, impressions: float, ctr: float, position: float}>
     */
    private function sortedByRank(array $rows): array
    {
        usort($rows, fn (array $first, array $second): int => [$first['position'], $second['impressions']]
            <=> [$second['position'], $first['impressions']]);

        return $rows;
    }

    /**
     * Plot one daily metric as an SVG line inside an 800x220 view box.
     *
     * Average position is drawn with the best (lowest) value at the top; counts start at zero at the bottom.
     *
     * @param  list<array{date: string, clicks: float, impressions: float, ctr: float, position: float}>  $trend
     * @param  'position'|'clicks'|'impressions'  $metric
     * @return array{
     *     points: list<array{x: float, y: float, date: string, value: float, tooltip: string}>,
     *     polyline: string,
     *     axis_labels: list<array{y: float, text: string}>,
     *     date_labels: list<array{x: float, text: string, anchor: string}>,
     *     show_markers: bool
     * }
     */
    private function trendChart(array $trend, string $metric): array
    {
        if ($trend === []) {
            return ['points' => [], 'polyline' => '', 'axis_labels' => [], 'date_labels' => [], 'show_markers' => false];
        }

        usort($trend, static fn (array $first, array $second): int => strcmp($first['date'], $second['date']));

        $values = array_map(static fn (array $point): float => (float) $point[$metric], $trend);
        $isPosition = $metric === 'position';
        $topValue = $isPosition ? min($values) : max($values);
        $bottomValue = $isPosition ? max($values) : 0.0;
        $valueSpan = $bottomValue - $topValue;
        $firstDay = Carbon::parse($trend[0]['date']);
        $daySpan = max(1, $firstDay->diffInDays(Carbon::parse($trend[count($trend) - 1]['date'])));
        $dateFormat = $daySpan > 120 ? 'M Y' : 'j M';
        $format = static fn (float $value): string => $isPosition ? number_format($value, 1) : number_format($value);
        $points = [];

        foreach ($trend as $point) {
            $value = (float) $point[$metric];
            $x = count($trend) === 1
                ? self::CHART_LEFT + (self::CHART_RIGHT - self::CHART_LEFT) / 2
                : self::CHART_LEFT + ($firstDay->diffInDays(Carbon::parse($point['date'])) / $daySpan) * (self::CHART_RIGHT - self::CHART_LEFT);
            $y = $valueSpan == 0
                ? (self::CHART_TOP + self::CHART_BOTTOM) / 2
                : self::CHART_TOP + (($value - $topValue) / $valueSpan) * (self::CHART_BOTTOM - self::CHART_TOP);

            $points[] = [
                'x' => round($x, 1),
                'y' => round($y, 1),
                'date' => $point['date'],
                'value' => $value,
                'tooltip' => sprintf(
                    '%s: average position %s, %s clicks, %s impressions',
                    Carbon::parse($point['date'])->format('j M Y'),
                    number_format((float) $point['position'], 1),
                    number_format((float) $point['clicks']),
                    number_format((float) $point['impressions']),
                ),
            ];
        }

        $labelSteps = min(5, count($points)) - 1;
        $labelIndexes = $labelSteps === 0 ? [0] : array_values(array_unique(array_map(
            static fn (int $step): int => (int) round($step / $labelSteps * (count($points) - 1)),
            range(0, $labelSteps),
        )));
        $dateLabels = [];

        foreach ($labelIndexes as $position => $index) {
            $dateLabels[] = [
                'x' => $points[$index]['x'],
                'text' => Carbon::parse($points[$index]['date'])->format($dateFormat),
                'anchor' => $position === 0 ? 'start' : ($position === count($labelIndexes) - 1 ? 'end' : 'middle'),
            ];
        }

        return [
            'points' => $points,
            'polyline' => implode(' ', array_map(
                static fn (array $point): string => sprintf('%.1f,%.1f', $point['x'], $point['y']),
                $points,
            )),
            'axis_labels' => [
                ['y' => self::CHART_TOP, 'text' => $format($topValue)],
                ['y' => (self::CHART_TOP + self::CHART_BOTTOM) / 2, 'text' => $format(($topValue + $bottomValue) / 2)],
                ['y' => self::CHART_BOTTOM, 'text' => $format($bottomValue)],
            ],
            'date_labels' => $dateLabels,
            'show_markers' => count($points) <= 31,
        ];
    }
}
