<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Environment;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\NodeMemoryCeilings;
use Hilos\Environment\NodeMemoryCeilingsStartupGuard;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Startup guard and catalog rules for per-node memory ceilings. */
final class NodeMemoryCeilingsStartupGuardTest extends TestCase
{
    private const array CLEARED_ENV_KEYS = [
        EnvConstants::CLUSTER_ENABLED,
        EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES,
        EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
        EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT,
        EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES,
        EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES,
        EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES,
    ];

    private ?EnvAccessor $previousEnv = null;

    /** @return iterable<string, array{EnvConstants, int}> Cataloged ceiling keys and their default values */
    public static function catalogDefaults(): iterable
    {
        yield 'websocket write buffer' => [EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES, 8388608];
        yield 'socket json frame' => [EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES, 1073741824];
        yield 'agent signal hold per agent' => [EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT, 1000];
        yield 'cluster link write buffer' => [EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES, 8388608];
        yield 'cluster session resend window' => [EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES, 67108864];
        yield 'cluster session after-hold' => [EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES, 67108864];
    }

    /** @return iterable<string, array{bool, array<string, string>, string}> Single-ratio violations and exact refusal lines */
    public static function violatedRatios(): iterable
    {
        yield 'single-node json frame below one agent signal' => [
            false,
            [EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => '4194303'],
            "Environment variable 'SOCKET_JSON_FRAME_MAX_BYTES' >= 4194304 must hold; got 4194303",
        ];
        yield 'cluster peer write buffer below one agent signal' => [
            true,
            [EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name => '4194303'],
            "Environment variable 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES' >= 4194304 must hold; got 4194303",
        ];
        yield 'cluster resend window below sixteen agent signals' => [
            true,
            [EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => '67108863'],
            "Environment variable 'CLUSTER_SESSION_RESEND_WINDOW_BYTES' >= 67108864 must hold; got 67108863",
        ];
        yield 'cluster json frame one byte below resend window plus peer write buffer' => [
            true,
            [EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => '75497471'],
            "Environment variables 'SOCKET_JSON_FRAME_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES'"
            . " + 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES' must hold; got 75497471, 67108864 and 8388608",
        ];
        yield 'cluster json frame at 32 MiB below default sum' => [
            true,
            [EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => '33554432'],
            "Environment variables 'SOCKET_JSON_FRAME_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES'"
            . " + 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES' must hold; got 33554432, 67108864 and 8388608",
        ];
        yield 'cluster after-hold below default resend window' => [
            true,
            [EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name => '67108863'],
            "Environment variables 'CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES'"
            . ' must hold; got 67108863 and 67108864',
        ];
        yield 'cluster default after-hold below raised resend window' => [
            true,
            [EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => '134217728'],
            "Environment variables 'CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES'"
            . ' must hold; got 67108864 and 134217728',
        ];
    }

    /** @return iterable<string, array{bool, EnvConstants, string}> Mode, key and invalid catalog value */
    public static function invalidCatalogValues(): iterable
    {
        $singleNodeKeys = [
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
            EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES,
            EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT,
        ];
        foreach ($singleNodeKeys as $key) {
            yield "single-node {$key->name} zero" => [false, $key, '0'];
            yield "single-node {$key->name} negative" => [false, $key, '-1'];
            yield "single-node {$key->name} non-integer" => [false, $key, 'abc'];
            yield "single-node {$key->name} decimal" => [false, $key, '1.5'];
        }

        $clusterKeys = [
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
            EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES,
            EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT,
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES,
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES,
            EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES,
        ];
        foreach ($clusterKeys as $key) {
            yield "cluster {$key->name} zero" => [true, $key, '0'];
            yield "cluster {$key->name} non-integer" => [true, $key, 'abc'];
        }
    }

