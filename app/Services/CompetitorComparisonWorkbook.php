<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Builds the competitor keyword comparison as an Excel workbook with a summary, charts and a sortable table.
 */
class CompetitorComparisonWorkbook
{
    private const COMPETITOR_COLOR = 'F47230';

    private const OWN_COLOR = '257DE0';

    private const TOP_KEYWORD_LIMIT = 10;

    private const STYLE_TITLE = 1;

    private const STYLE_SUBTITLE = 2;

    private const STYLE_HEADER = 3;

    private const STYLE_TEXT = 4;

    private const STYLE_NUMBER = 5;

    private const STYLE_WRAP = 6;

    private const STYLE_SECTION = 11;

    private const STYLE_KEYWORD = 12;

    private const PRIORITY_STYLES = [
        KeywordPriority::HIGH => 7,
        KeywordPriority::CHECK => 8,
        KeywordPriority::KEEP => 9,
        KeywordPriority::IGNORE => 10,
    ];

    private const STATUS_LABELS = [
        'missing' => 'Content gap',
        'shared' => 'Shared',
        'own_only' => 'Only on your site',
    ];

    public function __construct(private KeywordPriority $keywordPriority) {}

    /**
     * One row per compared keyword, most urgent priority first.
     *
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>  $ownAudit
     * @param  array{missing: list<array<string, mixed>>, shared: list<array<string, mixed>>, own_only: list<array<string, mixed>>}  $comparison
     * @return list<array{term: string, status: string, priority: string, action: string, reason: string, competitor_occurrences: int, competitor_pages: int, own_occurrences: int, own_pages: int, competitor_urls: list<string>}>
     */
    public function rows(array $audit, array $ownAudit, array $comparison): array
    {
        $competitorKeywords = array_column($audit['keywords'], null, 'term');
        $competitorPagesScanned = max(1, (int) $audit['pages_scanned']);
        $ownPagesScanned = max(1, (int) $ownAudit['pages_scanned']);
        $rows = [];

        foreach (self::STATUS_LABELS as $group => $label) {
            foreach ($comparison[$group] as $entry) {
                $term = $entry['term'];
                $competitorOccurrences = (int) ($entry['competitor_occurrences'] ?? 0);
                $ownOccurrences = (int) ($entry['own_occurrences'] ?? 0);
                $competitorPages = (int) ($audit['term_pages'][$term] ?? 0);
                $rating = $this->keywordPriority->rate(
                    $term,
                    $group,
                    $competitorPages,
                    $competitorOccurrences / $competitorPagesScanned,
                    $ownOccurrences / $ownPagesScanned,
                    $audit['domain'],
                    [$audit['domain'], $ownAudit['domain']],
                );

                $rows[] = [
                    'term' => $term,
                    'status' => $label,
                    ...$rating,
                    'competitor_occurrences' => $competitorOccurrences,
                    'competitor_pages' => $competitorPages,
                    'own_occurrences' => $ownOccurrences,
                    'own_pages' => (int) ($ownAudit['term_pages'][$term] ?? 0),
                    'competitor_urls' => array_column($competitorKeywords[$term]['page_details'] ?? [], 'url'),
                ];
            }
        }

        $priorityOrder = array_flip(KeywordPriority::ORDER);

        usort($rows, static fn (array $first, array $second): int => $priorityOrder[$first['priority']] <=> $priorityOrder[$second['priority']]
            ?: max($second['competitor_occurrences'], $second['own_occurrences']) <=> max($first['competitor_occurrences'], $first['own_occurrences']));

        return $rows;
    }

    /**
     * The most used meaningful keywords and the keyword count per priority, shared by the page and the workbook charts.
     *
     * @param  list<array<string, mixed>>  $rows  Rows from rows().
     * @return array{top_keywords: list<array<string, mixed>>, priority_counts: array<string, int>}
     */
    public function chartData(array $rows): array
    {
        $topKeywords = array_values(array_filter($rows, static fn (array $row): bool => $row['priority'] !== KeywordPriority::IGNORE));
        usort($topKeywords, static fn (array $first, array $second): int => max($second['competitor_occurrences'], $second['own_occurrences']) <=> max($first['competitor_occurrences'], $first['own_occurrences']));

        $priorityCounts = array_fill_keys(KeywordPriority::ORDER, 0);

        foreach ($rows as $row) {
            $priorityCounts[$row['priority']]++;
        }

        return [
            'top_keywords' => array_slice($topKeywords, 0, self::TOP_KEYWORD_LIMIT),
            'priority_counts' => $priorityCounts,
        ];
    }

