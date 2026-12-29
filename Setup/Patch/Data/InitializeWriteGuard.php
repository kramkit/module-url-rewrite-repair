<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Setup\Patch\Data;

use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class InitializeWriteGuard implements DataPatchInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function apply(): self
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(CatalogWriteGuard::TABLE),
            ['guard_id' => 1]
        );
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
