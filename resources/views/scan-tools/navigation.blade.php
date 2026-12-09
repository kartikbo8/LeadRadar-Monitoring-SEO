@php
    $scanRunQuery = isset($siteId, $runId) ? ['site_id' => $siteId, 'run_id' => $runId] : [];
    $scanNavigationItems = [
        'performance' => 'Performance',
        'technical-seo' => 'Technical SEO',
        'mobile' => 'Mobile',
        'accessibility' => 'Accessibility',
        'security' => 'Security',
        'schema' => 'Schema',
        'quality' => 'Website quality',
        'analytics' => 'Analytics',
    ];
    $workspaceNavigationItems = [
        'search-console' => ['label' => 'My Google rankings', 'url' => route('search-console.index')],
        'companies' => ['label' => 'Website audit', 'url' => route('companies.index')],
        'competitors' => ['label' => 'Competitor keywords', 'url' => route('competitors.index')],
        'health-monitor' => ['label' => 'Health monitor', 'url' => route('health-monitor.index')],
    ];
    $activeScan ??= null;
    $activePage ??= null;
    // Pages with their own desktop sidebar already list the workspace links there.
    $hasWorkspaceSidebar ??= false;
    $navigationSpacingClass ??= 'mb-6';
    $activeNavigationLabel = $scanNavigationItems[$activeScan ?? ''] ?? $workspaceNavigationItems[$activePage ?? '']['label'] ?? 'Browse tools';
    $mobileLinkClass = 'flex min-h-11 items-center rounded-lg px-3 py-2 text-sm font-medium transition';
    $desktopLinkClass = 'rounded-lg px-3 py-2 text-sm font-semibold transition';
    $activeLinkClass = 'bg-indigo-600 text-white';
    $idleLinkClass = 'text-slate-600 hover:bg-indigo-50 hover:text-indigo-700';
@endphp

<nav class="sticky top-2 z-30 min-w-0 {{ $navigationSpacingClass }} rounded-2xl border border-slate-200 bg-white/95 shadow-sm backdrop-blur" aria-label="Main navigation">
    <details class="group lg:hidden" data-navigation-menu>
        <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 rounded-2xl px-4 py-2 [&::-webkit-details-marker]:hidden">
            <span class="min-w-0">
                <span class="block text-[11px] font-medium uppercase tracking-wide text-slate-500">LeadRadar tools</span>
                <span class="mt-0.5 block truncate text-sm font-semibold text-indigo-700">{{ $activeNavigationLabel }}</span>
            </span>
            <span class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700">
                <span class="group-open:hidden">Menu</span>
                <span class="hidden group-open:inline">Close</span>
                <svg class="h-4 w-4 text-slate-500 transition group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M5.22 7.22a.75.75 0 0 1 1.06 0L10 10.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 8.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                </svg>
            </span>
        </summary>

        <div class="grid max-h-[70vh] gap-4 overflow-y-auto border-t border-slate-100 p-3">
            <div>
                <p class="px-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Workspace</p>
                <div class="mt-1 grid grid-cols-1 gap-1 min-[400px]:grid-cols-2">
                    @foreach($workspaceNavigationItems as $key => $item)
                        <a href="{{ $item['url'] }}" @if($activePage === $key) aria-current="page" @endif class="{{ $mobileLinkClass }} {{ $activePage === $key ? $activeLinkClass : $idleLinkClass }}">{{ $item['label'] }}</a>
                    @endforeach
                </div>
            </div>
            <div>
                <p class="px-3 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Scans</p>
                <div class="mt-1 grid grid-cols-2 gap-1 sm:grid-cols-4">
                    @foreach($scanNavigationItems as $key => $label)
                        <a href="{{ route('scan-tools.show', ['scan' => $key] + $scanRunQuery) }}" @if($activeScan === $key) aria-current="page" @endif class="{{ $mobileLinkClass }} {{ $activeScan === $key ? $activeLinkClass : $idleLinkClass }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
        </div>
    </details>

    <div class="hidden divide-y divide-slate-100 lg:block">
        @unless($hasWorkspaceSidebar)
            <div class="flex items-start gap-3 px-3 py-2">
                <span class="w-20 shrink-0 px-1 text-[11px] font-semibold uppercase leading-9 tracking-wide text-slate-500">Workspace</span>
                <div class="flex min-w-0 flex-1 flex-wrap gap-1">
                    @foreach($workspaceNavigationItems as $key => $item)
                        <a href="{{ $item['url'] }}" @if($activePage === $key) aria-current="page" @endif class="{{ $desktopLinkClass }} {{ $activePage === $key ? $activeLinkClass : $idleLinkClass }}">{{ $item['label'] }}</a>
                    @endforeach
                </div>
            </div>
        @endunless
        <div class="flex items-start gap-3 px-3 py-2">
            <span class="w-20 shrink-0 px-1 text-[11px] font-semibold uppercase leading-9 tracking-wide text-slate-500">Scans</span>
            <div class="flex min-w-0 flex-1 flex-wrap gap-1">
                @foreach($scanNavigationItems as $key => $label)
                    <a href="{{ route('scan-tools.show', ['scan' => $key] + $scanRunQuery) }}" @if($activeScan === $key) aria-current="page" @endif class="{{ $desktopLinkClass }} {{ $activeScan === $key ? $activeLinkClass : $idleLinkClass }}">{{ $label }}</a>
                @endforeach
            </div>
        </div>
    </div>
</nav>