    #[DataProvider('catalogDefaults')]
    public function testCatalogEntriesDeclarePerNodePositiveIntegerDefaults(EnvConstants $key, int $expectedDefault): void
    {
        $entry = EnvCatalogStub::getCatalog()[$key->name];

        $this->assertSame(EnvCatalogConstants::TYPE_INTEGER, $entry[EnvCatalogConstants::CATALOG_ENTRY_TYPE]);
        $this->assertSame($expectedDefault, $entry[EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
        $this->assertTrue($entry[EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING]);
        $this->assertFalse($entry[EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING]);
        $this->assertTrue($entry[EnvCatalogConstants::CATALOG_ENTRY_PER_NODE]);
        $this->assertSame(1, $entry[EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE]);
        $this->assertArrayNotHasKey(EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE, $entry);
        $this->assertArrayNotHasKey(EnvCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE, $entry);
    }

    public function testDefaultsPassOnSingleNode(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=false');

        $ceilings = NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(1073741824, $ceilings->jsonFrameMaxBytes);
        $this->assertSame(8388608, $ceilings->webSocketWriteBufferMaxBytes);
        $this->assertSame(1000, $ceilings->agentSignalHoldMaxPerAgent);
        $this->assertNull($ceilings->cluster);
    }

    public function testDefaultsPassInCluster(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');

        $clusterCeilings = NodeMemoryCeilingsStartupGuard::read(Hilos::$env)->requireCluster();

        $this->assertSame(8388608, $clusterCeilings->linkWriteBufferMaxBytes);
        $this->assertSame(67108864, $clusterCeilings->sessionResendWindowBytes);
        $this->assertSame(67108864, $clusterCeilings->sessionAfterHoldMaxBytes);
    }

    public function testEmptyValuesFallBackToDefaultsAndPass(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name . '=');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=');
        putenv(EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name . '=');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(1073741824, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
    }

    public function testExactThresholdsPassOnSingleNode(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=false');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=4194304');
        putenv(EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name . '=1');
        putenv(EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name . '=1');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(4194304, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
        $this->assertSame(1, Hilos::$env[EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES]->int());
        $this->assertSame(1, Hilos::$env[EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT]->int());
    }

    public function testExactThresholdsPassInCluster(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name . '=1');
        putenv(EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name . '=1');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=4194304');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=67108864');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=67108864');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=71303168');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(71303168, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
        $this->assertSame(67108864, Hilos::$env[EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES]->int());
    }

    public function testRaisedEqualResendWindowAndAfterHoldPassInCluster(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=134217728');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=134217728');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=142606336');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(134217728, Hilos::$env[EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES]->int());
        $this->assertSame(142606336, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
    }

