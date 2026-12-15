<?php

declare(strict_types=1);

namespace Hilos\Legal\Export;

use DateTimeZone;
use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationParticipantStep;
use Hilos\Auth\AccountOperation\AccountOperationResultPayload;
use Hilos\Auth\AccountOperation\Exception\AccountOperationStepRefusedException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\SessionToastSeverity;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\Exception\PageSubscriptionException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Database;
use Hilos\DataExport\DataExportTime;
use Hilos\Database\View\Item\AccountOperationAssignment;
use Hilos\Database\View\Item\AccountOperationResult;
use Hilos\Database\View\Item\LegalAcceptanceExport;
use Hilos\Files\Download\PrivateDownloadResponse;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\FsDirectory;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\Export\DTO\LegalAcceptancesExportStateSignalData;
use Hilos\Pages\Legal\DTO\HilosLegalAcceptancesExportActionDTO;
use Hilos\Pages\Legal\LegalAdminAudience;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Tables\Legal\AbstractHilosLegalAcceptancesTable;
use Hilos\Tables\Legal\HilosLegalAcceptanceTableRow;
use Hilos\Users\AskingAdministrator;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;
use Random\RandomException;
use Throwable;

/**
 * Files of acceptance records an administrator orders on the acceptances page (HIL-1234).
 *
 * The legal agent holds them, in its own process: an order is a row of the agent's table, the file is
 * built a part per tick so the pages of the section never wait, it is kept a day after it is ready and
 * handed only to the administrator who ordered it, over the session and never over a key in the address.
 * The state lives in the process the way {@see LegalAdminAudience} does: the build in progress, the
 * browser each order is to be told in, the expiry schedule, and the count of state frames sent with the
 * connections a frame overtook on their way in; a restarted agent builds an unfinished order again from
 * its first line and says nothing about it but its state on the page.
 */
final class LegalAcceptancesExports
{
    /** How long a finished file is kept, counted from the moment it is ready. */
    public const int LIFETIME_SECONDS = TimeConstants::SECONDS_PER_DAY;

    /** Most acceptance records one tick writes. */
    public const int RECORDS_PER_PART = 500;

    private const int STORED_NAME_BYTES = 16;
    private const string CSV_EXTENSION = '.csv';
    private const string BUILDING_EXTENSION = '.building.csv';
    private const string EXPIRE_RULE = CronRule::FRAMEWORK_NAME_PREFIX . 'legal_acceptances_export_expire';
    private const string EXPIRE_CRON = '0 * * * *';
    private const string CONTENT_TYPE = 'text/csv; charset=utf-8';
    private const string FILENAME_PREFIX = 'legal-acceptances-';

    private static ?FsDirectory $directory = null;
    private static ?CronRule $expireRule = null;

    /** The worker flushes action replies after ticks, so a new order lets that first turn go. */
    private static bool $orderReplyPending = false;

    private static ?LegalAcceptancesExportBuild $build = null;

    /**
     * Whether a preparing order may be waiting: raised on start, by an order and when erasure drops the
     * build in progress, lowered once the queue reads empty. Only {@see order()} writes an order, so
     * nothing else adds one behind the agent's back, and an idle tick does not ask the database.
     */
    private static bool $preparingMayWait = false;

    /** @var array<int, string> Hash of the session token of the browser that placed each order, keyed by order id */
    private static array $toastSessions = [];

    /** State frames sent to the acceptances page, so an answer can tell, as it leaves, whether one went out after it was built. */
    private static int $stateSends = 0;

    /** @var array<string, true> Connections a state frame overtook on their way in, owed their administrator's state */
    private static array $owedStates = [];

    /**
     * Reconciles the orders with the directory: a ready order without its file is removed, then the sweep runs.
     *
     * @param PageAgentInterface $agent The legal agent starting
     * @throws HilosException When the directory, an order or a state frame cannot be read or written
     * @throws CronRuleNameException When the expiry rule name does not match framework origin
     */
    public static function onStart(PageAgentInterface $agent): void
    {
        self::$directory = Hilos::$fs->getDirectory(FsContext::LEGAL_EXPORT);
        self::$directory->ensureDirectory();
        self::$expireRule = new CronRule(self::EXPIRE_RULE, self::EXPIRE_CRON, CronRuleOrigin::FRAMEWORK);
        foreach (Hilos::$db->legalAcceptanceExports->allReady() as $export) {
            if ($export->storedName === null || !self::$directory[$export->storedName]->exists()) {
                self::remove($export);
                self::sendState($agent, $export->userId);
            }
        }
        self::expire($agent);
        self::$preparingMayWait = true;
    }

