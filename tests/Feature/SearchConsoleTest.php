<?php

use App\Exceptions\SearchConsoleException;
use App\Models\User;
use App\Services\GoogleSearchConsoleService;
use App\Services\PublicHostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // The tools are only available to signed-in users.
    $this->actingAs(User::factory()->make());
});

function configuredGoogleSearchConsole(): void
{
    config([
        'services.google.client_id' => 'client-id',
        'services.google.client_secret' => 'client-secret',
        'services.google.redirect_uri' => config('app.url').'/search-console/callback',
    ]);
}

function validSearchConsoleToken(): array
{
    return [
        'access_token' => 'access-token',
        'created' => time(),
        'expires_in' => 3600,
    ];
}

it('shows setup steps without requiring a paid SEO provider', function () {
    config([
        'services.google.client_id' => null,
        'services.google.client_secret' => null,
        'services.google.redirect_uri' => null,
    ]);

    $this->get('/search-console')
        ->assertOk()
        ->assertSeeText('Connect Google Search Console')
        ->assertSeeText('GOOGLE_CLIENT_ID')
        ->assertSeeText('No paid SEO API is used.');
});

it('starts read-only Google OAuth with a session-bound state value', function () {
    configuredGoogleSearchConsole();

    $response = $this->get('/search-console/connect')->assertRedirect();
    $authorizationUrl = $response->headers->get('Location');

    expect($authorizationUrl)->toContain('accounts.google.com')
        ->and($authorizationUrl)->toContain('webmasters.readonly')
        ->and($authorizationUrl)->toContain('state=');

    $response->assertSessionHas('google_search_console_oauth_state');
});

it('moves the Google connect step to the callback address so the browser keeps the same session', function () {
    configuredGoogleSearchConsole();

    $this->get('http://127.0.0.1:8123/search-console/connect?query=chairs&page=https%3A%2F%2Fexample.com%2Fchairs')
        ->assertRedirect(config('app.url').'/search-console/connect?query=chairs&page=https%3A%2F%2Fexample.com%2Fchairs')
        ->assertSessionMissing('google_search_console_oauth_state');
});

it('preserves the selected keyword and page while connecting Google', function () {
    configuredGoogleSearchConsole();
    $target = [
        'query' => 'office chairs',
        'page' => 'https://example.com/chairs',
    ];

    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')
        ->once()
        ->andReturn(true);
    $searchConsoleService->shouldReceive('authorizationUrl')
        ->once()
        ->withArgs(fn (string $state): bool => strlen($state) === 64)
        ->andReturn('https://accounts.google.com/oauth');

    $connectResponse = $this->get(route('search-console.connect', $target))
        ->assertRedirect('https://accounts.google.com/oauth')
        ->assertSessionHas('google_search_console_ranking_target', $target);

    $state = $connectResponse->getSession()->get('google_search_console_oauth_state');

    $searchConsoleService->shouldReceive('exchangeAuthorizationCode')
        ->once()
        ->with('sample-code')
        ->andReturn(validSearchConsoleToken());

    $this->get(route('search-console.callback', [
        'state' => $state,
        'code' => 'sample-code',
    ]))
        ->assertRedirect(route('search-console.index', $target))
        ->assertSessionHas('status', 'Google Search Console is connected.');
});

it('rejects an OAuth callback with a mismatched state', function () {
    $this->withSession(['google_search_console_oauth_state' => 'expected-state'])
        ->get('/search-console/callback?state=wrong-state&code=sample')
        ->assertForbidden();
});

it('stores OAuth tokens encrypted in the session', function () {
    configuredGoogleSearchConsole();
    $token = ['access_token' => 'sensitive-access-token', 'expires_in' => 3600];

    $this->mock(GoogleSearchConsoleService::class)
        ->shouldReceive('exchangeAuthorizationCode')
        ->once()
        ->with('sample-code')
        ->andReturn($token);

    $response = $this->withSession(['google_search_console_oauth_state' => 'valid-state'])
        ->get('/search-console/callback?state=valid-state&code=sample-code')
        ->assertRedirect(route('search-console.index'))
        ->assertSessionHas('status', 'Google Search Console is connected.');

    $storedToken = $response->getSession()->get('google_search_console_token');

    expect($storedToken)->toBeString()
        ->and($storedToken)->not->toContain('sensitive-access-token')
        ->and(json_decode(Crypt::decryptString($storedToken), true))->toBe($token);
});

