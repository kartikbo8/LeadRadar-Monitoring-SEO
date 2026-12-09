<?php

namespace App\Services;

/**
 * Turns the on-page details found by the website audit into SEO problems and a 0–100 score per page.
 */
class SeoPageChecker
{
    public const TITLE_MIN_LENGTH = 30;

    public const TITLE_MAX_LENGTH = 60;

    public const DESCRIPTION_MIN_LENGTH = 70;

    public const DESCRIPTION_MAX_LENGTH = 160;

    public const THIN_CONTENT_WORDS = 300;

    private const ERROR_PENALTY = 15;

    private const WARNING_PENALTY = 7;

    /**
     * Add `checks`, `score` and `grade` to every page, and a site-wide `seo` summary to the audit.
     *
     * @param  array{pages: list<array<string, mixed>>}  $audit
     * @return array<string, mixed>
     */
    public function check(array $audit): array
    {
        $titleCounts = $this->duplicateCounts(array_map(
            static fn (array $page): ?string => ($page['has_title'] ?? true) ? $page['title'] : null,
            $audit['pages'],
        ));
        $descriptionCounts = $this->duplicateCounts(array_column($audit['pages'], 'description'));
        $canonicalCounts = $this->duplicateCounts(array_column($audit['pages'], 'canonical'));
        $problemCounts = [];

        foreach ($audit['pages'] as &$page) {
            $checks = $this->checksForPage($page, $titleCounts, $descriptionCounts, $canonicalCounts);
            $score = $this->score($checks);

            $page['checks'] = $checks;
            $page['score'] = $score;
            $page['grade'] = $this->grade($score);

            foreach ($checks as $check) {
                $problemCounts[$check['code']] ??= ['code' => $check['code'], 'severity' => $check['severity'], 'label' => $check['label'], 'pages' => 0];
                $problemCounts[$check['code']]['pages']++;
            }
        }
        unset($page);

        $scores = array_column($audit['pages'], 'score');
        $problems = array_values($problemCounts);

        usort($problems, static fn (array $first, array $second): int => [$first['severity'] === 'error' ? 0 : 1, -$first['pages']]
            <=> [$second['severity'] === 'error' ? 0 : 1, -$second['pages']]);

        $audit['seo'] = [
            'average_score' => $scores === [] ? null : (int) round(array_sum($scores) / count($scores)),
            'pages_with_problems' => count(array_filter($audit['pages'], static fn (array $page): bool => $page['checks'] !== [])),
            'problems' => $problems,
        ];

        return $audit;
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, int>  $titleCounts
     * @param  array<string, int>  $descriptionCounts
     * @param  array<string, int>  $canonicalCounts
     * @return list<array{code: string, severity: 'error'|'warning', label: string, message: string}>
     */
    private function checksForPage(array $page, array $titleCounts, array $descriptionCounts, array $canonicalCounts): array
    {
        $checks = [];
        $hasTitle = $page['has_title'] ?? true;
        $titleLength = $hasTitle ? mb_strlen($page['title']) : 0;
        $descriptionLength = mb_strlen($page['description']);

        if (! $hasTitle) {
            $checks[] = $this->problem('title_missing', 'error', 'Missing page title', 'The page has no <title>. Google shows the title as the link text in search results.');
        } elseif ($titleLength < self::TITLE_MIN_LENGTH) {
            $checks[] = $this->problem('title_short', 'warning', 'Title too short', "The title is {$titleLength} characters. Aim for ".self::TITLE_MIN_LENGTH.'–'.self::TITLE_MAX_LENGTH.' and include the main keyword.');
        } elseif ($titleLength > self::TITLE_MAX_LENGTH) {
            $checks[] = $this->problem('title_long', 'warning', 'Title too long', "The title is {$titleLength} characters. Google usually cuts it off after about ".self::TITLE_MAX_LENGTH.'.');
        }

        if ($hasTitle && ($titleCounts[$page['title']] ?? 0) > 1) {
            $others = $titleCounts[$page['title']] - 1;
            $checks[] = $this->problem('title_duplicate', 'warning', 'Duplicate title', "{$others} other scanned ".($others === 1 ? 'page has' : 'pages have').' the same title. Give each page its own title.');
        }

        if ($descriptionLength === 0) {
            $checks[] = $this->problem('description_missing', 'error', 'Missing meta description', 'Add a meta description of '.self::DESCRIPTION_MIN_LENGTH.'–'.self::DESCRIPTION_MAX_LENGTH.' characters. Google often shows it under the title.');
        } elseif ($descriptionLength < self::DESCRIPTION_MIN_LENGTH) {
            $checks[] = $this->problem('description_short', 'warning', 'Meta description too short', "The description is {$descriptionLength} characters. Aim for ".self::DESCRIPTION_MIN_LENGTH.'–'.self::DESCRIPTION_MAX_LENGTH.'.');
        } elseif ($descriptionLength > self::DESCRIPTION_MAX_LENGTH) {
            $checks[] = $this->problem('description_long', 'warning', 'Meta description too long', "The description is {$descriptionLength} characters. Google usually cuts it off after about ".self::DESCRIPTION_MAX_LENGTH.'.');
        }

        if ($descriptionLength > 0 && ($descriptionCounts[$page['description']] ?? 0) > 1) {
            $others = $descriptionCounts[$page['description']] - 1;
            $checks[] = $this->problem('description_duplicate', 'warning', 'Duplicate meta description', "{$others} other scanned ".($others === 1 ? 'page has' : 'pages have').' the same description.');
        }

        $canonical = $page['canonical'] ?? null;

        if ($canonical === null) {
            $checks[] = $this->problem('canonical_missing', 'warning', 'Canonical tag missing', 'Add a canonical link to identify the preferred URL for this page.');
        } elseif (($canonicalCounts[$canonical] ?? 0) > 1) {
            $checks[] = $this->problem('canonical_duplicate', 'warning', 'Duplicate canonical URL', 'Multiple scanned pages point to this same canonical URL.');
        }

        if (preg_match('/(?:^|[,\s])noindex(?:$|[,\s])/i', (string) ($page['robots'] ?? '')) === 1) {
            $checks[] = $this->problem('page_noindex', 'warning', 'Page tells search engines not to index it', 'The robots meta tag includes noindex. Remove it if this page should appear in search results.');
        }

        $h1Count = $page['h1_count'] ?? null;

        if ($h1Count === 0) {
            $checks[] = $this->problem('h1_missing', 'error', 'No H1 heading', 'Add one H1 heading that says what the page is about.');
        } elseif ($h1Count > 1) {
            $checks[] = $this->problem('h1_multiple', 'warning', 'More than one H1', "The page has {$h1Count} H1 headings. Use one H1 and H2/H3 for sections.");
        }

        if ($page['word_count'] < self::THIN_CONTENT_WORDS) {
            $checks[] = $this->problem('thin_content', 'warning', 'Thin content', "Only {$page['word_count']} words. Pages with under ".self::THIN_CONTENT_WORDS.' words rarely rank well.');
        }

        if (($page['mobile_viewport_configured'] ?? true) === false) {
            $checks[] = $this->problem('viewport_missing', 'error', 'Not set up for mobile', 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to the <head>.');
        }

        $missingAlt = $page['missing_image_alt_count'] ?? 0;

        if ($missingAlt > 0) {
            $checks[] = $this->problem('image_alt_missing', 'warning', 'Images without alt text', "{$missingAlt} ".($missingAlt === 1 ? 'image has' : 'images have').' no alt text. Describe each image for Google Images and screen readers.');
        }

        $brokenFragments = $page['broken_fragment_count'] ?? 0;

        if ($brokenFragments > 0) {
            $checks[] = $this->problem('broken_anchor', 'warning', 'Broken in-page links', "{$brokenFragments} #section ".($brokenFragments === 1 ? 'link points' : 'links point').' to a part of the page that does not exist.');
        }

        return $checks;
    }

    /**
     * @return array{code: string, severity: 'error'|'warning', label: string, message: string}
     */
    private function problem(string $code, string $severity, string $label, string $message): array
    {
        return compact('code', 'severity', 'label', 'message');
    }

    /**
     * @param  list<array{severity: string}>  $checks
     */
    private function score(array $checks): int
    {
        $penalty = 0;

        foreach ($checks as $check) {
            $penalty += $check['severity'] === 'error' ? self::ERROR_PENALTY : self::WARNING_PENALTY;
        }

        return max(0, 100 - $penalty);
    }

    /**
     * @return 'good'|'fair'|'poor'
     */
    private function grade(int $score): string
    {
        return match (true) {
            $score >= 80 => 'good',
            $score >= 50 => 'fair',
            default => 'poor',
        };
    }

    /**
     * How many pages share each value, ignoring empty values.
     *
     * @param  list<?string>  $values
     * @return array<string, int>
     */
    private function duplicateCounts(array $values): array
    {
        return array_count_values(array_filter(
            $values,
            static fn (?string $value): bool => $value !== null && $value !== '',
        ));
    }
}