    /**
     * @param bool $clusterEnabled Whether cluster mode is enabled
     * @param array<string, string> $overrides Env overrides for the scenario
     * @param string $expectedMessage Expected refusal message
     */
    #[DataProvider('violatedRatios')]
    public function testViolatedRatioRefusesStartupWithKeysAndValues(
        bool $clusterEnabled,
        array $overrides,
        string $expectedMessage,
    ): void {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . ($clusterEnabled ? 'true' : 'false'));
        foreach ($overrides as $name => $value) {
            putenv("{$name}={$value}");
        }

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage($expectedMessage);
        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
    }

    public function testSumRatioRefusesNearMaxIntWithoutOverflow(): void
    {
        $maxInt = (string)PHP_INT_MAX;
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=' . $maxInt);
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=' . $maxInt);
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=' . $maxInt);
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=4194304');

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(
            "Environment variables 'SOCKET_JSON_FRAME_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES' + 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES'"
            . " must hold; got {$maxInt}, {$maxInt} and 4194304",
        );
        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
    }

    public function testSumRatioPassesAtMaxIntBoundary(): void
    {
        $maxInt = PHP_INT_MAX;
        $resendWindow = $maxInt - 4194304;
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=' . $maxInt);
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=' . $resendWindow);
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=' . $resendWindow);
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=4194304');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame($maxInt, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
    }

    public function testTwoViolationsAreReportedInOneRefusal(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=1048576');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=33554432');

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(implode("\n", [
            "Environment variable 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES' >= 4194304 must hold; got 1048576",
            "Environment variables 'SOCKET_JSON_FRAME_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES' + 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES'"
            . ' must hold; got 33554432, 67108864 and 1048576',
        ]));
        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
    }

    public function testAllFiveViolationsAreReportedInOneRefusal(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=2097152');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=1048576');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=33554432');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=1048576');

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(implode("\n", [
            "Environment variable 'SOCKET_JSON_FRAME_MAX_BYTES' >= 4194304 must hold; got 2097152",
            "Environment variable 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES' >= 4194304 must hold; got 1048576",
            "Environment variable 'CLUSTER_SESSION_RESEND_WINDOW_BYTES' >= 67108864 must hold; got 33554432",
            "Environment variables 'SOCKET_JSON_FRAME_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES' + 'CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES'"
            . ' must hold; got 2097152, 33554432 and 1048576',
            "Environment variables 'CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES' >= 'CLUSTER_SESSION_RESEND_WINDOW_BYTES'"
            . ' must hold; got 1048576 and 33554432',
        ]));
        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
    }

    public function testSingleNodeStartsWithInconsistentClusterCeilings(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=false');
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=4194304');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=1');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=1');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=1');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(4194304, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
    }

    public function testSingleNodeStartsWithInvalidClusterCeilings(): void
    {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=false');
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=0');
        putenv(EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name . '=abc');
        putenv(EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name . '=-5');

        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);

        $this->assertSame(1073741824, Hilos::$env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int());
    }

    #[DataProvider('invalidCatalogValues')]
    public function testCatalogRejectsNonPositiveAndNonIntegerValues(
        bool $clusterEnabled,
        EnvConstants $key,
        string $value,
    ): void {
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . ($clusterEnabled ? 'true' : 'false'));
        putenv("{$key->name}={$value}");

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(
            "Environment variable '{$key->name}' value must be an integer greater than or equal to 1",
        );
        NodeMemoryCeilingsStartupGuard::read(Hilos::$env);
    }

    public function testStartupCeilingsSurviveBothReloadsAndClearingFileCaches(): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'hilos-memory-ceilings-');
        self::assertIsString($envFile);
        $key = EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT;

        try {
            file_put_contents($envFile, "{$key->name}=20\n");
            Hilos::$env->load($envFile);
            Hilos::$env->prepareNodeMemoryCeilings();
            $startup = Hilos::$env->nodeMemoryCeilings();
            self::assertSame(20, $startup->agentSignalHoldMaxPerAgent);

            file_put_contents($envFile, "{$key->name}=30\n");
            Hilos::$env->reload();
            self::assertSame(30, Hilos::$env[$key]->int());
            self::assertSame($startup, Hilos::$env->nodeMemoryCeilings());

            file_put_contents($envFile, "{$key->name}=40\n");
            $candidate = Hilos::$env->reloadChecking(
                static function (EnvAccessor $env, NodeMemoryCeilings $ceilings) use ($key): NodeMemoryCeilings {
                    self::assertSame(30, Hilos::$env[$key]->int());
                    self::assertSame(40, $env[$key]->int());
                    return $ceilings;
                },
            );
            self::assertSame(40, $candidate->agentSignalHoldMaxPerAgent);
            self::assertSame(40, Hilos::$env[$key]->int());
            self::assertSame($startup, Hilos::$env->nodeMemoryCeilings());

            Hilos::$env->clearCache();
            Hilos::$env->prepareNodeMemoryCeilings();
            self::assertSame($startup, Hilos::$env->nodeMemoryCeilings());
        } finally {
            unlink($envFile);
        }
    }

    public function testIndependentStartupUsesItsOwnEffectiveCeilings(): void
    {
        $key = EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT;
        putenv("{$key->name}=20");
        Hilos::$env->prepareNodeMemoryCeilings();

        putenv("{$key->name}=30");
        $other = new EnvAccessor();
        $other->prepareNodeMemoryCeilings();

        self::assertSame(20, Hilos::$env->nodeMemoryCeilings()->agentSignalHoldMaxPerAgent);
        self::assertSame(30, $other->nodeMemoryCeilings()->agentSignalHoldMaxPerAgent);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        foreach (self::CLEARED_ENV_KEYS as $key) {
            putenv($key->name);
        }
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }
}