it('shows authorized query, ranking page, and performance metrics for a selected property', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')
        ->once()
        ->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')
        ->once()
        ->with($token)
        ->andReturn([
            'token' => $token,
            'sites' => [[
                'site_url' => 'sc-domain:example.com',
                'permission_level' => 'siteOwner',
            ]],
        ]);
    $searchConsoleService->shouldReceive('searchAnalytics')
        ->once()
        ->with($token, 'sc-domain:example.com', '2026-10-19', '2026-11-15', null, null)
        ->andReturn([
            'token' => $token,
            'summary' => [
                'clicks' => 125,
                'impressions' => 2300,
                'ctr' => 0.0543,
                'position' => 12.7,
            ],
            'rows' => [[
                'query' => 'bulk packaging boxes',
                'page' => 'https://example.com/boxes',
                'clicks' => 40,
                'impressions' => 1900,
                'ctr' => 0.021,
                'position' => 14.6,
            ], [
                'query' => 'industrial packaging supplier',
                'page' => 'https://example.com/packaging',
                'clicks' => 24,
                'impressions' => 380,
                'ctr' => 0.0632,
                'position' => 4.2,
            ]],
            'queries' => [
                ['query' => 'bulk packaging boxes', 'clicks' => 40, 'impressions' => 1900, 'ctr' => 0.021, 'position' => 14.6],
                ['query' => 'industrial packaging supplier', 'clicks' => 24, 'impressions' => 380, 'ctr' => 0.0632, 'position' => 4.2],
            ],
        ]);

    $encryptedToken = Crypt::encryptString(json_encode($token));

    $this->withSession(['google_search_console_token' => $encryptedToken])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28')
        ->assertOk()
        ->assertSeeTextInOrder([
            '1', 'Rank 1–10 · Google page 1', '24 clicks', '1', 'Rank 11–20 · Google page 2', '40 clicks', '0', 'Rank 21–30 · Google page 3', '0 clicks', '0', 'Rank 31+', '0 clicks',
            'Rank 1–10 · Google page 1 · 1 keyword · 24 clicks', '#4', 'avg 4.2', 'industrial packaging supplier',
            'Rank 11–20 · Google page 2 · 1 keyword · 40 clicks', '#15', 'avg 14.6', 'bulk packaging boxes',
        ])
        ->assertDontSeeText('Rank 21–30 · Google page 3 · ')
        ->assertSeeText('https://example.com/packaging')
        ->assertSeeText('125')
        ->assertSeeText('2,300')
        ->assertSeeText('Average position is not a fixed rank');
});

it('hides queries seen fewer than 10 times unless the user picks another filter', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')->andReturn([
        'token' => $token,
        'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
    ]);
    $searchConsoleService->shouldReceive('searchAnalytics')->twice()->andReturn([
        'token' => $token,
        'summary' => ['clicks' => 30, 'impressions' => 400, 'ctr' => 0.075, 'position' => 6.0],
        'rows' => [
            ['query' => 'office chairs', 'page' => 'https://example.com/chairs', 'clicks' => 30, 'impressions' => 397, 'ctr' => 0.0756, 'position' => 6.4],
            ['query' => '12x20', 'page' => 'https://example.com/tables', 'clicks' => 0, 'impressions' => 3, 'ctr' => 0.0, 'position' => 1.0],
        ],
        'queries' => [
            ['query' => 'office chairs', 'clicks' => 30, 'impressions' => 397, 'ctr' => 0.0756, 'position' => 6.4],
            ['query' => '12x20', 'clicks' => 0, 'impressions' => 3, 'ctr' => 0.0, 'position' => 1.0],
        ],
    ]);
    $session = ['google_search_console_token' => Crypt::encryptString(json_encode($token))];

    $this->withSession($session)
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28')
        ->assertOk()
        ->assertSeeText('office chairs')
        ->assertDontSeeText('12x20')
        ->assertSeeText('1 hidden with fewer than 10 impressions');

    $this->withSession($session)
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28&min_impressions=0')
        ->assertOk()
        ->assertSeeTextInOrder(['12x20', 'office chairs'])
        ->assertSeeText('Showing 2 of 2');
});

