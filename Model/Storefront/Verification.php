<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model\Storefront;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Batch;
use KramKit\UrlRewriteRepair\Model\Catalog;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Magento\Framework\App\State;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Verification
{
    public function __construct(
        private readonly Batch $batches,
        private readonly StoreScope $scope,
        private readonly Catalog $catalog,
        private readonly StoreManagerInterface $stores,
        private readonly State $state,
        private readonly Selection $selection,
        private readonly HttpClient $client,
        private readonly Trace $trace
    ) {
    }

    public function run(string $code, int $batchId, string $base, array $options, ?array $previous): array
    {
        $store = $this->scope->resolve($code);
        $batch = $this->batches->get($code, $batchId);
        if ($store->getCode() !== $batch['store'] || (int) $store->getWebsiteId() !== $batch['website_id']
            || (int) $store->getStoreGroupId() !== $batch['group_id']
            || $this->catalog->rootCategoryId($store) !== $batch['root_category_id']
        ) {
            throw new DomainException('Store scope changed. Review a new batch.');
        }
        $local = $options['local'];
        if ($local && $this->state->getMode() !== State::MODE_DEVELOPER) {
            throw new InvalidArgumentException('Loopback checks are available only in developer mode.');
        }
        $configured = $this->stores->getStore($store->getId())->getBaseUrl(UrlInterface::URL_TYPE_LINK, !$local);
        if ($base !== $configured) {
            throw new InvalidArgumentException('Confirm the exact configured store link URL including the base path and trailing slash.');
        }
        $url = new StoreUrl($base, $local);
        $routes = $this->selection->routes($url, $batch, $options['ids'], $options['source'], $options['via']);
        $required = $options['require-canonical'];
        $context = [
            'version' => 1, 'store' => $code, 'store_id' => (int) $store->getId(), 'base_url' => $base,
            'batch' => $batchId, 'type' => $batch['type'], 'require_canonical' => $required,
            'selection' => hash('sha256', json_encode($routes, JSON_THROW_ON_ERROR))
        ];
        if ($previous !== null && (($previous['context'] ?? null) !== $context
            || !is_array($previous['results'] ?? null)
            || array_column($previous['results'], 'id') !== array_keys($routes)
            || count($previous['results']) !== count($routes))
        ) {
            throw new InvalidArgumentException('Compare a report for the same batch, store, paths and options.');
        }
        $before = array_column($previous['results'] ?? [], null, 'id');
        foreach ($before as $row) {
            if (!is_string($row['status'] ?? null) || !is_array($row['hops'] ?? null)) {
                throw new InvalidArgumentException('Invalid comparison report.');
            }
        }
        $results = [];
        $deadline = hrtime(true) + 60000000000;
        $address = $this->client->address($url);
        foreach ($routes as $id => $route) {
            $row = $this->trace->check($url, $address, $route, $required, $deadline);
            if (isset($before[$id])) {
                $row['change'] = $this->change($before[$id], $row);
            }
            $results[] = $row;
        }
        if ($this->batches->get($code, $batchId)['confirm'] !== $batch['confirm']) {
            throw new DomainException('The batch changed during verification. Run the check again.');
        }
        return [
            'context' => $context, 'state' => $batch['state'], 'checked_at' => gmdate('c'),
            'counts' => array_count_values(array_column($results, 'status')), 'results' => $results
        ];
    }

    private function change(array $before, array $now): string
    {
        if ($before['status'] === 'verified' && $now['status'] !== 'verified') {
            return 'regressed';
        }
        if ($before['status'] !== 'verified' && $now['status'] === 'verified') {
            return 'recovered';
        }
        foreach (['status', 'hops', 'identity', 'canonical'] as $field) {
            if (($before[$field] ?? null) !== $now[$field]) {
                return 'changed';
            }
        }
        return 'unchanged';
    }
}
