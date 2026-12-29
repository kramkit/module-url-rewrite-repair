<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use InvalidArgumentException;

/**
 * Work with decoded store-relative paths. Only this class constructs outbound URLs.
 */
class StoreUrl
{
    private readonly string $prefix;
    public readonly string $host;

    public function __construct(public readonly string $base, public readonly bool $local = false)
    {
        $pattern = $local
            ? '~^http://(127\.0\.0\.1):([1-9][0-9]{3,4})(/(?:[a-zA-Z0-9_-]+/)*)$~D'
            : '~^https://([a-z0-9.-]+\.[a-z]{2,63})()(/(?:[a-zA-Z0-9_-]+/)*)$~D';
        if (!preg_match($pattern, $base, $parts)
            || !filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ($local && ((int) $parts[2] < 1024 || (int) $parts[2] > 65535))
        ) {
            throw new InvalidArgumentException('Choose a supported store link URL including its trailing slash.');
        }
        $this->host = $parts[1];
        $this->prefix = $parts[3];
    }

    public function url(string $path): string
    {
        if ($path === '' || mb_strlen($path, 'UTF-8') > 255 || str_contains($path, '//')) {
            throw new InvalidArgumentException('Choose a nonempty store-relative path up to 255 characters.');
        }
        foreach (explode('/', rtrim($path, '/')) as $part) {
            if (!preg_match('~^[\p{L}\p{N}_-][\p{L}\p{N}\p{M}_.-]*$~uD', $part)) {
                throw new InvalidArgumentException('Use plain path segments without credentials, queries or fragments.');
            }
        }
        return $this->base . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Resolve a Location or canonical without returning untrusted authorities or query strings.
     */
    public function resolve(string $reference, string $current): ?string
    {
        if ($reference === '' || strlen($reference) > 4096
            || preg_match('~[\x00-\x20\x7f?#\\\\]|%(?![a-f0-9]{2})|%2f~i', $reference)
        ) {
            return null;
        }
        if (str_starts_with($reference, $this->base)) {
            $relative = substr($reference, strlen($this->base));
        } elseif (str_starts_with($reference, $this->prefix)) {
            $relative = substr($reference, strlen($this->prefix));
        } elseif (!str_starts_with($reference, '/') && !str_contains($reference, ':')) {
            $slash = strrpos($current, '/');
            $relative = ($slash === false ? '' : substr($current, 0, $slash + 1)) . $reference;
        } else {
            return null;
        }
        $path = rawurldecode($relative);
        try {
            $this->url($path);
        } catch (InvalidArgumentException) {
            return null;
        }
        return $path;
    }
}