it('explains instead of graphing rank 0 when Google never showed the page for the keyword', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')->andReturn([
        'token' => $token,
        'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
    ]);
    $searchConsoleService->shouldReceive('searchAnalytics')->once()->andReturn([
        'token' => $token,
        'summary' => ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0],
        'rows' => [],
        'queries' => [],
        'trend' => [
            ['date' => '2026-11-14', 'clicks' => 0.0, 'impressions' => 0.0, 'ctr' => 0.0, 'position' => 0.0],
            ['date' => '2026-11-15', 'clicks' => 0.0, 'impressions' => 0.0, 'ctr' => 0.0, 'position' => 0.0],
        ],
    ]);

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode($token))])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=7&query=furniture&page='.urlencode('https://example.com/'))
        ->assertOk()
        ->assertSeeText('No daily ranking data for this page and keyword')
        ->assertSeeText('Google did not show https://example.com/ for "furniture" in this period')
        ->assertDontSee('data-trend-hover=', false)
        ->assertSee('href="'.e(route('search-console.index', ['site' => 'sc-domain:example.com', 'range' => '7', 'min_impressions' => '10'])).'"', false);
});

it('renders a daily average-position graph for the exact query and page', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->once()->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')
        ->once()
        ->with($token)
        ->andReturn([
            'token' => $token,
            'sites' => [[
                'site_url' => 'sc-domain:example.com',
                'permission_level' => 'siteOwner',
            ]],
        ]);
    $searchConsoleService->shouldReceive('searchAnalytics')
        ->once()
        ->with($token, 'sc-domain:example.com', '2026-11-09', '2026-11-15', 'office chairs', 'https://example.com/chairs')
        ->andReturn([
            'token' => $token,
            'summary' => [
                'clicks' => 12,
                'impressions' => 220,
                'ctr' => 0.0545,
                'position' => 4.5,
            ],
            'rows' => [[
                'query' => 'office chairs',
                'page' => 'https://example.com/chairs',
                'clicks' => 12,
                'impressions' => 220,
                'ctr' => 0.0545,
                'position' => 4.5,
            ]],
            'queries' => [
                ['query' => 'office chairs', 'clicks' => 12, 'impressions' => 220, 'ctr' => 0.0545, 'position' => 4.5],
            ],
            'trend' => [
                ['date' => '2026-11-07', 'clicks' => 2.0, 'impressions' => 40.0, 'ctr' => 0.05, 'position' => 5.2],
                ['date' => '2026-11-08', 'clicks' => 3.0, 'impressions' => 60.0, 'ctr' => 0.05, 'position' => 4.2],
                ['date' => '2026-11-09', 'clicks' => 1.0, 'impressions' => 20.0, 'ctr' => 0.05, 'position' => 3.8],
            ],
        ]);

    $this->withSession([
        'google_search_console_token' => Crypt::encryptString(json_encode($token)),
    ])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=7&query=office+chairs&page=https%3A%2F%2Fexample.com%2Fchairs')
        ->assertOk()
        ->assertSeeText('Daily Google average position')
        ->assertSeeText('office chairs')
        ->assertSeeText('https://example.com/chairs')
        ->assertSeeText('7 Nov')
        ->assertSee('polyline points=', false)
        ->assertSeeText('Lower is better')
        ->assertSeeTextInOrder(['7 Nov', '8 Nov', '9 Nov']);
});

