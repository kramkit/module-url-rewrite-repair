<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Model\ResourceModel\Page;
use Magento\Framework\EntityManager\MetadataPool;

class CmsScope
{
    public function __construct(
        private readonly Page $pages,
        private readonly MetadataPool $metadata
    ) {
    }

    public function assertUnstaged(): void
    {
        if ($this->metadata->getMetadata(PageInterface::class)->getLinkField() !== 'page_id') {
            throw new RouteConflict(__('Staged CMS pages require a separate ownership review.'));
        }
    }

    public function page(int $id, bool $lock): array|false
    {
        $db = $this->pages->getConnection();
        return $db->fetchRow(
            $db->select()->from($this->pages->getMainTable(), ['identifier', 'is_active'])
                ->where('page_id = ?', $id)->forUpdate($lock)
        );
    }

    public function claims(string $path, int $storeId, bool $lock): array
    {
        $db = $this->pages->getConnection();
        return $db->fetchAll(
            $db->select()->from(['page' => $this->pages->getMainTable()], ['page_id', 'identifier'])
                ->join(
                    ['scope' => $this->pages->getTable('cms_page_store')],
                    'page.page_id = scope.page_id',
                    ['store_id']
                )
                ->where('page.identifier IN (?)', [$path, $path . '/'])
                ->where('page.is_active = ?', 1)
                ->where('scope.store_id IN (?)', [0, $storeId])
                ->order('scope.store_id DESC')->forUpdate($lock)
        );
    }

    /** A hit in any store, including an inactive page, requires the ordinary scoped checks. */
    public function hasCandidate(array $paths, bool $lock): bool
    {
        $db = $this->pages->getConnection();
        $identifiers = [];
        foreach ($paths as $path) {
            $identifiers[] = $path;
            $identifiers[] = $path . '/';
        }
        return (bool) $db->fetchOne(
            $db->select()->from($this->pages->getMainTable(), ['page_id'])
                ->where('identifier IN (?)', $identifiers)->limit(1)->forUpdate($lock)
        );
    }

    public function nativePageId(string $path, int $storeId): int
    {
        return (int) $this->pages->checkIdentifier($path, $storeId);
    }
}
