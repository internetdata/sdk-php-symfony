<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Client;
use InternetData\Options;
use InternetData\Symfony\InternetDataBundle;
use InternetData\Symfony\InternetDataListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

/**
 * A client address that is not public means the listener reads the wrong one. It is said once,
 * whatever the address: a visitor writing into the header the bundle reads can name a new one on
 * every request, and PHP-FPM builds the container for each, so the app's cache pool holds it.
 * The corpus's `bogonWarning` case, through an HttpKernel, with the header the bundle's
 * `client_ip_header` names, read off PHP's error log.
 */
final class BogonWarningTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    private ArrayAdapter $pool;

    private Stub $stub;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->stub = new Stub(Stub::lookups([
            self::PUBLIC_IP => ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP)],
        ]));
    }

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        return $data['middleware']['bogonWarning'];
    }

    /** One request as PHP-FPM serves it: the container built afresh, the app's cache pool shared. */
    private function visit(string $ip): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new InternetDataBundle())->getContainerExtension()->load([[
            'block_condition' => ['isHosting' => true],
            'client_ip_header' => 'X-Client-IP',
        ]], $builder);
        // The one thing YAML cannot name is the client answering, which is the stub here.
        $builder->register('test.client', Client::class)->setSynthetic(true)->setPublic(true);
        $builder->getDefinition('internetdata.listener')->getArgument(0)->getArgument(0)
            ->replaceArgument(0, new Reference('test.client'));
        $builder->compile();
        $builder->set('test.client', new Client(new Options(
            retries: 0,
            cacheStore: new Psr16Cache($this->pool),
            httpClient: $this->stub->client,
        )));
        $listener = $builder->get('internetdata.listener');
        self::assertInstanceOf(InternetDataListener::class, $listener);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($listener);
        $request = Request::create('/', server: ['HTTP_X_CLIENT_IP' => $ip]);
        $request->attributes->set('_controller', static fn (): Response => new Response('ok'));
        $response = (new HttpKernel($dispatcher, new ControllerResolver()))->handle($request);
        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * What the listener writes to PHP's error log while `$run` runs. Pointed at a file from the test's
     * own body, since PHPUnit moves the log for each test after `setUp`.
     *
     * @param callable(): void $run
     * @return list<string>
     */
    private function logged(callable $run): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'internetdata-symfony-log-');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return array_values(array_filter(
                explode("\n", (string) file_get_contents($log)),
                static fn (string $line): bool => str_contains($line, '[internetdata]'),
            ));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    public function testEveryNonPublicAddressIsOneWarningAndAWarningOfAnotherKindStillComesOut(): void
    {
        $case = self::corpus();
        $lines = $this->logged(function () use ($case): void {
            foreach ($case['ips'] as $ip) {
                $this->visit($ip);
            }
            self::assertSame([], $this->stub->calls);
            $this->visit(self::PUBLIC_IP);
            $this->visit(self::PUBLIC_IP);
        });
        self::assertCount($case['warnings'] + 1, $lines, $case['why']);
        self::assertStringContainsString('not a public address', $lines[0]);
        self::assertStringContainsString('isHosting', $lines[$case['warnings']]);
    }

    public function testAZonedAddressIsNamedWithoutItsZone(): void
    {
        $zoned = self::corpus()['zoned'];
        $lines = $this->logged(function () use ($zoned): void {
            $this->visit($zoned['ip']);
        });
        self::assertCount(1, $lines);
        self::assertStringContainsString("as {$zoned['names']}, which is not a public address", $lines[0]);
        self::assertStringNotContainsString('%', $lines[0]);
        self::assertStringNotContainsString("\x1b", $lines[0]);
        self::assertStringNotContainsString('forged', $lines[0]);
        self::assertSame([], $this->stub->calls);
    }
}
