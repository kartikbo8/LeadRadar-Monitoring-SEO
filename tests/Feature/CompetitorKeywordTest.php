<?php

use App\Exceptions\WebsiteAuditException;
use App\Models\User;
use App\Services\PublicHostResolver;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // The tools are only available to signed-in users.
    $this->actingAs(User::factory()->make());
});

it('scans competitor page terms for free and labels them as on-page content', function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->with('example.test')
        ->andReturn('93.184.216.34');

    Http::preventStrayRequests();
    Http::fake([
        'example.test/*' => Http::response(
            '<html><head><title>Industrial packaging</title><meta name="description" content="Packaging for businesses"></head><body><h1>Industrial packaging for businesses</h1><p>We supply industrial packaging to local businesses.</p></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $this->get('/competitors?website=example.test')
        ->assertOk()
        ->assertSeeText('Competitor page keywords')
        ->assertSeeText('industrial')
        ->assertSeeText('example.test')
        ->assertSeeText('not Google rankings')
        ->assertSee('https://www.google.com/search?q=industrial')
        ->assertSee('https://www.google.com/search?q=site%3Aexample.test+industrial')
        ->assertSeeText('Open Google results')
        ->assertSeeText('Find this site')
        ->assertSeeText('View details +')
        ->assertSee('<details', false)
        ->assertSee('https://example.test/')
        ->assertDontSeeText('DataForSEO')
        ->assertDontSeeText('Google position');

    Http::assertSentCount(1);
});

it('reuses a recent scan of the same competitor instead of crawling it again', function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->with('example.test')
        ->andReturn('93.184.216.34');

    Http::preventStrayRequests();
    Http::fake([
        'example.test/*' => Http::response(
            '<html><head><title>Industrial packaging</title></head><body><h1>Industrial packaging</h1></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $this->get('/competitors?website=example.test')->assertOk();
    $repeatSearch = $this->get('/competitors?website=https%3A%2F%2FEXAMPLE.test%2F');

    $repeatSearch->assertOk()->assertSeeText('industrial');
    Http::assertSentCount(1);
});

it('shows the scan error and retries the competitor on the next search', function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->twice()
        ->with('example.test')
        ->andThrow(new WebsiteAuditException('Only publicly accessible websites can be analyzed.'));

    Http::preventStrayRequests();

    $this->get('/competitors?website=example.test')
        ->assertOk()
        ->assertSeeText('Only publicly accessible websites can be analyzed.');
    $repeatSearch = $this->get('/competitors?website=example.test');

    $repeatSearch->assertOk()->assertSeeText('Only publicly accessible websites can be analyzed.');
});

it('requires a website to search', function () {
    Http::preventStrayRequests();

    $response = $this->get('/competitors?website=');

    $response->assertSessionHasErrors(['website' => 'The website field is required.']);
});

it('compares competitor terms with your website and shows page details', function () {
    $resolver = $this->mock(PublicHostResolver::class);
    $resolver->shouldReceive('resolve')->once()->with('competitor.test')->andReturn('93.184.216.34');
    $resolver->shouldReceive('resolve')->once()->with('mine.test')->andReturn('93.184.216.35');

    Http::preventStrayRequests();
    Http::fake([
        'competitor.test/*' => Http::response(
            '<html><head><title>Wholesale packaging</title><meta name="description" content="Cartons for factories"></head><body><h1>Industrial packaging cartons</h1></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
        'mine.test/*' => Http::response(
            '<html><head><title>Shipping</title></head><body><h1>Industrial shipping</h1></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $response = $this->get('/competitors?website=competitor.test&your_website=mine.test');

    $response->assertOk()
        ->assertSeeText('competitor.test vs mine.test')
        ->assertSeeTextInOrder(['Top keywords: how often each site uses them', 'How many keywords need attention', 'High - strengthen', 'Check - content gap', 'Good - keep', 'Ignore'])
        ->assertSeeTextInOrder(['Content gaps', 'packaging', 'Shared terms', 'industrial', 'Only on your site', 'shipping'])
        ->assertSeeTextInOrder(['Page-by-page SEO details', 'Wholesale packaging', 'Cartons for factories', 'Industrial packaging cartons']);
    Http::assertSentCount(2);
});

it('still shows the competitor scan when your website cannot be scanned', function () {
    $resolver = $this->mock(PublicHostResolver::class);
    $resolver->shouldReceive('resolve')->once()->with('competitor.test')->andReturn('93.184.216.34');
    $resolver->shouldReceive('resolve')->once()->with('mine.test')
        ->andThrow(new WebsiteAuditException('Only publicly accessible websites can be analyzed.'));

    Http::preventStrayRequests();
    Http::fake([
        'competitor.test/*' => Http::response(
            '<html><body><h1>Industrial packaging</h1></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $response = $this->get('/competitors?website=competitor.test&your_website=mine.test');

    $response->assertOk()
        ->assertSeeText('Your website could not be compared: Only publicly accessible websites can be analyzed.')
        ->assertSeeText('On-page keywords across competitor.test')
        ->assertDontSeeText('Content gaps');
});

it('downloads competitor keywords as a CSV file', function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->with('example.test')
        ->andReturn('93.184.216.34');

    Http::preventStrayRequests();
    Http::fake([
        'example.test/*' => Http::response(
            '<html><body><h1>Packaging</h1></body></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
    ]);

    $response = $this->get('/competitors/export?website=example.test');

    $response->assertOk()->assertDownload('competitor-keywords-example-test.csv');
    expect($response->streamedContent())->toBe("Keyword,Occurrences,Pages,\"Page URLs\"\npackaging,1,1,https://example.test/\n");
});

it('downloads the keyword comparison as an Excel workbook with a priority for each keyword', function () {
    $resolver = $this->mock(PublicHostResolver::class);
    $resolver->shouldReceive('resolve')->once()->with('competitor.test')->andReturn('93.184.216.34');
    $resolver->shouldReceive('resolve')->once()->with('mine.test')->andReturn('93.184.216.35');

    Http::preventStrayRequests();
    Http::fake([
        'competitor.test/*' => Http::response('<html><body><h1>Industrial packaging</h1><p>Industrial industrial industrial price</p></body></html>', 200, ['Content-Type' => 'text/html']),
        'mine.test/*' => Http::response('<html><body><h1>Industrial warehouse</h1></body></html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $response = $this->get('/competitors/export?website=competitor.test&your_website=mine.test');

    $response->assertOk()->assertDownload('competitor-comparison-competitor-test-vs-mine-test.xlsx');

    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();
    $keywordSheet = $zip->getFromName('xl/worksheets/sheet2.xml');
    $summarySheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $hasCharts = $zip->locateName('xl/charts/chart1.xml') !== false && $zip->locateName('xl/charts/chart2.xml') !== false;
    $zip->close();

    $priorityOf = function (string $term) use ($keywordSheet): string {
        preg_match('/<t xml:space="preserve">'.$term.'<\/t>.*?<t xml:space="preserve">([^<]+)<\/t>/', $keywordSheet, $matches);

        return $matches[1] ?? '';
    };

    expect($hasCharts)->toBeTrue()
        ->and($priorityOf('industrial'))->toBe('High - strengthen')
        ->and($priorityOf('packaging'))->toBe('Check - content gap')
        ->and($priorityOf('warehouse'))->toBe('Good - keep')
        ->and($priorityOf('price'))->toBe('Ignore')
        ->and($summarySheet)->toContain('competitor.test (competitor) vs mine.test (your site)');
});

it('sends the export back to the search page when the competitor cannot be scanned', function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->once()
        ->with('example.test')
        ->andThrow(new WebsiteAuditException('Only publicly accessible websites can be analyzed.'));

    Http::preventStrayRequests();

    $response = $this->get('/competitors/export?website=example.test');

    $response->assertRedirect(route('competitors.index', ['website' => 'example.test']));
});
