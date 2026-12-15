<?php

namespace App\Console\Commands;

use App\Exceptions\WebsiteAuditException;
use App\Models\MonitoredSite;
use App\Services\DomainOwnershipVerifier;
use App\Services\MetaTagOwnershipVerifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('app:recheck-site-ownership')]
#[Description('Re-check the DNS record or meta tag of every verified site and stop monitoring sites whose proof was removed')]
class RecheckSiteOwnership extends Command
{
    /**
     * A site stays verified while its DNS TXT record or its meta tag still holds the token. It loses
     * verification only when every check gave a clear "not found": a DNS failure or an unreachable
     * homepage proves nothing, so the site is left as it is until the next run.
     */
    public function handle(DomainOwnershipVerifier $ownershipVerifier, MetaTagOwnershipVerifier $metaTagVerifier): int
    {
        $unverified = 0;

        MonitoredSite::query()
            ->whereNotNull('verified_at')
            ->chunkById(100, function ($sites) use ($ownershipVerifier, $metaTagVerifier, &$unverified): void {
                foreach ($sites as $site) {
                    $result = $this->ownershipResult($site, $ownershipVerifier, $metaTagVerifier);

                    if ($result !== false) {
                        continue;
                    }

                    $site->forceFill(['verified_at' => null, 'is_active' => false])->save();
                    $unverified++;

                    Log::info('Site ownership proof was removed; monitoring stopped.', [
                        'site_id' => $site->id,
                        'host' => $site->host,
                    ]);
                }
            });

        $this->info($unverified.' '.str('site')->plural($unverified).' lost verification.');

        return self::SUCCESS;
    }

    /**
     * True when ownership is still proven, false when every check clearly failed, null when unknown.
     */
    private function ownershipResult(
        MonitoredSite $site,
        DomainOwnershipVerifier $ownershipVerifier,
        MetaTagOwnershipVerifier $metaTagVerifier,
    ): ?bool {
        $inconclusive = false;

        foreach ($site->verificationDomains() as $domain) {
            $found = $ownershipVerifier->lookup($domain, $site->verification_token);

            if ($found === true) {
                return true;
            }

            $inconclusive = $inconclusive || $found === null;
        }

        try {
            if ($metaTagVerifier->verify($site->website_url, $site->verification_token)) {
                return true;
            }
        } catch (WebsiteAuditException) {
            $inconclusive = true;
        }

        return $inconclusive ? null : false;
    }
}
