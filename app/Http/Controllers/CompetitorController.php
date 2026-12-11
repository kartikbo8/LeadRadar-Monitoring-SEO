<?php

namespace App\Http\Controllers;

use App\Exceptions\WebsiteAuditException;
use App\Services\CompetitorComparisonWorkbook;
use App\Services\CompetitorKeywordComparison;
use App\Services\WebsiteAuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompetitorController extends Controller
{
    /**
     * How long a successful website scan is reused before the site is crawled again.
     */
    private const AUDIT_CACHE_SECONDS = 3600;

    private const REQUEST_TIME_LIMIT_SECONDS = 90;

    public function index(
        Request $request,
        WebsiteAuditService $websiteAuditService,
        CompetitorKeywordComparison $keywordComparison,
        CompetitorComparisonWorkbook $comparisonWorkbook,
    ): View {
        $searchAttempted = $request->query->has('website');
        $competitor = trim((string) $request->query('website', ''));
        $ownWebsite = trim((string) $request->query('your_website', ''));
        $audit = null;
        $searchError = null;
        $comparison = null;
        $comparisonCharts = null;
        $ownAudit = null;
        $ownSiteError = null;

        if ($searchAttempted) {
            $validated = $request->validate([
                'website' => ['required', 'string', 'max:2048'],
                'your_website' => ['nullable', 'string', 'max:2048'],
            ]);

            $competitor = trim($validated['website']);
            $ownWebsite = trim($validated['your_website'] ?? '');

            // Two uncached crawls can each use the full crawl time budget.
            set_time_limit(self::REQUEST_TIME_LIMIT_SECONDS);

            try {
                $audit = $this->cachedAudit($websiteAuditService, $competitor);
            } catch (WebsiteAuditException $exception) {
                $searchError = $exception->getMessage();
            }

            if ($audit !== null && $ownWebsite !== '') {
                try {
                    $ownAudit = $this->cachedAudit($websiteAuditService, $ownWebsite);
                    $comparison = $keywordComparison->compare($audit, $ownAudit);
                    $comparisonCharts = $comparisonWorkbook->chartData($comparisonWorkbook->rows($audit, $ownAudit, $comparison));
                } catch (WebsiteAuditException $exception) {
                    $ownSiteError = $exception->getMessage();
                }
            }
        }

        return view('companies.competitors', compact(
            'competitor',
            'ownWebsite',
            'audit',
            'ownAudit',
            'comparison',
            'comparisonCharts',
            'searchAttempted',
            'searchError',
            'ownSiteError',
        ));
    }

    public function export(
        Request $request,
        WebsiteAuditService $websiteAuditService,
        CompetitorKeywordComparison $keywordComparison,
        CompetitorComparisonWorkbook $comparisonWorkbook,
    ): StreamedResponse|BinaryFileResponse|RedirectResponse {
        $validated = $request->validate([
            'website' => ['required', 'string', 'max:2048'],
            'your_website' => ['nullable', 'string', 'max:2048'],
        ]);

        set_time_limit(self::REQUEST_TIME_LIMIT_SECONDS);

        try {
            $audit = $this->cachedAudit($websiteAuditService, $validated['website']);
            $ownAudit = filled($validated['your_website'] ?? null)
                ? $this->cachedAudit($websiteAuditService, $validated['your_website'])
                : null;
        } catch (WebsiteAuditException) {
            return redirect()->route('competitors.index', array_filter([
                'website' => $validated['website'],
                'your_website' => $validated['your_website'] ?? null,
            ]));
        }

        if ($ownAudit !== null) {
            $fileName = 'competitor-comparison-'
                .Str::slug(str_replace('.', '-', $audit['domain'])).'-vs-'
                .Str::slug(str_replace('.', '-', $ownAudit['domain'])).'.xlsx';

            return response()->download(
                $comparisonWorkbook->build($audit, $ownAudit, $keywordComparison->compare($audit, $ownAudit)),
                $fileName,
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            )->deleteFileAfterSend();
        }

        $fileName = 'competitor-keywords-'.Str::slug(str_replace('.', '-', $audit['domain'])).'.csv';

        return response()->streamDownload(function () use ($audit): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Keyword', 'Occurrences', 'Pages', 'Page URLs'], escape: '');

            foreach ($audit['keywords'] as $keyword) {
                fputcsv($output, [
                    $keyword['term'],
                    $keyword['occurrences'],
                    $keyword['pages'],
                    implode(' ', array_column($keyword['page_details'], 'url')),
                ], escape: '');
            }

            fclose($output);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Scan a website, reusing a recent successful scan of the same normalized URL.
     *
     * @return array<string, mixed>
     *
     * @throws WebsiteAuditException
     */
    private function cachedAudit(WebsiteAuditService $websiteAuditService, string $website): array
    {
        return Cache::remember(
            'competitor-audit:v4:'.sha1($websiteAuditService->normalizeWebsite($website)),
            self::AUDIT_CACHE_SECONDS,
            fn (): array => $websiteAuditService->audit($website),
        );
    }
}