    /**
     * Write the workbook to a temporary file and return its path.
     *
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>  $ownAudit
     * @param  array{missing: list<array<string, mixed>>, shared: list<array<string, mixed>>, own_only: list<array<string, mixed>>}  $comparison
     */
    public function build(array $audit, array $ownAudit, array $comparison): string
    {
        $rows = $this->rows($audit, $ownAudit, $comparison);
        $competitor = $audit['domain'];
        $own = $ownAudit['domain'];
        ['top_keywords' => $topKeywords, 'priority_counts' => $priorityCounts] = $this->chartData($rows);

        [$summarySheet, $summaryRefs] = $this->summarySheet($audit, $ownAudit, $rows, $priorityCounts, $topKeywords);

        $files = [
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->rootRelationships(),
            'xl/workbook.xml' => $this->workbookXml(count($rows)),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelationships(),
            'xl/styles.xml' => $this->styles(),
            'xl/worksheets/sheet1.xml' => $summarySheet,
            'xl/worksheets/_rels/sheet1.xml.rels' => $this->relationships([
                ['rId1', 'drawing', '../drawings/drawing1.xml'],
            ]),
            'xl/worksheets/sheet2.xml' => $this->keywordSheet($rows, $competitor, $own),
            'xl/worksheets/sheet3.xml' => $this->pagesSheet($rows, $competitor),
            'xl/drawings/drawing1.xml' => $this->drawing(),
            'xl/drawings/_rels/drawing1.xml.rels' => $this->relationships([
                ['rId1', 'chart', '../charts/chart1.xml'],
                ['rId2', 'chart', '../charts/chart2.xml'],
            ]),
            'xl/charts/chart1.xml' => $this->topKeywordsChart($summaryRefs['top'], $topKeywords, $competitor, $own),
            'xl/charts/chart2.xml' => $this->priorityChart($summaryRefs['priority'], $priorityCounts),
        ];

        $path = tempnam(sys_get_temp_dir(), 'comparison');
        $zip = new ZipArchive;

        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel file.');
        }

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return $path;
    }

    /**
     * @param  array<string, mixed>  $audit
     * @param  array<string, mixed>  $ownAudit
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $priorityCounts
     * @param  list<array<string, mixed>>  $topKeywords
     * @return array{0: string, 1: array{top: array{first: int, last: int}, priority: array{first: int, last: int}}}
     */
    private function summarySheet(array $audit, array $ownAudit, array $rows, array $priorityCounts, array $topKeywords): array
    {
        $competitor = $audit['domain'];
        $own = $ownAudit['domain'];
        $statusCounts = array_count_values(array_column($rows, 'status'));
        $sheetRows = [];
        $row = 1;

        $sheetRows[$row++] = [[$this->text('Competitor keyword comparison'), self::STYLE_TITLE]];
        $sheetRows[$row++] = [[$this->text(sprintf('%s (competitor) vs %s (your site), created %s', $competitor, $own, now()->format('j M Y'))), self::STYLE_SUBTITLE]];
        $row++;

        $sheetRows[$row++] = [[$this->text('Key numbers'), self::STYLE_SECTION], [$this->text(''), self::STYLE_SECTION]];

        foreach ([
            'Competitor pages scanned' => (int) $audit['pages_scanned'],
            'Your pages scanned' => (int) $ownAudit['pages_scanned'],
            'Keywords compared' => count($rows),
            'Content gaps (only competitor)' => $statusCounts[self::STATUS_LABELS['missing']] ?? 0,
            'Shared keywords' => $statusCounts[self::STATUS_LABELS['shared']] ?? 0,
            'Only on your site' => $statusCounts[self::STATUS_LABELS['own_only']] ?? 0,
        ] as $label => $value) {
            $sheetRows[$row++] = [[$this->text($label), self::STYLE_TEXT], [$this->number($value), self::STYLE_NUMBER]];
        }

        $row++;
        $sheetRows[$row++] = [[$this->text('Priority'), self::STYLE_HEADER], [$this->text('Keywords'), self::STYLE_HEADER]];
        $priorityFirst = $row;

        foreach ($priorityCounts as $priority => $count) {
            $sheetRows[$row++] = [[$this->text($priority), self::PRIORITY_STYLES[$priority]], [$this->number($count), self::STYLE_NUMBER]];
        }

        $priorityLast = $row - 1;
        $row++;

        $sheetRows[$row++] = [
            [$this->text('Top keywords (times used)'), self::STYLE_HEADER],
            [$this->text($competitor), self::STYLE_HEADER],
            [$this->text($own), self::STYLE_HEADER],
        ];
        $topFirst = $row;

        foreach ($topKeywords as $keyword) {
            $sheetRows[$row++] = [
                [$this->text($keyword['term']), self::STYLE_TEXT],
                [$this->number($keyword['competitor_occurrences']), self::STYLE_NUMBER],
                [$this->number($keyword['own_occurrences']), self::STYLE_NUMBER],
            ];
        }

        $topLast = max($topFirst, $row - 1);
        $row++;

        $sheetRows[$row++] = [[$this->text('How to read this file'), self::STYLE_SECTION], [$this->text(''), self::STYLE_SECTION], [$this->text(''), self::STYLE_SECTION]];

        foreach ([
            KeywordPriority::HIGH.': both sites use it, but the competitor uses it much more. Do these first.',
            KeywordPriority::CHECK.': only the competitor uses it. Add it only if you sell that.',
            KeywordPriority::KEEP.': you cover it as well as the competitor, or only you cover it.',
            KeywordPriority::IGNORE.': menu, button, price or brand words that do not help SEO.',
            'Numbers = how often a word appears on scanned pages, not Google traffic or rankings.',
            'Full list with filters: Keywords sheet. Where each word appears: Competitor pages sheet.',
        ] as $note) {
            $sheetRows[$row++] = [[$this->text($note), 0]];
        }

        $columns = [[1, 1, 36], [2, 2, 22], [3, 3, 22], [4, 4, 3]];

        return [
            $this->worksheet($sheetRows, $columns, drawing: true),
            [
                'top' => ['first' => $topFirst, 'last' => $topLast],
                'priority' => ['first' => $priorityFirst, 'last' => $priorityLast],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function keywordSheet(array $rows, string $competitor, string $own): string
    {
        $sheetRows = [1 => array_map(fn (string $heading): array => [$this->text($heading), self::STYLE_HEADER], [
            'Keyword',
            'Priority',
            'What to do',
            'Why',
            'Status',
            $competitor.' uses',
            $competitor.' pages',
            $own.' uses',
            $own.' pages',
        ])];

        foreach ($rows as $index => $keyword) {
            $sheetRows[$index + 2] = [
                [$this->text($keyword['term']), self::STYLE_KEYWORD],
                [$this->text($keyword['priority']), self::PRIORITY_STYLES[$keyword['priority']]],
                [$this->text($keyword['action']), self::STYLE_WRAP],
                [$this->text($keyword['reason']), self::STYLE_WRAP],
                [$this->text($keyword['status']), self::STYLE_TEXT],
                [$this->number($keyword['competitor_occurrences']), self::STYLE_NUMBER],
                [$this->number($keyword['competitor_pages']), self::STYLE_NUMBER],
                [$this->number($keyword['own_occurrences']), self::STYLE_NUMBER],
                [$this->number($keyword['own_pages']), self::STYLE_NUMBER],
            ];
        }

        $columns = [[1, 1, 18], [2, 2, 20], [3, 3, 46], [4, 4, 46], [5, 5, 17], [6, 9, 16]];
        $lastRow = count($rows) + 1;

        return $this->worksheet($sheetRows, $columns, freezeHeader: true, autoFilter: "A1:I{$lastRow}");
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function pagesSheet(array $rows, string $competitor): string
    {
        $sheetRows = [1 => [
            [$this->text('Keyword'), self::STYLE_HEADER],
            [$this->text($competitor.' page where it appears'), self::STYLE_HEADER],
        ]];
        $row = 2;

        foreach ($rows as $keyword) {
            foreach ($keyword['competitor_urls'] as $url) {
                $sheetRows[$row++] = [[$this->text($keyword['term']), self::STYLE_TEXT], [$this->text($url), self::STYLE_TEXT]];
            }
        }

        return $this->worksheet($sheetRows, [[1, 1, 18], [2, 2, 90]], freezeHeader: true, autoFilter: 'A1:B'.max(1, $row - 1));
    }

    /**
     * @param  array<int, list<array{0: string|int, 1: int}>>  $rows  Cell values with their style index, keyed by row number.
     * @param  list<array{0: int, 1: int, 2: int}>  $columns  First column, last column and width.
     */
    private function worksheet(array $rows, array $columns, bool $freezeHeader = false, ?string $autoFilter = null, bool $drawing = false): string
    {
        $pane = $freezeHeader
            ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
            : '';
        $columnXml = implode('', array_map(
            static fn (array $column): string => sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', ...$column),
            $columns,
        ));
        $rowXml = '';

        foreach ($rows as $rowNumber => $cells) {
            $rowXml .= '<row r="'.$rowNumber.'">';

            foreach (array_values($cells) as $columnIndex => [$cell, $style]) {
                $attributes = 'r="'.$this->columnLetter($columnIndex + 1).$rowNumber.'" s="'.$style.'"';
                $rowXml .= is_int($cell)
                    ? '<c '.$attributes.'><v>'.$cell.'</v></c>'
                    : '<c '.$attributes.' t="inlineStr"><is><t xml:space="preserve">'.$this->escape($cell).'</t></is></c>';
            }

            $rowXml .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0">'.$pane.'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .'<cols>'.$columnXml.'</cols>'
            .'<sheetData>'.$rowXml.'</sheetData>'
            .($autoFilter !== null ? '<autoFilter ref="'.$autoFilter.'"/>' : '')
            .'<pageMargins left="0.5" right="0.5" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            .($drawing ? '<drawing r:id="rId1"/>' : '')
            .'</worksheet>';
    }

    /**
     * Text and number cells differ only by PHP type; worksheet() renders strings as text and ints as numbers.
     */
    private function text(string $value): string
    {
        return $value;
    }

    private function number(int $value): int
    {
        return $value;
    }

    private function columnLetter(int $column): string
    {
        $letters = '';

        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $column = intdiv($column - 1, 26);
        }

        return $letters;
    }

    private function escape(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * @param  array{first: int, last: int}  $range
     * @param  list<array<string, mixed>>  $topKeywords
     */
    private function topKeywordsChart(array $range, array $topKeywords, string $competitor, string $own): string
    {
        $categories = "'Summary'!\$A\${$range['first']}:\$A\${$range['last']}";
        $terms = array_column($topKeywords, 'term');

        $series = $this->barSeries(0, "'Summary'!\$B\$".($range['first'] - 1), $competitor, self::COMPETITOR_COLOR, $categories, $terms, "'Summary'!\$B\${$range['first']}:\$B\${$range['last']}", array_column($topKeywords, 'competitor_occurrences'), false)
            .$this->barSeries(1, "'Summary'!\$C\$".($range['first'] - 1), $own, self::OWN_COLOR, $categories, $terms, "'Summary'!\$C\${$range['first']}:\$C\${$range['last']}", array_column($topKeywords, 'own_occurrences'), false);

        return $this->barChart('Top keywords: how often each site uses them', $series, showLegend: true);
    }

    /**
     * @param  array{first: int, last: int}  $range
     * @param  array<string, int>  $priorityCounts
     */
    private function priorityChart(array $range, array $priorityCounts): string
    {
        $series = $this->barSeries(
            0,
            "'Summary'!\$B\$".($range['first'] - 1),
            'Keywords',
            self::OWN_COLOR,
            "'Summary'!\$A\${$range['first']}:\$A\${$range['last']}",
            array_keys($priorityCounts),
            "'Summary'!\$B\${$range['first']}:\$B\${$range['last']}",
            array_values($priorityCounts),
            true,
        );

        return $this->barChart('How many keywords need attention', $series, showLegend: false);
    }

    /**
     * @param  list<string>  $categories
     * @param  list<int>  $values
     */
    private function barSeries(int $index, string $nameReference, string $name, string $color, string $categoryReference, array $categories, string $valueReference, array $values, bool $showValues): string
    {
        $categoryPoints = '';
        $valuePoints = '';

        foreach (array_values($categories) as $point => $category) {
            $categoryPoints .= '<c:pt idx="'.$point.'"><c:v>'.$this->escape($category).'</c:v></c:pt>';
        }

        foreach (array_values($values) as $point => $value) {
            $valuePoints .= '<c:pt idx="'.$point.'"><c:v>'.$value.'</c:v></c:pt>';
        }

        $labels = $showValues
            ? '<c:dLbls><c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr><c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1000"><a:solidFill><a:srgbClr val="333333"/></a:solidFill></a:defRPr></a:pPr><a:endParaRPr lang="en-US"/></a:p></c:txPr><c:dLblPos val="outEnd"/><c:showLegendKey val="0"/><c:showVal val="1"/><c:showCatName val="0"/><c:showSerName val="0"/><c:showPercent val="0"/><c:showBubbleSize val="0"/></c:dLbls>'
            : '';

        return '<c:ser><c:idx val="'.$index.'"/><c:order val="'.$index.'"/>'
            .'<c:tx><c:strRef><c:f>'.$this->escape($nameReference).'</c:f><c:strCache><c:ptCount val="1"/><c:pt idx="0"><c:v>'.$this->escape($name).'</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            .'<c:spPr><a:solidFill><a:srgbClr val="'.$color.'"/></a:solidFill></c:spPr>'
            .'<c:invertIfNegative val="0"/>'
            .$labels
            .'<c:cat><c:strRef><c:f>'.$this->escape($categoryReference).'</c:f><c:strCache><c:ptCount val="'.count($categories).'"/>'.$categoryPoints.'</c:strCache></c:strRef></c:cat>'
            .'<c:val><c:numRef><c:f>'.$this->escape($valueReference).'</c:f><c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="'.count($values).'"/>'.$valuePoints.'</c:numCache></c:numRef></c:val>'
            .'</c:ser>';
    }

    private function barChart(string $title, string $series, bool $showLegend): string
    {
        $axisText = '<c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1000"><a:solidFill><a:srgbClr val="595959"/></a:solidFill></a:defRPr></a:pPr><a:endParaRPr lang="en-US"/></a:p></c:txPr>';
        $noLine = '<c:spPr><a:ln><a:noFill/></a:ln></c:spPr>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<c:roundedCorners val="0"/>'
            .'<c:chart>'
            .'<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1300" b="1"/></a:pPr><a:r><a:rPr lang="en-US" sz="1300" b="1"><a:solidFill><a:srgbClr val="1F1F1F"/></a:solidFill></a:rPr><a:t>'.$this->escape($title).'</a:t></a:r></a:p></c:rich></c:tx><c:overlay val="0"/></c:title>'
            .'<c:autoTitleDeleted val="0"/>'
            .'<c:plotArea><c:layout/>'
            .'<c:barChart><c:barDir val="bar"/><c:grouping val="clustered"/><c:varyColors val="0"/>'
            .$series
            .'<c:gapWidth val="60"/><c:overlap val="-10"/><c:axId val="5001"/><c:axId val="5002"/></c:barChart>'
            .'<c:catAx><c:axId val="5001"/><c:scaling><c:orientation val="maxMin"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:numFmt formatCode="General" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/>'.$noLine.$axisText.'<c:crossAx val="5002"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/><c:noMultiLvlLbl val="0"/></c:catAx>'
            .'<c:valAx><c:axId val="5002"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:majorGridlines><c:spPr><a:ln w="6350"><a:solidFill><a:srgbClr val="E6E6E6"/></a:solidFill></a:ln></c:spPr></c:majorGridlines><c:numFmt formatCode="#,##0" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/>'.$noLine.$axisText.'<c:crossAx val="5001"/><c:crosses val="max"/><c:crossBetween val="between"/></c:valAx>'
            .'<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>'
            .'</c:plotArea>'
            .($showLegend ? '<c:legend><c:legendPos val="t"/><c:overlay val="0"/>'.$axisText.'</c:legend>' : '')
            .'<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/>'
            .'</c:chart>'
            .'<c:spPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill><a:ln w="9525"><a:solidFill><a:srgbClr val="D9D9D9"/></a:solidFill></a:ln></c:spPr>'
            .'</c:chartSpace>';
    }

    private function drawing(): string
    {
        $anchor = static fn (int $chart, int $fromColumn, int $fromRow, int $toColumn, int $toRow): string => '<xdr:twoCellAnchor editAs="oneCell">'
            .'<xdr:from><xdr:col>'.$fromColumn.'</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>'.$fromRow.'</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
            .'<xdr:to><xdr:col>'.$toColumn.'</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>'.$toRow.'</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>'
            .'<xdr:graphicFrame macro=""><xdr:nvGraphicFramePr><xdr:cNvPr id="'.($chart + 1).'" name="Chart '.$chart.'"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>'
            .'<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm>'
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" r:id="rId'.$chart.'"/></a:graphicData></a:graphic>'
            .'</xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .$anchor(1, 4, 0, 14, 24)
            .$anchor(2, 4, 25, 14, 42)
            .'</xdr:wsDr>';
    }

    private function contentTypes(): string
    {
        $overrides = [
            '/xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            '/xl/styles.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml',
            '/xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
            '/xl/worksheets/sheet2.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
            '/xl/worksheets/sheet3.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml',
            '/xl/drawings/drawing1.xml' => 'application/vnd.openxmlformats-officedocument.drawing+xml',
            '/xl/charts/chart1.xml' => 'application/vnd.openxmlformats-officedocument.drawingml.chart+xml',
            '/xl/charts/chart2.xml' => 'application/vnd.openxmlformats-officedocument.drawingml.chart+xml',
        ];
        $overrideXml = '';

        foreach ($overrides as $part => $type) {
            $overrideXml .= '<Override PartName="'.$part.'" ContentType="'.$type.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .$overrideXml
            .'</Types>';
    }

    private function rootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(int $keywordCount): string
    {
        $lastRow = $keywordCount + 1;

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView activeTab="0"/></bookViews>'
            .'<sheets>'
            .'<sheet name="Summary" sheetId="1" r:id="rId1"/>'
            .'<sheet name="Keywords" sheetId="2" r:id="rId2"/>'
            .'<sheet name="Competitor pages" sheetId="3" r:id="rId3"/>'
            .'</sheets>'
            .'<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="1" hidden="1">Keywords!$A$1:$I$'.$lastRow.'</definedName></definedNames>'
            .'</workbook>';
    }

    private function workbookRelationships(): string
    {
        return $this->relationships([
            ['rId1', 'worksheet', 'worksheets/sheet1.xml'],
            ['rId2', 'worksheet', 'worksheets/sheet2.xml'],
            ['rId3', 'worksheet', 'worksheets/sheet3.xml'],
            ['rId4', 'styles', 'styles.xml'],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $relationships  Id, relationship type and target.
     */
    private function relationships(array $relationships): string
    {
        $xml = '';

        foreach ($relationships as [$id, $type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$xml.'</Relationships>';
    }

    /**
     * Cell styles, referenced by the STYLE_* and PRIORITY_STYLES indexes.
     */
    private function styles(): string
    {
        $border = 'borderId="1" applyBorder="1"';
        $top = '<alignment vertical="top"/>';
        $wrap = '<alignment vertical="top" wrapText="1"/>';

        $cellFormats = [
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>',
            '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>',
            '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>',
            '<xf numFmtId="0" fontId="2" fillId="2" '.$border.' xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="0" fillId="0" '.$border.' xfId="0" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="3" fontId="0" fillId="0" '.$border.' xfId="0" applyNumberFormat="1" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="0" fontId="0" fillId="0" '.$border.' xfId="0" applyAlignment="1">'.$wrap.'</xf>',
            '<xf numFmtId="0" fontId="1" fillId="3" '.$border.' xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="0" fontId="1" fillId="4" '.$border.' xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="0" fontId="1" fillId="5" '.$border.' xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="0" fontId="5" fillId="6" '.$border.' xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'.$top.'</xf>',
            '<xf numFmtId="0" fontId="1" fillId="7" borderId="0" xfId="0" applyFont="1" applyFill="1"/>',
            '<xf numFmtId="0" fontId="1" fillId="0" '.$border.' xfId="0" applyFont="1" applyAlignment="1">'.$top.'</xf>',
        ];

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="6">'
            .'<font><sz val="11"/><color rgb="FF1F1F1F"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FF1F1F1F"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="18"/><color rgb="FF1F3A5F"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><i/><sz val="10"/><color rgb="FF666666"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><sz val="11"/><color rgb="FF666666"/><name val="Calibri"/><family val="2"/></font>'
            .'</fonts>'
            .'<fills count="8">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1F3A5F"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFDE2E1"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFF1CC"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE2F5E5"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEDEDED"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFEAF2FB"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2">'
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left style="thin"><color rgb="FFD9D9D9"/></left><right style="thin"><color rgb="FFD9D9D9"/></right><top style="thin"><color rgb="FFD9D9D9"/></top><bottom style="thin"><color rgb="FFD9D9D9"/></bottom><diagonal/></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($cellFormats).'">'.implode('', $cellFormats).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }
}
