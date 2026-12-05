<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\DaemonSection\ClusterDaemonPictureMirror;
use Hilos\DaemonSection\DaemonPictureLease;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\Daemon\AbstractHilosDaemonAgentsPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonCronPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonEnvMismatchPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonHttpServerPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodeOverviewPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonPlacementPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonWebsocketsPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonWorkersPage;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;

/** Project-bound page agent holding the worker-local Daemon mirror and its interest lease. */
abstract class AbstractHilosDaemonAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_DAEMON;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION => DaemonClusterPicturePortionSignalData::class,
    ];

    private ?DaemonPictureLease $pictureLease = null;

    /** @throws InvalidArgumentException When a claim cannot be routed */
    public function onTick(): void
    {
        $this->pictureLease ??= new DaemonPictureLease(
            HilosSignalConstants::DAEMON_PICTURE_WATCH,
            'Daemon section: first full cluster picture has not arrived for its viewers',
        );
        $this->pictureLease->watchIfDue(
            microtime(true),
            ClusterDaemonPictureMirror::viewerKeys(),
            ClusterDaemonPictureMirror::removeViewer(...),
            ClusterDaemonPictureMirror::hasFullSnapshot(),
            $this->sendToAgent(...),
            $this->logAgentWarning(...),
        );
    }

    /** The mirror is worker static and must forget a stopped agent's old picture. */
    public function onStop(): void
    {
        ClusterDaemonPictureMirror::forgetPicture();
        AbstractHilosDaemonAgentsPage::onPictureForgotten();
        AbstractHilosDaemonCronPage::onPictureForgotten();
        AbstractHilosDaemonHttpServerPage::onPictureForgotten();
        AbstractHilosDaemonWorkersPage::onPictureForgotten();
        AbstractHilosDaemonNodeOverviewPage::onPictureForgotten();
        AbstractHilosDaemonWebsocketsPage::onPictureForgotten();
        AbstractHilosDaemonEnvMismatchPage::onPictureForgotten();
        AbstractHilosDaemonPage::onPictureForgotten();
        AbstractHilosDaemonPlacementPage::onPictureForgotten();
        $this->pictureLease = null;
    }

    /**
     * @param AgentSignalData $data Parsed frame
     * @param string $sender Full sender address, unused
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When the signal is not this agent's
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When a table-window signal cannot be named
     * @throws TableRowKeyMissingException When a windowed Daemon table row has no key
     * @throws HilosException When a Daemon table picture or its window cannot be served
     * @throws EnvException When cluster mode cannot be read for a node line
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION:
                $portion = $data->data;
                if (!$portion instanceof DaemonClusterPicturePortionSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DaemonClusterPicturePortionSignalData::class, $portion);
                }

                $before = ClusterDaemonPictureMirror::picture();
                ClusterDaemonPictureMirror::applyPortion($portion);
                AbstractHilosDaemonAgentsPage::onPictureChanged($before);
                AbstractHilosDaemonCronPage::onPictureChanged($before);
                AbstractHilosDaemonHttpServerPage::onPictureChanged($before);
                AbstractHilosDaemonWorkersPage::onPictureChanged($before);
                AbstractHilosDaemonNodeOverviewPage::onPictureChanged($before);
                AbstractHilosDaemonWebsocketsPage::onPictureChanged($before);
                AbstractHilosDaemonEnvMismatchPage::onPictureChanged($before);
                AbstractHilosDaemonPage::onPictureChanged($before);
                AbstractHilosDaemonPlacementPage::onPictureChanged($before);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /** Releases any page of this section when its connection closes. */
    public function onSignalConnectionClose(WebSocketCloseSignalDTO $data, string $source, string $name): void
    {
        ClusterDaemonPictureMirror::removeViewer($data->acceptKey);
    }
}
