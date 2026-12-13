<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;

/** Routes through the inherited action declarations and the real session-state recipient. */
final class SessionActionWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture project with session actions and their recipient */
    protected function hilosClass(): string
    {
        return SessionActionWireProject::class;
    }
}

abstract class SessionActionWireProject extends Hilos
{
    public const array AGENTS = [
        UsersLibraryAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => UsersLibraryAgent::class],
        SessionsLibraryAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SessionsLibraryAgent::class],
        OnlineTestingAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => OnlineTestingAgent::class],
        IntegrationUserAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => IntegrationUserAgent::class, AgentRegistryKey::INDEXED => true],
    ];
}
