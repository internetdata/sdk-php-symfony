# Changelog

What each release changed for you, newest first. Each line is a commit's summary, linked to its full description and diff.

## 3.0.0 - 2027-01-01

### Breaking changes

- Require PHP 8.3 and InternetData 4.0 to hide keys in Symfony dumps ([`78a735b`](https://github.com/internetdata/sdk-php-symfony/commit/78a735b12cd97616c741cdbe4be6e5c5fd5816e1))

Read `$options->apiKey()` and `$options->baseUrl()` with parentheses. The [PHP migration guide](https://github.com/internetdata/sdk-php#upgrading-from-3x) covers sign-in methods, date types and required AS fields. Use `reverseIp` for the domains on a visitor's address. Handle `quota_exceeded` for a spent quota. The SDK no longer raises `CapReachedException`.

- Use the connection address when X-Forwarded-For is too short ([`bbba490`](https://github.com/internetdata/sdk-php-symfony/commit/bbba49033d82eaf9b2be9ca8325288d59368716d))

Before, the selector used the leftmost address when the header was too short. A visitor can supply that address. Now, when `X-Forwarded-For` is missing or has fewer entries than a positive `depth`, the middleware looks up the connection address and warns once.

Set `depth` to the number of entries your trusted proxies add. To check, send a request through all your proxies without supplying the header yourself. Count the entries your app receives. If `depth` is too high and the header is long enough, your app can select an address the visitor supplied without any warning. A shorter header can make every visitor look like your proxy, so a rule that blocks hosting networks could block everyone.

## 2.0.19 - 2027-01-01

### Fixes

- Require internetdata 3.10.3 to reject ambiguous base URLs ([`5e50f27`](https://github.com/internetdata/sdk-php-symfony/commit/5e50f2789d64eed514b9dcc874d36425380c3a8c))
- Use the defaults for a null timeout or retry count in Symfony ([`45990a4`](https://github.com/internetdata/sdk-php-symfony/commit/45990a4d7174265447420bbebed058d0f7846eaf))
- Keep a block condition loaded from the environment in a list ([`92f0472`](https://github.com/internetdata/sdk-php-symfony/commit/92f04723dd8a2ad7c08d9cbab8a89ed90029a238))

## 2.0.18 - 2026-12-30

### Fixes

- Require internetdata 3.10.2: any @ past a base URL's host refused, no key in JSON ([`ee4dad7`](https://github.com/internetdata/sdk-php-symfony/commit/ee4dad7200265025fb76b4d146cf6e9617cd3eea))

## 2.0.17 - 2026-12-29

### Fixes

- Require internetdata 3.10.1: addresses with a port read, login slips refused ([`1b73923`](https://github.com/internetdata/sdk-php-symfony/commit/1b73923877ee208c3004d2a312454a7256d1d6a8))

## 2.0.16 - 2026-12-28

### Features

- Require internetdata 3.10.0: a proxy's match, and more unusable base URLs refused ([`916e28d`](https://github.com/internetdata/sdk-php-symfony/commit/916e28d6fc1393380c85a88f4890720efa637dff))

## 2.0.15 - 2026-12-27

### Fixes

- Require internetdata 3.9.1: a base URL that cannot be used is refused ([`d1d3d59`](https://github.com/internetdata/sdk-php-symfony/commit/d1d3d59e066b179f917042b314929642b0116f4a))

## 2.0.14 - 2026-12-26

### Features

- Require internetdata 3.9.0: a base URL that answers 404 is logged, and secrets stay out of errors ([`d3fba58`](https://github.com/internetdata/sdk-php-symfony/commit/d3fba58936ad6142254d175ba713bee44f95f546))

### Fixes

- Keep a setting read from the environment: timeout, retries, fail_closed and allow_bots ([`d994f7d`](https://github.com/internetdata/sdk-php-symfony/commit/d994f7df46dd016ed07350853e153a9b09a38be1))
- Refuse a negative timeout or retries when the container is built ([`8278faa`](https://github.com/internetdata/sdk-php-symfony/commit/8278faa4af47719ef2fc39fa2b95cb389ca62ae0))

## 2.0.13 - 2026-12-24

### Features

- Require internetdata 3.8.0: a lookup says when a crawler's agent was withheld ([`ab19340`](https://github.com/internetdata/sdk-php-symfony/commit/ab19340157f8e24e4298e1468d425d031f77a414))

### Fixes

- Refuse an onBlocked that cannot be called when the listener is built ([`fbc7157`](https://github.com/internetdata/sdk-php-symfony/commit/fbc7157bf92eda329b3d6469bd68f0747a465e25))

## 2.0.12 - 2026-12-24

### Fixes

- Require internetdata/internetdata 3.7.1: the device poll sends no extra request at its deadline, and a signal no longer cuts its wait short ([`e4ee0f2`](https://github.com/internetdata/sdk-php-symfony/commit/e4ee0f249d4d2b32317cefa45bbc75b42838f41d))

## 2.0.11 - 2026-12-24

### Features

- Require internetdata 3.7.0: a refused key and a failed lookup are logged, and a long User-Agent no longer gets past a block ([`43099b0`](https://github.com/internetdata/sdk-php-symfony/commit/43099b094414a52e1520c4c552b75ce1af5a1926))

### Fixes

- Refuse at cache:clear a block_condition that constrains nothing ([`9c5b118`](https://github.com/internetdata/sdk-php-symfony/commit/9c5b1182b78e83fcbdba81dbf9e97fd4b3caa402))

## 2.0.10 - 2026-12-23

### Fixes

- Require internetdata 3.6.3: the middleware warns once of a non-public client address, whatever the address ([`0541909`](https://github.com/internetdata/sdk-php-symfony/commit/05419096eb14df4ee1e2a603d5e3c35e12173d45))
- README: an address using no key has its own quota too ([`92e30bf`](https://github.com/internetdata/sdk-php-symfony/commit/92e30bf8814eab53efc22f576c631f2ea691cb24))

## 2.0.9 - 2026-12-21

### Fixes

- Require internetdata 3.6.2: a NaN bound is refused when built, and 12 more named crawlers ([`b082645`](https://github.com/internetdata/sdk-php-symfony/commit/b082645079684c72b0a2ef9c502b42649a6e7800))

## 2.0.8 - 2026-12-19

### Fixes

- Require internetdata 3.6.1: guzzle and psr7 past their security fixes, and 13 more named crawlers ([`bfdda49`](https://github.com/internetdata/sdk-php-symfony/commit/bfdda49dd514704707efd14a9e3c2936776b3401))

## 2.0.7 - 2026-12-16

### Features

- Require internetdata 3.6.0: IP Place's isPlace and place, and 9 more named crawlers ([`307cd3d`](https://github.com/internetdata/sdk-php-symfony/commit/307cd3d98e55abc88b7f825d4d51da5c1c96f92a))

## 2.0.6 - 2026-12-11

### Features

- Require internetdata 3.5.0: ip_ranges.domains and a range's domain, and 9 more named crawlers ([`f311619`](https://github.com/internetdata/sdk-php-symfony/commit/f311619f121310db08f65f619f75ac95624b8e6d))

## 2.0.5 - 2026-12-08

### Fixes

- Require internetdata 3.4.1: allowBots sends the User-Agent of 36 more named crawlers ([`3d7dceb`](https://github.com/internetdata/sdk-php-symfony/commit/3d7dcebea565fc012f075f71a3df04dde64fd21e))
- Warnings are given once an hour across requests: README, config and a test ([`2bcaee5`](https://github.com/internetdata/sdk-php-symfony/commit/2bcaee54ac95a9cb57584cd6f0af0cc003cc5400))

## 2.0.4 - 2026-12-07

### Features

- Require internetdata 3.4.0: a spent quota's 429 is logged once a minute ([`26e9c49`](https://github.com/internetdata/sdk-php-symfony/commit/26e9c49f2c36328f47e33b9934511ea94c2dff55))

## 2.0.3 - 2026-12-05

### Features

- Require internetdata 3.3.0: isIspproxy and ispproxy ([`721beef`](https://github.com/internetdata/sdk-php-symfony/commit/721beef75c46ac5f129fd8889c5ce8470b75d5bd))

### Fixes

- Read every X-Forwarded-For line as one list ([`af7795f`](https://github.com/internetdata/sdk-php-symfony/commit/af7795f94eef16bdca8debd7e73aa751bcd851d0))
- Docs: a free key answers the basics on its quota ([`da5dc98`](https://github.com/internetdata/sdk-php-symfony/commit/da5dc98d0c8bb6441c1859bf20e9db90ffe52d8e))

## 2.0.2 - 2026-12-03

### Features

- Require internetdata 3.2.0: reverse_ip, reverse_asn, reverse_ns, reverse_mx and a domain's company ([`2e56d60`](https://github.com/internetdata/sdk-php-symfony/commit/2e56d60e799c58b84e4b7c258b746f9362311b6f))

## 2.0.1 - 2026-11-30

### Features

- Require internetdata/internetdata 3.1.0: a vocabulary value the API adds reads as served ([`c5eca79`](https://github.com/internetdata/sdk-php-symfony/commit/c5eca79400ed459ffe7e1f57c9c37b96b4e863d5))

## 2.0.0 - 2026-11-29

### Breaking changes

- Require internetdata/internetdata 3.0.0: a capped lookup fails open and is logged, an absent member reads null ([`f9d2153`](https://github.com/internetdata/sdk-php-symfony/commit/f9d2153dc62edfec9d0676fd46c6eaf049355ce4))

## 1.1.4 - 2026-11-29

### Features

- Require internetdata/internetdata 2.21.0: an answer without the company and abuse contact reads ([`962be62`](https://github.com/internetdata/sdk-php-symfony/commit/962be62f8ff8cff26eda5b895adf84f0afcf260d))

### Fixes

- README: what a lookup without a key answers ([`df67190`](https://github.com/internetdata/sdk-php-symfony/commit/df67190653ef80d5430774de8147f83ee9bc19cc))

## 1.1.3 - 2026-11-28

### Features

- Require internetdata/internetdata 2.20.0: allowBots sends only a crawler's User-Agent, at most four an address ([`16d55a8`](https://github.com/internetdata/sdk-php-symfony/commit/16d55a8e25e842f3d75108b4eb8e225699041cea))

## 1.1.2 - 2026-11-27

### Features

- Require internetdata/internetdata 2.19.0: a keyless answer reads without the AS's type ([`f2ca9ee`](https://github.com/internetdata/sdk-php-symfony/commit/f2ca9eeee4dcf1a1785f3b2bb2804ad10b8b7b68))

## 1.1.1 - 2026-11-26

### Features

- Require internetdata/internetdata 2.18.0: a keyless answer reads without the bot, carrier, satellite and service flags ([`1298a1b`](https://github.com/internetdata/sdk-php-symfony/commit/1298a1b4f8f77e44c0cf8d87659c46ba2fd59990))

## 1.1.0 - 2026-11-25

### Features

- Add allow_bots on internetdata/internetdata 2.17.0: let a verified crawler through ([`a777096`](https://github.com/internetdata/sdk-php-symfony/commit/a777096012d9e0ee23d99f13618f1e10b707641e))

## 1.0.7 - 2026-11-24

### Features

- Require internetdata/internetdata 2.16.0: a condition matches a list member's elements ([`d2743a7`](https://github.com/internetdata/sdk-php-symfony/commit/d2743a72af2706d9739fbdca6e0a7d8ed71daee1))

## 1.0.6 - 2026-11-23

### Fixes

- Require internetdata/internetdata 2.15.1, on spec 2026.11.22 ([`43efbd4`](https://github.com/internetdata/sdk-php-symfony/commit/43efbd4cd9660f5eb78855a237b6319463983909))

## 1.0.5 - 2026-11-22

### Fixes

- Require internetdata/internetdata 2.15.0, which reads is_bot and the bot row ([`97e8258`](https://github.com/internetdata/sdk-php-symfony/commit/97e8258d869dc0513dbd8c761ba5ff7d33231547))
- README: a condition on isBot, which works on every plan ([`453cc44`](https://github.com/internetdata/sdk-php-symfony/commit/453cc44076b94a37c4ed5ff1ba152d9101e3c146))

## 1.0.4 - 2026-11-20

### Fixes

- Require internetdata 2.14.0: a paid domain answer's hosting, home page and linking domains ([`186cba7`](https://github.com/internetdata/sdk-php-symfony/commit/186cba75d1638cd08bbf76922673424e762f30dd))

## 1.0.3 - 2026-11-20

### Fixes

- Require internetdata 2.13.3: the spec re-pinned to 2026.11.20 ([`3555700`](https://github.com/internetdata/sdk-php-symfony/commit/355570071402bd0f363dc0aa03a1a917c4560642))

## 1.0.2 - 2026-11-19

### Fixes

- Require internetdata 2.13.2: a reduced answer is cached a minute at most ([`987f5d4`](https://github.com/internetdata/sdk-php-symfony/commit/987f5d482ed6728203fc5a63243075e2a80b2ff4))

## 1.0.1 - 2026-11-19

### Fixes

- Require internetdata 2.13.1: cap_reached on a paid answer past its overage cap ([`948c22b`](https://github.com/internetdata/sdk-php-symfony/commit/948c22b3718d069f1734fdfd6d1000f8c0b05dd0))

## 1.0.0 - 2026-11-14

### Features

- Attach the visitor's InternetData record to every request, read with `InternetDataListener::lookup($request)`: the location, the network and the company behind the address, and the anonymity and hosting flags your plan serves ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
- Refuse a request with a `block_condition` in `config/packages/internetdata.yaml`, written in the shape of a result, by country, network type, anonymity or any other member, with 403 before the router runs ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
- Choose where the client address comes from: `getClientIp()` by default, which honours `framework.trusted_proxies`, or `client_ip_header` for a header your edge writes ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
- Keep answers in `cache.app` for an hour, so a returning visitor costs nothing under PHP-FPM; `cache_pool` names another pool or turns it off ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
- Leave a path unlooked-up with `skip_paths`, each a regular expression matched against the path ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
- Fail open on any lookup failure unless `fail_closed` is set, with a 2.5 s bound and no retry by default ([`da73ad6`](https://github.com/internetdata/sdk-php-symfony/commit/da73ad6bc594c41066a57dce80747f012e94ac03))
