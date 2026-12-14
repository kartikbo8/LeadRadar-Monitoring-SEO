<?php

namespace App\Services;

use App\Exceptions\WebsiteAuditException;

class PublicHostResolver
{
    public function resolve(string $host): string
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA);

        if (! is_array($records)) {
            throw new WebsiteAuditException('Could not resolve this website domain.');
        }

        $addresses = [];

        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            throw new WebsiteAuditException('This domain does not resolve to a public website.');
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                throw new WebsiteAuditException('Only publicly accessible websites can be analyzed.');
            }
        }

        return $addresses[0];
    }

    /**
     * True only for globally routable addresses. Private, loopback, link-local, carrier-grade NAT
     * (100.64.0.0/10), benchmark (198.18.0.0/15) and NAT64 prefixes, which can wrap a private IPv4
     * address, are all rejected.
     */
    public function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $binary = (string) inet_pton($address);

        if (strlen($binary) !== 16) {
            return true;
        }

        return ! str_starts_with($binary, (string) hex2bin('0064ff9b0000000000000000'))
            && ! str_starts_with($binary, (string) hex2bin('0064ff9b0001'));
    }
}
