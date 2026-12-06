<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use DateTimeImmutable;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentIndexRequiredException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;
use Hilos\Core\Daemon\ProcessMetricsReader;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Utils\Helpers\ArgumentHelper;
use Hilos\Utils\Logger;

/** Placed addressee of the cluster stand's probe ping. */
final class AddresseeProbeAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_ADDRESSEE;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_PROBE_PING => [
            AgentSignalConfigKey::INDEX_FIELD => ProbePingSignalData::index,
            AgentSignalConfigKey::DTO => ProbePingSignalData::class,
        ],
    ];

    private const float HOLD_MARGIN_SECONDS = 1.0;

    /**
     * @param string $agentIndex Index this addressee answers for
     * @throws AgentIndexRequiredException When the index is empty
     */
    public function __construct(string $agentIndex)
    {
        if ($agentIndex === '') {
            throw new AgentIndexRequiredException('AddresseeProbeAgent requires a non-empty agentIndex');
        }

        $this->agentIndex = $agentIndex;
    }

    /** The probe holds no state that needs cleanup when its worker stops. */
    public function onStop(): void
    {
    }

    /**
     * @param AgentSignalData $data Signal carrying the probe ping
     * @param string $sender Agent that sent the signal
     * @param string $name Received signal name
     * @throws InvalidAgentSignalPayloadException When the ping carries the wrong DTO
     * @throws AgentUnknownSignalException When the addressee receives a signal it does not handle
     * @throws InvalidWorkerIdException When the worker launch lacks its index
     * @throws AgentException When the hold cannot be declared or its worker cannot be identified
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_PROBE_PING:
                $ping = $data->data;
                if (!$ping instanceof ProbePingSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ProbePingSignalData::class, $ping);
                }

                $this->receivePing($ping);
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * @param ProbePingSignalData $ping Probe token and requested synthetic hold
     * @throws InvalidWorkerIdException When the worker launch lacks its index
     * @throws AgentException When the hold cannot be declared or its worker cannot be identified
     */
    private function receivePing(ProbePingSignalData $ping): void
    {
        if ($ping->holdMs === 0) {
            Logger::logAgentInfo($this->getId(), "Probe ping {$ping->token} taken");
            return;
        }

        // The stand holds the handler open for a link cut or worker loss. Busy covers
        // the entire shared worker, so its other agents wait until the hold returns.
        $this->longOperation(
            'Cluster probe ping hold',
            $ping->holdMs / TimeConstants::MS_PER_SECOND + self::HOLD_MARGIN_SECONDS,
            function () use ($ping): void {
                $pid = posix_getpid();
                $startTicks = (new ProcessMetricsReader())->readStartTimeTicks($pid);
                if ($startTicks === null) {
                    throw new AgentException('Cannot identify the worker holding the cluster probe ping');
                }

                $workerIndex = ArgumentHelper::getWorkerIndex($_SERVER['argv']);
                Logger::logAgentInfo($this->getId(), "Probe ping {$ping->token} worker #{$workerIndex} pid {$pid} startTicks {$startTicks}");
                Logger::logAgentInfo($this->getId(), "Probe ping {$ping->token} taken");
                usleep($ping->holdMs * TimeConstants::US_PER_MILLISECOND);
                $finishedAtUs = (new DateTimeImmutable())->format('Uu');
                Logger::logAgentInfo($this->getId(), "Probe ping {$ping->token} hold finished [epochUs={$finishedAtUs}]");
            },
        );
    }
}
