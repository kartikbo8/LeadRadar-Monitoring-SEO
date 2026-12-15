@php($pageRows = collect($scanResult['pages'] ?? []))

<section class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="scan-results-heading">
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 pb-4">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.14em] text-emerald-700">Completed scan</p>
            <h2 id="scan-results-heading" class="mt-1 text-xl font-semibold text-slate-950">{{ $tool['title'] }} results</h2>
            <a href="{{ $run->monitoredSite->website_url }}" target="_blank" rel="noopener noreferrer" class="mt-1 inline-block break-all text-sm text-indigo-700 hover:underline">{{ $run->monitoredSite->host }} <span aria-hidden="true">&nearr;</span></a>
        </div>
        <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ $run->scanned_at?->timezone(config('app.display_timezone'))->format('M j, Y g:i A T') }}</span>
    </div>

    @switch($activeScan)
        @case('performance')
            <div class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-5">
                @foreach(['median_ttfb_ms' => 'Median TTFB', 'median_fcp_ms' => 'Median FCP', 'median_lcp_ms' => 'Median LCP', 'median_inp_ms' => 'Median INP', 'median_cls' => 'Median CLS'] as $key => $label)
                    <article class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                        <p class="text-xs font-medium text-slate-500">{{ $label }}</p>
                        <p class="mt-1 text-xl font-semibold text-slate-950">{{ $scanResult[$key] ?? '—' }}{{ str_ends_with($key, '_ms') && isset($scanResult[$key]) ? ' ms' : '' }}</p>
                    </article>
                @endforeach
            </div>
            <p class="mt-3 text-xs leading-5 text-slate-500">LCP, FCP, TTFB and CLS are synthetic browser measurements. INP appears only if a real interaction was observed during loading; CrUX field data is not included.</p>
            <div class="mt-5 overflow-x-auto">
                <table class="w-full min-w-[680px] text-left text-sm">
                    <thead><tr class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"><th class="py-2 pr-3">Page</th><th class="py-2 pr-3">LCP</th><th class="py-2 pr-3">CLS</th><th class="py-2 pr-3">Images</th><th class="py-2 pr-3">JS / CSS bytes</th><th class="py-2">Blocking files</th></tr></thead>
                    <tbody>
                        @foreach($pageRows as $page)
                            <tr class="border-b border-slate-100"><td class="max-w-64 truncate py-3 pr-3"><a class="text-indigo-700 hover:underline" href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a></td><td class="py-3 pr-3">{{ isset($page['lcp_ms']) ? $page['lcp_ms'].' ms' : '—' }}</td><td class="py-3 pr-3">{{ $page['cls'] ?? '—' }}</td><td class="py-3 pr-3">{{ $page['image_count'] ?? 0 }} · {{ $page['images_missing_dimensions'] ?? 0 }} missing sizes · {{ $page['images_cropped'] ?? 0 }} possible crops</td><td class="py-3 pr-3">{{ number_format($page['script_bytes'] ?? 0) }} / {{ number_format($page['stylesheet_bytes'] ?? 0) }}</td><td class="py-3">{{ ($page['render_blocking_scripts'] ?? 0) + ($page['stylesheet_count'] ?? 0) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @break

        @case('technical-seo')
            @php($crawlFiles = $scanResult['crawl_files'] ?? null)
            @php($links = $scanResult['links'] ?? [])
            @if($crawlFiles)
                <div class="mt-5 grid gap-3 sm:grid-cols-2">
                    <article class="min-w-0 break-words rounded-xl border border-slate-200 p-4"><h3 class="text-sm font-semibold">robots.txt</h3><p class="mt-1 text-sm text-slate-600">HTTP {{ $crawlFiles['robots']['status'] ?? 'unreachable' }} · {{ $crawlFiles['robots']['disallow_rules'] ?? 0 }} disallow rules</p>@foreach($crawlFiles['robots']['sitemap_directives'] ?? [] as $sitemapUrl)<a href="{{ $sitemapUrl }}" target="_blank" rel="noopener noreferrer" class="mt-1 block break-all py-1 text-xs text-indigo-700 hover:underline">Sitemap: {{ $sitemapUrl }}</a>@endforeach</article>
                    <article class="min-w-0 break-words rounded-xl border border-slate-200 p-4"><h3 class="text-sm font-semibold">sitemap.xml</h3><p class="mt-1 text-sm text-slate-600">HTTP {{ $crawlFiles['sitemap']['status'] ?? 'unreachable' }} · {{ $crawlFiles['sitemap']['urls'] ?? 0 }} URLs found</p></article>
                </div>
            @endif
            <div class="mt-5 overflow-x-auto">
                <table class="w-full min-w-[600px] text-left text-sm">
                    <thead><tr class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500"><th class="py-2 pr-3">Page</th><th class="py-2 pr-3">Canonical</th><th class="py-2 pr-3">Robots</th><th class="py-2">H1 count</th></tr></thead>
                    <tbody>@foreach($pageRows as $page)<tr class="border-b border-slate-100"><td class="max-w-56 truncate py-3 pr-3"><a class="text-indigo-700 hover:underline" href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a>@if($page['duplicate_title'])<span class="mt-1 block text-[11px] text-amber-800">Duplicate title</span>@endif @if($page['duplicate_url'])<span class="block text-[11px] text-amber-800">Duplicate path</span>@endif</td><td class="max-w-64 truncate py-3 pr-3">{{ $page['canonical'] ?? 'Missing' }} @if($page['canonical_duplicate'])<span class="block text-[11px] text-amber-800">Used by multiple pages</span>@endif</td><td class="py-3 pr-3">{{ $page['robots'] ?: 'default index' }} @if($page['noindex'])<span class="block text-[11px] text-rose-800">Noindex</span>@endif @if($page['robots_disallowed'])<span class="block text-[11px] text-amber-800">Disallowed by robots.txt</span>@endif</td><td class="py-3">{{ $page['h1_count'] ?? 0 }}</td></tr>@endforeach</tbody>
                </table>
            </div>
            <p class="mt-4 text-sm text-slate-600">Links checked: {{ $links['checked'] ?? 0 }} · Broken: {{ count($links['broken'] ?? []) }} · Redirect responses: {{ count($links['redirects'] ?? []) }}</p>
            @if(($links['redirects'] ?? []) !== [])<details class="mt-3 rounded-xl border border-slate-200 p-3"><summary class="cursor-pointer py-0.5 text-sm font-semibold text-slate-700">Review redirect chains</summary><ul class="mt-3 grid gap-2">@foreach($links['redirects'] as $redirect)<li class="rounded-lg bg-slate-50 p-3 text-xs"><a href="{{ $redirect['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-semibold text-indigo-700 hover:underline">{{ $redirect['url'] }}</a><p class="mt-1 text-slate-600">{{ $redirect['chain_hops'] }} hop(s) · final HTTP {{ $redirect['final_status'] ?? 'unknown' }}</p><ol class="mt-2 list-inside list-decimal text-slate-600">@foreach($redirect['chain'] as $hop)<li>HTTP {{ $hop['status'] }} → {{ $hop['location'] }}</li>@endforeach</ol></li>@endforeach</ul></details>@endif
            @if(($links['broken'] ?? []) !== [])<details class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3"><summary class="cursor-pointer py-0.5 text-sm font-semibold text-rose-900">{{ count($links['broken']) }} broken link(s)</summary><ul class="mt-3 grid gap-2">@foreach($links['broken'] as $broken)<li class="text-xs"><a href="{{ $broken['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all text-rose-800 underline">{{ $broken['url'] }}</a><span class="block text-slate-600">{{ $broken['reason'] }}</span></li>@endforeach</ul></details>@endif
            @break

        @case('mobile')
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                @foreach($scanResult as $row)
                    <article class="rounded-xl border {{ $row['status'] === 'ok' ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50' }} p-4">
                        <div class="flex items-center justify-between gap-2"><span class="text-sm font-semibold">{{ ucfirst($row['device']) }}</span><span class="text-xs font-bold uppercase">{{ $row['status'] }}</span></div>
                        <a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="mt-2 block truncate text-xs leading-6 text-indigo-700 hover:underline">{{ parse_url($row['url'], PHP_URL_PATH) ?: '/' }}</a>
                        <p class="mt-2 text-sm text-slate-700">{{ $row['detail'] }}</p>
                        @if($row['elements'] !== [])<p class="mt-2 text-xs text-slate-600">Elements: {{ implode(', ', $row['elements']) }}</p>@endif
                        @if(isset($row['screenshot']))
                            @php($screenshotUrl = route('health-monitor.sites.runs.screenshot', ['siteId' => $run->monitored_site_id, 'runId' => $run->id, 'shot' => $row['screenshot']]))
                            <a href="{{ $screenshotUrl }}" target="_blank" rel="noopener noreferrer" class="mt-3 block text-xs leading-6 font-semibold text-indigo-700 hover:underline">Open rendered screenshot &rarr;</a>
                            <a href="{{ $screenshotUrl }}" target="_blank" rel="noopener noreferrer" class="mt-2 block"><img src="{{ $screenshotUrl }}" alt="{{ ucfirst($row['device']) }} browser screenshot of {{ $row['url'] }} showing the responsive issue" loading="lazy" class="max-h-56 rounded-lg border border-slate-200 object-contain object-top"></a>
                        @endif
                    </article>
                @endforeach
            </div>
            @break

        @case('accessibility')
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                @foreach($pageRows as $page)
                    @php($issueCount = ($page['missing_alt'] ?? 0) + count($page['heading_issues'] ?? []) + count($page['unlabeled_controls'] ?? []) + count($page['low_contrast'] ?? []) + count($page['aria_issues'] ?? []) + count($page['controls_not_keyboard_reachable'] ?? []))
                    <article class="min-w-0 break-words rounded-xl border border-slate-200 p-4">
                        <div class="flex items-center justify-between gap-2"><a href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer" class="min-w-0 truncate text-sm leading-6 font-semibold text-indigo-700 hover:underline">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a><span class="shrink-0 rounded-full px-2 py-1 text-xs font-semibold {{ $issueCount === 0 ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900' }}">{{ $issueCount }} findings</span></div>
                        <p class="mt-2 text-xs leading-5 text-slate-600">{{ $page['missing_alt'] ?? 0 }} images missing alt · {{ count($page['unlabeled_controls'] ?? []) }} unlabeled controls · {{ count($page['low_contrast'] ?? []) }} sampled low-contrast items</p>
                        @foreach($page['heading_issues'] ?? [] as $issue)<p class="mt-2 text-xs text-amber-900">{{ $issue }}</p>@endforeach
                        @foreach($page['unlabeled_controls'] ?? [] as $issue)<p class="mt-1 text-xs text-amber-900">Unlabeled: {{ $issue }}</p>@endforeach
                        @foreach($page['low_contrast'] ?? [] as $issue)<p class="mt-1 text-xs text-amber-900">Contrast {{ $issue['ratio'] }}: {{ $issue['text'] }}</p>@endforeach
                        @foreach($page['aria_issues'] ?? [] as $issue)<p class="mt-1 text-xs text-amber-900">{{ $issue }}</p>@endforeach
                    </article>
                @endforeach
            </div>
            <p class="mt-4 text-xs leading-5 text-slate-500">Contrast is sampled from visible text and approximate computed backgrounds. Manual keyboard and screen-reader review is still needed.</p>
            @break

        @case('security')
            <ul class="mt-5 grid gap-2 sm:grid-cols-2">
                @foreach($scanResult['checks'] ?? [] as $check)
                    <li class="rounded-xl border p-4 {{ $check['status'] === 'pass' ? 'border-emerald-200 bg-emerald-50' : ($check['status'] === 'fail' ? 'border-rose-200 bg-rose-50' : 'border-amber-200 bg-amber-50') }}"><div class="flex items-center justify-between gap-3"><span class="text-sm font-semibold text-slate-900">{{ $check['label'] }}</span><span class="text-xs font-bold uppercase">{{ $check['status'] }}</span></div><p class="mt-1 text-sm leading-5 text-slate-700">{{ $check['detail'] }}</p></li>
                @endforeach
            </ul>
            @break

        @case('schema')
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                @foreach($pageRows as $page)
                    <article class="min-w-0 break-words rounded-xl border border-slate-200 p-4"><a href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer" class="block truncate text-sm leading-6 font-semibold text-indigo-700 hover:underline">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a><p class="mt-2 text-sm text-slate-700">Types: {{ ($page['types'] ?? []) !== [] ? implode(', ', $page['types']) : 'No JSON-LD or Microdata found' }}</p>@foreach($page['errors'] ?? [] as $error)<p class="mt-2 text-xs text-rose-800">{{ $error }}</p>@endforeach</article>
                @endforeach
            </div>
            @break

        @case('quality')
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                @foreach($pageRows as $page)
                    <article class="min-w-0 break-words rounded-xl border border-slate-200 p-4"><a href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer" class="block truncate text-sm leading-6 font-semibold text-indigo-700 hover:underline">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a><dl class="mt-3 grid grid-cols-2 gap-2 text-xs"><div><dt class="text-slate-500">Visible buttons</dt><dd class="font-semibold">{{ $page['visible_buttons'] ?? 0 }}</dd></div><div><dt class="text-slate-500">Disabled</dt><dd class="font-semibold">{{ $page['disabled_buttons'] ?? 0 }}</dd></div><div><dt class="text-slate-500">Empty links</dt><dd class="font-semibold">{{ $page['empty_links'] ?? 0 }}</dd></div><div><dt class="text-slate-500">Broken images</dt><dd class="font-semibold">{{ $page['broken_images'] ?? 0 }}</dd></div><div><dt class="text-slate-500">Forms without fields</dt><dd class="font-semibold">{{ $page['forms_without_controls'] ?? 0 }}</dd></div></dl>@foreach($page['duplicate_ctas'] ?? [] as $cta)<p class="mt-2 text-xs text-amber-900">Repeated button “{{ $cta['text'] }}” ({{ $cta['count'] }} times)</p>@endforeach @foreach($page['overlapping_content'] ?? [] as $overlap)<p class="mt-1 text-xs text-amber-900">Possible overlap: {{ $overlap['first'] }} / {{ $overlap['second'] }}</p>@endforeach @if(($page['forms'] ?? []) !== [])<details class="mt-3 rounded-lg bg-slate-50 p-2"><summary class="cursor-pointer py-1 text-xs font-semibold text-slate-700">{{ count($page['forms']) }} form structure(s) (not submitted)</summary><ul class="mt-2 grid gap-2">@foreach($page['forms'] as $form)<li class="text-xs text-slate-600">{{ $form['method'] }} · {{ $form['controls'] }} controls · {{ $form['secure'] ? 'HTTPS action' : 'HTTP action' }} · {{ $form['csrf_token_present'] ? 'token field found' : 'no token field found' }}<span class="block break-all text-[11px]">{{ $form['action'] }}</span></li>@endforeach</ul></details>@endif</article>
                @endforeach
            </div>
            @if(($scanResult['broken_links'] ?? []) !== [])<details class="mt-4 rounded-xl border border-rose-200 bg-rose-50 p-3"><summary class="cursor-pointer py-0.5 text-sm font-semibold text-rose-900">{{ count($scanResult['broken_links']) }} broken link(s)</summary><ul class="mt-3 grid gap-2">@foreach(array_slice($scanResult['broken_links'], 0, 30) as $link)<li class="text-xs"><a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all text-rose-800 underline">{{ $link['url'] }}</a><span class="block text-slate-600">{{ $link['reason'] }}</span></li>@endforeach</ul></details>@endif
            @if(($scanResult['broken_resources'] ?? []) !== [])<details class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3"><summary class="cursor-pointer py-0.5 text-sm font-semibold text-amber-950">{{ count($scanResult['broken_resources']) }} broken resource(s)</summary><ul class="mt-3 grid gap-2">@foreach(array_slice($scanResult['broken_resources'], 0, 30) as $resource)<li class="text-xs"><a href="{{ $resource['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all text-indigo-700 underline">{{ $resource['url'] }}</a><span class="ml-2 text-slate-600">{{ $resource['type'] }} · {{ $resource['status'] ?? $resource['error'] }}</span></li>@endforeach</ul></details>@endif
            @break

        @case('analytics')
            <div class="mt-5 grid gap-3 sm:grid-cols-3">
                <article class="rounded-xl border border-slate-200 bg-slate-50 p-4"><p class="text-xs font-medium text-slate-500">GA4 measurement IDs</p><p class="mt-2 break-words text-sm font-semibold">{{ ($scanResult['ga4_ids'] ?? []) !== [] ? implode(', ', $scanResult['ga4_ids']) : 'Not detected' }}</p></article>
                <article class="rounded-xl border border-slate-200 bg-slate-50 p-4"><p class="text-xs font-medium text-slate-500">GTM container IDs</p><p class="mt-2 break-words text-sm font-semibold">{{ ($scanResult['gtm_ids'] ?? []) !== [] ? implode(', ', $scanResult['gtm_ids']) : 'Not detected' }}</p></article>
                <article class="rounded-xl border border-slate-200 bg-slate-50 p-4"><p class="text-xs font-medium text-slate-500">Duplicate tags</p><p class="mt-2 text-sm font-semibold">GA4 {{ $scanResult['duplicate_ga4_tags'] ?? 0 }} · GTM {{ $scanResult['duplicate_gtm_tags'] ?? 0 }}</p></article>
            </div>
            <div class="mt-5 grid gap-3 sm:grid-cols-2">@foreach($pageRows as $page)<article class="min-w-0 break-words rounded-xl border border-slate-200 p-4"><a href="{{ $page['url'] }}" target="_blank" rel="noopener noreferrer" class="block truncate text-sm leading-6 font-semibold text-indigo-700 hover:underline">{{ parse_url($page['url'], PHP_URL_PATH) ?: '/' }}</a><p class="mt-2 text-xs text-slate-600">{{ $page['forms'] ?? 0 }} forms · {{ $page['forms_with_tracking_hooks'] ?? 0 }} form hooks · {{ $page['tracking_event_markers'] ?? 0 }} event-code markers</p>@foreach($page['trackable_links'] ?? [] as $link)<p class="mt-1 text-xs text-slate-700">{{ $link['type'] }} link {{ $link['tracking_marker'] ? '(tracking marker found)' : '(no tracking marker found)' }}: {{ $link['label'] ?: $link['href'] }}</p>@endforeach</article>@endforeach</div>
            <p class="mt-4 text-xs leading-5 text-slate-500">Tag detection confirms code is present in page source; it does not confirm that Google receives an event or that a conversion is configured correctly.</p>
            @break
    @endswitch
</section>
