<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Symfony\InternetDataBundle;
use InternetData\Symfony\InternetDataListener;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A `base_url` no request can be sent to fails the request that needs the listener, through a
 * booted kernel, rather than letting every visitor through without a lookup.
 */
final class BaseUrlTest extends TestCase
{
    private const UNUSABLE = 'https://gateway.example.test:99999';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/internetdata-symfony-' . bin2hex(random_bytes(6));
        $_ENV['INTERNETDATA_TEST_BASE_URL'] = self::UNUSABLE;
        putenv('INTERNETDATA_TEST_BASE_URL=' . self::UNUSABLE);
    }

    protected function tearDown(): void
    {
        unset($_ENV['INTERNETDATA_TEST_BASE_URL']);
        putenv('INTERNETDATA_TEST_BASE_URL');
        if (is_dir($this->dir)) {
            self::remove($this->dir);
        }
    }

    /** @return array<string, array{string}> */
    public static function written(): array
    {
        return [
            'in the config' => [self::UNUSABLE],
            'from the environment' => ['%env(INTERNETDATA_TEST_BASE_URL)%'],
            'an address with a trailing dot' => ['https://127.0.0.1.'],
        ];
    }

    #[DataProvider('written')]
    public function testABaseUrlNoRequestCanBeSentToFailsTheRequest(string $baseUrl): void
    {
        $kernel = new BaseUrlKernel($this->dir, $baseUrl);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '146.70.116.130']);
        $reached = false;
        $request->attributes->set('_controller', static function () use (&$reached): Response {
            $reached = true;
            return new Response('reached');
        });

        try {
            $kernel->handle($request);
            self::fail('the visitor was let through');
        } catch (InvalidArgumentException $e) {
            self::assertSame('baseUrl is not an http or https URL with a host', $e->getMessage());
        }
        self::assertFalse($reached);
    }

    public function testAnUnsetVariableReadAsNullIsTheDefaultBaseUrl(): void
    {
        $kernel = new BaseUrlKernel($this->dir, '%env(default::INTERNETDATA_TEST_UNSET)%');
        $kernel->boot();

        self::assertInstanceOf(InternetDataListener::class, $kernel->getContainer()->get('internetdata.listener'));
    }

    private static function remove(string $dir): void
    {
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $entry) {
            $path = "{$dir}/{$entry}";
            is_dir($path) ? self::remove($path) : unlink($path);
        }
        rmdir($dir);
    }
}

/** An app with the bundle and no FrameworkBundle, its container compiled and dumped as a real one is. */
final class BaseUrlKernel extends Kernel
{
    public function __construct(private readonly string $dir, private readonly string $baseUrl)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new InternetDataBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('internetdata', [
                'api_key' => 'k',
                'base_url' => $this->baseUrl,
                'block_condition' => ['isVpn' => true],
                'cache_pool' => false,
            ]);
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);
            $container->register('request_stack', RequestStack::class);
            $container->register('http_kernel', HttpKernel::class)->setPublic(true)->setArguments([
                new Reference('event_dispatcher'),
                new Definition(ControllerResolver::class),
                new Reference('request_stack'),
                new Definition(ArgumentResolver::class),
            ]);
        });
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new RegisterListenersPass());
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return "{$this->dir}/cache";
    }

    public function getLogDir(): string
    {
        return "{$this->dir}/log";
    }
}
