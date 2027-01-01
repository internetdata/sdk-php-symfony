<?php

declare(strict_types=1);

namespace InternetData\Symfony;

use InternetData\Middleware\Condition;
use InternetData\Middleware\Core;
use InternetData\Middleware\Options;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Registers the listener from `config/packages/internetdata.yaml`.
 *
 * An AbstractBundle, so there is no separate Extension or Configuration class and the
 * whole wiring is this file.
 */
final class InternetDataBundle extends AbstractBundle
{
    protected string $extensionAlias = 'internetdata';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('api_key')->defaultNull()->end()
                ->scalarNode('base_url')->defaultNull()->end()
                // A negative one is refused here rather than on every request.
                ->floatNode('timeout')->min(0)->defaultValue(2.5)->treatNullLike(2.5)->end()
                ->integerNode('retries')->min(0)->defaultValue(0)->treatNullLike(0)->end()
                ->booleanNode('fail_closed')->defaultFalse()->end()
                ->enumNode('on_missing_field')
                    ->values(['warn', 'throw', 'ignore'])->defaultValue('warn')->end()
                ->variableNode('block_condition')->defaultNull()->end()
                // Send each request's own User-Agent with its lookup, and never
                // refuse one whose answer's userAgent verdict is `verified`.
                ->booleanNode('allow_bots')->defaultFalse()->end()
                // A callable cannot live in YAML, so the common case - an edge that
                // writes the address into its own header - is a header NAME instead.
                // Anything more exotic means replacing the internetdata.listener
                // service, which is the Symfony answer rather than a config key.
                ->scalarNode('client_ip_header')->defaultNull()->end()
                // Paths never looked up, such as a health check or static
                // assets: each a regular expression matched against the path,
                // as `access_control`'s `path` is. Refused here if one will not
                // compile, rather than skipping nothing on every request.
                // The cache pool answers are kept in between requests: under
                // PHP-FPM the client, and a cache of its own, lasts one request.
                // Unset, `cache.app` where FrameworkBundle defines it; false keeps
                // them in the client alone. It also holds the once-a-minute error
                // log and the once-an-hour warnings across requests, which false
                // holds per request.
                ->scalarNode('cache_pool')->defaultNull()->end()
                ->arrayNode('skip_paths')
                    ->scalarPrototype()
                        ->validate()
                            ->ifTrue(static fn (mixed $pattern): bool => !is_string($pattern)
                                || @preg_match('{' . $pattern . '}', '') === false)
                            ->thenInvalid('%s is not a regular expression')
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, $container, ContainerBuilder $builder): void
    {
        self::assertCondition($config['block_condition'] ?? null);

        // No value is cast here: one read from an environment variable is a placeholder
        // string until a request, which cast to 0 (no time limit) or to true.
        $options = new Definition(Options::class);
        $options->setArguments([
            null,
            $config['api_key'] ?? null,
            $config['base_url'] ?? null,
            $config['timeout'] ?? 2.5,
            $config['retries'] ?? 0,
            null,
            $config['block_condition'] ?? null,
            $config['fail_closed'] ?? false,
            $config['on_missing_field'] ?? 'warn',
            self::skip($config['skip_paths'] ?? []),
            null,
            self::store($config['cache_pool'] ?? null),
            $config['allow_bots'] ?? false,
        ]);

        $header = $config['client_ip_header'] ?? null;
        if ($header === null) {
            $selector = new Definition('Closure');
            $selector->setFactory([Selectors::class, 'default']);
        } else {
            $selector = new Definition('Closure');
            $selector->setFactory([Selectors::class, 'header']);
            $selector->setArguments([$header]);
        }

        $core = new Definition(Core::class);
        $core->setArguments([$options, $selector]);

        $listener = new Definition(InternetDataListener::class);
        $listener->setArguments([$core]);
        $listener->addTag('kernel.event_subscriber');
        $listener->setPublic(true);

        $builder->setDefinition('internetdata.listener', $listener);
    }

    /**
     * Refuses when the container is compiled, `cache:clear` included, a `block_condition` the middleware
     * would refuse on every request. A value read from an environment variable is not known until a
     * request. Validate the surrounding structure with a mapping for a whole rule or a number
     * for a term or limit. The core validates the resolved value when the listener is built.
     */
    private static function assertCondition(mixed $condition): void
    {
        if ($condition === null || self::isEnv($condition)) {
            return;
        }
        try {
            if (!is_array($condition)) {
                throw new \InvalidArgumentException('internetdata: block condition must be a mapping or a list');
            }
            if (array_is_list($condition)) {
                foreach ($condition as $index => $rule) {
                    if (self::isEnv($rule)) {
                        $condition[$index] = ['isVpn' => true];
                    }
                }
            }
            array_walk_recursive($condition, static function (mixed &$value): void {
                if (self::isEnv($value)) {
                    $value = 1;
                }
            });
            Condition::validate($condition);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigurationException(
                'Invalid configuration for path "internetdata.block_condition": ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /** Whether a value is the placeholder Symfony holds for `%env(...)%` while it compiles. */
    private static function isEnv(mixed $value): bool
    {
        return is_string($value) && preg_match('/^env_[0-9a-f]{16}_\w+_[0-9a-f]{32}$/i', $value) === 1;
    }

    private static function store(string|bool|null $pool): ?Definition
    {
        if ($pool === false || $pool === '') {
            return null;
        }
        // The default pool may be absent without FrameworkBundle; one named here may not.
        $reference = $pool === null || $pool === true
            ? new Reference('cache.app', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            : new Reference($pool);
        $store = new Definition(CacheInterface::class);
        $store->setFactory([Stores::class, 'psr16']);
        $store->setArguments([$reference]);
        return $store;
    }

    /** @param list<string> $paths */
    private static function skip(array $paths): ?Definition
    {
        if ($paths === []) {
            return null;
        }
        $skip = new Definition('Closure');
        $skip->setFactory([Skips::class, 'paths']);
        $skip->setArguments([array_values($paths)]);
        return $skip;
    }
}
