<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerApplication;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\NodeMemoryCeilings;
use Hilos\Hilos;
use LogicException;
use PHPUnit\Framework\TestCase;

final class WorkerMemoryCeilingsStartupTest extends TestCase
{
    public function testInvalidCeilingRefusesBeforeManagerConstructionAndCorrectedStartupSucceeds(): void
    {
        $previousEnv = Hilos::$env;
        $envFile = tempnam(sys_get_temp_dir(), 'hilos-worker-ceiling-');
        self::assertIsString($envFile);
        $key = EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT;

        try {
            file_put_contents($envFile, "{$key->name}=0\n");
            Hilos::$env = new EnvAccessor();
            Hilos::$env->load($envFile);

            try {
                WorkerApplication::createManager(WorkerMemoryCeilingsStartupProbe::class, 1, []);
                self::fail('A worker with a zero hold ceiling must be refused');
            } catch (EnvInvalidValueException $failure) {
                self::assertSame(
                    "Environment variable '{$key->name}' value must be an integer greater than or equal to 1",
                    $failure->getMessage(),
                );
                self::assertNull(Hilos::$env->nodeMemoryCeilings());
            }

            file_put_contents($envFile, "{$key->name}=20\n");
            Hilos::$env = new EnvAccessor();
            Hilos::$env->load($envFile);

            $manager = WorkerApplication::createManager(WorkerMemoryCeilingsStartupProbe::class, 1, []);
            self::assertInstanceOf(WorkerMemoryCeilingsStartupProbe::class, $manager);
            self::assertSame(20, $manager->ceilings->agentSignalHoldMaxPerAgent);
        } finally {
            Hilos::$env = $previousEnv;
            unlink($envFile);
        }
    }
}

/** Records the ceilings visible at manager construction without wiring worker services. */
final class WorkerMemoryCeilingsStartupProbe extends WorkerManager
{
    public readonly NodeMemoryCeilings $ceilings;

    /**
     * @param int $workerIndex Worker index supplied by bootstrap
     * @param list<string> $argv Worker launch arguments supplied by bootstrap
     */
    public function __construct(int $workerIndex, array $argv = [])
    {
        $this->ceilings = Hilos::$env->nodeMemoryCeilings()
            ?? throw new LogicException('Worker manager was constructed before the environment was checked');
    }

    /** @return SignalRouter Unused by this probe */
    protected function createSignalRouter(): SignalRouter
    {
        throw new LogicException('The construction probe does not wire a signal router');
    }

    /** @return AgentManager Unused by this probe */
    protected function createAgentManager(): AgentManager
    {
        throw new LogicException('The construction probe does not wire an agent manager');
    }
}
