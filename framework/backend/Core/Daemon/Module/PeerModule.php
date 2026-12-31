<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon\Module;

use Hilos\Utils\Helpers\UtcMoment;
use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\NodePlacementModeUnreadableException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Tls\ClusterTlsConfig;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\DaemonContext;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseMarker;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Fs\ClusterDirectoryMarker;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\I18n\DefaultLanguage;
use Hilos\Utils\Logger;
use Random\RandomException;

/**
 * Cluster peer transport module: binds the peer port that forms the mesh, runs
 * consensus, and executes placement.
 *
 * Active only when this daemon opts into cluster mode, so a non-cluster single-node
 * daemon stays first-class and never binds the peer port.
 */
final class PeerModule implements DaemonModule
{
    /** @var Closure(): PeerMarkers Reads this node's markers once, before the peer port opens */
    private readonly Closure $localMarkers;

    /**
     * @param ?Closure(): PeerMarkers $localMarkers Reads this node's markers; the database marker, the marker of
     *     every cluster directory, the admin view mode variable, the project time zone and, with I18N, the default
     *     language variable when null - a unit test without a database hands its own
     * @param ?Closure(): LocalVoterSet $restoreVoterSet Boot preparation with substituted operations for tests
     */
    public function __construct(?Closure $localMarkers = null, private readonly ?Closure $restoreVoterSet = null)
    {
        $this->localMarkers = $localMarkers ?? self::localMarkers(...);
    }

    /**
     * @return bool True when cluster mode is enabled
     * @throws EnvException When the cluster-enabled flag value is invalid
     */
    public function isActive(): bool
    {
        return Hilos::$cluster?->isEnabled() ?? false;
    }

    /**
     * Builds the peer transport server from the CLUSTER_* env and registers it.
     *
     * The node's TLS files are checked first ({@see ClusterTlsConfig::fromEnv()}), then the node
     * reads the placement mode it was left with ({@see NodePlacementModeStore}). A cluster master
     * also prepares its local voter state ({@see LocalVoterSet::restore()}) before reading
     * the markers it names to its peers on every handshake - the database marker
     * ({@see DatabaseMarker}), the marker of every cluster directory of `$fs`
     * ({@see ClusterDirectoryMarker}), each written here by the first node to start, and the
     * admin view mode variable, the project time zone, plus the default language variable when the project declares
     * I18N.
     * The markers and restored placement mode are in memory before the peer listener opens.
     * The handshake compares the markers in memory. After an initial or resumed direct link
     * becomes the current writer, the master reconciles its voter set before completing link
     * registration. When reconciliation requires a new snapshot, the master durably publishes
     * its own voter file under the synchronous write exception in
     * docs/agents/antipatterns/heavy-work-in-master.md, *Exceptions*. A failed publication
     * closes consensus participation and requests node shutdown with an error.
     *
     * @param DaemonManager $daemon Daemon to register the peer server on
     * @param DaemonContext $context Resolved path context (unused; peer wiring is env-driven)
     * @throws HilosException When the daemon cannot register its server
     * @throws RandomException When a master cannot mint its file identity or upload ledger incarnation
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When enabled but node config or its TLS files are missing or invalid
     * @throws NodePlacementModeUnreadableException When a placement mode was left on disk and cannot be understood
     * @throws EnvException When a cluster env value, the daemon log path, the default language or the project time zone
     *     cannot be read
     * @throws EnvInvalidValueException When I18N is declared and the default language code is absent or unknown
     * @throws DatabaseException When the database marker cannot be read or written
     * @throws DirectoryCreateException When a cluster directory is absent and cannot be created
     * @throws FileReadException When a directory marker or local voter snapshot cannot be read or understood
     * @throws FileWriteException When a directory marker or the recovered voter snapshot cannot be written
     * @throws FileMoveException When the recovered voter snapshot cannot be replaced
     * @throws InvalidArgumentException When the markers read name a kind without the place it was read from
     */
    public function register(DaemonManager $daemon, DaemonContext $context): void
    {
        // Checked before the peer port opens: a node whose files cannot carry the channel does
        // not start, and says why.
        $identity = Hilos::$cluster->identity();
        $tls = ClusterTlsConfig::fromEnv($identity);
        self::restorePlacementMode();
        $voterSet = $identity->role === NodeRole::Master
            ? ($this->restoreVoterSet ?? LocalVoterSet::restore(...))()
            : null;

        $peerServer = new PeerServer(
            Hilos::$env[EnvConstants::CLUSTER_PEER_HOST]->string(),
            Hilos::$env[EnvConstants::CLUSTER_PEER_PORT]->int(),
            $identity,
            PeerAddress::parseList(Hilos::$env[EnvConstants::CLUSTER_SEEDS]->string()),
            $tls,
            ($this->localMarkers)(),
            Hilos::$cluster->connectionPolicy(),
            $daemon,
            localVoterSet: $voterSet,
            stopAfterVoterSetFailure: $daemon->requestVoterSetFailureStop(...),
            initialVoters: $voterSet === null ? [] : ClusterConsensusConfig::initialVoters(),
        );
        $daemon->registerServer($peerServer);
    }

