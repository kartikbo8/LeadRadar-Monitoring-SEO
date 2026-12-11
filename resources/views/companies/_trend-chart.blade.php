{{-- One daily Search Console metric as an SVG line chart with a hover crosshair (driven by resources/js/app.js).
     Expects $chart (from trendChart()), $metric, $chartId, $title, $description, $color and an optional $fontSize for small charts. --}}
<div class="relative" data-trend-chart="{{ $metric }}">
    <svg class="h-auto w-full touch-pan-y select-none outline-none focus-visible:ring-2 focus-visible:ring-indigo-400 rounded-lg" viewBox="0 0 800 200" role="img" tabindex="0" aria-label="{{ $title }}" aria-describedby="{{ $chartId }}-description">
        <desc id="{{ $chartId }}-description">{{ $description }} Hover, tap, or use the left and right arrow keys to read each day.</desc>
        @foreach($chart['axis_labels'] as $axisLabel)
            <line x1="56" y1="{{ $axisLabel['y'] }}" x2="760" y2="{{ $axisLabel['y'] }}" stroke="#e2e8f0" @if(! $loop->last) stroke-dasharray="4 5" @endif></line>
            <text x="48" y="{{ $axisLabel['y'] + 4 }}" text-anchor="end" fill="#64748b" font-size="{{ $fontSize ?? 11 }}">{{ $axisLabel['text'] }}</text>
        @endforeach
        <polyline points="{{ $chart['polyline'] }}" fill="none" stroke="{{ $color }}" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"></polyline>
        @if($chart['show_markers'])
            @foreach($chart['points'] as $point)
                <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="4" fill="{{ $color }}" stroke="white" stroke-width="2"></circle>
            @endforeach
        @endif
        @foreach($chart['date_labels'] as $dateLabel)
            <text x="{{ $dateLabel['x'] }}" y="184" text-anchor="{{ $dateLabel['anchor'] }}" fill="#64748b" font-size="{{ $fontSize ?? 11 }}">{{ $dateLabel['text'] }}</text>
        @endforeach
        <g data-trend-crosshair visibility="hidden">
            <line y1="18" y2="162" stroke="#94a3b8" stroke-width="1"></line>
            <circle r="6" fill="{{ $color }}" stroke="white" stroke-width="2.5"></circle>
        </g>
        <rect x="40" y="10" width="736" height="160" fill="transparent" data-trend-hit-area></rect>
    </svg>
    <div data-trend-tooltip hidden class="pointer-events-none absolute top-0 z-10 w-52 rounded-xl border border-slate-200 bg-white/95 p-3 text-xs shadow-lg backdrop-blur"></div>
</div>