it('graphs the whole website over a longer chosen period', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->once()->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')
        ->once()
        ->andReturn([
            'token' => $token,
            'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
        ]);
    $searchConsoleService->shouldReceive('searchAnalytics')
        ->once()
        ->with($token, 'sc-domain:example.com', '2025-11-16', '2026-11-15', null, null)
        ->andReturn([
            'token' => $token,
            'summary' => ['clicks' => 40, 'impressions' => 900, 'ctr' => 0.044, 'position' => 11.2],
            'rows' => [],
            'queries' => [],
            'trend' => [
                ['date' => '2025-11-14', 'clicks' => 1.0, 'impressions' => 20.0, 'ctr' => 0.05, 'position' => 14.0],
                ['date' => '2026-05-14', 'clicks' => 2.0, 'impressions' => 40.0, 'ctr' => 0.05, 'position' => 11.0],
                ['date' => '2026-11-13', 'clicks' => 4.0, 'impressions' => 60.0, 'ctr' => 0.067, 'position' => 8.5],
            ],
        ]);

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode($token))])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=365')
        ->assertOk()
        ->assertSeeText('Google ranking over time')
        ->assertSeeTextInOrder(['Average position', 'Clicks per day', 'Impressions per day'])
        ->assertSeeText('Nov 2025')
        ->assertSee('data-trend-hover=', false)
        ->assertSee('Fri, 14 Nov 2025', false)
        ->assertSee('aria-current="true"', false)
        ->assertSee('range=480', false)
        ->assertSee('polyline points=', false);
});

it('shows an honest empty state when Search Console has no daily ranking data', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->once()->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')
        ->once()
        ->with($token)
        ->andReturn([
            'token' => $token,
            'sites' => [[
                'site_url' => 'sc-domain:example.com',
                'permission_level' => 'siteOwner',
            ]],
        ]);
    $searchConsoleService->shouldReceive('searchAnalytics')
        ->once()
        ->with($token, 'sc-domain:example.com', '2026-11-09', '2026-11-15', 'office chairs', 'https://example.com/chairs')
        ->andReturn([
            'token' => $token,
            'summary' => ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0],
            'rows' => [],
            'queries' => [],
            'trend' => [],
        ]);

    $this->withSession([
        'google_search_console_token' => Crypt::encryptString(json_encode($token)),
    ])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=7&query=office+chairs&page=https%3A%2F%2Fexample.com%2Fchairs')
        ->assertOk()
        ->assertSeeText('No daily ranking data for this page and keyword')
        ->assertDontSee('polyline points=', false);
});

it('does not request data for a property the Google account cannot access', function () {
    configuredGoogleSearchConsole();
    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->once()->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')
        ->once()
        ->with($token)
        ->andReturn([
            'token' => $token,
            'sites' => [[
                'site_url' => 'sc-domain:example.com',
                'permission_level' => 'siteOwner',
            ]],
        ]);
    $searchConsoleService->shouldNotReceive('searchAnalytics');

    $this->withSession([
        'google_search_console_token' => Crypt::encryptString(json_encode($token)),
    ])
        ->get('/search-console?site=sc-domain%3Aother.test&range=28')
        ->assertSessionHasErrors('site');
});

it('rejects a ranking target that is not an HTTP or HTTPS page URL', function () {
    $this->get('/search-console?query=chairs&page=javascript%3Aalert%281%29')
        ->assertSessionHasErrors('page');
});

