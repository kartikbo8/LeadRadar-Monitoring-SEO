<?php

namespace App\Exceptions;

use Exception;
use Throwable;

class WebsiteAuditException extends Exception
{
    /**
     * @param  string  $message  User-facing message shown when the scanned website itself fails.
     * @param  string|null  $pageReason  Short reason shown when an internal page fails during a crawl.
     * @param  string|null  $redirectLocation  The Location header when the page responded with a redirect.
     */
    public function __construct(
        string $message = '',
        public readonly ?string $pageReason = null,
        public readonly ?string $redirectLocation = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
