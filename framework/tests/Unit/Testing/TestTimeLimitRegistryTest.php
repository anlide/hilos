<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Testing;

use Hilos\Fs\FsPath;
use Hilos\Testing\TimeLimit\TestTimeLimitRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class TestTimeLimitRegistryTest extends TestCase
{
    /**
     * @return array<string, array{string, string}> Snapshot and expected diagnostic by mistake
     */
    public static function invalidSnapshots(): array
    {
        return [
            'broken JSON' => ['[', 'Cannot load PHPUnit time limit configuration'],
            'object instead of list' => ['{}', 'must be a JSON list'],
            'list instead of row' => ['[["p","t",75]]', 'requires project, test and seconds'],
            'extra field' => ['[{"project":"p","test":"t","seconds":75,"note":"slow"}]', 'requires project, test and seconds'],
            'empty project' => ['[{"project":"","test":"t","seconds":75}]', 'requires nonempty project and test strings'],
            'blank test' => ['[{"project":"p","test":" ","seconds":75}]', 'requires nonempty project and test strings'],
            'numeric test' => ['[{"project":"p","test":12,"seconds":75}]', 'requires nonempty project and test strings'],
            'quoted seconds' => ['[{"project":"p","test":"t","seconds":"75"}]', 'requires integer seconds'],
            'fractional number type' => ['[{"project":"p","test":"t","seconds":75.0}]', 'requires integer seconds'],
            'default stored as override' => ['[{"project":"p","test":"t","seconds":60}]', 'requires integer seconds'],
            'off step' => ['[{"project":"p","test":"t","seconds":76}]', 'requires integer seconds'],
            'above ceiling' => ['[{"project":"p","test":"t","seconds":315}]', 'requires integer seconds'],
            'duplicate pair' => ['[{"project":"p","test":"t","seconds":75},{"project":"p","test":"t","seconds":90}]', 'duplicates p t'],
            'projects out of order' => [
                '[{"project":"z","test":"a","seconds":75},{"project":"p","test":"t","seconds":90}]',
                'out of project and test order',
            ],
            'tests out of order' => [
                '[{"project":"p","test":"z","seconds":75},{"project":"p","test":"t","seconds":90}]',
                'out of project and test order',
            ],
        ];
    }

    /** Keeps dataset suffixes verbatim and scopes the same test ID by Composer package. */
    public function testSelectsLimitByPackageAndExactEventId(): void
    {
        $registry = $this->loadSnapshot(<<<'JSON'
            [
                {"project":"example/one","test":"Example\\SampleTest::testAnswer#0","seconds":75},
                {"project":"example/one","test":"Example\\SampleTest::testAnswer#named case ","seconds":90},
                {"project":"example/two","test":"Example\\SampleTest::testAnswer#0","seconds":300}
            ]
            JSON);

        self::assertSame(75, $registry->secondsFor('example/one', 'Example\SampleTest::testAnswer#0'));
        self::assertSame(90, $registry->secondsFor('example/one', 'Example\SampleTest::testAnswer#named case '));
        self::assertSame(300, $registry->secondsFor('example/two', 'Example\SampleTest::testAnswer#0'));
        self::assertSame(60, $registry->secondsFor('example/one', 'Example\SampleTest::testAnswer#named case'));
        self::assertSame(60, $registry->secondsFor('example/one', 'Example\SampleTest::testAnswer'));
        self::assertSame(60, $registry->secondsFor('example/three', 'Example\SampleTest::testAnswer#0'));
    }

    /** Uses the framework root manifest and each demo's own manifest. */
    public function testResolvesProjectFromConfigurationPath(): void
    {
        $root = dirname(__DIR__, 4);
        $framework = realpath($root . '/framework/tests/phpunit.xml');
        $demo = realpath($root . '/demo/ecommerce-shop/tests/phpunit.xml');
        self::assertIsString($framework);
        self::assertIsString($demo);

        self::assertSame('anlide/hilos', TestTimeLimitRegistry::projectForConfiguration($framework));
        self::assertSame('anlide/hilos-demo-ecommerce-shop', TestTimeLimitRegistry::projectForConfiguration($demo));
        self::assertSame(TestTimeLimitRegistry::forConfiguration($framework), TestTimeLimitRegistry::forConfiguration($demo));
    }

    /** Keeps explicit extension runs without XML on the default. */
    public function testUsesEmptyRegistryWithoutConfiguration(): void
    {
        self::assertNull(TestTimeLimitRegistry::projectForConfiguration(null));
        $registry = TestTimeLimitRegistry::forConfiguration(null);
        self::assertSame([], $registry->limits());
        self::assertSame(60, $registry->secondsFor(null, 'Example\SampleTest::testAnswer#0'));
    }

    /**
     * @param string $json Supplied snapshot
     * @param string $message Expected diagnostic fragment
     */
    #[DataProvider('invalidSnapshots')]
    public function testRejectsInvalidSnapshot(string $json, string $message): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        $this->loadSnapshot($json);
    }

    /**
     * @param string $json Snapshot contents
     * @return TestTimeLimitRegistry Registry parsed from a temporary snapshot
     */
    private function loadSnapshot(string $json): TestTimeLimitRegistry
    {
        $path = FsPath::createTempFile('phpunit-time-limits-');
        try {
            FsPath::write($path, $json);
            return TestTimeLimitRegistry::fromFile($path);
        } finally {
            FsPath::delete($path);
        }
    }
}
