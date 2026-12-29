<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use DomainException;

class HttpClient
{
    private const MAX_BYTES = 2097152;

    public function address(StoreUrl $store): string
    {
        if ($store->local) {
            return '127.0.0.1';
        }
        return $this->publicAddress(gethostbynamel($store->host) ?: []);
    }

    public function publicAddress(array $addresses): string
    {
        if (!defined('FILTER_FLAG_GLOBAL_RANGE')) {
            throw new DomainException('Public address validation requires PHP 8.2 or newer.');
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || (int) explode('.', $address)[0] >= 224
            ) {
                throw new DomainException('The storefront must resolve only to public IPv4 addresses.');
            }
        }
        if (!$addresses) {
            throw new DomainException('Cannot resolve the storefront to a public IPv4 address.');
        }
        return $addresses[0];
    }

    /**
     * One anonymous request. Pin the validated address, disable proxies and handle every redirect separately.
     *
     * @return array{status:int,location:?string,html:?string,error:?string}
     */
    public function get(StoreUrl $store, string $address, string $path, int $timeoutMs): array
    {
        $curl = curl_init($store->url($path));
        $body = '';
        $locations = [];
        $headerBytes = 0;
        $oversized = false;
        $options = [
            CURLOPT_PROTOCOLS => $store->local ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'KramKit URL Rewrite Repair',
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$locations, &$headerBytes): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 32768) {
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $locations = [];
                } elseif (stripos($line, 'Location:') === 0) {
                    $locations[] = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$oversized): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $oversized = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ];
        if (!$store->local) {
            $options[CURLOPT_RESOLVE] = [$store->host . ':443:' . $this->publicAddress([$address])];
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new DomainException('Could not configure the storefront request.');
        }
        $ok = curl_exec($curl);
        $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return [
            'status' => $status,
            'location' => count($locations) === 1 ? $locations[0] : null,
            'html' => $status === 200 && preg_match('~^text/html(?:\s*;|$)~i', $type) ? $body : null,
            'error' => $ok ? null : ($oversized || $headerBytes > 32768 ? 'response_limit' : 'transport_error')
        ];
    }
}
