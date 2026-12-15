<?php

use App\Models\MonitoredSite;
use App\Models\User;
use App\Services\PlaywrightResponsiveAuditService;
use App\Services\PublicHostResolver;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

uses(LazilyRefreshDatabase::class);

function previewSite(User $user, bool $verified = true): MonitoredSite
{
    return $user->monitoredSites()->forceCreate([
        'website_url' => 'https://example.test/',
        'host' => 'example.test',
        'verification_token' => 'verification-token',
        'verified_at' => $verified ? now() : null,
        'is_active' => $verified,
    ]);
}

/**
 * One page render as the browser script reports it in fix preview mode.
 */
function previewRender(array $overrides = []): array
{
    return $overrides + [
        'url' => 'https://example.test/about',
        'viewport' => 'mobile',
        'response_status' => 200,
        'navigation_error' => null,
        'viewport_width' => 390,
        'document_width' => 390,
        'horizontal_overflow' => false,
        'overflow_elements' => [],
        'console_errors' => [],
        'page_errors' => [],
        'failed_requests' => [],
        'broken_resources' => [],
        'screenshot' => base64_encode('jpeg-bytes'),
    ];
}

function fakePreviewProcess(array $before, array $after): void
{
    test()->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->with('example.test')
        ->andReturn('93.184.216.34');

    Process::preventStrayProcesses();
    Process::fake([
        '*health-audit.mjs*' => Process::result(output: json_encode(['before' => $before, 'after' => $after], JSON_THROW_ON_ERROR)),
    ]);
}

it('renders the page with and without the fix and reports that the fix works', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    fakePreviewProcess(
        previewRender(['document_width' => 480, 'horizontal_overflow' => true, 'overflow_elements' => [['element' => 'div.hero', 'right' => 480, 'width' => 470, 'height' => 320]]]),
        previewRender(),
    );

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/about',
            'viewport' => 'mobile',
            'css' => 'div.hero { max-width: 100%; }',
            'js_timing' => 'load',
        ])
        ->assertOk()
        ->assertJsonPath('verdict', 'works')
        ->assertJsonPath('before.horizontal_overflow', true)
        ->assertJsonPath('before.overflow_elements', [['element' => 'div.hero', 'width' => 470, 'height' => 320]])
        ->assertJsonPath('after.horizontal_overflow', false)
        ->assertJsonPath('after.screenshot', base64_encode('jpeg-bytes'));

    Process::assertRan(function (PendingProcess $process, ProcessResult $result): bool {
        $input = json_decode($process->input, true);

        return $input['urls'] === ['https://example.test/about']
            && $input['preview'] === ['viewport' => 'mobile', 'css' => 'div.hero { max-width: 100%; }', 'js' => '', 'js_timing' => 'load']
            && $process->timeout === PlaywrightResponsiveAuditService::PREVIEW_TIMEOUT_SECONDS;
    });
});

it('treats wider content that the fix clips with overflow hidden as no longer scrolling sideways', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    $overflow = ['document_width' => 407, 'horizontal_overflow' => true, 'overflow_elements' => [['element' => 'input.subscribe', 'right' => 407]]];
    fakePreviewProcess(
        previewRender($overflow + ['scrolls_sideways' => true]),
        previewRender($overflow + ['scrolls_sideways' => false]),
    );

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/about',
            'viewport' => 'mobile',
            'css' => 'body { overflow-x: hidden; }',
            'js_timing' => 'load',
        ])
        ->assertOk()
        ->assertJsonPath('verdict', 'works')
        ->assertJsonPath('after.horizontal_overflow', false)
        ->assertJsonPath('after.document_width', 407);
});

it('warns when the fix causes a new script error', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    fakePreviewProcess(
        previewRender(['page_errors' => ['menu is not defined']]),
        previewRender(['page_errors' => ['fixMenu is not a function']]),
    );

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/about',
            'viewport' => 'desktop',
            'js' => 'fixMenu();',
            'js_timing' => 'start',
        ])
        ->assertOk()
        ->assertJsonPath('verdict', 'breaks')
        ->assertJsonPath('resolved_errors', ['menu is not defined'])
        ->assertJsonPath('new_errors', ['fixMenu is not a function']);
});

it('drops a screenshot that is not plain base64', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    fakePreviewProcess(previewRender(), previewRender(['screenshot' => '"><script>alert(1)</script>']));

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/about',
            'viewport' => 'mobile',
            'css' => 'body { margin: 0; }',
            'js_timing' => 'load',
        ])
        ->assertOk()
        ->assertJsonPath('verdict', 'clean')
        ->assertJsonPath('after.screenshot', null);
});

it('only tests pages on the monitored domain', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    Process::preventStrayProcesses();
    Process::fake();

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://other.test/',
            'viewport' => 'mobile',
            'css' => 'body { margin: 0; }',
            'js_timing' => 'load',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only pages on the monitored website can be tested.');

    Process::assertNothingRan();
});

it('requires some CSS or JavaScript to test', function () {
    $user = User::factory()->create();
    $site = previewSite($user);

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/',
            'viewport' => 'mobile',
            'js_timing' => 'load',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['css' => 'Enter some CSS or JavaScript to test.']);
});

it('reports a browser failure as a readable message', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    $this->mock(PublicHostResolver::class)
        ->shouldReceive('resolve')
        ->andReturn('93.184.216.34');
    Process::preventStrayProcesses();
    Process::fake(['*health-audit.mjs*' => Process::result(exitCode: 1, errorOutput: 'Chromium crashed')]);

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/',
            'viewport' => 'mobile',
            'css' => 'body { margin: 0; }',
            'js_timing' => 'load',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The browser could not run the test. Try again in a minute.');
});

it('requires a verified domain before testing fixes', function () {
    $user = User::factory()->create();
    $site = previewSite($user, verified: false);

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/',
            'viewport' => 'mobile',
            'css' => 'body { margin: 0; }',
            'js_timing' => 'load',
        ])
        ->assertForbidden();
});

it('does not let a user test fixes on another user\'s site', function () {
    $site = previewSite(User::factory()->create());
    Process::preventStrayProcesses();
    Process::fake();

    $this->actingAs(User::factory()->create())
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/',
            'viewport' => 'mobile',
            'css' => 'body { margin: 0; }',
            'js_timing' => 'load',
        ])
        ->assertNotFound();

    Process::assertNothingRan();
});

it('runs only one fix preview at a time for each user', function () {
    $user = User::factory()->create();
    $site = previewSite($user);
    Process::preventStrayProcesses();
    Process::fake();
    $runningPreview = Cache::lock('fix-preview:user:'.$user->id, 60);
    $runningPreview->get();

    $this->actingAs($user)
        ->postJson(route('health-monitor.sites.fix-preview', $site->id), [
            'url' => 'https://example.test/about',
            'viewport' => 'mobile',
            'css' => 'div.hero { max-width: 100%; }',
            'js_timing' => 'load',
        ])
        ->assertStatus(429)
        ->assertJsonPath('message', 'A fix preview is already running. Wait for it to finish, then try again.');

    Process::assertNothingRan();
    $runningPreview->release();
});
