<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Symfony\InternetDataBundle;
use InternetData\Symfony\InternetDataListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * PHP-FPM, mod_php and the built-in server build the container afresh for every request, and the
 * middleware's core with it, so a bound the core keeps itself is a bound of one request: six requests
 * against a spent quota wrote six error lines, and every request the same warning. Each request here is
 * a fresh container over one `cache.app` on disk, as the bundle wires it by default, served by a real
 * origin answering `429`, and what PHP's error log holds afterwards is counted.
 */
final class SpentQuotaTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';
    private const PRIVATE_IP = '10.0.0.7';
    /** What the core writes to PHP's error log for a spent quota. */
    private const QUOTA_LINE = '[internetdata] error: a lookup failed with quota_exceeded';

    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/internetdata-symfony-quota-' . bin2hex(random_bytes(6));
        mkdir(self::$dir);
        self::$port = random_int(20000, 60000);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/spent-quota-api.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_API_DIR' => self::$dir],
        );
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', self::$port);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        self::fail('the stand-in API never listened');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::remove(self::$dir);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    }

    protected function setUp(): void
    {
        // A cache of this test's own, and nothing asked of the API yet.
        self::remove(self::$dir . '/cache');
        @unlink(self::$dir . '/requests.jsonl');
    }

    /**
     * @param callable(): void $run The requests, with PHP's error log pointed at a file of its own
     * @return string What PHP's error log holds afterwards
     */
    private function errorLog(callable $run): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'internetdata-symfony-errors');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    /**
     * One request, as PHP-FPM serves it: the container, the listener and its core built afresh, over the
     * app's `cache.app`.
     *
     * @param array<string, mixed> $more Options on top of the bundle's defaults, as the same YAML would set them
     */
    private function visit(string $peer, array $more = []): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new InternetDataBundle())->getContainerExtension()->load([[
            'api_key' => 'k',
            'base_url' => 'http://127.0.0.1:' . self::$port,
            ...$more,
        ]], $builder);
        $builder->register('cache.app', FilesystemAdapter::class)->setSynthetic(true)->setPublic(true);
        $builder->compile();
        $builder->set('cache.app', new FilesystemAdapter('internetdata', 0, self::$dir . '/cache'));

        $listener = $builder->get('internetdata.listener');
        self::assertInstanceOf(InternetDataListener::class, $listener);
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response('ok');
            }
        };
        $event = new RequestEvent($kernel, new Request(server: ['REMOTE_ADDR' => $peer]), HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($event);
        self::assertNull($event->getResponse(), 'a spent quota fails open');
    }

    private static function lookups(): int
    {
        return count(array_filter(explode("\n", (string) @file_get_contents(self::$dir . '/requests.jsonl'))));
    }

    public function testASpentQuotaIsLoggedOnceAcrossRequestsThroughCacheApp(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PUBLIC_IP);
            }
        });

        self::assertSame(3, self::lookups(), 'every request asked the API');
        self::assertSame(1, substr_count($log, self::QUOTA_LINE), 'three requests, one line in PHP\'s error log');
    }

    public function testWithoutAPoolEachRequestLogsASpentQuota(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PUBLIC_IP, ['cache_pool' => false]);
            }
        });

        self::assertSame(3, substr_count($log, self::QUOTA_LINE), 'a bound kept per request holds nothing between them');
    }

    public function testAWarningIsGivenOnceAcrossRequestsThroughCacheApp(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PRIVATE_IP);
            }
        });

        self::assertSame(0, self::lookups(), 'a private address is answered locally');
        self::assertSame(1, substr_count($log, 'not a public address'));
    }

    public function testWithoutAPoolEachRequestGivesTheWarning(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PRIVATE_IP, ['cache_pool' => false]);
            }
        });

        self::assertSame(3, substr_count($log, 'not a public address'), 'a warning kept per request is given every request');
    }
}
