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

    /**
     * Plain-language help shown when a checklist item is opened: what it is and why it matters, then how to fix it.
     *
     * @var array<string, array{about: string, fix: string}>
     */
    private const CHECK_DETAILS = [
        'Website loading speed' => ['about' => 'How long the page takes to show content. Slow pages lose visitors and can rank lower on Google.', 'fix' => 'Compress large images, use caching and a CDN, and remove plugins or scripts the page does not need.'],
        'Core Web Vitals: LCP, INP, and CLS' => ['about' => 'Google\'s three user-experience scores: LCP is when the main content appears, INP is how fast the page reacts to a click, and CLS is how much the layout jumps.', 'fix' => 'Aim for LCP under 2.5 s, INP under 200 ms and CLS under 0.1. Preload the main image, keep JavaScript light, and give images and ads fixed sizes.'],
        'Image optimization' => ['about' => 'Whether images are larger than needed. Oversized images are the most common reason pages load slowly.', 'fix' => 'Resize images to the size they are shown at, save them as WebP or AVIF, and lazy-load images below the fold.'],
        'JavaScript and CSS loading' => ['about' => 'How much script and style code the page downloads. Heavy files delay the page and make it feel slow on phones.', 'fix' => 'Remove unused code and plugins, minify files, and load non-essential scripts with defer or async.'],
        'Render-blocking resources' => ['about' => 'Files the browser must finish downloading before it can draw anything, so visitors stare at a blank screen.', 'fix' => 'Inline the small CSS needed for the top of the page, defer the rest, and add defer to scripts in the page head.'],
        'Broken links and 404 errors' => ['about' => 'Links that lead to missing pages. They frustrate visitors and waste Google\'s crawl time.', 'fix' => 'Update each broken link to the right page, or redirect the old address to its replacement with a 301 redirect.'],
        'Redirect chains' => ['about' => 'A link that redirects more than once before reaching the final page, which slows visitors and Google down.', 'fix' => 'Point links and redirects straight to the final address so there is only one hop.'],
        'Duplicate URLs' => ['about' => 'Several addresses or titles showing the same content, so Google cannot tell which page to rank.', 'fix' => 'Pick one main address per page, redirect the others to it, and give every page its own title.'],
        'Canonical tags' => ['about' => 'A tag that tells Google which address is the main version of a page.', 'fix' => 'Add a canonical tag on every page that points to its own preferred address, and make sure it is not shared by different pages.'],
        'Sitemap.xml and robots.txt' => ['about' => 'The sitemap lists your pages for Google; robots.txt tells search engines what they may crawl.', 'fix' => 'Keep sitemap.xml up to date, mention it in robots.txt, and make sure robots.txt does not block important pages.'],
        'Indexing issues' => ['about' => 'Pages marked noindex or blocked from crawling cannot appear in Google results.', 'fix' => 'Remove noindex and robots.txt blocks from pages you want found, then request indexing in Google Search Console.'],
        'Mobile layout alignment' => ['about' => 'Whether the page lines up properly on a phone screen. Most visitors and Google\'s ranking use the mobile version.', 'fix' => 'Use a responsive layout and check the page on a real phone after each design change.'],
        'Tablet responsiveness' => ['about' => 'Whether the layout still works at tablet sizes, between phone and desktop.', 'fix' => 'Test at about 768 px wide and adjust columns, images and menus that break at that size.'],
        'Horizontal scrolling' => ['about' => 'Content wider than the screen, so visitors have to scroll sideways on a phone.', 'fix' => 'Find the element that is too wide (often a table, image or fixed-width box) and let it shrink or scroll inside itself.'],
        'Text overlapping' => ['about' => 'Text or elements sitting on top of each other, which makes the page hard to read.', 'fix' => 'Remove fixed heights and absolute positioning that do not adapt, and allow long words to wrap.'],
        'Image cropping' => ['about' => 'Images cut off or squashed on smaller screens, hiding products or text.', 'fix' => 'Use flexible image sizes and object-fit, and check which part of each image stays visible on phones.'],
        'Button and navigation issues' => ['about' => 'Menus and buttons that are too small, hidden or hard to tap on touch screens.', 'fix' => 'Make tap targets at least 44 px, keep the menu reachable on phones, and leave space between links.'],
        'Image ALT text' => ['about' => 'A short text description of an image, read aloud by screen readers and used by Google Images.', 'fix' => 'Add a short, specific alt text to every meaningful image, and an empty alt to purely decorative ones.'],
        'Heading hierarchy' => ['about' => 'Headings (H1, H2, H3) outline the page for screen readers and search engines.', 'fix' => 'Use one H1 per page and do not skip levels, for example from H2 straight to H4.'],
        'Color contrast' => ['about' => 'Whether text stands out enough from its background for people with weaker eyesight.', 'fix' => 'Use a contrast of at least 4.5:1 for normal text, for example darker grey text on white.'],
        'Keyboard navigation' => ['about' => 'Whether every link, button and form can be used with the Tab key alone.', 'fix' => 'Do not remove focus outlines, and avoid tabindex values that take controls out of the keyboard order.'],
        'Form labels' => ['about' => 'Every form field needs a label so people and screen readers know what to type.', 'fix' => 'Give every input a visible label connected with for and id, not just placeholder text.'],
        'ARIA attributes' => ['about' => 'Extra accessibility hints for screen readers. Wrong ARIA can make a page harder to use than none.', 'fix' => 'Make sure every aria-labelledby or aria-describedby points to an element that exists, and prefer plain HTML where possible.'],
        'HTTPS and SSL certificate' => ['about' => 'Whether the site uses a valid secure connection. Browsers warn visitors about sites without one.', 'fix' => 'Install a valid SSL certificate, renew it before it expires, and redirect every HTTP address to HTTPS.'],
        'Mixed content' => ['about' => 'A secure HTTPS page loading images or scripts over insecure HTTP, which browsers block or warn about.', 'fix' => 'Change every http:// file address on the page to https://.'],
        'Security headers' => ['about' => 'Server settings that protect visitors from attacks such as clickjacking and code injection.', 'fix' => 'Ask your developer or host to add Strict-Transport-Security, Content-Security-Policy, X-Frame-Options and X-Content-Type-Options.'],
        'Exposed sensitive information' => ['about' => 'Signs of hacked content, hidden spam links or private details visible in the page source.', 'fix' => 'Remove the suspicious code, change passwords, update your CMS and plugins, and scan the server for malware.'],
        'Third-party scripts' => ['about' => 'Scripts loaded from other companies\' servers. Each one can slow the page or become a security risk.', 'fix' => 'Remove scripts you no longer use and only load scripts from providers you trust.'],
        'Form security' => ['about' => 'Whether forms send data over HTTPS and include protection against fake submissions.', 'fix' => 'Make every form post to an HTTPS address and keep the CMS\'s built-in anti-spam token enabled.'],
        'Organization schema' => ['about' => 'Structured data that tells Google your company name, logo and contact details.', 'fix' => 'Add Organization JSON-LD to the home page with your name, logo, address and social profiles.'],
        'Product schema' => ['about' => 'Structured data that can show price, stock and ratings for products in Google results.', 'fix' => 'Add Product JSON-LD with name, image, and offer details to every product page.'],
        'FAQ schema' => ['about' => 'Structured data that marks up question-and-answer content on a page.', 'fix' => 'Add FAQPage JSON-LD only to pages that show the same questions and answers visibly.'],
        'Breadcrumb schema' => ['about' => 'Structured data that shows the page\'s place in the site, like Home > Chairs > Office chairs, in Google results.', 'fix' => 'Add BreadcrumbList JSON-LD that matches the breadcrumb trail shown on the page.'],
        'Article schema' => ['about' => 'Structured data for blog posts and news with the headline, author and date.', 'fix' => 'Add Article or BlogPosting JSON-LD with headline, image, author and publish date to each post.'],
        'Schema validation errors' => ['about' => 'Broken or incomplete structured data that Google will ignore.', 'fix' => 'Fix the reported errors and test the page with Google\'s Rich Results Test.'],
        'Header and footer alignment' => ['about' => 'Whether the header and footer line up and look the same across pages and screen sizes.', 'fix' => 'Use one shared header and footer template and check it at phone, tablet and desktop widths.'],
        'Missing images' => ['about' => 'Images that fail to load and show as empty boxes or broken icons.', 'fix' => 'Re-upload the missing files or correct the image addresses.'],
        'Broken buttons' => ['about' => 'Buttons or links with no text or no working destination.', 'fix' => 'Give every button a clear label and a working link or action, and remove disabled buttons that never turn on.'],
        'Incorrect internal links' => ['about' => 'Links between your own pages that are broken or point to the wrong place.', 'fix' => 'Update the links to the correct current page addresses.'],
        'Duplicate CTA' => ['about' => 'The same call-to-action button repeated many times on one page, which can confuse visitors.', 'fix' => 'Keep one clear main action per section and vary the wording where actions differ.'],
        'Typography and spacing' => ['about' => 'Text size, line spacing and gaps that make the page comfortable to read.', 'fix' => 'Use at least 16 px body text, comfortable line spacing and consistent gaps between sections.'],
        'Forms working or not' => ['about' => 'Whether forms have fields and send data securely. LeadRadar checks the structure but never submits your forms.', 'fix' => 'Submit each form yourself once after changes and confirm the enquiry arrives.'],
        'GA4 tracking' => ['about' => 'Whether Google Analytics 4 is installed so you can see visitors and where they come from.', 'fix' => 'Add the GA4 tag (G-XXXX) to every page, directly or through Google Tag Manager.'],
        'Google Tag Manager' => ['about' => 'A tool for managing tracking tags in one place without editing the website code each time.', 'fix' => 'Install the GTM container code in the head and body of every page, and add tags inside GTM.'],
        'Contact form tracking' => ['about' => 'Whether form submissions are recorded as conversions, so you know which pages bring enquiries.', 'fix' => 'Send a GA4 event, such as generate_lead, when a form is submitted successfully.'],
        'WhatsApp click tracking' => ['about' => 'Whether clicks on WhatsApp buttons are counted in analytics.', 'fix' => 'Add a click event in GTM or GA4 for links that start with wa.me or api.whatsapp.com.'],
        'Phone click tracking' => ['about' => 'Whether taps on phone numbers (tel: links) are counted in analytics.', 'fix' => 'Add a click event in GTM or GA4 for links that start with tel:.'],
        'Conversion events' => ['about' => 'Whether key actions such as enquiries and calls are marked as conversions in analytics.', 'fix' => 'Mark the important GA4 events as key events and check they appear in the GA4 real-time report.'],
        'Duplicate tracking scripts' => ['about' => 'The same analytics tag installed twice, which doubles visits and conversions in reports.', 'fix' => 'Keep each tag in one place only, either in the site code or in Google Tag Manager, not both.'],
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
            'checkDetails' => array_intersect_key(self::CHECK_DETAILS, array_flip($tool['checks'])),
            'actionUrl' => route($tool['route']),
            'run' => $run,
            'scanResult' => $scanResult,
            'siteId' => $siteId,
            'runId' => $runId,
        ]);
    }
}
