<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ScanToolController extends Controller
{
    private const TOOLS = [
        'performance' => [
            'title' => 'Performance scan',
            'priority' => 'Very high priority',
            'summary' => 'Review load speed, page resources, and Core Web Vitals for your website.',
            'checks' => ['Website loading speed', 'Core Web Vitals: LCP, INP, and CLS', 'Image optimization', 'JavaScript and CSS loading', 'Render-blocking resources'],
            'available' => ['Verified-site browser scans measure TTFB, FCP, LCP, CLS, image loading, JavaScript/CSS weight, and render-blocking files. INP is recorded only when the page produces a real interaction; field data is not available.'],
            'action' => 'Open performance workspace',
            'route' => 'health-monitor.index',
        ],
        'technical-seo' => [
            'title' => 'Technical SEO scan',
            'priority' => 'Very high priority',
            'summary' => 'Find crawl and on-page issues that can make pages harder to understand and index.',
            'checks' => ['Broken links and 404 errors', 'Redirect chains', 'Duplicate URLs', 'Canonical tags', 'Sitemap.xml and robots.txt', 'Indexing issues'],
            'available' => ['Verified-site scans check page titles, canonical and robots tags, robots.txt, sitemap.xml, crawled links, broken links, and redirect responses.'],
            'action' => 'Open verified SEO scan workspace',
            'route' => 'health-monitor.index',
        ],
        'mobile' => [
            'title' => 'Mobile responsiveness scan',
            'priority' => 'Very high priority',
            'summary' => 'Check how authorized websites render at mobile, tablet, and desktop sizes.',
            'checks' => ['Mobile layout alignment', 'Tablet responsiveness', 'Horizontal scrolling', 'Text overlapping', 'Image cropping', 'Button and navigation issues'],
            'available' => ['The browser health check tests mobile, tablet, and desktop layouts and records screenshots for verified websites.'],
            'action' => 'Open mobile scan workspace',
            'route' => 'health-monitor.index',
        ],
        'accessibility' => [
            'title' => 'Accessibility scan',
            'priority' => 'High priority',
            'summary' => 'Review common page structure and image issues that affect accessible browsing.',
            'checks' => ['Image ALT text', 'Heading hierarchy', 'Color contrast', 'Keyboard navigation', 'Form labels', 'ARIA attributes'],
            'available' => ['Browser scans report missing alt text, heading hierarchy, sampled text contrast, unlabeled controls, invalid ARIA references, and controls removed from keyboard focus.'],
            'action' => 'Open accessibility scan workspace',
            'route' => 'health-monitor.index',
        ],
        'security' => [
            'title' => 'Security scan',
            'priority' => 'High priority',
            'summary' => 'Check passive security signals on a website you own or are authorized to monitor.',
            'checks' => ['HTTPS and SSL certificate', 'Mixed content', 'Security headers', 'Exposed sensitive information', 'Third-party scripts', 'Form security'],
            'available' => ['Verified-site scans check TLS, security headers, mixed content, suspicious source patterns, form transport, third-party scripts, and browser errors.'],
            'action' => 'Open security workspace',
            'route' => 'health-monitor.index',
        ],
        'schema' => [
            'title' => 'Schema and structured data scan',
            'priority' => 'High priority',
            'summary' => 'Review structured data types and validation issues across your website.',
            'checks' => ['Organization schema', 'Product schema', 'FAQ schema', 'Breadcrumb schema', 'Article schema', 'Schema validation errors'],
            'available' => ['The browser scan reads JSON-LD and Microdata, reports schema types, malformed JSON-LD, and missing common required properties.'],
            'action' => 'Open structured data scan workspace',
            'route' => 'health-monitor.index',
        ],
        'quality' => [
            'title' => 'Website quality and UI scan',
            'priority' => 'High priority',
            'summary' => 'Find broken pages, resources, and responsive UI problems across your website.',
            'checks' => ['Header and footer alignment', 'Missing images', 'Broken buttons', 'Incorrect internal links', 'Duplicate CTA', 'Typography and spacing', 'Forms working or not'],
            'available' => ['Verified-site browser scans report failed resources, empty links, duplicate button labels, overlapping content, form structure, and responsive layout issues.'],
            'action' => 'Open website quality workspace',
            'route' => 'health-monitor.index',
        ],
        'analytics' => [
            'title' => 'Analytics and conversion scan',
            'priority' => 'High priority',
            'summary' => 'Review search performance and check analytics and conversion tracking setup.',
            'checks' => ['GA4 tracking', 'Google Tag Manager', 'Contact form tracking', 'WhatsApp click tracking', 'Phone click tracking', 'Conversion events', 'Duplicate tracking scripts'],
            'available' => ['Browser scans detect GA4/GTM IDs, duplicate tags, event-code markers, forms, and phone/WhatsApp links. They cannot confirm that an event reaches the analytics account.'],
            'action' => 'Open analytics scan workspace',
            'route' => 'health-monitor.index',
        ],
    ];

    public function show(Request $request, string $scan): View
    {
        $tool = self::TOOLS[$scan] ?? throw new NotFoundHttpException;
        $run = null;
        $siteId = null;
        $runId = null;
        $scanResult = null;

        if ($request->query->has('site_id') || $request->query->has('run_id')) {
            $validated = $request->validate([
                'site_id' => ['required', 'integer', 'min:1'],
                'run_id' => ['required', 'integer', 'min:1'],
            ]);
            abort_unless($request->user() !== null, 404);

            $site = $request->user()->monitoredSites()->whereKey($validated['site_id'])->firstOrFail();
            $run = $site->runs()->whereKey($validated['run_id'])->where('status', 'completed')->firstOrFail();
            $siteId = $site->id;
            $runId = $run->id;
            if (($run->results['report']['version'] ?? 0) >= 3) {
                $scanResult = match ($scan) {
                    'mobile' => $run->results['report']['responsive'] ?? [],
                    default => $run->results['report']['scans'][$scan] ?? null,
                };
            }
        }

        return view('scan-tools.show', [
            'activeScan' => $scan,
            'tool' => $tool,
            'actionUrl' => route($tool['route']),
            'run' => $run,
            'scanResult' => $scanResult,
            'siteId' => $siteId,
            'runId' => $runId,
        ]);
    }
}
