<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $tool['title'] }} · LeadRadar</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <div class="mx-auto max-w-[1440px] px-4 py-5 sm:px-6 lg:px-8">
        @include('scan-tools.navigation', ['activeScan' => $activeScan])

        <header class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
            <div class="grid gap-6 bg-gradient-to-br from-indigo-50 via-white to-white p-6 sm:p-9 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-end">
                <div>
                    <a href="{{ route('companies.index') }}" class="inline-flex min-h-6 items-center text-sm font-semibold text-indigo-700 hover:underline">&larr; Website dashboard</a>
                    <div class="mt-5 flex flex-wrap items-center gap-2">
                        <span class="rounded-full border border-indigo-200 bg-white px-3 py-1 text-xs font-semibold uppercase tracking-wide text-indigo-700">{{ $tool['priority'] }}</span>
                        <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ $tool['title'] }}</span>
                    </div>
                    <h1 class="mt-4 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">{{ $tool['title'] }}</h1>
                    <p class="mt-3 max-w-3xl text-base leading-7 text-slate-600">{{ $tool['summary'] }}</p>
                </div>
                <a href="{{ $actionUrl }}" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-200">
                    {{ $tool['action'] }} <span class="ml-2" aria-hidden="true">&rarr;</span>
                </a>
            </div>
        </header>

        <main class="mt-6 grid gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(280px,0.8fr)]">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" aria-labelledby="checks-heading">
                <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 pb-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-indigo-700">Scan checklist</p>
                        <h2 id="checks-heading" class="mt-1 text-xl font-semibold text-slate-950">What this scan checks</h2>
                    </div>
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ count($tool['checks']) }} checks</span>
                </div>
                <p class="mt-4 text-sm text-slate-500">Click a check to see what it means and how to fix it.</p>
                <ul class="mt-3 grid items-start gap-3 sm:grid-cols-2">
                    @foreach($tool['checks'] as $check)
                        <li>
                            <details class="group rounded-xl border border-slate-200 bg-slate-50 transition open:border-indigo-200 open:bg-white open:shadow-sm hover:border-indigo-200">
                                <summary class="flex min-h-16 cursor-pointer list-none items-start gap-3 rounded-xl p-3.5 focus:outline-none focus-visible:ring-4 focus-visible:ring-indigo-100 [&::-webkit-details-marker]:hidden">
                                    <span class="mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full bg-indigo-100 text-xs font-bold text-indigo-700" aria-hidden="true">{{ $loop->iteration }}</span>
                                    <span class="flex-1 text-sm leading-6 text-slate-700 group-open:font-semibold group-open:text-slate-950">{{ $check }}</span>
                                    <svg class="mt-1 h-4 w-4 shrink-0 text-slate-400 transition group-open:rotate-180 group-open:text-indigo-600" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M5.22 7.22a.75.75 0 0 1 1.06 0L10 10.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 8.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                                    </svg>
                                </summary>
                                <div class="grid gap-3 border-t border-slate-100 px-3.5 pb-4 pt-3 text-sm leading-6">
                                    @isset($checkDetails[$check])
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">What it checks</p>
                                            <p class="mt-1 text-slate-700">{{ $checkDetails[$check]['about'] }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-emerald-700">How to fix</p>
                                            <p class="mt-1 text-slate-700">{{ $checkDetails[$check]['fix'] }}</p>
                                        </div>
                                    @endisset
                                    <div class="flex flex-wrap gap-2">
                                        @if($scanResult !== null)
                                            <a href="#scan-results-heading" class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white transition hover:bg-indigo-700">See results for your site &darr;</a>
                                        @endif
                                        <a href="{{ $actionUrl }}" class="inline-flex items-center rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-800 transition hover:bg-indigo-100">Run this check on your website &rarr;</a>
                                    </div>
                                </div>
                            </details>
                        </li>
                    @endforeach
                </ul>
            </section>

            <aside class="space-y-6">
                <section class="rounded-2xl border border-indigo-200 bg-indigo-50 p-5 sm:p-6" aria-labelledby="coverage-heading">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-indigo-700">Current scanner coverage</p>
                    <h2 id="coverage-heading" class="mt-1 text-lg font-semibold text-indigo-950">What you can run now</h2>
                    <ul class="mt-4 grid gap-3">
                        @foreach($tool['available'] as $item)
                            <li class="flex items-start gap-2 text-sm leading-6 text-indigo-950">
                                <span class="mt-1 font-bold" aria-hidden="true">&#10003;</span>
                                <span>{{ $item }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <a href="{{ $actionUrl }}" class="mt-5 inline-flex w-full items-center justify-center rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-200">
                        {{ $tool['action'] }} <span class="ml-2" aria-hidden="true">&rarr;</span>
                    </a>
                    <p class="mt-3 text-xs leading-5 text-indigo-900">Detailed scans run together on a verified website. Add a site, confirm you are authorized, verify its DNS record, then select <span class="font-semibold">Run check now</span>. The finished report links back to this focused page.</p>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="report-help-heading">
                    <h2 id="report-help-heading" class="text-base font-semibold text-slate-950">Need to locate a heading?</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-600">In the website audit report, each heading shows its H1, H2, or H3 level and links back to the matching spot on the scanned page.</p>
                    <a href="{{ route('companies.index') }}" class="mt-3 inline-flex min-h-6 items-center text-sm font-semibold text-indigo-700 hover:underline">Open website audit &rarr;</a>
                </section>
            </aside>
        </main>

        @if($run)
            @if($scanResult !== null)
                @include('scan-tools.result')
            @else
                <div role="status" class="mt-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">This saved scan was created before this report type was added. Run a new health check to see its results.</div>
            @endif
        @endif
    </div>
</body>
</html>