it('loads Search Console query and page data from the Google API', function () {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/webmasters/v3/sites/*/searchAnalytics/query' => Http::sequence()
            ->push(['rows' => [[
                'clicks' => 25,
                'impressions' => 500,
                'ctr' => 0.05,
                'position' => 8.4,
            ]]])
            ->push(['rows' => [[
                'keys' => ['packaging supplier', 'https://example.com/packaging'],
                'clicks' => 10,
                'impressions' => 170,
                'ctr' => 0.0588,
                'position' => 4.6,
            ]]])
            ->push(['rows' => [[
                'keys' => ['packaging supplier'],
                'clicks' => 10,
                'impressions' => 200,
                'ctr' => 0.05,
                'position' => 7.9,
            ]]])
            ->push(['rows' => [[
                'keys' => ['2026-10-01'],
                'clicks' => 3,
                'impressions' => 40,
                'ctr' => 0.075,
                'position' => 9.1,
            ]]]),
    ]);

    $report = app(GoogleSearchConsoleService::class)->searchAnalytics(
        validSearchConsoleToken(),
        'sc-domain:example.com',
        '2026-10-01',
        '2026-10-28',
    );

    expect($report['summary']['clicks'])->toBe(25.0)
        ->and($report['rows'][0]['query'])->toBe('packaging supplier')
        ->and($report['rows'][0]['position'])->toBe(4.6)
        ->and($report['queries'])->toBe([['query' => 'packaging supplier', 'clicks' => 10.0, 'impressions' => 200.0, 'ctr' => 0.05, 'position' => 7.9]])
        ->and($report['trend'])->toBe([[
            'date' => '2026-10-01',
            'clicks' => 3.0,
            'impressions' => 40.0,
            'ctr' => 0.075,
            'position' => 9.1,
        ]]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer access-token')
        && ($request->data()['dimensions'] ?? null) === ['query', 'page']
        && $request->data()['rowLimit'] === 25000
        && $request->data()['dataState'] === 'all');
    Http::assertSent(fn (Request $request): bool => ($request->data()['dimensions'] ?? null) === ['query']
        && $request->data()['rowLimit'] === 25000);
    Http::assertSent(fn (Request $request): bool => ($request->data()['dimensions'] ?? null) === ['date']
        && ! isset($request->data()['dimensionFilterGroups']));
    Http::assertSentCount(4);
});

it('requests daily positions filtered to the exact query and page', function () {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/webmasters/v3/sites/*/searchAnalytics/query' => Http::sequence()
            ->push(['rows' => [[
                'clicks' => 12,
                'impressions' => 200,
                'ctr' => 0.06,
                'position' => 4.5,
            ]]])
            ->push(['rows' => [[
                'keys' => ['office chairs', 'https://example.com/chairs'],
                'clicks' => 12,
                'impressions' => 200,
                'ctr' => 0.06,
                'position' => 4.5,
            ]]])
            ->push(['rows' => [[
                'keys' => ['packaging supplier'],
                'clicks' => 10,
                'impressions' => 200,
                'ctr' => 0.05,
                'position' => 7.9,
            ]]])
            ->push(['rows' => [[
                'keys' => ['2026-11-01'],
                'clicks' => 2,
                'impressions' => 30,
                'ctr' => 0.0667,
                'position' => 5.2,
            ]]]),
    ]);

    $report = app(GoogleSearchConsoleService::class)->searchAnalytics(
        validSearchConsoleToken(),
        'sc-domain:example.com',
        '2026-11-01',
        '2026-11-07',
        'office chairs',
        'https://example.com/chairs',
    );

    expect($report['trend'])->toBe([[
        'date' => '2026-11-01',
        'clicks' => 2.0,
        'impressions' => 30.0,
        'ctr' => 0.0667,
        'position' => 5.2,
    ]]);

    Http::assertSent(fn (Request $request): bool => ($request->data()['dimensions'] ?? null) === ['date']
        && ($request->data()['dimensionFilterGroups'] ?? null) === [[
            'groupType' => 'and',
            'filters' => [
                ['dimension' => 'query', 'operator' => 'equals', 'expression' => 'office chairs'],
                ['dimension' => 'page', 'operator' => 'equals', 'expression' => 'https://example.com/chairs'],
            ],
        ]]);
    Http::assertSentCount(4);
});

it('surfaces Search Console permission errors without hiding them', function () {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/webmasters/v3/sites' => Http::response([], 403),
    ]);

    expect(fn () => app(GoogleSearchConsoleService::class)->listSites(validSearchConsoleToken()))
        ->toThrow(SearchConsoleException::class, 'Google denied access to this Search Console property.');
});

