<?php

namespace App\Services;

class KeywordPriority
{
    public const HIGH = 'High - strengthen';

    public const CHECK = 'Check - content gap';

    public const KEEP = 'Good - keep';

    public const IGNORE = 'Ignore';

    /** Display order, most urgent first. */
    public const ORDER = [self::HIGH, self::CHECK, self::KEEP, self::IGNORE];

    /**
     * A competitor using a shared word this many times more per page marks it as worth strengthening.
     */
    private const STRENGTHEN_RATIO = 2.0;

    /** Words from menus, buttons, shop widgets and footers that say nothing about what a business sells. */
    private const GENERIC_WORDS = [
        'account', 'add', 'all', 'apply', 'available', 'back', 'best', 'blog', 'buy', 'call', 'cancel', 'careers',
        'cart', 'checkout', 'clear', 'click', 'close', 'collection', 'collections', 'com', 'compare', 'contact',
        'content', 'cookie', 'cookies', 'copyright', 'detail', 'details', 'discount', 'email', 'enter', 'faq', 'faqs',
        'facebook', 'filter', 'find', 'follow', 'free', 'get', 'grid', 'help', 'home', 'how', 'http', 'https', 'image',
        'images', 'info', 'information', 'inr', 'instagram', 'item', 'items', 'just', 'know', 'learn', 'like',
        'linkedin', 'list', 'loading', 'log', 'login', 'mail', 'menu', 'more', 'new', 'news', 'next', 'now', 'off',
        'offer', 'offers', 'one', 'online', 'open', 'order', 'orders', 'otp', 'page', 'pages', 'password', 'phone',
        'please', 'policy', 'previous', 'price', 'prices', 'privacy', 'product', 'products', 'purchase', 'quantity', 'quick', 'read',
        'register', 'regular', 'required', 'reserved', 'reset', 'results', 'rights', 'sale', 'search', 'see',
        'select', 'seller', 'sellers', 'send', 'share', 'shipping', 'shop', 'show', 'sign', 'site', 'skip', 'sort',
        'stock', 'submit', 'subtotal', 'terms', 'thank', 'thanks', 'top', 'total', 'twitter', 'unit', 'usd', 'view',
        'website', 'welcome', 'whatsapp', 'why', 'www', 'yes', 'youtube',
    ];

    /**
     * Decide how much a keyword matters for the user's own website.
     *
     * @param  'missing'|'shared'|'own_only'  $status
     * @param  float  $competitorPerPage  Average uses per scanned competitor page.
     * @param  float  $ownPerPage  Average uses per scanned page on the user's site.
     * @param  list<string>  $brandDomains  Domains whose names count as brand words.
     * @return array{priority: string, action: string, reason: string}
     */
    public function rate(
        string $term,
        string $status,
        int $competitorPages,
        float $competitorPerPage,
        float $ownPerPage,
        string $competitorDomain,
        array $brandDomains,
    ): array {
        if ($this->isBrandWord($term, $brandDomains)) {
            return [
                'priority' => self::IGNORE,
                'action' => 'Not useful for SEO comparison.',
                'reason' => 'Brand or website name.',
            ];
        }

        if (in_array($term, self::GENERIC_WORDS, true)) {
            return [
                'priority' => self::IGNORE,
                'action' => 'Not useful for SEO comparison.',
                'reason' => 'Common website word from menus, buttons or the shop layout.',
            ];
        }

        if ($status === 'missing') {
            return [
                'priority' => self::CHECK,
                'action' => 'Add a page or section about this only if you sell it.',
                'reason' => sprintf('%s uses it on %d %s; your site never mentions it.', $competitorDomain, $competitorPages, $competitorPages === 1 ? 'page' : 'pages'),
            ];
        }

        if ($status === 'own_only') {
            return [
                'priority' => self::KEEP,
                'action' => 'Keep it. This is a topic the competitor does not cover.',
                'reason' => 'Only your site uses it.',
            ];
        }

        if ($competitorPerPage >= $ownPerPage * self::STRENGTHEN_RATIO) {
            $ratio = $ownPerPage > 0 ? round($competitorPerPage / $ownPerPage) : 0;

            return [
                'priority' => self::HIGH,
                'action' => 'Use this word more in titles, headings and product text on your relevant pages.',
                'reason' => sprintf('Both sites use it, but %s uses it about %dx more per page.', $competitorDomain, $ratio),
            ];
        }

        return [
            'priority' => self::KEEP,
            'action' => 'No change needed.',
            'reason' => 'Both sites use it about as often, or your site uses it more.',
        ];
    }

    /**
     * @param  list<string>  $domains
     */
    private function isBrandWord(string $term, array $domains): bool
    {
        foreach ($domains as $domain) {
            foreach (preg_split('/[.\-]/', strtolower($domain)) ?: [] as $label) {
                if (in_array($label, ['www', 'com', 'in', 'co', 'net', 'org'], true)) {
                    continue;
                }

                if (str_starts_with($label, $term)) {
                    return true;
                }
            }
        }

        return false;
    }
}