    /**
     * Sends the states owed to newcomers, lets a new order's reply leave first, then either sweeps on schedule
     * or writes one part of a file.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @throws HilosException When the orders, the sweep or a state frame fail outside a build
     */
    public static function onTick(PageAgentInterface $agent): void
    {
        if (self::$expireRule === null) {
            return;
        }
        self::sendOwedStates($agent);
        if (self::$orderReplyPending) {
            self::$orderReplyPending = false;

            return;
        }
        if (self::$expireRule->shouldRun()) {
            JournalReceiptScope::run(
                JournalReceiptData::cron(self::EXPIRE_RULE, self::$expireRule->expression, $agent->getId()),
                static fn () => self::expire($agent),
            );

            return;
        }
        self::buildPart($agent);
    }

    /** @return list<CronRule> Current export expiration schedule */
    public static function cronRules(): array
    {
        return self::$expireRule === null ? [] : [self::$expireRule];
    }

    /**
     * Places an administrator's order for the records the table shows under the given filters and search.
     *
     * The confirmation is required before anything else is read: it is the administrator of this browser
     * who confirms. An order already preparing answers silently; any other order of theirs is replaced
     * together with its file.
     *
     * @param PageAgentInterface $agent Agent serving the acceptances page
     * @param string $acceptKey Connection that ordered
     * @param HilosLegalAcceptancesExportActionDTO $dto Filters and search of the table at the press
     * @throws HilosException When the administrator, the confirmation or the order is refused, the administrator's erasure has
     *     begun, or the file cannot be removed
     */
    public static function order(PageAgentInterface $agent, string $acceptKey, HilosLegalAcceptancesExportActionDTO $dto): void
    {
        $userId = AskingAdministrator::confirmed($acceptKey, StepUpOperationKey::EXPORT_LEGAL_ACCEPTANCES);
        if (Hilos::$db->accountDeletions->startedOf($userId) !== null) {
            throw new ValidationException(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE);
        }
        $previous = Hilos::$db->legalAcceptanceExports->ofUser($userId);
        if ($previous?->state === LegalAcceptancesExportState::PREPARING) {
            return;
        }
        if ($previous !== null) {
            if ($previous->storedName !== null) {
                self::directory()[$previous->storedName]->unlink();
            }
            unset(self::$toastSessions[(int) $previous->id]);
        }
        $export = Hilos::$db->legalAcceptanceExports->actions->order(
            $userId,
            $dto->document,
            $dto->revisionId,
            $dto->search,
            TimeHelper::nowMs(),
        );
        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->sessionToken;
        if ($export->id !== null && $sessionToken !== null) {
            self::$toastSessions[$export->id] = ProtectedModeRuntime::hashSessionToken($sessionToken);
        }
        self::$orderReplyPending = true;
        self::$preparingMayWait = true;
        self::sendState($agent, $userId);
    }