    /**
     * Reads the placement mode this node was left with into the cluster context.
     *
     * A node whose mode was never changed has no file and keeps the default of the context, open at
     * revision 0. A node that comes up blocked says so in its log, because the block was set before
     * this start; an open one writes nothing.
     *
     * @throws EnvException When the daemon log path the mode is stored beside cannot be read
     * @throws NodePlacementModeUnreadableException When a mode was left on disk and cannot be understood
     */
    private static function restorePlacementMode(): void
    {
        $state = new NodePlacementModeStore()->load();
        if ($state === null) {
            return;
        }

        Hilos::$cluster->registerLocalPlacementMode($state);
        if ($state->mode === NodePlacementMode::Blocked) {
            Logger::warning("Placement mode: this node came up {$state->mode->value}, revision {$state->revision}");
        }
    }

    /**
     * Reads the database marker, then the marker of every cluster directory, writing each first where
     * there is none yet, then the admin view mode variable and project time zone, plus the default language with I18N,
     * and says so.
     *
     * The database comes first: a refusal names the first breach, so a node on another database is
     * named by its database and not by a directory. No `$fs` context, or no cluster directory in it,
     * leaves no directory marker. A project without I18N never reads the default language variable.
     *
     * @return PeerMarkers This node's markers
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When enabled but node config is missing or invalid
     * @throws EnvException When a cluster env value, the default language or the project time zone cannot be read
     * @throws EnvInvalidValueException When I18N is declared and the default language code is absent or unknown
     * @throws DatabaseException When the database marker cannot be read or written
     * @throws DirectoryCreateException When a cluster directory is absent and cannot be created
     * @throws FileReadException When a cluster directory's marker cannot be read, or is a file this build does not write
     * @throws FileWriteException When a cluster directory's marker is absent and cannot be written
     * @throws InvalidArgumentException When a kind comes without its place; every kind is built with both
     */
    private static function localMarkers(): PeerMarkers
    {
        $nodeId = Hilos::$cluster->identity()->nodeId;
        $database = DatabaseMarker::ensure($nodeId);
        $place = DatabaseMarker::place();
        Logger::info(
            "Database marker {$database->marker} written by {$database->writtenBy} at "
            . UtcMoment::fromMs($database->writtenAt) . ", read from {$place}",
        );
        $values = [PeerMarkers::DATABASE => $database->marker];
        $places = [PeerMarkers::DATABASE => $place];

        foreach (Hilos::$fs?->clusterDirectories() ?? [] as $name => $path) {
            $directory = ClusterDirectoryMarker::ensure($name, $path, $nodeId);
            Logger::info(
                "Cluster directory {$name} marker {$directory->marker} written by {$directory->writtenBy}"
                . " at {$directory->writtenAt}, read from " . ClusterDirectoryMarker::pathIn($path),
            );
            $values[PeerMarkers::directoryKind($name)] = $directory->marker;
            $places[PeerMarkers::directoryKind($name)] = ClusterDirectoryMarker::place($name, $path);
        }

        try {
            $adminViewModeOn = Hilos::$env[EnvConstants::HILOS_ADMIN_VIEW_MODE_ENABLED]->bool();
        } catch (EnvException) {
            $adminViewModeOn = false;
        }
        $values[PeerMarkers::ADMIN_VIEW_MODE] = PeerMarkers::adminViewMode($adminViewModeOn);
        $places[PeerMarkers::ADMIN_VIEW_MODE] = 'the variable ' . EnvConstants::HILOS_ADMIN_VIEW_MODE_ENABLED->name;
        Logger::info(
            "Admin view mode marker {$values[PeerMarkers::ADMIN_VIEW_MODE]}, read from"
            . ' ' . $places[PeerMarkers::ADMIN_VIEW_MODE],
        );

        if (Hilos::hasFeature(HilosFeature::I18N)) {
            $values[PeerMarkers::DEFAULT_LANGUAGE] = DefaultLanguage::code();
            $places[PeerMarkers::DEFAULT_LANGUAGE] = 'the variable ' . EnvConstants::HILOS_DEFAULT_LANGUAGE->name;
            Logger::info(
                "Default language marker {$values[PeerMarkers::DEFAULT_LANGUAGE]}, read from"
                . ' ' . $places[PeerMarkers::DEFAULT_LANGUAGE],
            );
        }

        $values[PeerMarkers::PROJECT_TIME_ZONE] = Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string();
        $places[PeerMarkers::PROJECT_TIME_ZONE] = 'the variable ' . EnvConstants::HILOS_PROJECT_TIME_ZONE->name;
        Logger::info(
            "Project time zone marker {$values[PeerMarkers::PROJECT_TIME_ZONE]}, read from"
            . ' ' . $places[PeerMarkers::PROJECT_TIME_ZONE],
        );

        return new PeerMarkers($values, $places);
    }
}
