<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use DomainException;
use KramKit\UrlRewriteRepair\Model\CatalogWriteGuard;
use KramKit\UrlRewriteRepair\Model\ProductOwnership;
use KramKit\UrlRewriteRepair\Plugin\ImportedRewrites;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\ResourceConnection\ConnectionFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class CatalogWriteGuardTest extends TestCase
{
    public function testRecoveryFailsClosedWhenTheGuardIsBusyOrMissing(): void
    {
        $writer = $this->createMock(AdapterInterface::class);
        $writer->method('getTransactionLevel')->willReturn(1);
        $writer->method('quoteIdentifier')->willReturn('test_guard');
        $writer->expects(self::once())->method('fetchOne')
            ->with(self::stringContains('FOR UPDATE SKIP LOCKED'))->willReturn(false);
        $guard = $this->guard($this->createStub(AdapterInterface::class), $writer);
        $this->expectException(DomainException::class);
        $guard->lockRecovery();
    }

    public function testImportTimesOutBeforeWriting(): void
    {
        $reader = $this->createMock(AdapterInterface::class);
        $this->expectGuardTransaction($reader);
        $reader->method('fetchOne')->willReturnCallback(static function (string $sql): int {
            if (str_contains($sql, 'LOCK IN SHARE MODE')) {
                throw new LockWaitException('Busy');
            }
            return 8;
        });
        $guard = $this->guard($reader);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('URL repair is busy');
        $guard->import(static fn() => self::fail('Import ran while busy.'));
    }

    public function testImportFailureReleasesLockAndPreservesOriginalError(): void
    {
        $reader = $this->createMock(AdapterInterface::class);
        $this->expectGuardTransaction($reader);
        $reader->method('fetchOne')->willReturn(42);
        $guard = $this->guard($reader);
        try {
            $guard->import(static function () use ($guard) {
                self::assertTrue($guard->isImporting());
                throw new RuntimeException('Import error');
            });
            self::fail('Import error was lost.');
        } catch (RuntimeException $error) {
            self::assertSame('Import error', $error->getMessage());
        }
        self::assertFalse($guard->isImporting());
    }

    public function testGuardRejectsChangedSessionDuringPublication(): void
    {
        $reader = $this->createMock(AdapterInterface::class);
        $this->expectGuardTransaction($reader);
        $reader->method('fetchOne')->willReturn(4, 4, 5);
        $guard = $this->guard($reader);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('coordination was lost');
        $guard->import($guard->isImporting(...));
    }

    public function testProductReplacementRevokesUndoWithAndWithoutImport(): void
    {
        $guard = $this->createStub(CatalogWriteGuard::class);
        $guard->method('isImporting')->willReturn(false, true, true);
        $ownership = $this->createMock(ProductOwnership::class);
        $calls = [];
        $ownership->expects(self::exactly(5))->method('relinquish')->willReturnCallback(
            static function (array $ids, ?int $store = null) use (&$calls): void {
                $calls[] = [$store, $ids];
            }
        );
        $storage = $this->createStub(UrlPersistInterface::class);
        $plugin = new ImportedRewrites($guard, $ownership);
        $product = (new UrlRewrite([], new Json()))->setEntityType('product');
        $rows = [
            (clone $product)->setStoreId(3)->setEntityId(12),
            (clone $product)->setStoreId(3)->setEntityId(12),
            (clone $product)->setStoreId(4)->setEntityId(99),
            (clone $product)->setEntityType('category')->setStoreId(4)->setEntityId(12)
        ];
        $plugin->beforeReplace($storage, $rows);
        self::assertSame([[3, [12]], [4, [99]]], $calls);
        $calls = [];
        $plugin->beforeReplace($storage, $rows);
        $plugin->beforeDeleteByData($storage, ['entity_type' => 'product', 'entity_id' => [17, 18]]);
        self::assertSame([[3, [12]], [4, [99]], [null, [17, 18]]], $calls);
    }

    private function expectGuardTransaction(AdapterInterface $reader): void
    {
        $expected = ['SET SESSION innodb_lock_wait_timeout = 30', 'START TRANSACTION', 'ROLLBACK'];
        $reader->expects(self::exactly(3))->method('query')->willReturnCallback(
            static function (string $sql) use (&$expected): void {
                self::assertSame(array_shift($expected), $sql);
            }
        );
    }

    private function guard(AdapterInterface $reader, ?AdapterInterface $writer = null): CatalogWriteGuard
    {
        if ($writer === null) {
            $writer = $this->createStub(AdapterInterface::class);
            $writer->method('getTransactionLevel')->willReturn(0);
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($writer);
        $resource->method('getTableName')->willReturn('test_guard');
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn([]);
        $connections = $this->createStub(ConnectionFactory::class);
        $connections->method('create')->willReturn($reader);
        return new CatalogWriteGuard($resource, $deployment, $connections, new NullLogger());
    }
}
