<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as Answer;
use InternetData\Client;
use InternetData\Middleware\Core;
use InternetData\Middleware\Options;
use InternetData\Options as ClientOptions;
use InternetData\Symfony\InternetDataListener;
use InternetData\Symfony\Selectors;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** The README's listener for a crawler whose agent was withheld, run as it is written there. */
final class ReadmeCrawlerTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    private static function loadFromReadme(): string
    {
        $class = 'App\\EventListener\\RefuseUnverifiedCrawlers';
        if (!class_exists($class, false)) {
            $readme = (string) file_get_contents(__DIR__ . '/../README.md');
            self::assertSame(
                1,
                preg_match('/```php\n(namespace App\\\\EventListener;\n(?:(?!```).)*)```/s', $readme, $m),
                'the README no longer shows the listener for a withheld agent',
            );
            $file = (string) tempnam(sys_get_temp_dir(), 'readme');
            file_put_contents($file, "<?php\n" . $m[1]);
            require $file;
            unlink($file);
        }
        return $class;
    }

    public function testACrawlerWhoseAgentWasWithheldIsRefused(): void
    {
        // A plan that answers `bot`, for an address that is no bot's.
        self::assertSame([200, 200, 200, 200, 403], self::visits(['is_bot' => false, 'bot' => new \stdClass()]));
    }

    public function testAPlanWithoutBotRefusesNobody(): void
    {
        self::assertSame([200, 200, 200, 200, 200], self::visits([]));
    }

    /**
     * @param array<string, mixed> $members
     * @return list<int>
     */
    private static function visits(array $members): array
    {
        $answers = array_fill(0, 5, new Answer(200, [], (string) json_encode(Stub::answer(self::PUBLIC_IP, $members))));
        $client = new Client(new ClientOptions(
            apiKey: 'k',
            httpClient: new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($answers))]),
            cache: false,
        ));
        $first = new InternetDataListener(new Core(new Options(
            client: $client,
            allowBots: true,
            onWarn: static function (string $line): void {
            },
        ), Selectors::default()));
        $second = new (self::loadFromReadme())();
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response('ok');
            }
        };

        $statuses = [];
        for ($i = 1; $i <= 5; $i++) {
            $request = new Request(server: ['REMOTE_ADDR' => self::PUBLIC_IP, 'HTTP_USER_AGENT' => "Googlebot/2.{$i}"]);
            $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
            $first->onKernelRequest($event);
            $second($event);
            $statuses[] = $event->getResponse()?->getStatusCode() ?? 200;
        }
        return $statuses;
    }
}
