<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Google Rankings | LeadRadar</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <div class="min-h-screen lg:flex">
        <aside class="hidden w-64 shrink-0 border-r border-slate-200 bg-white lg:flex lg:flex-col">
            <a href="{{ route('search-console.index') }}" class="flex h-16 items-center gap-3 border-b border-slate-100 px-5">
                <span class="grid h-9 w-9 place-items-center rounded-xl bg-indigo-600 text-sm font-bold text-white">LR</span>
                <span class="text-base font-bold tracking-tight text-slate-950">LeadRadar</span>
            </a>
            <nav aria-label="SEO tools" class="flex-1 space-y-1 px-3 py-5 text-sm">
                <a href="{{ route('search-console.index') }}" aria-current="page" class="block rounded-lg bg-indigo-50 px-3 py-2.5 font-semibold text-indigo-700">My Google rankings</a>
                <a href="{{ route('competitors.index') }}" class="block rounded-lg px-3 py-2.5 text-slate-600 transition hover:bg-slate-100">Competitor page keywords</a>
                <a href="{{ route('companies.index') }}" class="block rounded-lg px-3 py-2.5 text-slate-600 transition hover:bg-slate-100">Website audit</a>
                <a href="{{ route('health-monitor.index') }}" class="block rounded-lg px-3 py-2.5 text-slate-600 transition hover:bg-slate-100">Health monitor</a>
            </nav>
            <div class="border-t border-slate-100 p-4">
                <p class="text-xs leading-5 text-slate-500">Google Search Console data is free and limited to properties your account can access.</p>
            </div>
        </aside>

        <div class="min-w-0 flex-1">
            <header class="border-b border-slate-200 bg-white">
                <div class="mx-auto max-w-[1440px] px-4 py-4 sm:px-6 lg:px-8">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-[0.14em] text-slate-500">SEO / Search performance</p>
                            <h1 class="mt-1 text-xl font-semibold tracking-tight text-slate-950 sm:text-2xl">My Google rankings</h1>
                        </div>
                        @if($token !== null)
                            <form method="POST" action="{{ route('search-console.disconnect') }}">
                                @csrf
                                <button type="submit" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50">Disconnect</button>
                            </form>
                        @endif
                    </div>
                </div>
            </header>

            <main class="mx-auto grid max-w-[1440px] gap-6 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
                @include('scan-tools.navigation', ['activePage' => 'search-console', 'hasWorkspaceSidebar' => true, 'navigationSpacingClass' => ''])

                @if(session('status'))
                    <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
                @endif

                @if($searchError)
                    <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm leading-6 text-rose-800">{{ $searchError }}</div>
                @endif

                @if($selectedQuery !== '' && $selectedPage !== '')
                    <section class="rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 sm:px-5" aria-labelledby="selected-ranking-heading">
                        <h2 id="selected-ranking-heading" class="text-sm font-semibold text-indigo-950">Selected keyword and page</h2>
                        <p class="mt-1 break-words text-sm text-indigo-900"><span class="font-medium">{{ $selectedQuery }}</span></p>
                        <p class="mt-1 break-all text-xs leading-5 text-indigo-800">{{ $selectedPage }}</p>
                        @if($selectedSite === '')
                            <p class="mt-2 text-xs leading-5 text-indigo-800">Choose a Search Console property that includes this page to load its ranking graph.</p>
                        @endif
                    </section>
                @endif

                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="connect-heading">
                    <div class="border-b border-slate-100 bg-gradient-to-br from-indigo-50 via-white to-white px-5 py-6 sm:px-7">
                        <span class="inline-flex items-center gap-2 rounded-full border border-indigo-100 bg-white px-3 py-1 text-xs font-semibold text-indigo-700">
                            <span class="h-2 w-2 rounded-full {{ $token !== null ? 'bg-emerald-500' : 'bg-amber-400' }}"></span>
                            {{ $token !== null ? 'Google account connected' : 'Free first-party data' }}
                        </span>
                        <h2 id="connect-heading" class="mt-4 text-lg font-semibold text-slate-950 sm:text-xl">Search Console performance</h2>
                        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
                            View the queries bringing people to your verified website, their Google average position, and the pages that appear in search.
                        </p>
                    </div>

                    @if(!$configured)
                        <div class="grid gap-5 p-5 sm:p-7 lg:grid-cols-[minmax(0,1.3fr)_minmax(260px,0.7fr)]">
                            <div>
                                <h3 class="text-sm font-semibold text-slate-900">Connect Google Search Console</h3>
                                <p class="mt-2 text-sm leading-6 text-slate-600">Set up a Google OAuth web client on your server to connect. No paid SEO API is used.</p>
                                <ol class="mt-4 grid gap-2 text-sm leading-6 text-slate-700">
                                    <li><span class="mr-2 font-semibold text-indigo-700">1.</span>Create an OAuth client in Google Cloud and enable the Search Console API.</li>
                                    <li><span class="mr-2 font-semibold text-indigo-700">2.</span>Add the callback URL below to the OAuth client's authorized redirect URIs.</li>
                                    <li><span class="mr-2 font-semibold text-indigo-700">3.</span>Set <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">GOOGLE_CLIENT_ID</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">GOOGLE_CLIENT_SECRET</code>, and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">GOOGLE_REDIRECT_URI</code> in the server's <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">.env</code>.</li>
                                    <li><span class="mr-2 font-semibold text-indigo-700">4.</span>Run <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">php artisan config:clear</code> and refresh this page. The connect button will then turn on.</li>
                                </ol>
                                <div class="mt-5 flex flex-col gap-2 sm:flex-row sm:items-center">
                                    <button type="button" disabled aria-describedby="connect-disabled-reason" class="inline-flex cursor-not-allowed items-center justify-center gap-2 rounded-xl bg-slate-200 px-5 py-3 text-sm font-semibold text-slate-500">
                                        Connect Search Console
                                    </button>
                                    <p id="connect-disabled-reason" class="text-xs leading-5 text-slate-500">Available after the three Google keys are added to <code class="font-mono">.env</code>.</p>
                                </div>
                            </div>
                            <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">OAuth callback URL</p>
                                <code class="mt-2 block break-all text-xs leading-5 text-slate-800">{{ route('search-console.callback') }}</code>
                                <p class="mt-3 text-xs leading-5 text-slate-500">The URL must exactly match your app's public host and port. Never paste OAuth secrets into chat or source control.</p>
                            </div>
                        </div>
                    @elseif($token === null)
                        <div class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-7">
                            <div>
                                <h3 class="text-sm font-semibold text-slate-900">Connect your Google account</h3>
                                <p class="mt-1 max-w-2xl text-sm leading-6 text-slate-600">Authorize read-only access to Search Console. Only properties available to that Google account will be listed.</p>
                            </div>
                            <a href="{{ route('search-console.connect', $rankingTarget) }}" class="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-200">
                                Connect Search Console
                                <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 17 17 7M7 7h10v10"></path>
                                </svg>
                            </a>
                        </div>
                    @else
                        <div class="p-5 sm:p-7">
                            @if($sites === [])
                                <div role="status" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-6 text-amber-900">
                                    No Search Console properties were returned for this Google account. Add and verify your website in Search Console, then reconnect or refresh this page.
                                </div>
                            @else
                                <form method="GET" action="{{ route('search-console.index') }}" class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_180px_auto]">
                                    @if($selectedQuery !== '' && $selectedPage !== '')
                                        <input type="hidden" name="query" value="{{ $selectedQuery }}">
                                        <input type="hidden" name="page" value="{{ $selectedPage }}">
                                    @endif
                                    <input type="hidden" name="min_impressions" value="{{ $minImpressions }}">
                                    <div class="min-w-0">
                                        <label for="site" class="mb-1.5 block text-sm font-medium text-slate-700">Search Console property</label>
                                        <select id="site" name="site" required class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 outline-none transition focus:border-indigo-500 focus:ring-4 focus:ring-indigo-100">
                                            <option value="">Choose a verified property</option>
                                            @foreach($sites as $site)
                                                <option value="{{ $site['site_url'] }}" @selected($selectedSite === $site['site_url'])>
                                                    {{ $site['site_url'] }} — {{ str_replace('_', ' ', $site['permission_level']) }}
                                                </option>
                                            @endforeach
                                        </select>
                                        @error('site')
                                            <p class="mt-1.5 text-sm text-rose-700">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label for="range" class="mb-1.5 block text-sm font-medium text-slate-700">Date range</label>
                                        <select id="range" name="range" class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 outline-none transition focus:border-indigo-500 focus:ring-4 focus:ring-indigo-100">
                                            @foreach(\App\Http\Controllers\SearchConsoleController::RANGES as $rangeValue => $rangeLabel)
                                                <option value="{{ $rangeValue }}" @selected($range === (string) $rangeValue)>{{ $rangeLabel }}</option>
                                            @endforeach
                                        </select>
                                        @error('range')
                                            <p class="mt-1.5 text-sm text-rose-700">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <div class="self-end">
                                        <button type="submit" class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-200 sm:w-auto">
                                            Load report
                                        </button>
                                    </div>
                                </form>
                            @endif
                        </div>
                    @endif
                </section>

                @if($summary)
                    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Search performance summary">
                        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                            <p class="text-sm font-medium text-slate-500">Google clicks</p>
                            <p class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">{{ number_format($summary['clicks']) }}</p>
                            <p class="mt-1 text-xs text-slate-500">Clicks from Google Search</p>
                        </article>
                        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                            <p class="text-sm font-medium text-slate-500">Impressions</p>
                            <p class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">{{ number_format($summary['impressions']) }}</p>
                            <p class="mt-1 text-xs text-slate-500">Times your site appeared</p>
                        </article>
                        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                            <p class="text-sm font-medium text-slate-500">Average CTR</p>
                            <p class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">{{ number_format($summary['ctr'] * 100, 1) }}%</p>
                            <p class="mt-1 text-xs text-slate-500">Clicks divided by impressions</p>
                        </article>
                        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                            <p class="text-sm font-medium text-slate-500">Average position</p>
                            <p class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">{{ number_format($summary['position'], 1) }}</p>
                            <p class="mt-1 text-xs text-slate-500">Average for the selected period</p>
                        </article>
                    </section>

                    @php($hasRankingTarget = $selectedQuery !== '' && $selectedPage !== '')
                    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="ranking-trend-heading">
                        <div class="flex flex-col gap-3 border-b border-slate-200 px-5 py-4 sm:px-6 lg:flex-row lg:items-start lg:justify-between">
                            <div class="min-w-0">
                                <h2 id="ranking-trend-heading" class="text-lg font-semibold text-slate-950">{{ $hasRankingTarget ? 'Daily Google average position' : 'Google ranking over time' }}</h2>
                                @if($hasRankingTarget)
                                    <p class="mt-1 break-words text-sm font-medium text-slate-700">{{ $selectedQuery }}</p>
                                    <p class="mt-1 break-all text-xs leading-5 text-slate-500">{{ $selectedPage }}</p>
                                    <a href="{{ route('search-console.index', ['site' => $selectedSite, 'range' => $range, 'min_impressions' => $minImpressions]) }}" class="mt-2 inline-block py-1 text-xs font-semibold text-indigo-700 hover:text-indigo-900">← Show the whole website instead</a>
                                @else
                                    <p class="mt-1 text-sm text-slate-500">Whole website · {{ $selectedSite }}</p>
                                @endif
                            </div>
                            <nav aria-label="Graph period" class="flex flex-wrap gap-1.5">
                                @foreach(\App\Http\Controllers\SearchConsoleController::RANGES as $rangeValue => $rangeLabel)
                                    @php($isCurrentRange = $range === (string) $rangeValue)
                                    <a
                                        href="{{ route('search-console.index', array_filter(['site' => $selectedSite, 'range' => $rangeValue, 'query' => $selectedQuery, 'page' => $selectedPage, 'min_impressions' => $minImpressions], static fn ($value): bool => $value !== '')) }}"
                                        @if($isCurrentRange) aria-current="true" @endif
                                        class="rounded-full border px-3 py-1.5 text-xs font-semibold transition {{ $isCurrentRange ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                                    >{{ str_replace('Last ', '', $rangeLabel) }}</a>
                                @endforeach
                            </nav>
                        </div>

                        @if($trend !== [] && $trendCharts !== null)
                            <div class="grid gap-6 p-4 sm:p-6" data-trend-hover="{{ json_encode($trendHover) }}">
                                <figure>
                                    <figcaption class="mb-1 flex flex-wrap items-baseline justify-between gap-2">
                                        <span class="text-sm font-semibold text-slate-950">Average position</span>
                                        <span class="text-xs text-slate-500">Lower is better. Top of the graph = best ranking. This is not a fixed rank.</span>
                                    </figcaption>
                                    @include('companies._trend-chart', [
                                        'chart' => $trendCharts['position'],
                                        'metric' => 'position',
                                        'chartId' => 'position-chart',
                                        'title' => $hasRankingTarget ? 'Daily average position for '.$selectedQuery : 'Daily average Google position for the whole website',
                                        'description' => 'Average Google position per day. Lower positions are better.',
                                        'color' => '#4f46e5',
                                    ])
                                </figure>
                                <div class="grid gap-6 lg:grid-cols-2">
                                    <figure>
                                        <figcaption class="mb-1 text-sm font-semibold text-slate-950">Clicks per day</figcaption>
                                        @include('companies._trend-chart', [
                                            'chart' => $trendCharts['clicks'],
                                            'metric' => 'clicks',
                                            'chartId' => 'clicks-chart',
                                            'title' => 'Google clicks per day',
                                            'description' => 'How many people clicked through to the website from Google each day.',
                                            'color' => '#257de0',
                                            'fontSize' => 17,
                                        ])
                                    </figure>
                                    <figure>
                                        <figcaption class="mb-1 text-sm font-semibold text-slate-950">Impressions per day</figcaption>
                                        @include('companies._trend-chart', [
                                            'chart' => $trendCharts['impressions'],
                                            'metric' => 'impressions',
                                            'chartId' => 'impressions-chart',
                                            'title' => 'Google impressions per day',
                                            'description' => 'How many times the website appeared in Google results each day.',
                                            'color' => '#257de0',
                                            'fontSize' => 17,
                                        ])
                                    </figure>
                                </div>
                                <p class="text-xs leading-5 text-slate-500">Move the mouse over any graph (or tap it on a phone) to see that day's position, clicks, impressions and CTR. Days without any Google data are skipped.</p>
                            </div>
                        @else
                            <div class="px-5 py-10 text-center sm:px-6">
                                <h3 class="text-sm font-semibold text-slate-900">{{ $hasRankingTarget ? 'No daily ranking data for this page and keyword' : 'No daily Google data for this period' }}</h3>
                                @if($hasRankingTarget)
                                    <p class="mx-auto mt-2 max-w-xl text-sm leading-6 text-slate-500">Google did not show <span class="font-medium text-slate-700">{{ $selectedPage }}</span> for "<span class="font-medium text-slate-700">{{ $selectedQuery }}</span>" in this period, so there is no ranking to draw. Try a longer period, or check the table below to see which page Google shows for this keyword.</p>
                                @else
                                    <p class="mx-auto mt-2 max-w-xl text-sm leading-6 text-slate-500">Try a longer period. Search Console may omit low-volume queries and can delay recent data.</p>
                                @endif
                            </div>
                        @endif
                    </section>

                    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="seo-keywords-heading">
                        <div class="flex flex-col gap-3 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-6">
                            <div>
                                <h2 id="seo-keywords-heading" class="scroll-mt-20 text-lg font-semibold text-slate-950">Your website's SEO keywords</h2>
                                <p class="mt-1 max-w-3xl text-sm leading-6 text-slate-500">The keywords written in your pages' meta keywords tag, and how each one does on Google: its rank, how many times Google showed your website for it, and every real search that contains it. The automatic searches Google found on its own are in the next table.</p>
                            </div>
                            @if(!$hasRankingTarget && $seoKeywords !== null)
                                <span class="inline-flex w-fit shrink-0 items-center rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-600">{{ number_format(count($seoKeywords)) }} {{ Str::plural('keyword', count($seoKeywords)) }} from {{ $seoKeywordPagesScanned }} {{ Str::plural('page', $seoKeywordPagesScanned) }}</span>
                            @endif
                        </div>

                        @if($hasRankingTarget)
                            <p class="px-5 py-6 text-sm leading-6 text-slate-600 sm:px-6">This report is limited to one keyword and page. <a href="{{ route('search-console.index', ['site' => $selectedSite, 'range' => $range, 'min_impressions' => $minImpressions]) }}#seo-keywords-heading" class="font-semibold text-indigo-700 hover:text-indigo-900">Show the whole website</a> to see your SEO keywords.</p>
                        @elseif($seoKeywordError !== null)
                            <div class="px-5 py-6 sm:px-6">
                                <p role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm leading-6 text-rose-800">Your website could not be read: {{ $seoKeywordError }}</p>
                            </div>
                        @elseif($seoKeywords === null)
                            <div class="flex flex-col gap-3 px-5 py-6 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                                <p class="text-sm leading-6 text-slate-600">LeadRadar reads up to 30 pages of your website to find these keywords. It takes up to a minute the first time.</p>
                                <a href="{{ route('search-console.index', ['site' => $selectedSite, 'range' => $range, 'min_impressions' => $minImpressions, 'seo_keywords' => 1]) }}#seo-keywords-heading" class="inline-flex shrink-0 items-center justify-center rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-200">Read SEO keywords from my website</a>
                            </div>
                        @elseif($seoKeywords === [])
                            <p class="px-5 py-6 text-sm leading-6 text-slate-600 sm:px-6">None of the {{ $seoKeywordPagesScanned }} pages read has a meta keywords tag, so there are no SEO keywords to show. The searches Google found on its own are in the table below.</p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[900px] text-left text-sm">
                                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th scope="col" class="px-5 py-3 sm:px-6">SEO keyword</th>
                                            <th scope="col" class="px-5 py-3">Google rank</th>
                                            <th scope="col" class="px-5 py-3">Times shown</th>
                                            <th scope="col" class="px-5 py-3">Clicks</th>
                                            <th scope="col" class="px-5 py-3">Searches containing it</th>
                                            <th scope="col" class="px-5 py-3 sm:px-6">Written on</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100">
                                        @foreach($seoKeywords as $seoKeyword)
                                            <tr class="align-top">
                                                <td class="px-5 py-4 font-medium text-slate-900 sm:px-6">{{ $seoKeyword['keyword'] }}</td>
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    @if($seoKeyword['exact'] !== null)
                                                        @php($exactRank = max(1, (int) round($seoKeyword['exact']['position'])))
                                                        <span class="inline-flex min-w-12 justify-center rounded-full px-2.5 py-1 text-sm font-bold {{ $exactRank <= 10 ? 'bg-emerald-100 text-emerald-800' : ($exactRank <= 20 ? 'bg-amber-100 text-amber-900' : 'bg-slate-200 text-slate-700') }}">#{{ $exactRank }}</span>
                                                        <span class="mt-1 block text-xs text-slate-500">avg {{ number_format($seoKeyword['exact']['position'], 1) }}</span>
                                                    @elseif($seoKeyword['best_position'] !== null)
                                                        <span class="text-sm text-slate-700">Not for this exact search</span>
                                                        <span class="mt-1 block text-xs text-slate-500">Best related: #{{ max(1, (int) round($seoKeyword['best_position'])) }}</span>
                                                    @else
                                                        <span class="inline-flex rounded-full bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700">Not seen on Google</span>
                                                    @endif
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($seoKeyword['impressions']) }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($seoKeyword['clicks']) }}</td>
                                                <td class="px-5 py-4 text-slate-700">
                                                    @if($seoKeyword['matches'] === [])
                                                        <span class="text-xs text-slate-500">No searches in this period</span>
                                                    @else
                                                        <details>
                                                            <summary class="cursor-pointer py-0.5 text-sm font-semibold text-indigo-700 hover:text-indigo-900">{{ number_format(count($seoKeyword['matches'])) }} {{ Str::plural('search', count($seoKeyword['matches'])) }}</summary>
                                                            <ul class="mt-2 max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 text-xs">
                                                                @foreach($seoKeyword['matches'] as $match)
                                                                    <li class="flex items-start justify-between gap-3 px-3 py-2">
                                                                        <span class="min-w-0 break-words text-slate-800">{{ $match['query'] }}</span>
                                                                        <span class="shrink-0 whitespace-nowrap text-slate-500">#{{ max(1, (int) round($match['position'])) }} · {{ number_format($match['impressions']) }} shown · {{ number_format($match['clicks']) }} {{ Str::plural('click', (int) $match['clicks']) }}</span>
                                                                    </li>
                                                                @endforeach
                                                            </ul>
                                                        </details>
                                                    @endif
                                                </td>
                                                <td class="max-w-xs px-5 py-4 text-xs leading-5 text-slate-600 sm:px-6">
                                                    <span class="block truncate">{{ $seoKeyword['pages'][0]['url'] }}</span>
                                                    @if(count($seoKeyword['pages']) > 1)
                                                        <span class="mt-0.5 block text-slate-400">+{{ count($seoKeyword['pages']) - 1 }} more {{ Str::plural('page', count($seoKeyword['pages']) - 1) }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <p class="border-t border-slate-100 px-5 py-3 text-xs leading-5 text-slate-500 sm:px-6">Times shown is how often Google showed your website for searches containing the keyword in this period (impressions). It is not the total number of people who searched it: Google does not share that in Search Console. Google also hides very rare searches for privacy, and ignores the meta keywords tag when ranking pages. Keywords are re-read from your website every hour.</p>
                        @endif
                    </section>

                    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="query-heading">
                        <div class="flex flex-col gap-2 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                            <div>
                                <h2 id="query-heading" class="text-lg font-semibold text-slate-950">Automatic searches on Google</h2>
                                <p class="mt-1 text-sm text-slate-500">Every search Google showed {{ $selectedSite }} for, found by Google on its own · sorted by Google rank, best first</p>
                            </div>
                            <span class="inline-flex w-fit items-center gap-2 rounded-full bg-indigo-50 px-3 py-1.5 text-xs font-medium text-indigo-700">
                                Average position is not a fixed rank
                            </span>
                        </div>

                        @php($hiddenRowCount = $allRowCount - count($rows))
                        <div class="flex flex-col gap-2 border-b border-slate-100 bg-slate-50/60 px-5 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                            <nav aria-label="Minimum impressions" class="flex flex-wrap items-center gap-1.5">
                                <span class="mr-1 text-xs font-medium text-slate-600">Show queries seen</span>
                                @foreach(\App\Http\Controllers\SearchConsoleController::MIN_IMPRESSIONS as $minValue => $minLabel)
                                    @php($isCurrentMin = $minImpressions === (string) $minValue)
                                    <a
                                        href="{{ route('search-console.index', array_filter(['site' => $selectedSite, 'range' => $range, 'query' => $selectedQuery, 'page' => $selectedPage, 'min_impressions' => (string) $minValue], static fn ($value): bool => $value !== '')) }}#query-heading"
                                        @if($isCurrentMin) aria-current="true" @endif
                                        class="rounded-full border px-3 py-1 text-xs font-semibold transition {{ $isCurrentMin ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' }}"
                                    >{{ $minLabel === 'All' ? 'All' : $minLabel.' times' }}</a>
                                @endforeach
                            </nav>
                            <p class="text-xs text-slate-500">
                                Showing {{ number_format(count($rows)) }} of {{ number_format($allRowCount) }}
                                @if($hiddenRowCount > 0)
                                    · {{ number_format($hiddenRowCount) }} hidden with fewer than {{ $minImpressions }} impressions
                                @endif
                            </p>
                        </div>

                        @if($rows !== [])
                            @php($groupStyles = [
                                ['card' => 'border-emerald-200 bg-emerald-50 text-emerald-800 hover:bg-emerald-100', 'badge' => 'bg-emerald-100 text-emerald-800', 'heading' => 'bg-emerald-50 text-emerald-900'],
                                ['card' => 'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100', 'badge' => 'bg-amber-100 text-amber-900', 'heading' => 'bg-amber-50 text-amber-950'],
                                ['card' => 'border-orange-200 bg-orange-50 text-orange-900 hover:bg-orange-100', 'badge' => 'bg-orange-100 text-orange-900', 'heading' => 'bg-orange-50 text-orange-950'],
                                ['card' => 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100', 'badge' => 'bg-slate-200 text-slate-700', 'heading' => 'bg-slate-100 text-slate-800'],
                            ])
                            <nav aria-label="Keywords by Google page" class="grid grid-cols-2 gap-3 border-b border-slate-100 px-5 py-4 sm:px-6 lg:grid-cols-4">
                                @foreach($rankGroups as $groupIndex => $group)
                                    <a href="#{{ $group['key'] }}" class="rounded-xl border px-4 py-3 transition {{ $groupStyles[$groupIndex]['card'] }}">
                                        <span class="block text-2xl font-bold">{{ number_format(count($group['rows'])) }}</span>
                                        <span class="mt-0.5 block text-xs font-semibold">{{ $group['label'] }}</span>
                                        <span class="mt-1 block text-xs opacity-80">{{ number_format($group['clicks']) }} {{ Str::plural('click', $group['clicks']) }}</span>
                                    </a>
                                @endforeach
                            </nav>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[820px] text-left text-sm">
                                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th scope="col" class="px-5 py-3 sm:px-6">Google rank</th>
                                            <th scope="col" class="px-5 py-3">Search query</th>
                                            <th scope="col" class="px-5 py-3">Clicks</th>
                                            <th scope="col" class="px-5 py-3">Impressions</th>
                                            <th scope="col" class="px-5 py-3">CTR</th>
                                            <th scope="col" class="px-5 py-3 sm:px-6">Page shown</th>
                                        </tr>
                                    </thead>
                                    @foreach($rankGroups as $groupIndex => $group)
                                        @continue($group['rows'] === [])
                                        <tbody id="{{ $group['key'] }}" class="scroll-mt-20 divide-y divide-slate-100 border-t border-slate-200">
                                            <tr>
                                                <th scope="colgroup" colspan="6" class="px-5 py-3 text-left sm:px-6 {{ $groupStyles[$groupIndex]['heading'] }}">
                                                    <span class="text-sm font-semibold">{{ $group['label'] }} · {{ number_format(count($group['rows'])) }} {{ Str::plural('keyword', count($group['rows'])) }} · {{ number_format($group['clicks']) }} {{ Str::plural('click', $group['clicks']) }}</span>
                                                    <span class="mt-0.5 block text-xs font-normal opacity-80">{{ $group['hint'] }}</span>
                                                </th>
                                            </tr>
                                        @foreach($group['rows'] as $row)
                                            @php($rank = max(1, (int) round($row['position'])))
                                            <tr class="align-top transition hover:bg-slate-50/70">
                                                <td class="whitespace-nowrap px-5 py-4 sm:px-6">
                                                    <span class="inline-flex min-w-12 justify-center rounded-full px-2.5 py-1 text-sm font-bold {{ $groupStyles[$groupIndex]['badge'] }}">#{{ $rank }}</span>
                                                    <span class="mt-1 block text-xs text-slate-500">avg {{ number_format($row['position'], 1) }}</span>
                                                </td>
                                                <td class="max-w-xs px-5 py-4 font-medium text-slate-900">{{ $row['query'] }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['clicks']) }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['impressions']) }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['ctr'] * 100, 1) }}%</td>
                                                <td class="max-w-sm px-5 py-4 text-xs leading-5 text-slate-600 sm:px-6">
                                                    <span class="block truncate">{{ $row['page'] !== '' ? $row['page'] : '—' }}</span>
                                                    @if($row['other_pages'] > 0)
                                                        <span class="mt-0.5 block text-slate-400">+{{ $row['other_pages'] }} more {{ Str::plural('page', $row['other_pages']) }} for this keyword</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        @elseif($allRowCount > 0)
                            <div class="px-5 py-12 text-center sm:px-6">
                                <h3 class="text-sm font-semibold text-slate-900">No query was seen {{ $minImpressions }}+ times in this period</h3>
                                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-500">Choose a smaller filter above or a longer period to see the {{ number_format($allRowCount) }} hidden queries.</p>
                            </div>
                        @else
                            <div class="px-5 py-12 text-center sm:px-6">
                                <h3 class="text-sm font-semibold text-slate-900">No query data for this period</h3>
                                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-500">Try a longer date range. Search Console may also delay recent data by a few days.</p>
                            </div>
                        @endif

                        <div class="border-t border-slate-100 px-5 py-3 text-xs leading-5 text-slate-500 sm:px-6">
                            Includes data up to yesterday (India time). The last 2–3 days are fresh data that Google is still finalizing, so they can change slightly, and the newest day may be incomplete until Google catches up. Rank is the keyword's average position across all your pages, as in the Queries tab of Search Console. Page shown is the page Google showed most often for that keyword.
                        </div>
                    </section>
                @endif

                <div role="note" class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm leading-6 text-slate-600">
                    Search Console can show clicks, impressions, queries, pages, and average position for properties your Google account can access. It cannot reveal competitor search rankings. <a href="{{ route('competitors.index') }}" class="font-semibold text-indigo-700 hover:text-indigo-900">Scan competitor page content instead</a>.
                </div>
            </main>
        </div>
    </div>
</body>
</html>