it('explains which Google setting caused a permission error', function (array $error, string $expectedMessage) {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/webmasters/v3/sites' => Http::response(['error' => $error], 403),
    ]);

    expect(fn () => app(GoogleSearchConsoleService::class)->listSites(validSearchConsoleToken()))
        ->toThrow(SearchConsoleException::class, $expectedMessage);
})->with([
    'API disabled' => [
        ['code' => 403, 'status' => 'PERMISSION_DENIED', 'details' => [['reason' => 'SERVICE_DISABLED']]],
        'The Google Search Console API is not enabled',
    ],
    'scope not granted' => [
        ['code' => 403, 'errors' => [['reason' => 'insufficientPermissions']]],
        'tick the Search Console permission box',
    ],
]);

it('groups keywords by their overall position like the Queries tab, not by a single page', function () {
    configuredGoogleSearchConsole();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')->andReturn([
        'token' => $token,
        'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
    ]);
    $searchConsoleService->shouldReceive('searchAnalytics')->once()->andReturn([
        'token' => $token,
        'summary' => ['clicks' => 5, 'impressions' => 120, 'ctr' => 0.0417, 'position' => 9.0],
        'rows' => [
            ['query' => 'conference table', 'page' => 'https://example.com/old-tables', 'clicks' => 1, 'impressions' => 30, 'ctr' => 0.033, 'position' => 14.0],
            ['query' => 'conference table', 'page' => 'https://example.com/meeting-tables', 'clicks' => 4, 'impressions' => 90, 'ctr' => 0.044, 'position' => 12.0],
        ],
        'queries' => [
            ['query' => 'conference table', 'clicks' => 5, 'impressions' => 100, 'ctr' => 0.05, 'position' => 8.6],
        ],
    ]);

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode($token))])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28')
        ->assertOk()
        ->assertSeeTextInOrder([
            'Rank 1–10 · Google page 1 · 1 keyword · 5 clicks', '#9', 'avg 8.6', 'conference table',
            'https://example.com/meeting-tables', '+1 more page for this keyword',
        ])
        ->assertDontSeeText('Rank 11–20 · Google page 2 · ')
        ->assertDontSeeText('https://example.com/old-tables');
});

/**
 * Mocks a connected Google account for sc-domain:example.com whose report has the given searches.
 *
 * @param  list<array{query: string, clicks: float, impressions: float, ctr: float, position: float}>  $queries
 * @return array<string, string>
 */
function connectedDomainPropertyWithQueries(array $queries): array
{
    configuredGoogleSearchConsole();
    $token = validSearchConsoleToken();
    $searchConsoleService = test()->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')->andReturn([
        'token' => $token,
        'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
    ]);
    $searchConsoleService->shouldReceive('searchAnalytics')->andReturn([
        'token' => $token,
        'summary' => ['clicks' => 5, 'impressions' => 105, 'ctr' => 0.05, 'position' => 9.0],
        'rows' => [
            ['query' => 'conference table', 'page' => 'https://www.example.com/tables', 'clicks' => 3, 'impressions' => 40, 'ctr' => 0.075, 'position' => 6.4],
        ],
        'queries' => $queries,
        'trend' => [],
    ]);

    return ['google_search_console_token' => Crypt::encryptString(json_encode($token))];
}

