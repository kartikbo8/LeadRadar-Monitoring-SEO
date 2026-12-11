<?php

use App\Services\FixAdvisor;

it('explains that an error inside a tracking script cannot be fixed with site code', function () {
    $advice = app(FixAdvisor::class)->advise(
        "Cannot read properties of null (reading 'sequence') at https://scripts.clarity.ms/0.8.9/clarity.js:1:2345",
    );

    expect($advice['third_party'])->toBeTrue()
        ->and($advice['problem'])->toContain('Microsoft Clarity')
        ->and($advice['js'])->toBe('')
        ->and($advice['css'])->toBe('')
        ->and($advice['console_check'])->toContain('const hosts = ["clarity.ms"];')
        ->and($advice['console_check'])->toContain('Loaded more than once');
});

it('suggests a null check for a missing element in the site\'s own script', function () {
    $advice = app(FixAdvisor::class)->advise(
        "Cannot read properties of null (reading 'addEventListener') at https://example.test/js/main.js:10:5",
    );

    expect($advice['third_party'])->toBeFalse()
        ->and($advice['problem'])->toContain('addEventListener')
        ->and($advice['js'])->toContain('DOMContentLoaded')
        ->and($advice['js'])->toContain('if (!element)');
});

it('suggests ready-to-test CSS for an element that goes off-screen', function () {
    $advice = app(FixAdvisor::class)->advise('Page is wider than the screen.', 'div.header-navbar');

    expect($advice['css'])->toContain("div.header-navbar {\n    max-width: 100%;")
        ->and($advice['js'])->toBe('');
});
