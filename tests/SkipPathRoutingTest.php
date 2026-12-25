<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Client;
use InternetData\Middleware\Core;
use InternetData\Middleware\Options as MwOptions;
use InternetData\Options;
use InternetData\Symfony\InternetDataListener;
use InternetData\Symfony\Selectors;
use InternetData\Symfony\Skips;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * `skip_paths` through a real kernel and router. Neither resolves dot segments, so a path
 * skipped under `^/static` cannot reach a route outside it. A router that did would hand
 * these to `/signup` unchecked.
 */
final class SkipPathRoutingTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    public function testADotSegmentUnderASkippedPathDoesNotReachAnotherRoute(): void
    {
        $found = ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP)];
        $stub = new Stub(Stub::lookups([self::PUBLIC_IP => $found]));
        $kernel = self::kernel(new MwOptions(
            client: new Client(new Options(cache: false, retries: 0, httpClient: $stub->client)),
            ipSelector: static fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => 'AT']],
            skip: Skips::paths(['^/static']),
        ));

        // The route is guarded, and a path under the skipped one is served with no lookup.
        self::assertSame(403, $kernel->handle(Request::create('/signup'))->getStatusCode());
        $asset = $kernel->handle(Request::create('/static/app.css'));
        self::assertSame('asset', $asset->getContent());
        self::assertCount(1, $stub->calls);

        $dotted = [
            '/static/../signup',
            '/static/%2e%2e/signup',
            '/static/..%2fsignup',
            '/static/%2E%2E%2Fsignup',
        ];
        foreach ($dotted as $path) {
            try {
                $response = $kernel->handle(Request::create($path), catch: false);
                self::fail("$path reached a route: {$response->getContent()}");
            } catch (NotFoundHttpException) {
                // The router reads the unresolved path the pattern read, and has no such route.
            }
        }
        self::assertCount(1, $stub->calls, 'each of them was skipped');
    }

    private static function kernel(MwOptions $options): HttpKernel
    {
        $routes = new RouteCollection();
        foreach (['signup' => '/signup', 'asset' => '/static/app.css'] as $name => $path) {
            $routes->add($name, new Route($path, ['_controller' => static fn () => new Response($name)]));
        }
        $requests = new RequestStack();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new InternetDataListener(new Core($options, Selectors::default())));
        $matcher = new UrlMatcher($routes, new RequestContext());
        $dispatcher->addSubscriber(new RouterListener($matcher, $requests));
        return new HttpKernel($dispatcher, new ControllerResolver(), $requests, new ArgumentResolver());
    }
}