it('reads the meta keywords of the website and shows how each one does on Google', function () {
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));
    $session = connectedDomainPropertyWithQueries([
        ['query' => 'conference table', 'clicks' => 3, 'impressions' => 40, 'ctr' => 0.075, 'position' => 6.4],
        ['query' => 'conference tables noida', 'clicks' => 2, 'impressions' => 60, 'ctr' => 0.033, 'position' => 11.2],
        ['query' => 'table for conference room', 'clicks' => 0, 'impressions' => 5, 'ctr' => 0, 'position' => 18.0],
        ['query' => 'portable conference speaker', 'clicks' => 9, 'impressions' => 500, 'ctr' => 0.018, 'position' => 3.0],
    ]);
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->with('www.example.com')
        ->andReturn('93.184.216.34');
    Http::preventStrayRequests();
    Http::fake([
        'www.example.com/*' => Http::response(
            '<html><head><title>Tables</title><meta name="keywords" content="Conference  Table, ergonomic sofa, conference table"></head><body><p>Tables</p></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $this->withSession($session)
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28&seo_keywords=1')
        ->assertOk()
        ->assertSeeTextInOrder([
            "Your website's SEO keywords", '2 keywords from 1 page',
            'conference table', '#6', 'avg 6.4', '105', '5', '3 searches',
            'conference tables noida', '#11 · 60 shown · 2 clicks',
            'conference table', '#6 · 40 shown · 3 clicks',
            'table for conference room', '#18 · 5 shown · 0 clicks',
            'https://www.example.com/',
            'ergonomic sofa', 'Not seen on Google', 'No searches in this period',
            'Automatic searches on Google',
        ]);

    // The keywords are reused on the next visit without reading the website again.
    $this->withSession($session)
        ->get('/search-console?site=sc-domain%3Aexample.com&range=7')
        ->assertOk()
        ->assertSeeText('ergonomic sofa');

    Http::assertSentCount(1);
});

it('reads the website only when asked to', function () {
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00'));
    $session = connectedDomainPropertyWithQueries([]);
    Http::preventStrayRequests();

    $this->withSession($session)
        ->get('/search-console?site=sc-domain%3Aexample.com&range=28')
        ->assertOk()
        ->assertSeeText('Read SEO keywords from my website');

    Http::assertNothingSent();
});

it('removes LeadRadar\'s access at Google when disconnecting', function () {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);
    $token = validSearchConsoleToken() + ['refresh_token' => 'refresh-token'];

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode($token))])
        ->post('/search-console/disconnect')
        ->assertRedirect(route('search-console.index'))
        ->assertSessionHas('status', 'Google Search Console has been disconnected and LeadRadar\'s access was removed at Google.')
        ->assertSessionMissing('google_search_console_token');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke'
        && $request['token'] === 'refresh-token');
});

it('still disconnects the browser and explains when Google cannot be reached', function () {
    configuredGoogleSearchConsole();
    Http::preventStrayRequests();
    Http::fake(['oauth2.googleapis.com/revoke' => Http::failedConnection()]);

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode(validSearchConsoleToken()))])
        ->post('/search-console/disconnect')
        ->assertSessionHas('status', 'Google Search Console has been disconnected from this browser. Google could not be reached to remove LeadRadar\'s access: remove it at myaccount.google.com/permissions.')
        ->assertSessionMissing('google_search_console_token');
});

it('reports up to yesterday in India even while it is still that day in Google\'s Pacific time', function () {
    configuredGoogleSearchConsole();
    // 11:00 on 15 December in India is 21:30 on 14 December in California.
    $this->travelTo(Carbon::parse('2026-12-15 05:30:00', 'UTC'));

    $token = validSearchConsoleToken();
    $searchConsoleService = $this->mock(GoogleSearchConsoleService::class);
    $searchConsoleService->shouldReceive('isConfigured')->andReturn(true);
    $searchConsoleService->shouldReceive('listSites')->andReturn([
        'token' => $token,
        'sites' => [['site_url' => 'sc-domain:example.com', 'permission_level' => 'siteOwner']],
    ]);
    $searchConsoleService->shouldReceive('searchAnalytics')
        ->once()
        ->with($token, 'sc-domain:example.com', '2026-12-08', '2026-12-14', null, null)
        ->andReturn([
            'token' => $token,
            'summary' => ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0],
            'rows' => [],
            'queries' => [],
            'trend' => [],
        ]);

    $this->withSession(['google_search_console_token' => Crypt::encryptString(json_encode($token))])
        ->get('/search-console?site=sc-domain%3Aexample.com&range=7')
        ->assertOk()
        ->assertSeeText('Includes data up to yesterday (India time).');
});
