<?php

declare(strict_types=1);

namespace InternetData\Symfony\Tests;

use InternetData\Symfony\InternetDataBundle;
use InternetData\Symfony\InternetDataListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** What the bundle's configuration refuses or warns of when the container is compiled and built. */
final class BundleConfigTest extends TestCase
{
    /** Compiled as `cache:clear` compiles it, `%env()%` placeholders and all. */
    private static function compiled(array $config): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $builder->registerExtension((new InternetDataBundle())->getContainerExtension());
        $builder->loadFromExtension('internetdata', $config + ['cache_pool' => false]);
        $builder->compile();
        return $builder;
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return [
            'a flag set to false' => [['isVpn' => false]],
            'an empty mapping' => [[]],
            'a member set to null' => [['location' => ['country' => null]]],
            'a limit that is no number' => [['asn' => ['asn' => ['gte' => 'x']]]],
            'a word' => ['isVpn'],
        ];
    }

    #[DataProvider('refused')]
    public function testAConditionTheMiddlewareWouldRefuseIsRefusedAtCompile(mixed $condition): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('internetdata.block_condition');

        self::compiled(['block_condition' => $condition]);
    }

    /** @return array<string, array{mixed}> */
    public static function accepted(): array
    {
        return [
            'none' => [null],
            'a flag' => [['isVpn' => true]],
            'a list' => [[['isVpn' => true], ['isTor' => true]]],
            'a limit from the environment' => [['asn' => ['asn' => ['gte' => '%env(int:MIN_ASN)%']]]],
            'a flag from the environment' => [['isVpn' => '%env(bool:BLOCK_VPN)%']],
            'a list from the environment' => [['location' => ['country' => '%env(csv:COUNTRIES)%']]],
            'the whole condition from the environment' => ['%env(json:BLOCK_CONDITION)%'],
        ];
    }

    #[DataProvider('accepted')]
    public function testAConditionThatCanMatchCompiles(mixed $condition): void
    {
        self::assertTrue(self::compiled(['block_condition' => $condition])->hasDefinition('internetdata.listener'));
    }

    public function testWithNoKeyBuildingTheListenerWarnsOnce(): void
    {
        $noKey = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        )['middleware']['noKey'];

        foreach ([...$noKey['keys'], 'k'] as $key) {
            $log = (string) tempnam(sys_get_temp_dir(), 'internetdata-symfony-log-');
            $previous = ini_set('error_log', $log);
            try {
                self::assertInstanceOf(
                    InternetDataListener::class,
                    self::compiled(['api_key' => $key])->get('internetdata.listener'),
                );
                $written = (string) file_get_contents($log);
            } finally {
                ini_set('error_log', $previous === false ? '' : $previous);
                @unlink($log);
            }
            self::assertSame($key === 'k' ? 0 : $noKey['warnings'], substr_count($written, $noKey['names']), var_export($key, true));
        }
    }
}
