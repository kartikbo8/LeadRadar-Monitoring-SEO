<?php

use App\Exceptions\WebsiteAuditException;
use App\Models\MonitoredSite;
use App\Models\User;
use App\Services\DomainOwnershipVerifier;
use App\Services\MetaTagOwnershipVerifier;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

function verifiedSiteForRecheck(): MonitoredSite
{
    return User::factory()->create()->monitoredSites()->forceCreate([
        'website_url' => 'https://www.example.com/',
        'host' => 'www.example.com',
        'verification_token' => 'verification-token',
        'verified_at' => now()->subMonth(),
        'is_active' => true,
    ]);
}

it('keeps a site verified while its DNS record is still in place', function () {
    $site = verifiedSiteForRecheck();
    $this->mock(DomainOwnershipVerifier::class)->shouldReceive('lookup')
        ->with('www.example.com', 'verification-token')->andReturn(true);
    $this->mock(MetaTagOwnershipVerifier::class)->shouldNotReceive('verify');

    $this->artisan('app:recheck-site-ownership')->assertSuccessful();

    expect($site->fresh()->verified_at)->not->toBeNull()
        ->and($site->fresh()->is_active)->toBeTrue();
});

it('stops monitoring a site whose DNS record and meta tag were both removed', function () {
    $site = verifiedSiteForRecheck();
    $this->mock(DomainOwnershipVerifier::class)->shouldReceive('lookup')->twice()->andReturn(false);
    $this->mock(MetaTagOwnershipVerifier::class)->shouldReceive('verify')
        ->with('https://www.example.com/', 'verification-token')->andReturn(false);

    $this->artisan('app:recheck-site-ownership')
        ->expectsOutput('1 site lost verification.')
        ->assertSuccessful();

    expect($site->fresh()->verified_at)->toBeNull()
        ->and($site->fresh()->is_active)->toBeFalse();
});

it('leaves a site verified when DNS or the homepage cannot be checked', function () {
    $site = verifiedSiteForRecheck();
    $this->mock(DomainOwnershipVerifier::class)->shouldReceive('lookup')->andReturn(null, false);
    $this->mock(MetaTagOwnershipVerifier::class)->shouldReceive('verify')
        ->andThrow(new WebsiteAuditException('The website could not be reached.'));

    $this->artisan('app:recheck-site-ownership')
        ->expectsOutput('0 sites lost verification.')
        ->assertSuccessful();

    expect($site->fresh()->verified_at)->not->toBeNull();
});
