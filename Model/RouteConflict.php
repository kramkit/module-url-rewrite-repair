<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use Magento\Framework\Phrase;

class RouteConflict extends DomainException
{
    public function __construct(
        Phrase|string $message,
        public readonly string $requestPath = '',
        public readonly string $targetPath = '',
        public readonly bool $alreadyPresent = false
    ) {
        parent::__construct((string) $message);
    }
}
