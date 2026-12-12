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
                                @else
                                    <p class="mt-1 text-sm text-slate-500">Whole website · {{ $selectedSite }}</p>
                                @endif
                            </div>
                            <nav aria-label="Graph period" class="flex flex-wrap gap-1.5">
                                @foreach(\App\Http\Controllers\SearchConsoleController::RANGES as $rangeValue => $rangeLabel)
                                    @php($isCurrentRange = $range === (string) $rangeValue)
                                    <a
                                        href="{{ route('search-console.index', array_filter(['site' => $selectedSite, 'range' => $rangeValue, 'query' => $selectedQuery, 'page' => $selectedPage], static fn ($value): bool => $value !== '')) }}"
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
                                <p class="mx-auto mt-2 max-w-xl text-sm leading-6 text-slate-500">Try a longer period. Search Console may omit low-volume queries and can delay recent data.</p>
                            </div>
                        @endif
                    </section>

                    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="query-heading">
                        <div class="flex flex-col gap-2 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                            <div>
                                <h2 id="query-heading" class="text-lg font-semibold text-slate-950">Queries and ranking pages</h2>
                                <p class="mt-1 text-sm text-slate-500">{{ $selectedSite }} · up to {{ number_format(count($rows)) }} query/page rows</p>
                            </div>
                            <span class="inline-flex w-fit items-center gap-2 rounded-full bg-indigo-50 px-3 py-1.5 text-xs font-medium text-indigo-700">
                                Average position is not a fixed rank
                            </span>
                        </div>

                        @if($rows !== [])
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[820px] text-left text-sm">
                                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th scope="col" class="px-5 py-3 sm:px-6">Search query</th>
                                            <th scope="col" class="px-5 py-3">Avg. position</th>
                                            <th scope="col" class="px-5 py-3">Clicks</th>
                                            <th scope="col" class="px-5 py-3">Impressions</th>
                                            <th scope="col" class="px-5 py-3">CTR</th>
                                            <th scope="col" class="px-5 py-3 sm:px-6">Page shown</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100">
                                        @foreach($rows as $row)
                                            <tr class="align-top transition hover:bg-slate-50/70">
                                                <td class="max-w-xs px-5 py-4 font-medium text-slate-900 sm:px-6">{{ $row['query'] }}</td>
                                                <td class="whitespace-nowrap px-5 py-4">
                                                    <span @class([
                                                        'inline-flex min-w-12 justify-center rounded-full px-2.5 py-1 text-xs font-semibold',
                                                        'bg-emerald-50 text-emerald-700' => $row['position'] <= 10,
                                                        'bg-amber-50 text-amber-800' => $row['position'] > 10 && $row['position'] <= 30,
                                                        'bg-slate-100 text-slate-700' => $row['position'] > 30,
                                                    ])>{{ number_format($row['position'], 1) }}</span>
                                                </td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['clicks']) }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['impressions']) }}</td>
                                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ number_format($row['ctr'] * 100, 1) }}%</td>
                                                <td class="max-w-sm px-5 py-4 text-xs leading-5 text-slate-600 sm:px-6"><span class="block truncate">{{ $row['page'] }}</span></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="px-5 py-12 text-center sm:px-6">
                                <h3 class="text-sm font-semibold text-slate-900">No query data for this period</h3>
                                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-500">Try a longer date range. Search Console may also delay recent data by a few days.</p>
                            </div>
                        @endif

                        <div class="border-t border-slate-100 px-5 py-3 text-xs leading-5 text-slate-500 sm:px-6">
                            Includes data up to yesterday (Google's time). The last 2–3 days are fresh data that Google is still finalizing, so they can change slightly. This report is limited to 250 query/page combinations.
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
