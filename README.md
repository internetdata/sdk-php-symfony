# [<img src="https://s3.internetdata.io/internetdata-public/brand/mark.svg" alt="InternetData" height="28"/>](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony) InternetData Symfony Bundle

[![Packagist](https://img.shields.io/packagist/v/internetdata/symfony.svg)](https://packagist.org/packages/internetdata/symfony)
[![license](https://img.shields.io/packagist/l/internetdata/symfony.svg)](LICENSE)

The official [Symfony](https://symfony.com) bundle for the [InternetData](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony) API.

It looks up the visitor behind each request, where they are, which network they come from and whether it's a VPN, a proxy, Tor or a hosting server, and hands the answer to your code. Blocking is opt-in.

## Getting Started

```bash
composer require internetdata/symfony
```

Requires PHP 8.3 or newer and Symfony 6.4, 7 or 8.

**Start with a free API key**, no card needed: create one in the [console](https://app.internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony) and pass it in. A free key answers the basics on its organization's quota: the Tor, relay and anycast flags, the hostname, `location` to the country and `asn` without its `type`. Past the quota, each lookup is `quota_exceeded` until the quota resets. A paid plan answers more, the company and its abuse contact, the VPN and proxy flags, the city and the services among them, at the volume you need ([pricing](https://internetdata.io/pricing?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony)).

Register the bundle and configure it:

```php
// config/bundles.php
InternetData\Symfony\InternetDataBundle::class => ["all" => true],
```

```yaml
# config/packages/internetdata.yaml
internetdata:
    api_key: "%env(default::INTERNETDATA_API_KEY)%"
```

`default::` reads an unset `INTERNETDATA_API_KEY` as empty, where a plain `%env(INTERNETDATA_API_KEY)%` makes every request a 500 while the variable is unset.

```php
use InternetData\Symfony\InternetDataListener;

#[Route("/")]
public function index(Request $request): Response
{
    $result = InternetDataListener::lookup($request)?->result;
    return new Response("Hello, visitor from " . ($result?->location->countryName ?? "somewhere"));
}
```

The listener runs just before Symfony's router, so a blocked request costs no route match, and sub-requests are not looked up again: every `forward()` and ESI fragment is the same visitor.

By default nothing is blocked. Every request gets an answer and your own code decides what it means: a currency to show, a sign-up to review, a page to keep from some countries.

## Blocking

Set a `block_condition` and a matching request is answered with `403` and never reaches your code.

```yaml
# config/packages/internetdata.yaml
internetdata:
    api_key: "%env(default::INTERNETDATA_API_KEY)%"
    block_condition:
        location:
            country: [CU, IR, KP]
```

A condition is written in the shape of a `Result`, and only the members you name are considered, so it can refuse on anything in the answer. The country works on every plan, and so does the first of these:

```yaml
block_condition: { isAnycast: true }                                       # anycast space
block_condition: { isBot: true }                                           # crawlers, monitors and scanners
block_condition: { place: { category: airport } }                          # an airport's network, on a paid plan that includes it
block_condition: { isPlace: true }                                         # any place's network, on a paid plan
block_condition: [{ isSatellite: true }, { isCarrier: true }]              # satellite and mobile carrier space
block_condition: [{ isVpn: true }, { isTor: true }]                        # anonymity: a list is OR
block_condition: { isVpn: true, vpn: { provider: nordvpn } }               # one provider
block_condition: { isDcproxy: true, dcproxy: { hits: { gte: 5 } } }        # a numeric threshold
```

A rule on residential proxies or on hosting also refuses people on iCloud Private Relay, Apple's service for iPhone and Mac users, whose addresses are often seen as both. If you write one, let those visitors through first, as a controller can:

```php
#[Route("/signup", methods: ["POST"])]
public function signup(Request $request): Response
{
    $result = InternetDataListener::lookup($request)?->result;
    if (!$result?->isRelay && ($result?->isResproxy || $result?->isHosting)) {
        return new Response("Please sign up from your own connection.", 403);
    }
    // ...
}
```

Values are matched by equality, strings without regard to case. A LIST means any-of. A map of `gte`/`gt`/`lte`/`lt` compares numbers, and every bound you give must hold, so two of them are a range. A member the answer holds as a list, such as `web`'s rows or `pubproxy.protocols`, matches when any one element does, and a nested condition must hold within that one element. Members set to `false` or `null` are ignored, so a condition states the signals you act on; one that constrains nothing would match every request, and is refused when the container is built, at `cache:clear`, rather than silently blocking all your traffic.

## Let a verified crawler through

Set `allow_bots` and the bundle sends each request's own `User-Agent` with its lookup when it names a crawler, so the answer says whose bot it names and whether this address bears that out. A request whose verdict is `verified`, a crawler its operator vouches for here, is never refused, whatever `block_condition` matches; its answer is still attached:

```yaml
# config/packages/internetdata.yaml
internetdata:
    api_key: "%env(default::INTERNETDATA_API_KEY)%"
    allow_bots: true
    block_condition: { isDcproxy: true }
```

With it on, a condition can also refuse a forged crawler: `{ userAgent: { verdict: spoofed } }`. Any other agent, or none, is not sent, since its verdict could only be `not_bot`. One address is looked up with at most four crawler agents an hour, remembered in the framework's cache pool (`cache_pool`) so the bound holds under PHP-FPM too (with it set to `false`, only within one process): past those its lookup sends none, and a request passes as a crawler only where the answer's `bot.verified` is true. Only an answer on a paid plan that includes it carries the verdict, and `bot` is a paid member too, so a key on a plan without it gets no bot pass and nothing is let through by it; the bundle warns, at most once an hour, when an agent was sent and the answer had no verdict. Off by default, since on, answers are cached per address and user agent rather than per address.

`$lookup->agentWithheld` is `true` where a crawler's agent was not sent: past those four, or because its name came after the 1,024 bytes an agent is cut to. No verdict comes back for such a request, so a condition on the verdict cannot match it. To refuse there a request from an address that is no verified bot's (`bot` is a paid member too, and on a plan without it this lets every request through), add this listener, which runs right after the bundle's:

```php
namespace App\EventListener;

use InternetData\Symfony\InternetDataListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

// The bundle's listener runs at priority 33, so 32 comes just after it.
#[AsEventListener(event: KernelEvents::REQUEST, priority: 32)]
final class RefuseUnverifiedCrawlers
{
    public function __invoke(RequestEvent $event): void
    {
        $lookup = InternetDataListener::lookup($event->getRequest());
        $bot = $lookup?->result?->bot;
        if ($lookup?->agentWithheld && $bot !== null && $bot->verified !== true) {
            $event->setResponse(new JsonResponse(['error' => 'access denied'], 403));
        }
    }
}
```

## Where the client address comes from

This is the setting that decides whether any of the above works, and it is the one thing only you can get right.

By default the listener uses `$request->getClientIp()`, which honours Symfony's trusted-proxy configuration. That is the right fix behind a load balancer: set `framework.trusted_proxies` to the proxies actually in front of you and Symfony walks the chain for you. Without it, and behind one, every visitor looks like the load balancer, and that is the address that gets looked up: every visitor gets its country and network, and if it is a hosting address, a hosting rule blocks everyone. A load balancer in your own network usually has a private address, which the listener answers locally without a lookup, as an address with no country, and logs a warning.

For an edge that writes the address into its own header, name the header:

```yaml
# config/packages/internetdata.yaml
internetdata:
    client_ip_header: CF-Connecting-IP
```

That header is read from every connection, whatever your proxy settings, so name it only when your edge is the one way in: let only its published address ranges reach the app, or have your own proxy drop the header from every other connection. Otherwise a visitor who reaches the app directly picks the address that gets looked up.

A callable cannot live in YAML, so a header NAME is the config key. Anything more exotic, a chain depth or your own logic, means replacing the `internetdata.listener` service, which is Symfony's own answer rather than a config key we would have to keep inventing.

If you replace the listener service, `\InternetData\Symfony\Selectors::xff()` reads the leftmost address in `X-Forwarded-For`. A visitor can supply it unless your proxy overwrites the header. With one proxy, use `Selectors::xff(1)` to read the address your proxy saw.

Set `depth` to the number of entries your trusted proxies add. To check, send a request through all your proxies without supplying `X-Forwarded-For` yourself. Count the addresses in the header your app receives. A positive `depth` counts from the right.

If the header is missing or shorter than `depth`, the listener looks up `REMOTE_ADDR` and warns once. Set `depth` too high and your app may look up its own proxy for every visitor. A rule that blocks hosting networks could then block everyone. If the header has enough entries, an excessive `depth` can select an address the visitor supplied without any warning.

If the address resolves to a private one, the middleware says so, at most once an hour across requests through the cache pool (`cache_pool`; once per request with it set to `false`, which under PHP-FPM is every request). That is expected locally and is the signal to fix your configuration anywhere else.

## When a lookup fails

The request is let through, and the reason is on the answer's `error`. Our outage should not become yours, so a network failure, a rate limit or a rejected key all fail open. Set `fail_closed` to block instead. Private addresses are answered locally and never fail, so this will not lock you out in development.

Each is logged to PHP's error log, at most once a minute across requests through the cache pool (`cache_pool`). A key the API refuses, `unauthorized` or `forbidden`, is an error, since requests are not being checked until it is replaced. A network failure, a server error or a rate limit is a warning. A `bad_request` is not logged, since a visitor can cause one. With no `api_key`, lookups run on the small quota your server's own address has, with the basic fields alone, and the bundle warns of it when the listener is built.

When your organization runs out of lookups, the API returns `429` without `Retry-After`. The same happens when your server runs out of keyless lookups. The request goes through with no result and a `quota_exceeded` error unless you set `fail_closed` to refuse it.

The listener writes `quota_exceeded` to PHP's error log. The cache pool (`cache.app` by default) limits the message to once a minute across requests. If you set `cache_pool` to `false`, the limit applies to each listener instance. Under PHP-FPM that means once per request.

## Cost and latency

Answers are cached for an hour in your app's `cache.app` pool, keyed by a hash of your API key and the visitor's address, so a returning visitor costs nothing even under PHP-FPM, where the application is built afresh for every request. Private addresses never leave the process. A lookup is one request to our API, bounded at 2.5 seconds by default and not retried: on a request path, failing open quickly beats holding a visitor while we try again.

Name another pool with `cache_pool`, or set it to `false` to keep answers in the client alone, which under PHP-FPM lasts one request:

```yaml
internetdata:
    cache_pool: cache.internetdata
```

Skip the paths that never need an answer, such as a health check or static assets. Each is a regular expression matched against the path, the way `access_control`'s `path` is, and a skipped request carries no lookup:

```yaml
internetdata:
    skip_paths: ["^/healthz", "^/assets/"]
```

Beyond a few million distinct visitors a day, stop calling the API per request: look addresses up locally in [our databases](https://internetdata.io/databases?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony) instead.

## Absent is not false

The free plan's answer leaves out `company` and `abuse`, `isVpn`, `isHosting`, `isCdn`, the five proxy flags, `isBot`, `isCarrier`, `isSatellite`, the service flags and `isPlace`, the detail behind them (`place` too), and the paid members inside `location` and `asn`, such as `location->city` and `asn->type`. A property your plan does not include is `null`, which means "not in your plan" rather than "checked, and no". That holds for the eight flags `isBot`, `isCarrier`, `isSatellite`, `isSsh`, `isSmtp`, `isWeb`, `isDnsResolver` and `isBittorrent`, for `asn->type`, and for `company` and `abuse` too: each reads `null` when the answer leaves it out, never `false`, `''` or an empty object, and a condition naming one is warned about.

```php
$lookup->result->isVpn ?? false   // when you only want the flag
$lookup->result->company?->name   // null on the free plan, never ''
```

A `block_condition` naming a member your plan does not serve, such as `location.city` or `asn.type` on the free plan, can never match, and neither can a misspelled limit such as `gtee` for `gte`, so the middleware warns, at most once an hour across requests through the cache pool (`cache_pool`; once per request with it set to `false`), instead of failing silently. A term inside `company` or `abuse` is reported by that object's name, `company`. Set `on_missing_field` to `throw` to make it an error.

## Upgrading from 2.x

Use PHP 8.3 or newer. This release requires [InternetData for PHP 4.0](https://github.com/internetdata/sdk-php#upgrading-from-3x). If you read options directly, change `$options->apiKey` to `$options->apiKey()` and `$options->baseUrl` to `$options->baseUrl()`. The SDK also uses methods for sign-in codes and tokens. This keeps those values out of framework dumps. Your own configuration and anything you log yourself can still show them.

The SDK returns `DateTimeImmutable` for dates such as `firstSeen` and `lastSeen` on service details, AS prefixes and DNS records. To get the date as text, use `$detail->firstSeen?->format('Y-m-d')`. If you create an `Asn` yourself, pass `country` and `rpkiStatus` before the optional `type`.

On a visitor lookup, replace `$result->hostedDomains` with `$result->reverseIp`. Handle a spent quota through `quota_exceeded`. The SDK no longer uses `capReached` or `CapReachedException`.

## Other Libraries

There are official InternetData client libraries available for many languages including PHP, Python, Go, Java, and Ruby. See our GitHub at https://github.com/internetdata for more.

## About InternetData

Geolocation, anonymity, ownership, network, service and domain data for any IP address, AS or domain, by API or as databases you download.

[<picture><source media="(prefers-color-scheme: dark)" srcset="https://s3.internetdata.io/internetdata-public/brand/logo-dark.svg"><img src="https://s3.internetdata.io/internetdata-public/brand/logo.svg" alt="InternetData" height="40"/></picture>](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-symfony)

## License

This project is licensed under the [MIT License](LICENSE).
