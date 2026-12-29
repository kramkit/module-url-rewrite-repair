<?php
declare(strict_types=1);

use KramKit\UrlRewriteRepair\Block\Adminhtml\BulkRestore;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Checks;
use KramKit\UrlRewriteRepair\Block\Adminhtml\Issues;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Audit\Index as Diagnostics;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Apply;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Index as Preview;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Preview as CreatePreview;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Bulk\Undo;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks\Delete;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Checks\Index as Saved;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Download;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Index;
use KramKit\UrlRewriteRepair\Controller\Adminhtml\Issues\Suppress;
use Magento\Authorization\Model\Acl\Role\Group;
use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\Rules;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Authorization;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable on a local test installation.');
}
$root = realpath($argv[1]);
if (!$root || !is_file($root . '/app/etc/env.php')) {
    throw new InvalidArgumentException('Supply an installed Magento root.');
}
$config = require $root . '/app/etc/env.php';
foreach ($config['db']['connection'] as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || ($config['MAGE_MODE'] ?? '') === 'production') {
        throw new RuntimeException('Use a local nonproduction test database.');
    }
}
unset($connection, $config);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objects->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$objects->get(AreaList::class)->getArea(Area::AREA_ADMINHTML)->load(Area::PART_CONFIG);
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$roles = $resource->getTableName('authorization_role');
$rules = $resource->getTableName('authorization_rule');
$builder = $objects->get(Builder::class);
$cache = $objects->get(CacheInterface::class);
$prefix = 'History test ' . bin2hex(random_bytes(5)) . ' ';
$ids = [];
$cases = [
    'reader' => [true, false, false],
    'manage only' => [false, true, false],
    'preview only' => [false, false, true],
    'manager' => [true, true, false],
    'reviewer' => [true, false, true],
    'diagnostics' => [false, false, false],
    'combined' => [true, true, true],
    'both without history' => [false, true, true],
    'checks reader' => [false, false, false, true, false],
    'checks deletion only' => [false, false, false, false, true],
    'checks manager' => [false, false, false, true, true],
    'cross feature' => [true, true, true, true, false],
    'apply only' => [false, false, false, false, false, true, false],
    'undo only' => [false, false, false, false, false, false, true],
    'apply operator' => [false, false, true, false, false, true, false],
    'undo operator' => [false, false, true, false, false, false, true],
    'bulk operator' => [false, false, true, false, false, true, true]
];
$db->beginTransaction();
try {
    foreach ($cases as $name => $grants) {
        $role = $objects->create(Role::class)->setParentId(0)->setRoleType(Group::ROLE_TYPE)
            ->setUserType(UserContextInterface::USER_TYPE_ADMIN)->setRoleName($prefix . $name);
        $role->getResource()->save($role);
        $id = (int) $role->getId();
        if (!$id) {
            throw new RuntimeException('Could not create the test role.');
        }
        $ids[$name] = $id;
        $allowed = ['Magento_Backend::dashboard'];
        if ($name === 'diagnostics') {
            $allowed[] = 'KramKit_UrlRewriteRepair::audit';
        }
        $permissions = [
            Index::ADMIN_RESOURCE, Suppress::ADMIN_RESOURCE, Preview::ADMIN_RESOURCE,
            Saved::ADMIN_RESOURCE, Delete::ADMIN_RESOURCE, Apply::ADMIN_RESOURCE, Undo::ADMIN_RESOURCE
        ];
        foreach ($permissions as $i => $action) {
            if ($grants[$i] ?? false) {
                $allowed[] = $action;
            }
        }
        $objects->create(Rules::class)->setRoleId($id)->setResources($allowed)->saveRel();
    }

    foreach ($ids as $name => $id) {
        [$read, $manage, $preview, $checks, $delete, $apply, $undo] = array_pad($cases[$name], 7, false);
        $builder->resetRuntimeAcl();
        $cache->clean();
        $locator = new class ($id) implements RoleLocatorInterface {
            public function __construct(private readonly int $id)
            {
            }

            public function getAclRoleId(): string
            {
                return (string) $this->id;
            }
        };
        $auth = $objects->create(Authorization::class, ['roleLocator' => $locator]);
        $block = new class ($auth) extends Issues {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }
        };
        $checksBlock = new class ($auth) extends Checks {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }
        };
        $bulk = new class ($auth) extends BulkRestore {
            public function __construct(AuthorizationInterface $auth)
            {
                $this->_authorization = $auth;
            }
        };
        // Test the controller permission checks without dispatching a write or creating a user session.
        $canOpen = static function (string $class) use ($auth): bool {
            $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            (new ReflectionProperty($class, '_authorization'))->setValue($controller, $auth);
            return (new ReflectionMethod($class, '_isAllowed'))->invoke($controller);
        };
        $actual = [
            $canOpen(Index::class), $canOpen(Suppress::class), $canOpen(Preview::class),
            $block->canManageSuppressions(), $block->canPreviewRepair(), $block->needsDashboardLink(),
            $canOpen(Download::class), $canOpen(Saved::class), $canOpen(Delete::class),
            $checksBlock->canDeleteCheck(), $checksBlock->needsDashboardLink(), $canOpen(Diagnostics::class),
            $canOpen(CreatePreview::class), $canOpen(Apply::class), $canOpen(Undo::class),
            $bulk->canApply(), $bulk->canUndo()
        ];
        $expected = [
            $read, $read && $manage, $preview, $read && $manage, $read && $preview, $read,
            $read, $checks, $checks && $delete, $checks && $delete, $checks, $name === 'diagnostics',
            $preview, $preview && $apply, $preview && $undo, $preview && $apply, $preview && $undo
        ];
        if ($actual !== $expected) {
            throw new RuntimeException('Unexpected issue history access for ' . $name . '.');
        }
    }
} finally {
    $db->rollBack();
    $cache->clean();
    $builder->resetRuntimeAcl();
}
foreach ([$roles, $rules] as $table) {
    if ($db->fetchOne($db->select()->from($table, ['role_id'])->where('role_id IN (?)', array_values($ids)))) {
        throw new RuntimeException('Temporary role data was not removed.');
    }
}
fwrite(STDOUT, "Seventeen Admin roles passed 289 controller and view checks. Role and rule changes rolled back.\n");
