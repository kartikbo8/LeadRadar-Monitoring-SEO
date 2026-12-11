<?php

namespace App\Services;

/**
 * Analytics, advertising and session-recording hosts. Their scripts often refuse automated
 * browsers (rate limits, bot filters, corporate web filters), and a failure there does not
 * affect what visitors see, so it is reported separately instead of as a website problem.
 * Subdomains match too (www.clarity.ms matches clarity.ms).
 */
class TrackingScripts
{
    /** @var array<string, string> Host => service name shown to the user. */
    private const HOSTS = [
        'clarity.ms' => 'Microsoft Clarity',
        'google-analytics.com' => 'Google Analytics',
        'analytics.google.com' => 'Google Analytics',
        'googletagmanager.com' => 'Google Tag Manager',
        'doubleclick.net' => 'Google Ads',
        'googlesyndication.com' => 'Google AdSense',
        'googleadservices.com' => 'Google Ads',
        'connect.facebook.net' => 'Meta (Facebook) Pixel',
        'hotjar.com' => 'Hotjar',
        'hotjar.io' => 'Hotjar',
        'bat.bing.com' => 'Microsoft Ads',
        'c.msn.com' => 'Microsoft Ads',
        'snap.licdn.com' => 'LinkedIn Insight Tag',
        'px.ads.linkedin.com' => 'LinkedIn Insight Tag',
        'ads-twitter.com' => 'X (Twitter) Ads',
        'analytics.tiktok.com' => 'TikTok Pixel',
        'mixpanel.com' => 'Mixpanel',
        'segment.io' => 'Segment',
    ];

    public function isTrackingUrl(string $url): bool
    {
        return $this->serviceName($url) !== null;
    }

    /**
     * The tracking service a URL belongs to, or null when it is not a known tracking host.
     */
    public function serviceName(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach (self::HOSTS as $trackingHost => $name) {
            if ($host === $trackingHost || str_ends_with($host, '.'.$trackingHost)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Every host that belongs to a tracking service, e.g. both Hotjar hosts.
     *
     * @return list<string>
     */
    public function hostsFor(string $serviceName): array
    {
        return array_keys(array_filter(self::HOSTS, fn (string $name): bool => $name === $serviceName));
    }
}
