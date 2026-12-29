<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Setup;

use KramKit\UrlRewriteRepair\Setup\Patch\Data\InitializeWriteGuard;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\Patch\PatchHistory;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Explicit data removal only. Catalog routes, relations and merchant indexes are not journal data.
 */
class Uninstall implements UninstallInterface
{
    public function __construct(private readonly PatchHistory $patches)
    {
    }

    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $db = $setup->getConnection();
        foreach (['check', 'mute', 'issue', 'watch', 'scan', 'ownership', 'repair', 'batch', 'guard'] as $suffix) {
            $table = $setup->getTable('kramkit_url_rewrite_' . $suffix);
            if ($db->isTableExists($table)) {
                $db->dropTable($table);
            }
        }
        $db->delete($setup->getTable('core_config_data'), ['path IN (?)' => [
            'kramkit_url_rewrite_repair/monitoring/enabled',
            'kramkit_url_rewrite_repair/monitoring/paused',
            'kramkit_url_rewrite_repair/verification/enabled'
        ]]);
        // The installation patch must seed a fresh coordination row on reinstall.
        if ($this->patches->isApplied(InitializeWriteGuard::class)) {
            $this->patches->revertPatchFromHistory(InitializeWriteGuard::class);
        }
    }
}
