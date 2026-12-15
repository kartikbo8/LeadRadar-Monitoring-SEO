<?php

use App\Http\Controllers\ScanToolController;
use App\Models\User;

beforeEach(function () {
    // The tools are only available to signed-in users.
    $this->actingAs(User::factory()->make());
});

it('explains every checklist item with what it checks and how to fix it', function (string $scan) {
    $tools = (new ReflectionClassConstant(ScanToolController::class, 'TOOLS'))->getValue();
    $details = (new ReflectionClassConstant(ScanToolController::class, 'CHECK_DETAILS'))->getValue();

    expect(array_diff($tools[$scan]['checks'], array_keys($details)))->toBe([]);

    $this->get(route('scan-tools.show', $scan))
        ->assertOk()
        ->assertSee('<details', false)
        ->assertSeeText('Click a check to see what it means and how to fix it.')
        ->assertSeeText($details[$tools[$scan]['checks'][0]]['fix'])
        ->assertSeeText('Run this check on your website')
        ->assertDontSeeText('See results for your site');
})->with(['performance', 'technical-seo', 'mobile', 'accessibility', 'security', 'schema', 'quality', 'analytics']);
