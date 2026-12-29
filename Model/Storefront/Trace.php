<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

class Trace
{
    private const MAX_REDIRECTS = 3;

    public function __construct(
        private readonly HttpClient $client,
        private readonly PageEvidence $evidence
    ) {
    }

    /**
     * Each approved path is relative to the same store. Source aliases may redirect to the expected direct path.
     */
    public function check(
        StoreUrl $store,
        string $address,
        array $route,
        bool $requireCanonical,
        int $deadline
    ): array {
        $path = $route['source'];
        $seen = [];
        $hops = [];
        $signals = ['identity' => 'unchecked', 'canonical' => 'unchecked'];
        while (true) {
            $remaining = intdiv($deadline - hrtime(true), 1000000);
            if ($remaining < 1) {
                $status = 'time_limit';
                break;
            }
            $seen[$path] = true;
            $response = $this->client->get($store, $address, $path, min(6000, $remaining));
            $code = $response['status'];
            $hops[] = ['path' => $path, 'http' => $code];
            if ($response['error'] !== null) {
                $status = $response['error'];
                break;
            }
            if (!in_array($code, [301, 302, 303, 307, 308], true)) {
                if ($code === 200) {
                    $signals = $this->evidence->inspect($response['html'], $store, $path, $route['identity']);
                }
                $status = match (true) {
                    $code !== 200 => 'http_error',
                    $path !== $route['expected'] => 'wrong_destination',
                    $signals['identity'] === 'mismatch' => 'wrong_entity',
                    $signals['identity'] !== 'match' => 'unconfirmed',
                    $signals['canonical'] === 'absent' && $requireCanonical => 'canonical_missing',
                    in_array($signals['canonical'], ['mismatch', 'ambiguous'], true) => 'canonical_conflict',
                    default => 'verified'
                };
                break;
            }
            $next = $store->resolve((string) $response['location'], $path);
            if ($next === null || !in_array($next, $route['approved'], true)) {
                $status = 'redirect_blocked';
                break;
            }
            if (isset($seen[$next])) {
                $status = 'redirect_loop';
                break;
            }
            if (count($hops) > self::MAX_REDIRECTS) {
                $status = 'hop_limit';
                break;
            }
            $path = $next;
        }
        $result = [
            'id' => $route['id'], 'source' => $route['source'], 'expected' => $route['expected'],
            'status' => $status, 'hops' => $hops
        ] + $signals;
        if ($status !== 'verified') {
            $result['next_step'] = $this->nextStep($status, $route, $path, $code ?? 0);
        }
        return $result;
    }

    private function nextStep(string $status, array $route, string $path, int $code): string
    {
        if ($status === 'http_error' && $code === 404) {
            if ($path !== $route['expected']) {
                return 'Check the approved alias and its redirect chain. Test the direct path separately.';
            }
            return str_starts_with($route['identity'], 'product:')
                ? 'Audit the direct route. If correct, check product availability, store category indexes, logs and caches.'
                : 'Review the direct route, store assignment, active status, access rules and caches.';
        }
        return match ($status) {
            'wrong_entity', 'wrong_destination' =>
                'Check store routing, the current path owner and cached responses before changing any rewrites.',
            'unconfirmed' => 'Check the store marker setting, rendered HTML head, theme and page caches.',
            'canonical_conflict', 'canonical_missing' =>
                'Review the HTML canonical links, store base URL and SEO configuration.',
            'redirect_blocked' => 'Review the redirect destination and store scope before approving another path.',
            'redirect_loop', 'hop_limit' => 'Inspect the redirect chain in Magento and at the edge.',
            'response_limit' => 'Inspect the response size and headers separately.',
            'time_limit' => 'Retry with fewer selected IDs and check storefront latency.',
            'transport_error' => 'Check connectivity, TLS and storefront response time.',
            default => 'Check the HTTP status, storefront access rules and application logs.'
        };
    }
}
