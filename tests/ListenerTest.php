<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Client;
use InternetData\ErrorKind;
use InternetData\Middleware\Core;
use InternetData\Middleware\Options as MwOptions;
use InternetData\Options;
use InternetData\Symfony\InternetDataBundle;
use InternetData\Symfony\InternetDataListener;
use InternetData\Symfony\Selectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

/**
 * The listener, driven with real Symfony request events, plus the shared corpus.
 *
 * A request with no REMOTE_ADDR resolves to nothing, and one from 127.0.0.1 is a bogon
 * answered locally. Anything that needs a served answer therefore has to arrive
 * wearing a public address, through a selector.
 */
final class ListenerTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    /** An origin that refuses every connection, so an answer can only come from a cache. */
    private const REFUSED = 'http://127.0.0.1:9';

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        return $data['middleware'];
    }

    private static function toIdiom(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'toIdiom'], $value);
        }
        $out = [];
        foreach ($value as $key => $entry) {
            $out[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = self::toIdiom($entry);
        }
        return $out;
    }

    /** @param object|array<string, mixed> $body */
    private static function serving(object|array $body, int $status = 200): Stub
    {
        $ip = is_object($body) ? $body->ip : ($body['ip'] ?? self::PUBLIC_IP);
        return new Stub(Stub::lookups([$ip => ['status' => $status, 'body' => $body]]));
    }

    private static function client(Stub $stub): Client
    {
        return new Client(new Options(cache: false, retries: 0, httpClient: $stub->client));
    }

    private static function request(array $headers = [], string $ip = '127.0.0.1'): Request
    {
        $server = ['REMOTE_ADDR' => $ip];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return new Request(server: $server);
    }

    private static function dispatch(InternetDataListener $listener, Request $request): ?Response
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response('ok');
            }
        };
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($event);
        return $event->getResponse();
    }

    private static function listener(MwOptions $options, mixed $onBlocked = null): InternetDataListener
    {
        return new InternetDataListener(new Core($options, Selectors::default()), $onBlocked);
    }

    public function testItRunsBeforeTheRouter(): void
    {
        // Not a taste question: refusing after routing would cost a route match on
        // every blocked request, and any router-priority listener would see one.
        $events = InternetDataListener::getSubscribedEvents();
        self::assertSame(['onKernelRequest', 33], $events[KernelEvents::REQUEST]);
    }

    public function testVarDumperHidesTheApiKeyAndCredentialsInTheBaseUrl(): void
    {
        $options = new MwOptions(
            apiKey: 'example-key',
            baseUrl: 'https://example-login:example-password@example.test',
        );
        $listener = self::listener($options);
        $dumper = new CliDumper();
        $dumper->setColors(false);
        $dump = $dumper->dump((new VarCloner())->cloneVar([$options, $listener]), true);

        self::assertStringContainsString('InternetDataListener', $dump);
        self::assertStringContainsString('Options', $dump);
        self::assertStringNotContainsString('example-key', $dump);
        self::assertStringNotContainsString('example-login', $dump);
        self::assertStringNotContainsString('example-password', $dump);
        self::assertSame('example-key', $options->apiKey());
        self::assertSame('https://example-login:example-password@example.test', $options->baseUrl());
    }

    public function testEnrichesTheRequestAndLeavesTheDecisionToTheApp(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
        ));
        $request = self::request();
        self::assertNull(self::dispatch($listener, $request));

        $lookup = InternetDataListener::lookup($request);
        self::assertNotNull($lookup);
        self::assertSame('AT', $lookup->result?->location->country);
        self::assertSame(9009, $lookup->result?->asn->asn);
        self::assertSame(self::PUBLIC_IP, $lookup->ip);
    }

    public function testBlocksWhenTheConditionMatches(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => ['CU', 'IR', 'AT']]],
        ));
        $response = self::dispatch($listener, self::request());
        self::assertSame(403, $response?->getStatusCode());
        self::assertSame('{"error":"access denied"}', $response?->getContent());
    }

    public function testOnBlockedReplacesTheRefusal(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $listener = self::listener(
            new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                blockCondition: ['location' => ['country' => 'AT']],
            ),
            fn (Request $r, $lookup): Response => new JsonResponse(
                ['why' => $lookup->result->location->country],
                451
            ),
        );
        $response = self::dispatch($listener, self::request());
        self::assertSame(451, $response?->getStatusCode());
        self::assertSame('{"why":"AT"}', $response?->getContent());
    }

    public function testAnOnBlockedThatCannotBeCalledIsRefusedWhenBuilt(): void
    {
        $core = new Core(new MwOptions(client: new Client(new Options())), Selectors::default());
        $given = ['App\\Missing', 'App\\Missing::refuse', [Refusals::class, 'missing'], new \stdClass(), false];
        foreach ($given as $onBlocked) {
            try {
                new InternetDataListener($core, $onBlocked);
                self::fail(var_export($onBlocked, true) . ' was taken as onBlocked');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('on_blocked must be callable', $e->getMessage());
            }
        }
    }

    // The shapes an app can hand the listener service it defines itself, as the container resolves them.
    public function testEveryFormOfCallableOnBlockedAnswersTheRefusal(): void
    {
        $forms = [
            'an invokable service' => new Reference('test.refusals'),
            'a method on a service' => [new Reference('test.refusals'), 'answer'],
            'a static method' => [Refusals::class, 'answerStatically'],
            'a static method as a string' => Refusals::class . '::answerStatically',
        ];
        foreach ($forms as $why => $onBlocked) {
            $builder = new ContainerBuilder();
            $builder->register('test.refusals', Refusals::class);
            $builder->register('test.core', Core::class)->setSynthetic(true)->setPublic(true);
            $builder->register('test.listener', InternetDataListener::class)
                ->setArguments([new Reference('test.core'), $onBlocked])
                ->setPublic(true);
            $builder->compile();
            $builder->set('test.core', new Core(new MwOptions(
                client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
                ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                blockCondition: ['location' => ['country' => 'AT']],
            ), Selectors::default()));

            $response = self::dispatch($builder->get('test.listener'), self::request());

            self::assertSame(451, $response?->getStatusCode(), $why);
        }
    }

    // The free plan's answer leaves out `company` and `abuse`, which read null: a condition
    // inside either never matches there and is warned about by the object's name, and the same
    // condition refuses an address whose paid answer carries the company.
    public function testACompanyConditionOnAnAnswerWithoutItNeverMatches(): void
    {
        $condition = ['company' => ['type' => 'hosting']];
        $warnings = [];
        $listener = self::listener(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: $condition,
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        $request = self::request();
        self::assertNull(self::dispatch($listener, $request));
        $result = InternetDataListener::lookup($request)?->result;
        self::assertNull($result?->company);
        self::assertNull($result->abuse);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('blockCondition names company,', $warnings[0]);

        $paid = Stub::answer(self::PUBLIC_IP, [
            'company' => ['name' => 'M247 LTD Vienna Infrastructure', 'domain' => 'm247.ro', 'type' => 'hosting'],
        ]);
        $warnings = [];
        $blocking = self::listener(new MwOptions(
            client: self::client(self::serving($paid)),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: $condition,
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        self::assertSame(403, self::dispatch($blocking, self::request())?->getStatusCode());
        self::assertSame([], $warnings);
    }

    public function testASubRequestIsNotClassifiedAgain(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
        ));
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response('ok');
            }
        };
        $event = new RequestEvent($kernel, self::request(), HttpKernelInterface::SUB_REQUEST);
        $listener->onKernelRequest($event);

        // Every forward() and ESI fragment is a sub-request for the SAME visitor, so
        // classifying one would multiply the cost of a single page view.
        self::assertSame([], $stub->calls);

        // The main request is classified, so the sub-request was passed over on purpose.
        $listener->onKernelRequest(new RequestEvent($kernel, self::request(), HttpKernelInterface::MAIN_REQUEST));
        self::assertCount(1, $stub->calls);
    }

    // The corpus's `failedLookups`, through the listener: the request goes on with nothing attached (or
    // is refused under failClosed), and the failure is said once a minute at its own level.
    public function testAFailedLookupIsSaidAtItsLevelOnceAMinute(): void
    {
        $failed = self::corpus()['failedLookups'];
        self::assertNotEmpty($failed['cases']);
        foreach ($failed['cases'] as $case) {
            foreach ([false, true] as $closed) {
                $why = "{$case['name']}, " . ($closed ? 'failClosed' : 'fail open');
                $errors = $warnings = [];
                $listener = self::listener(new MwOptions(
                    client: self::client(new Stub(Stub::lookups([self::PUBLIC_IP => [
                        'status' => $case['status'], 'headers' => $case['headers'], 'body' => $case['body'],
                    ]]))),
                    ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                    blockCondition: self::toIdiom($failed['condition']),
                    failClosed: $closed,
                    onWarn: function (string $m) use (&$warnings): void {
                        $warnings[] = $m;
                    },
                    onError: function (string $m) use (&$errors): void {
                        $errors[] = $m;
                    },
                ));
                for ($i = 0; $i < 4; $i++) {
                    $request = self::request();
                    $response = self::dispatch($listener, $request);
                    self::assertSame($closed ? 403 : null, $response?->getStatusCode(), $why);
                    self::assertNull(InternetDataListener::lookup($request)?->result, $why);
                }
                foreach (['error' => $errors, 'warn' => $warnings] as $level => $lines) {
                    $want = ($case['log']['level'] ?? null) === $level ? 1 : 0;
                    self::assertCount($want, $lines, "{$why}: {$level}");
                    foreach ($lines as $line) {
                        self::assertStringContainsString("a lookup raised {$case['log']['names']}", $line, $why);
                    }
                }
            }
        }
    }

    public function testALongAgentIsCutBeforeItIsSent(): void
    {
        $long = self::corpus()['longAgent'];
        foreach ($long['agents'] as $agent) {
            $header = $agent['prefix'] . str_repeat($agent['repeat'], $agent['times']);
            $stub = self::serving(Stub::answer(self::PUBLIC_IP, ['is_vpn' => true]));
            $listener = self::listener(new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r): string => $long['ip'],
                blockCondition: self::toIdiom($long['condition']),
                allowBots: true,
                onWarn: static function (string $m): void {
                },
            ));

            $response = self::dispatch($listener, self::request(['User-Agent' => $header]));

            self::assertSame(403, $response?->getStatusCode());
            self::assertCount($long['expect']['requests'], $stub->calls);
            parse_str($stub->requests[0]->getUri()->getQuery(), $query);
            self::assertSame(substr($header, 0, $agent['sentBytes']), $query['user_agent'] ?? null);
        }
    }

    public function testAFailingLookupLetsTheVisitorThrough(): void
    {
        $failing = self::client(self::serving(['ip' => self::PUBLIC_IP, 'error' => 'boom'], 500));
        $listener = self::listener(new MwOptions(
            client: $failing,
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => 'AT']],
        ));
        $request = self::request();
        self::assertNull(self::dispatch($listener, $request));
        self::assertNotNull(InternetDataListener::lookup($request)?->error);
    }

    public function testTheRetiredCapFlagDoesNotPreventBlocking(): void
    {
        $body = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            false,
            512,
            JSON_THROW_ON_ERROR
        )->middleware->capped->body;
        self::assertTrue($body->cap_reached);
        $stub = self::serving($body);
        $logged = [];
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            blockCondition: ['location' => ['country' => 'AT']],
            onError: static function (string $message) use (&$logged): void {
                $logged[] = $message;
            },
        ));
        $request = self::request(ip: $body->ip);

        self::assertSame(403, self::dispatch($listener, $request)?->getStatusCode());
        self::assertSame(["/{$body->ip}"], $stub->calls);
        $lookup = InternetDataListener::lookup($request);
        self::assertSame($body->ip, $lookup?->result?->ip);
        self::assertFalse(property_exists($lookup->result, 'capReached'));
        self::assertNull($lookup->error);
        self::assertSame([], $logged);
    }

    /**
     * The corpus's `quotaSpent` case, through the middleware: a key past its quota is refused with a `429`
     * and no answer, so the request goes on with nothing attached (or is refused under failClosed), and
     * one error naming quota_exceeded is logged a minute however many requests fail open.
     */
    public function testASpentQuotaFailsOpenAttachesNothingAndLogsOnceAMinute(): void
    {
        $spent = self::corpus()['quotaSpent'];
        self::assertSame(
            [429, [], ['level' => 'error', 'names' => 'quota_exceeded', 'atMostPerSeconds' => 60]],
            [$spent['status'], $spent['headers'], $spent['expect']['log']],
            'the corpus says what this test asserts',
        );
        $logged = [];
        $options = static function (bool $closed) use ($spent, &$logged): MwOptions {
            $stub = new Stub(Stub::lookups([self::PUBLIC_IP => [
                'status' => $spent['status'], 'headers' => $spent['headers'], 'body' => $spent['body'],
            ]]));
            return new MwOptions(
                client: new Client(new Options(cache: false, retries: 3, httpClient: $stub->client)),
                ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                blockCondition: self::toIdiom($spent['condition']),
                failClosed: $closed,
                onError: function (string $m) use (&$logged): void {
                    $logged[] = $m;
                },
            );
        };

        $open = self::listener($options(false));
        for ($i = 0; $i < 4; $i++) {
            $request = self::request();
            self::assertNull(self::dispatch($open, $request), 'fails open');
            $lookup = InternetDataListener::lookup($request);
            self::assertNull($lookup?->result, 'nothing is attached');
            self::assertSame(ErrorKind::QuotaExceeded, $lookup?->error?->kind);
        }
        self::assertCount(1, $logged, 'one error a minute');
        self::assertStringContainsString('quota_exceeded', $logged[0]);

        $closed = self::listener($options(true));
        self::assertSame(403, self::dispatch($closed, self::request())?->getStatusCode(), 'failClosed refuses');
    }

    public function testAForgedXForwardedForIsIgnoredByDefault(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $listener = self::listener(new MwOptions(client: self::client($stub)));
        $request = self::request(['X-Forwarded-For' => self::PUBLIC_IP]);
        self::dispatch($listener, $request);

        self::assertSame('127.0.0.1', InternetDataListener::lookup($request)?->ip);
        self::assertSame([], $stub->calls, 'a bogon is answered locally, so nothing was asked');

        $explicit = self::serving(Stub::answer(self::PUBLIC_IP));
        $viaSelector = self::listener(new MwOptions(
            client: self::client($explicit),
            ipSelector: Selectors::xff(),
        ));
        $forged = self::request(['X-Forwarded-For' => self::PUBLIC_IP]);
        self::dispatch($viaSelector, $forged);
        self::assertSame(self::PUBLIC_IP, InternetDataListener::lookup($forged)?->ip);
    }

    /** @return array<string, array{string, string}> */
    public static function writtenWithAPort(): array
    {
        return [
            'IPv4' => ['45.83.91.1:51234', '45.83.91.1'],
            'IPv6' => ['[2001:4860:4860::8888]:443', '2001:4860:4860::8888'],
        ];
    }

    // A proxy may write the visitor's address with its port, as Azure's gateways do.
    #[DataProvider('writtenWithAPort')]
    public function testAnAddressWrittenWithItsPortIsRefusedThroughXff(string $written, string $asked): void
    {
        $stub = self::serving(Stub::answer($asked, ['is_vpn' => true]));
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            ipSelector: Selectors::xff(),
            blockCondition: ['isVpn' => true],
        ));
        $request = self::request(['X-Forwarded-For' => $written]);

        self::assertSame(403, self::dispatch($listener, $request)?->getStatusCode());
        self::assertSame(["/{$asked}"], $stub->calls);
        self::assertSame($asked, InternetDataListener::lookup($request)?->ip);
    }

    // Symfony's accessor takes the port off a trusted proxy's entry itself, so the default selector
    // is handed none.
    #[DataProvider('writtenWithAPort')]
    public function testTheDefaultSelectorBehindATrustedProxyReadsNoPort(string $written, string $asked): void
    {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $stub = self::serving(Stub::answer($asked, ['is_vpn' => true]));
            $listener = self::listener(new MwOptions(
                client: self::client($stub),
                blockCondition: ['isVpn' => true],
            ));
            $request = self::request(['X-Forwarded-For' => $written]);

            self::assertSame($asked, (Selectors::default())($request));
            self::assertSame(403, self::dispatch($listener, $request)?->getStatusCode());
            self::assertSame(["/{$asked}"], $stub->calls);
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public static function forwardedChains(): iterable
    {
        $chain = self::corpus()['shortForwardedFor'];
        foreach ($chain['cases'] as $case) {
            yield "depth {$case['depth']}" => [$chain['peer'], $chain['header'], $case];
        }
        yield 'missing header' => [$chain['peer'], null, $chain['missing']];
    }

    /** @param array{depth:int, asked:string, warnings:int} $case */
    #[DataProvider('forwardedChains')]
    public function testShortForwardedChainsUseTheConnectionEvenWhenEveryProxyIsTrusted(
        string $peer,
        ?string $header,
        array $case,
    ): void {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['0.0.0.0/0', '::/0'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $asked = $case['asked'];
            $stub = self::serving(Stub::answer($asked));
            $warnings = [];
            $listener = self::listener(new MwOptions(
                client: self::client($stub),
                ipSelector: Selectors::xff($case['depth']),
                blockCondition: ['location' => ['country' => 'AT']],
                onWarn: static function (string $message) use (&$warnings): void {
                    $warnings[] = $message;
                },
            ));

            for ($i = 0; $i < 2; $i++) {
                $request = self::request($header === null ? [] : ['X-Forwarded-For' => $header], $peer);
                if ($header !== null) {
                    self::assertSame(explode(',', $header)[0], (Selectors::default())($request));
                }
                self::assertSame(403, self::dispatch($listener, $request)?->getStatusCode());
                self::assertSame($asked, InternetDataListener::lookup($request)?->ip);
            }
            self::assertSame(["/{$asked}", "/{$asked}"], $stub->calls);
            self::assertCount($case['warnings'], $warnings);
            foreach ($warnings as $warning) {
                self::assertStringContainsString('X-Forwarded-For', $warning);
                self::assertStringContainsString('depth', $warning);
                self::assertStringNotContainsString($peer, $warning);
                foreach ($header === null ? [] : explode(',', $header) as $ip) {
                    self::assertStringNotContainsString(trim($ip), $warning);
                }
            }
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    // RFC 9110 section 5.3: repeated header lines are one list. A runtime that hands the framework each
    // line as its own value (RoadRunner, FrankenPHP) must not let the first, which the caller wrote,
    // stand in front of the proxy's: depth 1 is the last hop, 8.8.4.4, and a public address is
    // asked about rather than answered locally.
    public function testARepeatedXForwardedForIsOneListForTheHopCount(): void
    {
        $stub = self::serving(Stub::answer('8.8.4.4'));
        $listener = self::listener(new MwOptions(
            client: self::client($stub),
            ipSelector: Selectors::xff(1),
        ));
        $request = self::request();
        $request->headers->set('X-Forwarded-For', ['6.6.6.6', '8.8.4.4']);
        self::assertCount(2, $request->headers->all('x-forwarded-for'), 'the request holds two lines');
        self::dispatch($listener, $request);

        self::assertSame('8.8.4.4', InternetDataListener::lookup($request)?->ip);
        self::assertSame(['/8.8.4.4'], $stub->calls, 'the lookup that reached the API asked for the last hop');
    }

    public function testCorpusConditions(): void
    {
        // Decoded with objects too, so a detail served as `{}` is not sent as `[]`.
        $wire = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            false,
            512,
            JSON_THROW_ON_ERROR
        )->middleware->conditions;
        foreach (self::corpus()['conditions'] as $i => $case) {
            $why = "{$case['name']}: {$case['why']}";
            $ip = $case['bogon'] ?? $case['body']['ip'];
            $stub = self::serving(isset($case['body']) ? $wire[$i]->body : ['ip' => $ip]);
            $warnings = [];
            $listener = self::listener(new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r) => $ip,
                blockCondition: self::toIdiom($case['condition']),
                onWarn: function (string $m) use (&$warnings): void {
                    $warnings[] = $m;
                },
            ));
            $response = self::dispatch($listener, self::request());
            self::assertSame($case['expect']['blocked'] ? 403 : null, $response?->getStatusCode(), $why);

            $reported = array_values(array_filter(
                $warnings,
                static fn (string $m): bool => str_contains($m, 'does not include')
            ));
            self::assertCount($case['expect']['missing'] === [] ? 0 : 1, $reported, $why);
        }
    }

    /**
     * The bundle's wiring, compiled for real.
     *
     * A YAML key that silently produces no selector, or one the container cannot
     * instantiate, looks identical to a working config until the first request.
     */
    public function testTheBundleCompilesAndWiresTheConfiguredSelector(): void
    {
        foreach ([null, 'CF-Connecting-IP'] as $header) {
            $builder = new ContainerBuilder();
            $bundle = new InternetDataBundle();
            $config = ['api_key' => 'k', 'client_ip_header' => $header];
            $instanceof = [];
            $bundle->loadExtension($config, new ContainerConfigurator(
                $builder,
                new PhpFileLoader($builder, new FileLocator()),
                $instanceof,
                __DIR__,
                'internetdata'
            ), $builder);
            $builder->compile();

            $listener = $builder->get('internetdata.listener');
            self::assertInstanceOf(InternetDataListener::class, $listener);
        }
    }

    /**
     * A condition as `config/packages/internetdata.yaml` gives it, through the bundle's
     * own config tree and container. Every other test builds the core by hand, so a key
     * the bundle dropped on its way to the core would pass them all.
     */
    public function testAConfiguredConditionRefusesTheRequest(): void
    {
        $builder = new ContainerBuilder();
        // What the kernel sets before it loads any bundle's configuration.
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new InternetDataBundle())->getContainerExtension()->load([[
            'block_condition' => ['location' => ['country' => ['CU', 'IR', 'AT']]],
            'client_ip_header' => 'CF-Connecting-IP',
        ]], $builder);
        // The one thing YAML cannot name is the client answering, which is the stub here.
        $builder->register('test.client', Client::class)->setSynthetic(true)->setPublic(true);
        $builder->getDefinition('internetdata.listener')->getArgument(0)->getArgument(0)
            ->replaceArgument(0, new Reference('test.client'));
        $builder->compile();
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $builder->set('test.client', self::client($stub));

        $listener = $builder->get('internetdata.listener');
        self::assertInstanceOf(InternetDataListener::class, $listener);
        $response = self::dispatch($listener, self::request(['CF-Connecting-IP' => self::PUBLIC_IP]));

        self::assertSame(403, $response?->getStatusCode());
        self::assertCount(1, $stub->calls);
    }

    // A bot is a paid answer's, so the condition is judged on an answer that serves `is_bot`, as the
    // bundle's configuration names it, from a public visitor read through the framework's own accessor.
    public function testAConfiguredBotConditionRefusesABotsAddressAndLetsAnotherThrough(): void
    {
        $listener = function (array $answer): array {
            $builder = new ContainerBuilder();
            $builder->setParameter('kernel.environment', 'test');
            $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
            (new InternetDataBundle())->getContainerExtension()->load([['block_condition' => ['isBot' => true]]], $builder);
            $builder->register('test.client', Client::class)->setSynthetic(true)->setPublic(true);
            $builder->getDefinition('internetdata.listener')->getArgument(0)->getArgument(0)
                ->replaceArgument(0, new Reference('test.client'));
            $builder->compile();
            $stub = self::serving($answer);
            $builder->set('test.client', self::client($stub));
            return [$builder->get('internetdata.listener'), $stub];
        };

        [$bot, $botStub] = $listener(Stub::answer('66.249.66.1', ['is_bot' => true]));
        self::assertSame(403, self::dispatch($bot, self::request(ip: '66.249.66.1'))?->getStatusCode());
        self::assertSame(['/66.249.66.1'], $botStub->calls);

        [$person, $personStub] = $listener(Stub::answer(self::PUBLIC_IP, ['is_bot' => false]));
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertNull(self::dispatch($person, $request));
        self::assertSame(['/' . self::PUBLIC_IP], $personStub->calls);
        self::assertFalse(InternetDataListener::lookup($request)?->result->isBot);
    }

    // IP Place is a paid answer's: a configured `isPlace` or `place.category` condition refuses a place's
    // address from a public visitor, with its point served or null, and lets another category, an empty row
    // and a visitor outside it through.
    public function testAConfiguredPlaceConditionRefusesAPlacesAddressAndLetsAnotherThrough(): void
    {
        $listener = function (array $condition, array $answer): array {
            $builder = new ContainerBuilder();
            $builder->setParameter('kernel.environment', 'test');
            $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
            (new InternetDataBundle())->getContainerExtension()->load([['block_condition' => $condition]], $builder);
            $builder->register('test.client', Client::class)->setSynthetic(true)->setPublic(true);
            $builder->getDefinition('internetdata.listener')->getArgument(0)->getArgument(0)
                ->replaceArgument(0, new Reference('test.client'));
            $builder->compile();
            $stub = self::serving($answer);
            $builder->set('test.client', self::client($stub));
            return [$builder->get('internetdata.listener'), $stub];
        };
        $airport = ['category' => 'airport', 'name' => 'Heathrow Airport', 'city' => 'West Drayton', 'country' => 'GB',
            'iata' => 'LHR', 'confidence' => 'high'];

        foreach ([[...$airport, 'latitude' => 51.4775, 'longitude' => -0.46139],
            [...$airport, 'latitude' => null, 'longitude' => null]] as $place) {
            foreach ([['isPlace' => true], ['place' => ['category' => 'airport']]] as $condition) {
                [$blocked, $stub] = $listener($condition, Stub::answer('37.218.227.5', ['is_place' => true, 'place' => $place]));
                self::assertSame(
                    403,
                    self::dispatch($blocked, self::request(ip: '37.218.227.5'))?->getStatusCode(),
                    json_encode($condition),
                );
                self::assertSame(['/37.218.227.5'], $stub->calls);
            }
        }

        [$hotel] = $listener(['place' => ['category' => 'hotel']], Stub::answer('37.218.227.5', ['is_place' => true, 'place' => $airport]));
        self::assertNull(self::dispatch($hotel, self::request(ip: '37.218.227.5')));

        [$person, $personStub] = $listener(
            ['isPlace' => true],
            Stub::answer(self::PUBLIC_IP, ['is_place' => false, 'place' => new \stdClass()]),
        );
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertNull(self::dispatch($person, $request));
        self::assertSame(['/' . self::PUBLIC_IP], $personStub->calls);
        self::assertFalse(InternetDataListener::lookup($request)?->result->isPlace);
        self::assertTrue(InternetDataListener::lookup($request)?->result->place?->isEmpty());
    }

    /**
     * `skip_paths` as `config/packages/internetdata.yaml` gives it: a matching path is
     * never looked up and carries no answer, and any other path still is.
     */
    public function testAConfiguredSkipPathIsNeverLookedUp(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new InternetDataBundle())->getContainerExtension()->load([[
            'client_ip_header' => 'CF-Connecting-IP',
            'skip_paths' => ['^/healthz', '^/assets/'],
        ]], $builder);
        $builder->register('test.client', Client::class)->setSynthetic(true)->setPublic(true);
        $builder->getDefinition('internetdata.listener')->getArgument(0)->getArgument(0)
            ->replaceArgument(0, new Reference('test.client'));
        $builder->compile();
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $builder->set('test.client', self::client($stub));
        $listener = $builder->get('internetdata.listener');
        self::assertInstanceOf(InternetDataListener::class, $listener);

        foreach (['/healthz', '/healthz/db', '/assets/app.css'] as $path) {
            $request = Request::create($path, server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => self::PUBLIC_IP]);
            self::assertNull(self::dispatch($listener, $request));
            self::assertNull(InternetDataListener::lookup($request));
        }
        self::assertCount(0, $stub->calls);

        $request = Request::create('/checkout', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => self::PUBLIC_IP]);
        self::dispatch($listener, $request);
        self::assertSame('AT', InternetDataListener::lookup($request)?->result?->location->country);
        self::assertCount(1, $stub->calls);
    }

    /**
     * Under PHP-FPM the container, and the client in it, is built for every request,
     * so only the framework's pool carries an answer from one request to the next.
     * Another client sharing the pool writes the answer, and the bundle's own client
     * reaches only an origin that refuses it: it can answer from the pool alone.
     */
    public function testTheBundleKeepsAnswersInTheFrameworksPool(): void
    {
        $pool = new ArrayAdapter();
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        (new Client(new Options(
            apiKey: 'k',
            baseUrl: self::REFUSED,
            cacheStore: new Psr16Cache($pool),
            httpClient: $stub->client,
        )))->lookup(self::PUBLIC_IP);
        $config = ['api_key' => 'k', 'base_url' => self::REFUSED, 'client_ip_header' => 'CF-Connecting-IP'];

        foreach ([[], ['cache_pool' => 'cache.app']] as $pooled) {
            $request = self::request(['CF-Connecting-IP' => self::PUBLIC_IP]);
            self::dispatch(self::compiled([...$config, ...$pooled], $pool), $request);
            self::assertSame('AT', InternetDataListener::lookup($request)?->result?->location->country);
        }
        self::assertCount(1, $stub->calls);

        $request = self::request(['CF-Connecting-IP' => self::PUBLIC_IP]);
        self::dispatch(self::compiled([...$config, 'cache_pool' => false], $pool), $request);
        self::assertNull(InternetDataListener::lookup($request)?->result);
        self::assertNotNull(InternetDataListener::lookup($request)?->error);
    }

    public function testANamedPoolThatDoesNotExistIsRefused(): void
    {
        $this->expectException(ServiceNotFoundException::class);
        self::compiled(['cache_pool' => 'app.missing'], new ArrayAdapter());
    }

    /** @param array<string, mixed> $config */
    private static function compiled(array $config, ArrayAdapter $pool): InternetDataListener
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new InternetDataBundle())->getContainerExtension()->load([$config], $builder);
        $builder->register('cache.app', ArrayAdapter::class)->setSynthetic(true)->setPublic(true);
        $builder->compile();
        $builder->set('cache.app', $pool);
        $listener = $builder->get('internetdata.listener');
        self::assertInstanceOf(InternetDataListener::class, $listener);
        return $listener;
    }

    public function testASkipPathThatIsNotARegularExpressionIsRefused(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        (new InternetDataBundle())->getContainerExtension()->load([['skip_paths' => ['^/(unclosed']]], $builder);
    }

    public function testCorpusRefusesAConditionThatConstrainsNothing(): void
    {
        foreach (self::corpus()['invalidConditions'] as $case) {
            $refused = false;
            try {
                self::listener(new MwOptions(blockCondition: self::toIdiom($case['condition'])));
            } catch (\InvalidArgumentException $e) {
                $refused = str_contains($e->getMessage(), 'constrains nothing');
            }
            self::assertTrue($refused, "{$case['name']}: {$case['why']}");
        }
    }
}

/** An `onBlocked` in each shape PHP can call. */
final class Refusals
{
    public function __invoke(): Response
    {
        return new Response('no', 451);
    }

    public function answer(): Response
    {
        return new Response('no', 451);
    }

    public static function answerStatically(): Response
    {
        return new Response('no', 451);
    }
}
