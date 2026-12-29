<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Model;

use DomainException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\ResourceConnection\ConnectionFactory;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Throwable;

class CatalogWriteGuard
{
    public const TABLE = 'kramkit_url_rewrite_guard';
    private ?AdapterInterface $reader = null;
    private int $session = 0;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $deployment,
        private readonly ConnectionFactory $connections,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Called first in the same transaction as the journal and its rewrite changes.
     */
    public function lockRecovery(): void
    {
        if (!$this->tryLock()) {
            throw new DomainException((string) __(
                'URL repair is unavailable. Wait for product imports and repairs to finish and check the module upgrade.'
            ));
        }
    }

    public function tryLock(): bool
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName(self::TABLE));
        return $db->getTransactionLevel() === 1 && $this->reader === null
            && $db->fetchOne("SELECT guard_id FROM $table WHERE guard_id = 1 FOR UPDATE SKIP LOCKED");
    }

    /**
     * An import commits in stages. Hold its shared row lock on an independent writer connection.
     */
    public function import(callable $operation): mixed
    {
        if ($this->reader !== null || $this->resource->getConnection()->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('Run the product import outside other catalog transactions.'));
        }
        $config = $this->deployment->get(ConfigOptionsListConstants::CONFIG_PATH_DB_CONNECTION_DEFAULT);
        $config['driver_options'][\PDO::ATTR_PERSISTENT] = false;
        $db = $this->connections->create($config);
        $table = $db->quoteIdentifier($this->resource->getTableName(self::TABLE));
        $db->query('SET SESSION innodb_lock_wait_timeout = 30');
        $session = (int) $db->fetchOne('SELECT CONNECTION_ID()');
        // This private session has no catalog writes or nested Magento transactions. A reconnect
        // discards its lock, so never leave a stale adapter transaction counter on the new session.
        $db->query('START TRANSACTION');
        try {
            try {
                $owner = $db->fetchOne("SELECT CONNECTION_ID() FROM $table WHERE guard_id = 1 LOCK IN SHARE MODE");
            } catch (LockWaitException $error) {
                throw new LocalizedException(__('URL repair is busy. Retry the product import later.'), $error);
            }
            if (!$owner || (int) $owner !== $session) {
                throw new LocalizedException(__('Cannot coordinate the product import. Check the module upgrade.'));
            }
            $this->reader = $db;
            $this->session = $session;
            return $operation();
        } finally {
            $this->reader = null;
            $this->session = 0;
            try {
                $db->query('ROLLBACK');
            } catch (Throwable $error) {
                // The native importer may have committed already.
                $this->logger->critical('Could not release the product import guard.', ['exception' => $error]);
            }
        }
    }

    public function isImporting(): bool
    {
        if ($this->reader === null) {
            return false;
        }
        if ((int) $this->reader->fetchOne('SELECT CONNECTION_ID()') !== $this->session) {
            throw new LocalizedException(__('Import coordination was lost. Review the affected product URLs.'));
        }
        return true;
    }
}
