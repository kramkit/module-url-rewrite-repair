<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Block\Adminhtml\Issues;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IssuePermissionsTest extends TestCase
{
    #[DataProvider('roles')]
    public function testHistoryControls(array $resources, bool $shortcut, bool $manage, bool $preview): void
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(
            static fn(string $resource): bool => in_array($resource, $resources, true)
        );
        $block = new class ($auth) extends Issues {
            public function __construct(AuthorizationInterface $authorization)
            {
                $this->_authorization = $authorization;
            }
        };
        self::assertSame($shortcut, $block->needsDashboardLink());
        self::assertSame($manage, $block->canManageSuppressions());
        self::assertSame($preview, $block->canPreviewRepair());
    }

    public static function roles(): array
    {
        $read = 'KramKit_UrlRewriteRepair::issues';
        $manage = 'KramKit_UrlRewriteRepair::issues_manage';
        $preview = 'KramKit_UrlRewriteRepair::bulk_preview';
        $marketing = 'Magento_Backend::marketing';
        $seo = 'Magento_Backend::marketing_seo';

        return [
            'read only' => [[$read], true, false, false],
            'marketing without SEO' => [[$marketing, $read], true, false, false],
            'ordinary menu' => [[$marketing, $seo, $read], false, false, false],
            'manage' => [[$read, $manage], true, true, false],
            'review' => [[$read, $preview], true, false, true],
            'diagnostics only' => [['KramKit_UrlRewriteRepair::audit'], false, false, false],
            'manage without read' => [[$manage], false, false, false],
            'preview without read' => [[$preview], false, false, false],
            'all controls' => [[$marketing, $seo, $read, $manage, $preview], false, true, true],
        ];
    }
}
