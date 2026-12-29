<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use DOMDocument;
use DOMXPath;

class PageEvidence
{
    /**
     * Read only the two public head signals. Never return page text, raw tags or unapproved links.
     */
    public function inspect(?string $html, StoreUrl $store, string $path, string $identity): array
    {
        $result = ['identity' => 'absent', 'canonical' => 'absent'];
        if ($html === null || $html === '') {
            return $result;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT)) {
                return $result;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $markers = $xpath->query('/html/head/meta[@name="kramkit-route"]');
        if ($markers->length === 1) {
            $value = $markers->item(0)->getAttribute('content');
            $result['identity'] = $value === $identity ? 'match' : 'mismatch';
        } elseif ($markers->length > 1) {
            $result['identity'] = 'ambiguous';
        }

        $links = [];
        foreach ($xpath->query('/html/head/link[@rel]') as $link) {
            if (preg_match('/(?:^|\s)canonical(?:\s|$)/i', $link->getAttribute('rel'))) {
                $links[] = $link->getAttribute('href');
            }
        }
        if (count($links) > 1) {
            $result['canonical'] = 'ambiguous';
        } elseif ($links) {
            $hasBase = $xpath->query('/html/head/base[@href]')->length > 0;
            $absolute = str_starts_with($links[0], $store->base);
            $result['canonical'] = (!$hasBase || $absolute) && $store->resolve($links[0], $path) === $path
                ? 'match' : 'mismatch';
        }
        return $result;
    }
}