    /**
     * The legal agent's part of an account erasure, carried as its participant step (HIL-1947).
     *
     * Called by the agent in its own frame with the assignment the coordinator gave it. Before any work the
     * assignment must be an erasure's and name its account, and the account's acceptances must already be
     * gone, so no file built after this step can list them; each refusal writes nothing. Inside the step's
     * transaction the account's own order is deleted, whatever its state, and so is every ready and failed
     * export of any administrator, because which person is in which file is not known; both counts are
     * recorded as the result in the same transaction, so a failure rolls back the deletions and the result
     * together. The files leave only once that transaction commits: the deleted orders' files and the file
     * being built go, the build starts again from its first line, the directory is swept, and each
     * administrator whose order went is sent its state. A failed removal is logged and not repeated: a file
     * no row keeps is left to the agent's start and to the hourly sweep. A repeated call returns the saved
     * result without deleting or removing again.
     *
     * @param PageAgentInterface $agent The legal agent, the step's caller
     * @param int $assignmentId Assignment the coordinator gave the agent
     * @return AccountOperationResult Committed result or the saved outcome of an earlier attempt
     * @throws AccountOperationStepRefusedException When the caller, assignment or current stage refuses new work
     * @throws ValidationException When the assignment is not an erasure's, names no account, or the account's acceptances remain
     * @throws Throwable When storage or the deletion fails, preserving the original failure
     */
    public static function eraseAccountPart(PageAgentInterface $agent, int $assignmentId): AccountOperationResult
    {
        return AccountOperationParticipantStep::run(
            $assignmentId,
            static function (AccountOperationAssignment $assignment) use ($agent): AccountOperationResultPayload {
                if ($assignment->operation?->kind !== AccountOperationKind::Erasure) {
                    throw new ValidationException('A legal export erasure part must belong to an erasure.');
                }
                $userId = $assignment->userId;
                if ($userId === null) {
                    throw new ValidationException('A legal export erasure part must name its account.');
                }
                if (count(Hilos::$db->legalAcceptances->ofUser($userId)) > 0) {
                    throw new ValidationException('A legal export erasure part waits for the account\'s acceptances to go.');
                }
                $storedNames = [];
                $touched = [];
                $ownOrders = 0;
                $own = Hilos::$db->legalAcceptanceExports->ofUser($userId);
                if ($own !== null) {
                    $storedNames[(int) $own->id] = $own->storedName;
                    $own->actions->delete();
                    $ownOrders = 1;
                }
                $sharedExports = 0;
                foreach (Hilos::$db->legalAcceptanceExports->allFinished() as $export) {
                    $storedNames[(int) $export->id] = $export->storedName;
                    $touched[$export->userId] = true;
                    $export->actions->delete();
                    $sharedExports++;
                }
                $touched[$userId] = true;
                Database::afterCommit(static function () use ($agent, $userId, $storedNames, $touched): void {
                    try {
                        self::restartBuildAndTell($agent, array_keys($touched));
                    } catch (HilosException $e) {
                        Logger::logAgentError(
                            $agent->getId(),
                            "Account of user {$userId} erased, but what follows the commit of its legal exports failed: {$e->getMessage()}",
                        );
                    }
                    foreach ($storedNames as $exportId => $storedName) {
                        unset(self::$toastSessions[$exportId]);
                        try {
                            if ($storedName !== null) {
                                self::directory()[$storedName]->unlink();
                            }
                        } catch (HilosException $e) {
                            Logger::logAgentError(
                                $agent->getId(),
                                "Account of user {$userId} erased, but its legal export file {$storedName} could not be deleted: {$e->getMessage()}",
                            );
                        }
                    }
                });

                return LegalAcceptancesExportErasureResult::payloadOf($ownOrders, $sharedExports);
            },
        );
    }

