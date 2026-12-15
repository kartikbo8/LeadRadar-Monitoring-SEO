<?php

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('renders the sign-in and account creation forms', function () {
    config(['auth.registration_allowed_emails' => ['owner@example.test']]);

    $this->get(route('login'))
        ->assertOk()
        ->assertSeeText('Sign in to site monitoring')
        ->assertSeeText('Create your account');

    $this->get(route('register'))
        ->assertOk()
        ->assertSeeText('Create your account');
});

it('registers an invited email address with a hashed password', function () {
    config(['auth.registration_allowed_emails' => ['owner@example.test']]);

    $this->post(route('register.store'), [
        'name' => 'Site Owner',
        'email' => 'Owner@Example.test',
        'password' => 'StrongPassword123',
        'password_confirmation' => 'StrongPassword123',
    ])->assertRedirect(route('health-monitor.index'));

    $user = User::query()->where('email', 'Owner@Example.test')->firstOrFail();

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseMissing('users', [
        'email' => 'Owner@Example.test',
        'password' => 'StrongPassword123',
    ]);
});

it('rejects invalid credentials without authenticating', function () {
    User::factory()->create([
        'email' => 'owner@example.test',
        'password' => 'StrongPassword123',
    ]);

    $this->post(route('login.store'), [
        'email' => 'owner@example.test',
        'password' => 'wrong-password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('logs out and invalidates the signed-in session', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('health-monitor.logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('asks guests to sign in before using a tool', function (string $path) {
    $this->get($path)->assertRedirect(route('login'));
})->with([
    'Search Console' => '/search-console',
    'Google connect' => '/search-console/connect',
    'website audit' => '/companies?website=example.com',
    'competitor keywords' => '/competitors?website=example.com',
    'competitor export' => '/competitors/export?website=example.com',
    'scan tool' => '/scans/performance',
]);

it('returns a guest to the tool they opened after signing in', function () {
    $user = User::factory()->create(['password' => 'StrongPassword123']);

    $this->get('/competitors')->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'StrongPassword123'])
        ->assertRedirect('/competitors');
});

it('closes registration when no email address is invited', function () {
    config(['auth.registration_allowed_emails' => []]);

    $this->get(route('login'))
        ->assertOk()
        ->assertSeeText('New accounts are by invitation only.')
        ->assertDontSee(route('register'));
    $this->get(route('register'))->assertNotFound();
    $this->post(route('register.store'), [
        'name' => 'Stranger',
        'email' => 'stranger@example.test',
        'password' => 'StrongPassword123',
        'password_confirmation' => 'StrongPassword123',
    ])->assertNotFound();

    expect(User::count())->toBe(0);
});

it('rejects an email address that was not invited', function () {
    config(['auth.registration_allowed_emails' => ['owner@example.test']]);

    $this->post(route('register.store'), [
        'name' => 'Stranger',
        'email' => 'stranger@example.test',
        'password' => 'StrongPassword123',
        'password_confirmation' => 'StrongPassword123',
    ])->assertSessionHasErrors(['email' => 'This email address has not been invited. Ask your LeadRadar admin to add it.']);

    $this->assertGuest();
    expect(User::count())->toBe(0);
});
