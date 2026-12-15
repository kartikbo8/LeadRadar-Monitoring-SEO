<?php

use App\Models\User;

it('adds hardening headers to web pages', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; object-src 'none'")
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('keeps every page out of search engine results', function () {
    $this->actingAs(User::factory()->make());

    $this->get(route('search-console.index'))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

it('sends HSTS only over HTTPS', function () {
    config(['app.url' => 'https://leadradar.test']);

    $this->get('https://leadradar.test/login')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('redirects plain HTTP to HTTPS when the app is served over HTTPS', function () {
    config(['app.url' => 'https://leadradar.test']);

    $this->get('http://leadradar.test/login?next=1')
        ->assertStatus(301)
        ->assertRedirect('https://leadradar.test/login?next=1');
});

it('does not redirect when the app runs over plain HTTP, as in local development', function () {
    config(['app.url' => 'http://localhost:8000']);

    $this->get('http://localhost:8000/login')->assertOk();
});

it('does not count opening the competitor page towards the search limit', function () {
    $this->actingAs(User::factory()->make());

    foreach (range(1, 8) as $visit) {
        $this->get(route('competitors.index'))->assertOk();
    }
});

it('limits competitor searches to five a minute', function () {
    $this->actingAs(User::factory()->make());

    foreach (range(1, 5) as $search) {
        $this->get(route('competitors.index', ['website' => '']))->assertStatus(302);
    }

    $this->get(route('competitors.index', ['website' => '']))->assertTooManyRequests();
});
