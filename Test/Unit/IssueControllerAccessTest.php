<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Index;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Suppress;
use Magento\Framework\Acl;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IssueControllerAccessTest extends TestCase
{
    #[DataProvider('roles')]
    public function testHistoryAndSubmissionPermissions(
        array $allow,
        array $deny,
        bool $view,
        bool $manage
    ): void {
        $acl = new Acl();
        $acl->addRole('operator');
        $resources = simplexml_load_file(dirname(__DIR__, 2) . '/etc/acl.xml');
        $section = $resources->acl->resources->resource->resource->resource;
        self::assertSame('Magento_Backend::marketing_seo', (string) $section['id']);
        $acl->addResource((string) $section['id']);
        foreach ($section->resource as $child) {
            $acl->addResource((string) $child['id'], (string) $section['id']);
        }
        foreach ($allow as $resource) {
            $acl->allow('operator', $resource);
        }
        foreach ($deny as $resource) {
            $acl->deny('operator', $resource);
        }

        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(
            static fn(string $resource): bool => $acl->isAllowed('operator', $resource)
        );
        $history = new class ($auth) extends Index {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }

            public function canOpen(): bool
            {
                return $this->_isAllowed();
            }
        };
        $suppression = new class ($auth) extends Suppress {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }

            public function canSubmit(): bool
            {
                return $this->_isAllowed();
            }
        };
        self::assertSame($view, $history->canOpen());
        self::assertSame($manage, $suppression->canSubmit());
    }

    public static function roles(): array
    {
        $read = Index::ADMIN_RESOURCE;
        $write = Suppress::ADMIN_RESOURCE;
        $parent = 'Magento_Backend::marketing_seo';
        return [
            'no grants' => [[], [], false, false],
            'diagnostics' => [['KramKit_UrlRewriteRepair::audit'], [], false, false],
            'preview only' => [['KramKit_UrlRewriteRepair::bulk_preview'], [], false, false],
            'read only' => [[$read], [], true, false],
            'management without history' => [[$write], [], false, false],
            'manager' => [[$read, $write], [], true, true],
            'inherited permissions' => [[$parent], [], true, true],
            'history explicitly denied' => [[$parent], [$read], false, false],
            'management explicitly denied' => [[$parent], [$write], true, false]
        ];
    }
}