    /**
     * Answers the download address: the file of the administrator whose browser asks, while it is kept.
     *
     * The file is named by the date it became ready in the zone it was written in, UTC for a file kept from
     * before files carried a zone, and never by the moment of the download or the asker's zone of that moment.
     *
     * @param PageAgentInterface $agent The legal agent, whose journal names a transport the operator must fix
     * @param HttpRequestDTO $request Request carrying a cookie or header session, never a URL credential
     * @return HttpReplyDTO The file or a refusal without caching
     * @throws HilosException When a database source, an environment value or this node's cluster identity cannot be read
     */
    public static function serve(PageAgentInterface $agent, HttpRequestDTO $request): HttpReplyDTO
    {
        $session = $request->sessionToken === null ? null : Hilos::$db->sessions->findByToken($request->sessionToken);
        if ($session === null || ($session->expiresAt !== null && $session->expiresAt <= TimeHelper::nowMs())) {
            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_UNAUTHORIZED);
        }
        if ($session->impersonatorUserId !== null) {
            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_FORBIDDEN);
        }
        if ($session->userId === null) {
            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_UNAUTHORIZED);
        }
        if (!in_array($session->userId, Hilos::adminAudienceClass()::all(), true)) {
            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_FORBIDDEN);
        }
        $export = Hilos::$db->legalAcceptanceExports->ofUser($session->userId);
        if ($export?->state !== LegalAcceptancesExportState::READY || $export->storedName === null || $export->finishedAt === null
            || $export->expiresAt === null || $export->expiresAt <= TimeHelper::nowMs()
        ) {
            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_NOT_FOUND);
        }
        try {
            $response = PrivateDownloadResponse::forFile(
                $request,
                self::directory()[$export->storedName],
                self::CONTENT_TYPE,
                self::FILENAME_PREFIX
                    . DataExportTime::dateMs($export->finishedAt, new DateTimeZone($export->timeZone ?? TimeConstants::UTC_TIME_ZONE))
                    . self::CSV_EXTENSION,
                Hilos::$env[EnvConstants::HILOS_LEGAL_EXPORT_XACCEL_LOCATION]->string(),
                Hilos::$cluster?->localNodeId(),
            );
        } catch (FsException $e) {
            Logger::logAgentError($agent->getId(), 'Cannot serve the export of legal acceptances: ' . $e->getMessage());

            return HttpReplyDTO::refusal($request, HttpConstants::HTTP_INTERNAL_ERROR);
        }
        if ($response->tooLarge) {
            Logger::logAgentError(
                $agent->getId(),
                'The export of legal acceptances exceeds the direct response ceiling; set '
                . EnvConstants::HILOS_LEGAL_EXPORT_XACCEL_LOCATION->name,
            );
        }
        if ($response->onAnotherNode) {
            Logger::logAgentError(
                $agent->getId(),
                "The export of legal acceptances is not sent by the daemon: the browser's connection is on node "
                . "{$request->originNodeId} and the daemon's own body does not travel between nodes; set "
                . EnvConstants::HILOS_LEGAL_EXPORT_XACCEL_LOCATION->name,
            );
        }

        return $response->reply;
    }

    /**
     * Counts the state frames sent to the acceptances page, so an answer can tell, as it leaves, whether one
     * went out after it was built.
     *
     * @return int State frames sent since the serving agent started, whether anybody was subscribed or not
     */
    public static function stateSends(): int
    {
        return self::$stateSends;
    }

    /**
     * Owes a connection whose answer has left the worker its administrator's state when a state frame went
     * out after that answer was built.
     *
     * The answer carries the state of its build, and a frame sent in between went to the subscribers the
     * connection was not one of yet. Only assigns: the nearest tick sends the current state, once.
     *
     * @param string $acceptKey Connection on the acceptances page
     * @param int $seenStateSends {@see self::stateSends()} as the connection's answer was built
     */
    public static function oweState(string $acceptKey, int $seenStateSends): void
    {
        if ($seenStateSends !== self::$stateSends) {
            self::$owedStates[$acceptKey] = true;
        }
    }

    /**
     * Forgets the build in progress, the browsers to tell, the state frames counted and owed, and the schedule
     * before another agent uses this worker.
     */
    public static function reset(): void
    {
        self::$directory = null;
        self::$expireRule = null;
        self::$orderReplyPending = false;
        self::$build = null;
        self::$preparingMayWait = false;
        self::$toastSessions = [];
        self::$stateSends = 0;
        self::$owedStates = [];
    }

    /**
     * Starts the earliest order, or writes one part of the file being built and finishes it after the last.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @throws HilosException When the queue cannot be read, or a failed build cannot be recorded
     */
    private static function buildPart(PageAgentInterface $agent): void
    {
        $build = self::$build;
        if ($build === null) {
            if (!self::$preparingMayWait) {
                return;
            }
            $export = Hilos::$db->legalAcceptanceExports->nextPreparing();
            if ($export === null) {
                self::$preparingMayWait = false;

                return;
            }
            self::startBuild($agent, $export);

            return;
        }
        try {
            $rows = self::table()->exportChunk($build->where, $build->params, $build->after, self::RECORDS_PER_PART);
            if ($rows !== []) {
                FsPath::append(
                    self::directory()[$build->buildingName]->getPath(),
                    implode('', array_map(
                        static fn (HilosLegalAcceptanceTableRow $row): string => LegalAcceptancesCsv::line($row, $build->timeZone),
                        $rows,
                    )),
                );
                $build->records += count($rows);
                $build->after = $rows[array_key_last($rows)];
            }
            if (count($rows) < self::RECORDS_PER_PART) {
                self::finishBuild($agent, $build);
            }
        } catch (WiringRefusal $e) {
            self::discard($build);
            throw $e;
        } catch (HilosException $e) {
            self::fail($agent, $build->exportId, $build->userId, $build, $e);
        }
    }

    /**
     * Resolves the order's filters and search once, chooses the one time zone of the whole file for the administrator
     * who placed it, and opens the file with the byte order mark and the header.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @param LegalAcceptanceExport $export Earliest preparing order
     * @throws HilosException When a failed start cannot be recorded
     */
    private static function startBuild(PageAgentInterface $agent, LegalAcceptanceExport $export): void
    {
        $exportId = (int) $export->id;
        $build = null;
        try {
            try {
                $basename = RandomHelper::secureHex(self::STORED_NAME_BYTES);
            } catch (RandomException $e) {
                throw new FsException('Cannot mint a legal acceptances export filename', previous: $e);
            }
            [$where, $params] = self::table()->exportScope($export->document, $export->revisionId, $export->search);
            $build = new LegalAcceptancesExportBuild(
                $exportId,
                $export->userId,
                $basename . self::CSV_EXTENSION,
                $basename . self::BUILDING_EXTENSION,
                $where,
                $params,
                TimeHelper::serverTextTimeZone($export->userId),
            );
            FsPath::write(self::directory()[$build->buildingName]->getPath(), LegalAcceptancesCsv::bom() . LegalAcceptancesCsv::header());
            self::$build = $build;
        } catch (WiringRefusal $e) {
            if ($build !== null) {
                self::discard($build);
            }
            throw $e;
        } catch (HilosException $e) {
            self::fail($agent, $exportId, $export->userId, $build, $e);
        }
    }

    /**
     * Publishes the whole file under its stored name and records the order ready, unless it went meanwhile.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @param LegalAcceptancesExportBuild $build The build whose last part was written
     * @throws HilosException When the file cannot be published, the order recorded or its state sent
     */
    private static function finishBuild(PageAgentInterface $agent, LegalAcceptancesExportBuild $build): void
    {
        $finalPath = self::directory()[$build->storedName]->getPath();
        FsPath::move(self::directory()[$build->buildingName]->getPath(), $finalPath);
        self::$build = null;
        $export = Hilos::$db->legalAcceptanceExports->ofUser($build->userId);
        $now = TimeHelper::nowMs();
        if ($export?->id !== $build->exportId || !$export->actions->finishReady(
            $build->storedName,
            FsPath::size($finalPath),
            $build->records,
            $now,
            self::expiresAt($now),
            $build->timeZone->getName(),
        )) {
            FsPath::delete($finalPath);

            return;
        }
        self::sendState($agent, $build->userId);
        self::announce($agent, $build->exportId, $build->userId, true);
    }

    /**
     * Removes what the failed build wrote, says why in the journal and records the order failed.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @param int $exportId Order that failed
     * @param int $userId Administrator who placed it
     * @param ?LegalAcceptancesExportBuild $build Its build, or null when the build never opened
     * @param HilosException $e Reason for the journal
     * @throws HilosException When the files, the order or the state frame cannot be written
     */
    private static function fail(
        PageAgentInterface $agent,
        int $exportId,
        int $userId,
        ?LegalAcceptancesExportBuild $build,
        HilosException $e,
    ): void {
        if ($build !== null) {
            self::discard($build);
        }
        Logger::logAgentError($agent->getId(), "Cannot prepare the export of legal acceptances {$exportId}: {$e->getMessage()}");
        $export = Hilos::$db->legalAcceptanceExports->ofUser($userId);
        $now = TimeHelper::nowMs();
        if ($export?->id !== $exportId || !$export->actions->finishFailed($now, self::expiresAt($now))) {
            return;
        }
        self::sendState($agent, $userId);
        self::announce($agent, $exportId, $userId, false);
    }

    /**
     * @param LegalAcceptancesExportBuild $build Build whose files go and which stops being the current one
     * @throws FsException When a file exists and cannot be removed
     */
    private static function discard(LegalAcceptancesExportBuild $build): void
    {
        if (self::$build === $build) {
            self::$build = null;
        }
        FsPath::delete(self::directory()[$build->buildingName]->getPath());
        FsPath::delete(self::directory()[$build->storedName]->getPath());
    }

    /**
     * Removes expired orders with their files, then every file of the directory nothing keeps.
     *
     * The directory is listed by {@see FsDirectory::entries()}: the cluster directory marker is the
     * framework's, not one of the files, and stays (HIL-1242).
     *
     * @param PageAgentInterface $agent The legal agent
     * @throws HilosException When an expired order, a file or a state frame fails
     */
    private static function expire(PageAgentInterface $agent): void
    {
        foreach (Hilos::$db->legalAcceptanceExports->expiredBy(TimeHelper::nowMs()) as $export) {
            self::remove($export);
            self::sendState($agent, $export->userId);
        }
        $keptNames = [];
        foreach (Hilos::$db->legalAcceptanceExports->allReady() as $export) {
            if ($export->storedName !== null) {
                $keptNames[$export->storedName] = true;
            }
        }
        if (self::$build !== null) {
            $keptNames[self::$build->buildingName] = true;
        }
        foreach (self::directory()->entries() as $name) {
            if (isset($keptNames[$name])) {
                continue;
            }
            $path = self::directory()[$name]->getPath();
            if (!is_dir($path) || is_link($path)) {
                FsPath::delete($path);
            }
        }
    }

    /**
     * @param LegalAcceptanceExport $export Order whose row and file are removed
     * @throws HilosException When either removal fails
     */
    private static function remove(LegalAcceptanceExport $export): void
    {
        if ($export->storedName !== null) {
            self::directory()[$export->storedName]->unlink();
        }
        unset(self::$toastSessions[(int) $export->id]);
        $export->actions->delete();
    }

    /**
     * After an erasure removed finished orders: drops the file being built so it starts again from its first
     * line, sweeps, and sends each named administrator their state.
     *
     * @param PageAgentInterface $agent The legal agent
     * @param list<int> $adminIds Administrators whose order changed, and the erased account
     * @throws HilosException When a file, an expired order or a state frame cannot be removed or sent
     */
    private static function restartBuildAndTell(PageAgentInterface $agent, array $adminIds): void
    {
        if (self::$build !== null) {
            FsPath::delete(self::directory()[self::$build->buildingName]->getPath());
            self::$build = null;
            self::$preparingMayWait = true;
        }
        self::expire($agent);
        foreach ($adminIds as $adminId) {
            self::sendState($agent, $adminId);
        }
    }

    /**
     * Sends an administrator's export state to each of their connections on the acceptances page.
     *
     * Every send is counted, subscribed connections or not: a connection whose answer has not left the
     * worker yet is not one of them, and {@see self::oweState()} compares the count to tell it missed one.
     *
     * @param PageAgentInterface $agent The legal agent
     * @param int $userId Administrator whose state changed
     * @throws HilosException When the order or the administrator access cannot be read
     * @throws InvalidArgumentException When the state signal cannot be named
     */
    private static function sendState(PageAgentInterface $agent, int $userId): void
    {
        $pageClass = Hilos::appClass()::PAGES[HilosPageConstants::HILOS_LEGAL_ACCEPTANCES] ?? null;
        if ($pageClass === null) {
            return;
        }
        self::$stateSends++;
        $subscribers = LegalAdminAudience::acceptancesSubscribers();
        if ($subscribers === []) {
            return;
        }
        $data = new LegalAcceptancesExportStateSignalData(
            LegalAcceptancesExportProjector::nodeFor(Hilos::$db->legalAcceptanceExports->ofUser($userId)),
        );
        foreach ($subscribers as $acceptKey) {
            if (Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->userId !== $userId) {
                continue;
            }
            self::sendStateTo($agent, $pageClass, $acceptKey, $data);
        }
    }

    /**
     * Sends each connection a state frame overtook on its way in its administrator's current state, once.
     *
     * A connection that has left the acceptances page since, or has no person behind it, is let go without a
     * frame.
     *
     * @param PageAgentInterface $agent The legal agent ticking
     * @throws HilosException When an order or the administrator access cannot be read
     * @throws InvalidArgumentException When the state signal cannot be named
     */
    private static function sendOwedStates(PageAgentInterface $agent): void
    {
        if (self::$owedStates === []) {
            return;
        }
        $pageClass = Hilos::appClass()::PAGES[HilosPageConstants::HILOS_LEGAL_ACCEPTANCES] ?? null;
        $subscribers = LegalAdminAudience::acceptancesSubscribers();
        foreach (array_keys(self::$owedStates) as $acceptKey) {
            $userId = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->userId;
            if ($pageClass !== null && $userId !== null && in_array($acceptKey, $subscribers, true)) {
                self::sendStateTo($agent, $pageClass, $acceptKey, new LegalAcceptancesExportStateSignalData(
                    LegalAcceptancesExportProjector::nodeFor(Hilos::$db->legalAcceptanceExports->ofUser($userId)),
                ));
            }
            unset(self::$owedStates[$acceptKey]);
        }
    }

    /**
     * Sends an administrator's export state to one of their connections on the acceptances page.
     *
     * A connection the page's verdict refuses today is skipped, as the vocabulary frame skips it; a viewer
     * of the admin view mode has no export of their own to see.
     *
     * @param PageAgentInterface $agent The legal agent
     * @param string $pageClass The project's acceptances page
     * @param string $acceptKey The administrator's connection on that page
     * @param LegalAcceptancesExportStateSignalData $data The administrator's export state
     * @throws HilosException When the administrator access cannot be read
     * @throws InvalidArgumentException When the state signal cannot be named
     */
    private static function sendStateTo(
        PageAgentInterface $agent,
        string $pageClass,
        string $acceptKey,
        LegalAcceptancesExportStateSignalData $data,
    ): void {
        try {
            PageAccessGate::assert($pageClass, $acceptKey);
            Hilos::$browser?->assertSubscriptionAccess(HilosPageConstants::HILOS_LEGAL_ACCEPTANCES, $acceptKey, new PageRouteParams([]));
        } catch (PageSubscriptionException) {
            // A reassessment keeps the subscription alive while its current verdict denies delivery.
            return;
        }
        if (Hilos::$browser?->isAdminViewModeViewer($pageClass::ACCESS_LEVEL, $acceptKey) === true) {
            return;
        }
        Hilos::$sr->queueSignal(
            signalSource: $agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(HilosSignalConstants::HILOS_LEGAL_ACCEPTANCES_EXPORT_STATE),
            signalData: new WebSocketSignalData(data: $data, targetAcceptKey: $acceptKey),
        );
    }

    /**
     * Tells the browser that placed the order how it ended; an order rebuilt after a restart has no browser to tell.
     *
     * @param PageAgentInterface $agent The legal agent
     * @param int $exportId Order that ended
     * @param int $userId Administrator who placed it, at the keyboard: an impersonated session cannot order
     * @param bool $ready Whether the file is ready rather than failed
     * @throws InvalidArgumentException When the toast cannot be named or queued
     */
    private static function announce(PageAgentInterface $agent, int $exportId, int $userId, bool $ready): void
    {
        $sessionTokenHash = self::$toastSessions[$exportId] ?? null;
        unset(self::$toastSessions[$exportId]);
        if ($sessionTokenHash === null) {
            return;
        }
        Hilos::$sr->queueSignal(
            signalSource: $agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            signalName: new SignalName(HilosSignalConstants::HILOS_SESSION_TOAST_RAISE),
            signalData: new AgentSignalData(data: new RaiseSessionToastSignalData(
                sessionTokenHash: $sessionTokenHash,
                addresseeUserId: $userId,
                message: $ready ? LegalAcceptancesExportMessages::READY : LegalAcceptancesExportMessages::FAILED,
                severity: $ready ? SessionToastSeverity::SUCCESS : SessionToastSeverity::WARNING,
                source: LegalAcceptancesExportMessages::TOAST_SOURCE,
                destination: LegalAcceptancesExportMessages::TOAST_DESTINATION,
            )),
        );
    }

    /**
     * @return AbstractHilosLegalAcceptancesTable The project's acceptances table, with its names
     * @throws LogicException When the project registers no acceptances table
     */
    private static function table(): AbstractHilosLegalAcceptancesTable
    {
        $table = Hilos::$table?->get(AbstractHilosLegalAcceptancesTable::TABLE);
        if (!$table instanceof AbstractHilosLegalAcceptancesTable) {
            throw new LogicException('The legal acceptances table is not registered');
        }

        return $table;
    }

    /**
     * @return FsDirectory The export directory, read again after a stop
     * @throws FsException When the directory is not registered
     */
    private static function directory(): FsDirectory
    {
        return self::$directory ??= Hilos::$fs->getDirectory(FsContext::LEGAL_EXPORT);
    }

    /**
     * @param int $finishedAt Moment the file finished, in epoch milliseconds
     * @return int The moment that file stops being kept, in epoch milliseconds
     */
    private static function expiresAt(int $finishedAt): int
    {
        return $finishedAt + self::LIFETIME_SECONDS * TimeConstants::MS_PER_SECOND;
    }
}
