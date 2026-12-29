<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Test\Unit;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\BatchSelection;
use KramKit\UrlRewriteRepair\Model\Storefront\HttpClient;
use KramKit\UrlRewriteRepair\Model\Storefront\PageEvidence;
use KramKit\UrlRewriteRepair\Model\Storefront\Selection;
use KramKit\UrlRewriteRepair\Model\Storefront\StoreUrl;
use KramKit\UrlRewriteRepair\Model\Storefront\Trace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorefrontTest extends TestCase
{
    private const BASE = 'https://shop.example.org/outlet/fr/';
    private const MARKER = '<meta name="kramkit-route" content="product:2:17">';

    public function testScopedRelativeAbsoluteAndUnicodeReferences(): void
    {
        $url = new StoreUrl(self::BASE);
        self::assertSame(self::BASE . 'bags/caf%C3%A9.html', $url->url('bags/café.html'));
        foreach (['café.html', '/outlet/fr/bags/caf%C3%A9.html', self::BASE . 'bags/café.html'] as $reference) {
            self::assertSame('bags/café.html', $url->resolve($reference, 'bags/old'));
        }
        self::assertSame('bags/old/item', $url->resolve('item', 'bags/old/'));
        self::assertSame('127.0.0.1', (new StoreUrl('http://127.0.0.1:8080/', true))->host);
    }

    public function testDecodedPathLimitIsInCharacters(): void
    {
        $url = new StoreUrl(self::BASE);
        $path = str_repeat('茶', 250) . '.html';
        self::assertSame($path, $url->resolve($url->url($path), 'old'));
        self::assertNull($url->resolve(str_repeat('x', 4097), 'old'));
        $this->expectException(InvalidArgumentException::class);
        $url->url('a' . $path);
    }

    #[DataProvider('unsafeBases')]
    public function testUnsafeBase(string $value, bool $local): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StoreUrl($value, $local);
    }

    public static function unsafeBases(): array
    {
        return [
            ['http://shop.example.org/', false], ['https://127.0.0.1/', false], ['https://shop.example.org:444/', false],
            ['https://shop.example.org@other.example.org/', false], ['https://shop.example.org/fr/../', false],
            ['https://shop.example.org/?/', false], ['https://shop.example.org/fr', false],
            ['http://localhost:8080/', true], ['http://127.0.0.1:80/', true], ['http://127.0.0.1:65536/', true]
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function testAllAddressesMustBePublic(array $answers): void
    {
        $this->expectException(DomainException::class);
        (new HttpClient())->publicAddress($answers);
    }

    public static function invalidAnswers(): array
    {
        return [
            [[]], [['::1']], [['10.1.1.1']], [['127.0.0.1']], [['224.0.0.1']], [['169.254.169.254']],
            [['8.8.8.8', '192.168.2.1']], [['100.64.0.1']], [['0.0.0.0']]
        ];
    }

    public function testOutOfScopeReferencesAreNeverResolved(): void
    {
        $store = new StoreUrl(self::BASE);
        foreach ([
            '', '/outlet/de/bag', '/outlet/france/bag', '//other.example.org/outlet/fr/bag',
            'https://shop.example.org.evil.test/outlet/fr/bag', 'https://shop.example.org@other.test/outlet/fr/bag',
            'http://shop.example.org/outlet/fr/bag', 'bag?token=secret', 'bag#fragment', '../bag',
            'bag/%2e%2e/item', 'bag/%252e%252e/item', 'bag%2fitem', 'bag%5citem', 'bag%00', 'bag//item',
            "bag\r\nHost: other", 'bag\item', self::BASE . '//other.example.org'
        ] as $reference) {
            self::assertNull($store->resolve($reference, 'old'), $reference);
        }
    }

    public function testOnlyEligiblePathsCanBeSelected(): void
    {
        $picker = new Selection(new BatchSelection());
        $url = new StoreUrl(self::BASE);
        $batch = ['type' => 'product', 'store_id' => 2, 'items' => [
            ['id' => 17, 'status' => 'ready', 'request_path' => 'bag.html'],
            ['id' => 18, 'status' => 'blocked', 'request_path' => 'claimed'],
            ['id' => 19, 'status' => 'excluded', 'request_path' => 'ignored']
        ]];
        $chosen = $picker->routes($url, $batch, null, ['17=old'], ['17=step']);
        self::assertSame([17], array_keys($chosen));
        self::assertSame('product:2:17', $chosen[17]['identity']);
        self::assertSame(['bag.html', 'old', 'step'], $chosen[17]['approved']);
        foreach ([
            ['17,18', [], []], ['19', [], []], ['20', [], []], [null, ['18=old'], []],
            [null, ['17=old', '17=second'], []], [null, [], ['17=step']], [null, ['17=../old'], []]
        ] as [$ids, $sources, $via]) {
            try {
                $picker->routes($url, $batch, $ids, $sources, $via);
                self::fail('Invalid selection accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        $batch['items'] = array_map(static fn($id) => [
            'id' => $id, 'status' => 'present', 'request_path' => 'item-' . $id
        ], range(1, 21));
        $this->expectException(InvalidArgumentException::class);
        $picker->routes($url, $batch, null, [], []);
    }

    #[DataProvider('signals')]
    public function testRenderedEvidence(string $head, string $result, bool $strict = false): void
    {
        $page = '<html><head>' . $head . '</head><body>' . self::MARKER . '</body></html>';
        $trace = $this->runTrace([[200, null, $page]], $strict);
        self::assertSame($result, $trace['status']);
        self::assertStringNotContainsString('meta name', json_encode($trace, JSON_THROW_ON_ERROR));
    }

    public static function signals(): array
    {
        $canonical = '<link rel="canonical" href="' . self::BASE . 'bag.html">';
        return [
            [self::MARKER, 'verified'], [self::MARKER, 'canonical_missing', true],
            [self::MARKER . $canonical, 'verified', true],
            [$canonical, 'unconfirmed'], [self::MARKER . self::MARKER, 'unconfirmed'],
            [str_replace('2:17', '3:17', self::MARKER), 'wrong_entity'],
            [str_replace('product', 'category', self::MARKER), 'wrong_entity'],
            [str_replace('17', '18', self::MARKER), 'wrong_entity'],
            [self::MARKER . $canonical . $canonical, 'canonical_conflict'],
            [self::MARKER . '<link rel="alternate CANONICAL" href="wrong.html">', 'canonical_conflict'],
            [self::MARKER . '<base href="https://elsewhere.test/"><link rel="canonical" href="bag.html">',
                'canonical_conflict']
        ];
    }

    public function testRedirectApprovalAndRedaction(): void
    {
        $row = $this->runTrace([[301, 'step'], [302, 'bag.html'], [200, null, '<head>' . self::MARKER . '</head>']]);
        self::assertSame('verified', $row['status']);
        self::assertSame([301, 302, 200], array_column($row['hops'], 'http'));
        foreach (['unapproved.html', 'https://other.test/bag', 'step?secret=private'] as $location) {
            $result = $this->runTrace([[301, $location]]);
            self::assertSame('redirect_blocked', $result['status']);
            self::assertStringNotContainsString($location, json_encode($result, JSON_THROW_ON_ERROR));
        }
        self::assertSame('redirect_loop', $this->runTrace([[301, 'step'], [302, 'old']])['status']);
        self::assertSame('wrong_destination', $this->runTrace([[302, 'step'], [200, null, self::MARKER]])['status']);
        $alias = $this->runTrace([[404]]);
        self::assertSame('http_error', $alias['status']);
        self::assertStringContainsString('alias', $alias['next_step']);
        $product = $this->runTrace([[301, 'bag.html'], [404]]);
        self::assertStringContainsString('store category indexes', $product['next_step']);
        self::assertArrayNotHasKey('next_step', $row);
        self::assertSame('response_limit', $this->runTrace([[200, null, self::MARKER, 'response_limit']])['status']);
    }

    private function runTrace(array $responses, bool $strict = false): array
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::exactly(count($responses)))->method('get')->willReturnCallback(
            static function () use (&$responses): array {
                [$status, $location, $html, $error] = array_pad(array_shift($responses), 4, null);
                return compact('status', 'location', 'html', 'error');
            }
        );
        $route = [
            'id' => 17, 'source' => $responses[0][0] < 300 ? 'bag.html' : 'old',
            'expected' => 'bag.html', 'identity' => 'product:2:17', 'approved' => ['old', 'step', 'bag.html']
        ];
        return (new Trace($client, new PageEvidence()))->check(
            new StoreUrl(self::BASE),
            'unused',
            $route,
            $strict,
            hrtime(true) + 1000000000
        );
    }
}
