<?php

use App\Models\User;
use App\Services\PublicHostResolver;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // The tools are only available to signed-in users.
    $this->actingAs(User::factory()->make());
});

beforeEach(function () {
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->with('example.test')
        ->andReturn('93.184.216.34');

    Http::preventStrayRequests();
});

function seoTestPage(string $head, string $body): string
{
    return "<!doctype html><html><head>{$head}</head><body>{$body}</body></html>";
}

it('gives a page that meets every on-page check a full score', function () {
    $words = str_repeat('Ergonomic office chairs for long working days. ', 50);

    Http::fake([
        'example.test/*' => Http::response(seoTestPage(
            '<title>Ergonomic office chairs for businesses</title>'
            .'<meta name="description" content="Ergonomic office chairs with lumbar support, built for teams that sit all day and need comfort.">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<link rel="canonical" href="https://example.test/">',
            '<h1>Ergonomic office chairs</h1><p>'.$words.'</p><img src="/chair.jpg" alt="Black office chair"><a href="#specs">Specs</a><div id="specs"></div>',
        ), 200, ['Content-Type' => 'text/html']),
    ]);

    $this->get('/companies?website=example.test')
        ->assertOk()
        ->assertSeeText('SEO 100/100')
        ->assertSeeText('This page passed every on-page check.')
        ->assertSeeText('No on-page SEO problems were found on the scanned pages.');
});

it('lists what to fix on a page and lowers its score', function () {
    Http::fake([
        'example.test/*' => Http::response(seoTestPage(
            '<title>Chairs</title>',
            '<h2>Chairs</h2><p>Office chairs.</p><img src="/chair.jpg"><a href="#missing">Jump</a>',
        ), 200, ['Content-Type' => 'text/html']),
    ]);

    // Errors: description, H1, viewport (3 × 15). Warnings: title, canonical, thin content, alt text, anchor (5 × 7).
    $this->get('/companies?website=example.test')
        ->assertOk()
        ->assertSeeText('SEO 20/100')
        ->assertSeeText('Canonical tag missing')
        ->assertSeeText('Fix these first')
        ->assertSeeText('Title too short: The title is 6 characters.')
        ->assertSeeText('Missing meta description')
        ->assertSeeText('No H1 heading')
        ->assertSeeText('Thin content: Only 4 words.')
        ->assertSeeText('Not set up for mobile')
        ->assertSeeText('Images without alt text: 1 image has no alt text.')
        ->assertSeeText('Broken in-page links: 1 #section link points')
        ->assertDontSeeText('This page passed every on-page check.');
});

it('flags pages that share the same title and description', function () {
    $page = seoTestPage(
        '<title>Office chairs and desks for every business</title>'
        .'<meta name="description" content="Same description on every page, which Google may treat as duplicate content.">',
        '<h1>Office furniture</h1><p>Chairs.</p><a href="/desks/">Desks</a>',
    );

    Http::fake([
        'example.test/*' => Http::response($page, 200, ['Content-Type' => 'text/html']),
    ]);

    $this->get('/companies?website=example.test')
        ->assertOk()
        ->assertSeeText('Duplicate title: 1 other scanned page has the same title.')
        ->assertSeeText('Duplicate meta description: 1 other scanned page has the same description.');
});
