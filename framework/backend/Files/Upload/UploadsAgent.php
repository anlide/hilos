<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use finfo;
use Generator;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\Exception\FeatureNotDeclaredException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\Exception\ActionForbiddenException;
use Hilos\Core\Page\Exception\ActionUnauthorizedException;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Files\ContentHash;
use Hilos\Files\DTO\FilePublishItemData;
use Hilos\Files\DTO\FilePublishSignalData;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Files\Metadata\ImageMetadataOutcome;
use Hilos\Files\Metadata\ImageMetadataStripResult;
use Hilos\Files\Metadata\ImageMetadataStripper;
use Hilos\Files\Upload\Check\AllowedContentCheck;
use Hilos\Files\Upload\Check\DeclaredMimeCheck;
use Hilos\Files\Upload\Check\DuplicateContentCheck;
use Hilos\Files\Upload\Check\SizeLimitCheck;
use Hilos\Files\Upload\Check\StorageLimitCheck;
use Hilos\Files\Upload\DTO\UploadCancelActionDTO;
use Hilos\Files\Upload\DTO\UploadHoldSettleSignalData;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadOwnerCheckResultSignalData;
use Hilos\Files\Upload\DTO\UploadOwnerCheckSignalData;
use Hilos\Files\Upload\DTO\UploadInitReplyDTO;
use Hilos\Files\Upload\DTO\UploadPublishSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\FsException;
use Hilos\Fs\FsPath;
use Hilos\Fs\FsTmpDirectory;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\State\Item\HilosModerationCheck as StateHilosModerationCheck;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\View\Item\HilosModerationCheck;
use Hilos\Runtime\View\Item\HilosUpload;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Utils\Helpers\TimeHelper;
use LogicException as NativeLogicException;

/**
 * The one writer of the uploads: accepts declarations, receives signed chunks, checks, cleans up
 * (HIL-135), and hands complete uploads over to the files registry on the project's word
 * (HIL-136).
 *
 * An upload lives on the connection, so this agent - not a page - answers the two upload actions
 * and receives every frame_binary chunk of a project that declares HilosFeature::UPLOADS,
 * whatever page is open. It is the only truth source of the uploads collection; every other
 * process reads its replica, and a consumer takes a complete upload's file from there.
 *
 * The row is written on a change of phase and at most once per
 * {@see self::PROGRESS_MIN_INTERVAL_SECONDS} while chunks arrive: the collection is held in
 * every process, and a write per chunk would be a sync per chunk to all of them. The exact byte
 * count between two writes is kept here, in memory, and dies with the rows when the agent
 * starts or stops.
 */
final class UploadsAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_UPLOADS;

    /**
     * @var array<string, list<TruthSourceOperation>> The uploads, which this agent alone writes:
     *     every other process holds a replica for the consumers that take received files.
     */
    public const array OWNS_RT = [StateHilosUpload::RT_COLLECTION => TruthSourceOperation::BY_KIND];

    /**
     * The two upload actions, owned by the agent rather than by a page: an upload outlives the
     * navigation that started it. Neither is in AUTH_ACTIONS - who may perform them is the
     * target's access level, not the action's; a cancel is judged by the level of an ADMIN target
     * alone, and a connection cancels its own upload of any other target by itself.
     */
    public const array AGENT_ACTIONS = [
        HilosSignalConstants::HILOS_UPLOAD_INIT => UploadInitActionDTO::class,
        HilosSignalConstants::HILOS_UPLOAD_CANCEL => UploadCancelActionDTO::class,
    ];

    /**
     * Publication, settlement of held bytes and the socket master's addressed declaration check.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_UPLOAD_PUBLISH => UploadPublishSignalData::class,
        HilosSignalConstants::HILOS_UPLOAD_HOLD_SETTLE => UploadHoldSettleSignalData::class,
        HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK => UploadOwnerCheckSignalData::class,
    ];

    /**
     * The files registry, read for the storage limit and the duplicate check. The collection is
     * mounted in every project - inert without HilosFeature::FILES - so the declaration holds in
     * a project that keeps no files too.
     *
     * @var list<string>
     */
    public const array READS_DB = [HilosDbContext::files];

    /** Uploads one connection may hold a file for at once, while nothing else limits the disk. */
    public const int MAX_OPEN_UPLOADS_PER_CONNECTION = 16;

    /** Shortest time between two progress writes of one upload; a change of phase is never held back. */
    public const float PROGRESS_MIN_INTERVAL_SECONDS = 0.3;

    /** How long an upload may go unchanged before it is dropped with its file. */
    public const int UPLOAD_TTL_SECONDS = 3600;

    /** Shortest time between two sweeps of the uploads, so the tick stays cheap. */
    private const float SWEEP_INTERVAL_SECONDS = 1.0;

    /** Maximum rows of each recovery walk processed in one tick. */
    private const int SWEEP_ROWS_PER_TICK = 16;

    /** Bytes of the head of a received file its type is read from - the amount libmagic reads itself. */
    private const int SNIFF_HEAD_BYTES = 1048576;

    private const string MESSAGE_NOT_ACCEPTED = 'This upload is not accepted here';

    private const string MESSAGE_IN_PROGRESS = 'This upload is already in progress';

    private const string MESSAGE_TOO_MANY = 'Too many uploads at once';

    private const string MESSAGE_CANNOT_START = 'Cannot start upload';

    private const string MESSAGE_OVERFLOW = 'Uploaded data exceeds declared size';

    private const string MESSAGE_WRITE_ERROR = 'Cannot store upload data';

    /** Allow for a complete read, metadata rewrite and digest on a slow upload volume. */
    private const int INSPECTION_FLOOR_BYTES_PER_SECOND = 1_048_576;

    private const string MESSAGE_CANNOT_FINISH = 'Cannot finish upload';

    private const string MESSAGE_FILES_NOT_KEPT = 'Files are not kept here';

    private const string MESSAGE_GONE = 'This file is gone; upload it again';

    private const string MESSAGE_NOT_FINISHED = 'This file has not finished uploading';

    private const string MESSAGE_OTHER_TARGET = 'This file was uploaded for something else';

    private const string MESSAGE_SIGN_IN = 'Sign in to keep this file';

    private const string MESSAGE_HELD = 'This file is being checked; wait for the result';

    private const string MESSAGE_NOT_APPROVED = 'This file is not approved for publication; try again';

    /** @var array<string, AbstractUploadTarget> Targets by name, created once on start */
    private array $targets = [];

    /** @var array<string, list<UploadCheckInterface>> Checks of each target, in the order they run */
    private array $checks = [];

    /** @var array<string, int> Exact bytes received by upload row id */
    private array $receivedBytes = [];

    /** @var array<string, float> Moment of the last write of each upload row, by row id */
    private array $writtenAt = [];

    /** @var array<string, ContentHash> Running fingerprint of each receiving upload, by row id */
    private array $hashes = [];

    /** Moment of the last sweep. */
    private float $lastSweepAt = 0.0;

    /** @var ?Generator<mixed, HilosUpload> Process-local cursor, never a second store of upload facts */
    private ?Generator $uploadSweep = null;

    /** @var ?Generator<mixed, HilosModerationCheck> Process-local recovery cursor over the existing RT requests */
    private ?Generator $holdSweep = null;

    /**
     * Creates the targets, drops whatever a predecessor left and tells each live connection
     * that its upload is gone.
     *
     * @throws FeatureNotDeclaredException When a target adds a check needing a feature the project did not declare
     * @throws HilosException Whatever wiping the collection and its files raises
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws NativeLogicException When the runtime item factory rejects an upload
     */
    public function onStart(): void
    {
        foreach (Hilos::appClass()::uploadTargets() as $name => $class) {
            $target = new $class();
            $this->targets[$name] = $target;
            $this->checks[$name] = $this->checksOf($target);
        }

        $this->lastSweepAt = microtime(true);
        $this->dropAllAndNotify();
    }

    /**
     * Answers a declaration or a cancel.
     *
     * @param string $acceptKey Acting connection accept key
     * @param string $action Owned action name from AGENT_ACTIONS
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Internal file identity for a tracked declaration
     * @throws AgentUnknownActionException When the action is not one of the two
     * @throws ValidationException When the declaration is refused, with the sentence the person reads
     * @throws ActionViewModeException When the target is ADMIN and the connection is a viewer of the admin view mode
     * @throws ActionUnauthorizedException When a declared or replaced target, or the ADMIN target of a canceled upload,
     *     wants a signed-in connection and it is anonymous
     * @throws ActionForbiddenException When the target is ADMIN and the connection does not act as an admin
     * @throws HilosException Whatever writing the upload row, deleting a replaced file or the administrator lookup raises
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        if ($dto instanceof UploadInitActionDTO) {
            $tmpIndex = $this->declare($acceptKey, $dto);

            return $this->currentActionRequestId() === null ? null : new UploadInitReplyDTO($tmpIndex);
        }

        if ($dto instanceof UploadCancelActionDTO) {
            $this->cancel($acceptKey, $dto);

            return null;
        }

        throw new AgentUnknownActionException($action);
    }

    /**
     * Receives one signed chunk.
     *
     * A frame that names no upload of its connection - no signature, an unknown id, an upload
     * that no longer receives - is dropped with a debug line: it creates no row, or a client
     * sending garbage would create rows by the frame.
     *
     * @param WebSocketFrameBinarySignalDTO $data Binary frame of one connection
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws HilosException Whatever writing the upload row or deleting a failed file raises
     */
    public function onSignalFrameBinary(WebSocketFrameBinarySignalDTO $data, string $source, string $name): void
    {
        $frame = UploadFrame::parse($data->payload);
        if ($frame === null) {
            $this->logAgentDebug("Dropped a binary frame of {$data->acceptKey}: it carries no upload signature");

            return;
        }

        $upload = Hilos::$rt->hilosUploads->find($data->acceptKey, $frame->clientUploadId);
        if ($upload === null || !$upload->phase->isReceiving()) {
            $this->logAgentDebug("Dropped a chunk of {$data->acceptKey} for upload {$frame->clientUploadId}: it is not receiving");

            return;
        }

        if ($frame->bytes === '') {
            return;
        }

        $this->receive($upload, $frame->bytes);
    }

    /**
     * Hands complete uploads over to the files registry, on the project's word.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one this agent declares
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws DatabaseException When the registry cannot be read to judge a guest's draft for a duplicate
     * @throws RtActionsStateCollectionNullException When the uploads cannot be read to judge a guest's draft for a duplicate
     * @throws HilosException Whatever removing an upload row raises
     * @throws InvalidArgumentException When the answer, the state frame or the frame to the library cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK:
                $check = $data->data;
                if (!$check instanceof UploadOwnerCheckSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UploadOwnerCheckSignalData::class, $check);
                }
                $row = Hilos::$rt->hilosUploads->find($check->acceptKey, $check->clientUploadId);
                if ($row?->staleSince() === null) {
                    $this->sendToAgent(HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK_RESULT, new UploadOwnerCheckResultSignalData(
                        $check->attemptId, $row?->tmpIndex === $check->tmpIndex && $row->phase->isReceiving(),
                    ));
                }
                return;

            case HilosSignalConstants::HILOS_UPLOAD_PUBLISH:
                $publish = $data->data;
                if (!$publish instanceof UploadPublishSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UploadPublishSignalData::class, $publish);
                }
                $this->handOver($publish);

                return;

            case HilosSignalConstants::HILOS_UPLOAD_HOLD_SETTLE:
                $settle = $data->data;
                if (!$settle instanceof UploadHoldSettleSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UploadHoldSettleSignalData::class, $settle);
                }

                $this->settleHold($settle);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Drops the uploads whose connection is gone, silently, and those unchanged for an hour.
     *
     * An upload that cannot be dropped - its file will not delete - is logged and tried again on
     * the next sweep; one bad file does not stop the others from being dropped.
     *
     * @throws HilosException When runtime requests cannot be read or hold marks cannot be written
     */
    public function onTick(): void
    {
        $now = microtime(true);
        if ($this->uploadSweep === null && $this->holdSweep === null) {
            if ($now - $this->lastSweepAt < self::SWEEP_INTERVAL_SECONDS) {
                return;
            }
            $this->lastSweepAt = $now;
            $this->uploadSweep = Hilos::$rt->hilosUploads->getIterator();
            if (Hilos::hasFeature(HilosFeature::MODERATION)) {
                $this->holdSweep = Hilos::$rt->hilosModerationChecks->getIterator();
            }
        }

        $connections = Hilos::$rt->connectionsSource();
        $expiredBefore = time() - self::UPLOAD_TTL_SECONDS;
        for ($i = 0; $i < self::SWEEP_ROWS_PER_TICK && $this->uploadSweep?->valid(); $i++) {
            $upload = Hilos::$rt->hilosUploads[$this->uploadSweep->key()];
            $this->uploadSweep->next();
            if ($upload === null) {
                continue;
            }
            if ($upload->uploadHoldId !== null && $upload->uploadHoldDeadlineAt !== null
                && $upload->uploadHoldDeadlineAt <= TimeHelper::nowMs()
            ) {
                $upload->actions->releaseHold($upload->uploadHoldId);
            }
            $connectionGone = $connections !== null && $connections->get($upload->acceptKey) === null;
            if (!$connectionGone && $upload->updatedAt >= $expiredBefore) {
                continue;
            }

            try {
                $this->forget($upload);
            } catch (HilosException $unremovable) {
                $this->logAgentError("Cannot drop upload {$upload->clientUploadId} of {$upload->acceptKey}: {$unremovable->getMessage()}");

                continue;
            }

            if (!$connectionGone) {
                $this->sendState($upload->acceptKey, UploadStateSignalData::gone($upload->clientUploadId));
            }
        }
        if (!$this->uploadSweep?->valid()) {
            $this->uploadSweep = null;
        }
        for ($i = 0; $i < self::SWEEP_ROWS_PER_TICK && $this->holdSweep?->valid(); $i++) {
            $check = Hilos::$rt->hilosModerationChecks[$this->holdSweep->key()];
            $this->holdSweep->next();
            if ($check !== null) {
                $this->admitHold($check);
            }
        }
        if (!$this->holdSweep?->valid()) {
            $this->holdSweep = null;
        }
    }

    /**
     * A check is the hold request. Other shared created signals are deliberately ignored.
     *
     * @param RtSyncCreatedSignalData $data Applied runtime creation
     * @param string $source Framework signal source (unused)
     * @param string $name Framework signal name (unused)
     * @throws HilosException When the request cannot be read or hold marks cannot be written
     */
    public function onSignalRtSyncCreated(RtSyncCreatedSignalData $data, string $source, string $name): void
    {
        if (Hilos::hasFeature(HilosFeature::MODERATION) && $data->collectionKey === StateHilosModerationCheck::RT_COLLECTION) {
            $check = Hilos::$rt->hilosModerationChecks[$data->stateId];
            if ($check !== null) {
                $this->admitHold($check);
            }
        }
    }

    /**
     * Drops every upload with its file and tells each connection still here that its upload is gone.
     *
     * @throws HilosException Whatever wiping the collection and its files raises
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws NativeLogicException When the runtime item factory rejects an upload
     */
    public function onStop(): void
    {
        $this->dropAllAndNotify();

        $this->receivedBytes = [];
        $this->writtenAt = [];
        $this->hashes = [];
        $this->uploadSweep = null;
        $this->holdSweep = null;
    }

    /**
     * Checks the whole immutable group before writing any mark. A missing or mismatched request
     * waits out its original deadline; a later replica never refreshes its expected bytes.
     *
     * @param HilosModerationCheck $check Current request from the mounted moderation feature
     * @throws HilosException When uploads cannot be read or hold marks cannot be written
     */
    private function admitHold(HilosModerationCheck $check): void
    {
        $nowMs = TimeHelper::nowMs();
        if ($check->staleSince() !== null || $check->uploadHoldId === null || $check->uploadHoldId === ''
            || count($check->uploadSnapshots) === 0 || count($check->uploadSnapshots) > self::MAX_OPEN_UPLOADS_PER_CONNECTION
            || $check->deadlineAt <= $nowMs
        ) {
            return;
        }
        $uploads = [];
        foreach ($check->uploadSnapshots as $snapshot) {
            $upload = Hilos::$rt->hilosUploads->find($check->acceptKey, $snapshot->clientUploadId);
            if ($upload === null || $upload->staleSince() !== null || $upload->phase !== UploadPhase::COMPLETE
                || $upload->userId !== $check->userId || $upload->tmpIndex !== $snapshot->tmpIndex
                || $upload->contentHash !== $snapshot->contentHash
                || ($upload->uploadHoldId === $check->uploadHoldId && $upload->uploadHoldDeadlineAt !== $check->deadlineAt)
                || ($upload->uploadHoldId !== $check->uploadHoldId
                    && $upload->uploadHoldDeadlineAt !== null && $upload->uploadHoldDeadlineAt > $nowMs)
            ) {
                return;
            }
            $uploads[] = $upload;
        }
        foreach ($uploads as $upload) {
            $upload->actions->hold($check->uploadHoldId, $check->deadlineAt);
        }
    }

    /**
     * A late settlement never changes a different token. Deleting a check is deliberately not a
     * settlement: all stages of the consumer's original group keep the same marks.
     *
     * @param UploadHoldSettleSignalData $settlement Consumer's final approval or release
     * @throws HilosException When uploads cannot be read or hold marks cannot be written
     */
    private function settleHold(UploadHoldSettleSignalData $settlement): void
    {
        foreach (Hilos::$rt->hilosUploads->forConnection($settlement->acceptKey) as $upload) {
            if ($upload->uploadHoldId !== $settlement->uploadHoldId) {
                continue;
            }
            if ($settlement->outcome === UploadHoldOutcome::RELEASED) {
                $upload->actions->releaseHold($settlement->uploadHoldId);
            } elseif ($upload->uploadHoldDeadlineAt !== null && $upload->uploadHoldDeadlineAt > TimeHelper::nowMs()
                && $upload->phase === UploadPhase::COMPLETE && $upload->tmpIndex !== null && $upload->contentHash !== null
            ) {
                $upload->actions->approveHold($settlement->uploadHoldId);
            }
        }
    }

    /**
     * Lets the connection declare or cancel a file of the target only where the target's access level lets it in.
     *
     * The order of {@see PageAccessGate::verdict()}: a PUBLIC target asks nothing; on an ADMIN target a
     * viewer of the admin view mode - a guest too - meets the mode's refusal; a guest has to sign in; on an
     * ADMIN target a person who does not act as an administrator is refused. The freeze and the takeover
     * are judged by the dispatcher before the action reaches this agent. With the mode off a failed
     * administrator lookup leaves here, as it leaves the page gate.
     *
     * @param AbstractUploadTarget $target Target whose file is declared, replaced or canceled
     * @param string $acceptKey Acting connection accept key
     * @param ?int $userId Person the connection acts as, or null for a guest
     * @throws ActionViewModeException When the target is ADMIN and the connection is a viewer of the admin view mode
     * @throws ActionUnauthorizedException When the target's level requires a signed-in connection and it is anonymous
     * @throws ActionForbiddenException When the target is ADMIN and the connection does not act as an admin
     * @throws HilosException When the administrator lookup fails with the admin view mode off
     */
    private function assertTargetAccess(AbstractUploadTarget $target, string $acceptKey, ?int $userId): void
    {
        $level = $target->accessLevel();
        if ($level === PageAccessLevel::PUBLIC) {
            return;
        }

        if (Hilos::$browser?->isAdminViewModeViewer($level, $acceptKey) === true) {
            throw new ActionViewModeException();
        }

        $userId = ActionUnauthorizedException::requireUser($userId);
        if ($level === PageAccessLevel::ADMIN && Hilos::$browser?->actsAsAdmin($acceptKey, $userId) !== true) {
            throw new ActionForbiddenException();
        }
    }

    /**
     * @param HilosUpload $upload Authoritative row before a browser mutation
     * @throws ValidationException When the owner holds the upload for a live attempt
     */
    private function assertNotHeld(HilosUpload $upload): void
    {
        if ($upload->uploadHoldId !== null && $upload->uploadHoldDeadlineAt !== null
            && $upload->uploadHoldDeadlineAt > TimeHelper::nowMs()
        ) {
            throw new ValidationException(self::MESSAGE_HELD);
        }
    }

    /**
     * Accepts or refuses one declaration, in the order the refusals are specified.
     *
     * @param string $acceptKey Acting connection accept key
     * @param UploadInitActionDTO $dto Declaration, already in its checked form
     * @return string Temporary file opened for this declaration
     * @throws ValidationException When the declaration is refused
     * @throws ActionViewModeException When the declared or replaced target is ADMIN and the connection is a viewer of the admin view mode
     * @throws ActionUnauthorizedException When the target's level requires a signed-in connection and it is anonymous
     * @throws ActionForbiddenException When the declared or replaced target is ADMIN and the connection does not act as an admin
     * @throws HilosException Whatever writing the upload row, deleting a replaced file or the administrator lookup raises
     */
    private function declare(string $acceptKey, UploadInitActionDTO $dto): string
    {
        $target = $this->targets[$dto->target] ?? throw new ValidationException(self::MESSAGE_NOT_ACCEPTED);

        $userId = Hilos::$browser?->resolveActionUserId($acceptKey);
        $this->assertTargetAccess($target, $acceptKey, $userId);

        $uploads = Hilos::$rt->hilosUploads;
        $existing = $uploads->find($acceptKey, $dto->clientUploadId);
        if ($existing !== null && $existing->phase->isReceiving()) {
            throw new ValidationException(self::MESSAGE_IN_PROGRESS);
        }
        if ($existing !== null) {
            $this->assertNotHeld($existing);
        }
        $target->assertBrowserMutationAllowed($acceptKey, $dto->clientUploadId);
        if ($existing !== null) {
            if ($existing->target !== $dto->target) {
                $this->assertTargetAccess($this->targets[$existing->target], $acceptKey, $userId);
                $this->targets[$existing->target]->assertBrowserMutationAllowed($acceptKey, $dto->clientUploadId);
            }
            $this->forget($existing);
        }

        if ($uploads->countHoldingFiles($acceptKey) >= self::MAX_OPEN_UPLOADS_PER_CONNECTION) {
            throw new ValidationException(self::MESSAGE_TOO_MANY);
        }

        $declaration = new UploadDeclaration(
            acceptKey: $acceptKey,
            clientUploadId: $dto->clientUploadId,
            target: $dto->target,
            userId: $userId,
            filename: $dto->filename,
            mimeType: UploadMime::normalize($dto->mimeType),
            size: $dto->size,
        );
        foreach ($this->checks[$dto->target] as $check) {
            $refusal = $check->checkDeclared($declaration);
            if ($refusal !== null) {
                throw new ValidationException($refusal->message);
            }
        }

        try {
            $tmpIndex = $this->tmp()->create();
        } catch (FsException $unwritable) {
            $this->logAgentError("Cannot create the temporary file of upload {$dto->clientUploadId}: {$unwritable->getMessage()}");

            throw new ValidationException(self::MESSAGE_CANNOT_START);
        }

        $upload = $uploads->actions->open(
            $acceptKey,
            $dto->clientUploadId,
            $dto->target,
            $userId,
            $declaration->filename,
            $declaration->mimeType,
            $declaration->size,
            $tmpIndex,
        );
        $key = StateHilosUpload::keyFor($acceptKey, $dto->clientUploadId);
        $this->receivedBytes[$key] = 0;
        $this->writtenAt[$key] = microtime(true);
        $this->hashes[$key] = ContentHash::start();

        $this->sendState($acceptKey, UploadStateSignalData::fromUpload($upload));
        return $tmpIndex;
    }

    /**
     * Hands the named uploads over to the files library, or refuses them all.
     *
     * The owner of every file is whoever is signed in on the connection of the request now, not
     * whoever was when the upload was declared: a guest's draft published after signing in
     * becomes the file of the person signed in.
     *
     * Every upload is judged before any is touched, in the order the request names them, and the
     * first that does not pass refuses the whole request: nothing moves, and the answer goes
     * straight back to the asker. The uploads that pass leave their rows - their temporary files
     * stay, handed over - and go on to the library in one frame; each connection hears that its
     * upload is gone, as it would after a cancel.
     *
     * @param UploadPublishSignalData $request Publication request of the project
     * @throws DatabaseException When the registry cannot be read to judge a guest's draft for a duplicate
     * @throws RtActionsStateCollectionNullException When the uploads cannot be read to judge a guest's draft for a duplicate
     * @throws HilosException Whatever removing an upload row raises
     * @throws InvalidArgumentException When the answer, the state frame or the frame to the library cannot be named
     */
    private function handOver(UploadPublishSignalData $request): void
    {
        if (!Hilos::hasFeature(HilosFeature::FILES)) {
            $this->refuseHandOver($request, self::MESSAGE_FILES_NOT_KEPT);

            return;
        }

        $ownerUserId = Hilos::$browser?->resolveActionUserId($request->acceptKey);
        $uploads = [];
        foreach ($request->clientUploadIds as $clientUploadId) {
            $upload = Hilos::$rt->hilosUploads->find($request->acceptKey, $clientUploadId);
            $refusal = $upload === null ? self::MESSAGE_GONE : $this->refusalToHandOver($upload, $request->target, $ownerUserId);
            if ($refusal !== null) {
                $this->refuseHandOver($request, $refusal);

                return;
            }
            $uploads[] = $upload;
        }

        if ($this->targets[$request->target]->requiresUploadHoldForPublication()) {
            $holdId = null;
            foreach ($uploads as $upload) {
                if ($upload->phase !== UploadPhase::COMPLETE || $upload->uploadHoldId === null || $upload->uploadHoldId === ''
                    || $upload->uploadHoldDeadlineAt === null || $upload->uploadHoldDeadlineAt <= TimeHelper::nowMs()
                    || !$upload->uploadHoldApproved || ($holdId !== null && $upload->uploadHoldId !== $holdId)
                    || ($request->uploadHoldId !== null && $request->uploadHoldId !== $upload->uploadHoldId)
                ) {
                    $this->refuseHandOver($request, self::MESSAGE_NOT_APPROVED);

                    return;
                }
                $holdId = $upload->uploadHoldId;
            }
        }

        $files = [];
        foreach ($uploads as $upload) {
            $files[] = new FilePublishItemData(
                tmpIndex: $upload->tmpIndex,
                filename: $upload->filename,
                mimeType: $upload->detectedMimeType ?? $upload->mimeType,
                ownerUserId: $ownerUserId,
                contentHash: $upload->contentHash,
            );
        }

        foreach ($uploads as $upload) {
            $this->forgetMemory($upload);
            $upload->actions->handOver();
            $this->sendState($request->acceptKey, UploadStateSignalData::gone($upload->clientUploadId));
        }

        $this->sendToAgent(HilosSignalConstants::HILOS_FILE_PUBLISH, new FilePublishSignalData(
            acceptKey: $request->acceptKey,
            clientUploadIds: $request->clientUploadIds,
            visibility: $this->targets[$request->target]->visibility()->value,
            replySignal: $request->replySignal,
            files: $files,
            uploadHoldId: $request->uploadHoldId,
        ));
    }

    /**
     * Answers a publication request with a refusal; nothing has moved.
     *
     * @param UploadPublishSignalData $request Publication request of the project
     * @param string $error Sentence for the person
     * @throws InvalidArgumentException When the answer cannot be named
     */
    private function refuseHandOver(UploadPublishSignalData $request, string $error): void
    {
        $this->sendToAgent($request->replySignal, FilesPublishedSignalData::refused(
            $request->acceptKey, $request->clientUploadIds, $error, $request->uploadHoldId,
        ));
    }

    /**
     * Judges one upload named for publication, in the order the refusals are specified.
     *
     * A complete upload always has its file and its fingerprint; one that has lost either is as
     * gone as a failed one, and saying so keeps the asker from waiting on a frame that would
     * never be built.
     *
     * The owner is judged last. Nobody signed in keeps nothing. A draft another person declared
     * is gone for the one signed in now - the person reads that, and the agent's log keeps who
     * declared it and who is signed in. A guest's draft becomes the file of the one signed in,
     * so the target's duplicate check, which let it through on arrival with nobody to compare
     * with, judges it again for that person.
     *
     * @param HilosUpload $upload Upload the request names
     * @param string $target Upload target the request publishes for
     * @param ?int $ownerUserId Person signed in on the connection of the request now, null for a guest
     * @return ?string Sentence of the refusal, or null when the upload may be handed over
     * @throws DatabaseException When the registry cannot be read to judge a guest's draft for a duplicate
     * @throws RtActionsStateCollectionNullException When the uploads cannot be read to judge a guest's draft for a duplicate
     */
    private function refusalToHandOver(HilosUpload $upload, string $target, ?int $ownerUserId): ?string
    {
        if ($upload->phase === UploadPhase::FAILED) {
            return self::MESSAGE_GONE;
        }
        if ($upload->phase->isReceiving()) {
            return self::MESSAGE_NOT_FINISHED;
        }
        if ($upload->tmpIndex === null || $upload->contentHash === null) {
            return self::MESSAGE_GONE;
        }
        if ($upload->target !== $target) {
            return self::MESSAGE_OTHER_TARGET;
        }
        if ($ownerUserId === null) {
            return self::MESSAGE_SIGN_IN;
        }

        if ($upload->userId !== null) {
            if ($upload->userId === $ownerUserId) {
                return null;
            }
            $this->logAgentWarning(
                "Refused to publish upload {$upload->clientUploadId} of {$upload->acceptKey}: "
                    . "user {$upload->userId} declared it, user {$ownerUserId} is signed in now",
            );

            return self::MESSAGE_GONE;
        }

        foreach ($this->checks[$upload->target] as $check) {
            if (!$check instanceof DuplicateContentCheck) {
                continue;
            }
            $refusal = $check->checkOwner($upload, $ownerUserId);
            if ($refusal !== null) {
                return $refusal->message;
            }
        }

        return null;
    }

    /**
     * Drops one upload of the connection, if it still has it; a missing one is not an error.
     *
     * Only an ADMIN target judges the connection by its access level, as a declaration does. A connection
     * cancels an upload of any other level on its own, without asking who it is now: after a sign-out the
     * browser cancels the uploads it declared, and the server already takes that connection for a guest.
     *
     * @param string $acceptKey Acting connection accept key
     * @param UploadCancelActionDTO $dto Cancel of one upload
     * @throws ActionViewModeException When the upload's target is ADMIN and the connection is a viewer of the admin view mode
     * @throws ActionUnauthorizedException When the upload's target is ADMIN and the connection is anonymous with the admin view mode off
     * @throws ActionForbiddenException When the upload's target is ADMIN and the connection does not act as an admin
     * @throws HilosException Whatever removing the upload row, deleting its file or the administrator lookup raises
     */
    private function cancel(string $acceptKey, UploadCancelActionDTO $dto): void
    {
        $upload = Hilos::$rt->hilosUploads->find($acceptKey, $dto->clientUploadId);
        if ($upload === null) {
            return;
        }

        $target = $this->targets[$upload->target];
        if ($target->accessLevel() === PageAccessLevel::ADMIN) {
            $this->assertTargetAccess($target, $acceptKey, Hilos::$browser?->resolveActionUserId($acceptKey));
        }
        $this->assertNotHeld($upload);
        $target->assertBrowserMutationAllowed($acceptKey, $dto->clientUploadId);
        $this->forget($upload);
        $this->sendState($acceptKey, UploadStateSignalData::gone($dto->clientUploadId));
    }

    /**
     * Appends one chunk and moves the upload on: failed, complete, or progress when it is due.
     *
     * @param HilosUpload $upload Upload that is receiving
     * @param string $bytes Non-empty chunk bytes
     * @throws HilosException Whatever writing the upload row or deleting its file raises
     */
    private function receive(HilosUpload $upload, string $bytes): void
    {
        $key = StateHilosUpload::keyFor($upload->acceptKey, $upload->clientUploadId);
        $received = ($this->receivedBytes[$key] ?? $upload->receivedBytes) + strlen($bytes);
        if ($received > $upload->declaredSize) {
            $this->fail($upload, UploadFailureCode::SIZE_OVERFLOW, self::MESSAGE_OVERFLOW);

            return;
        }

        try {
            $this->tmp()[$upload->tmpIndex ?? throw new DirectoryNotFoundException('The upload has no temporary file')]
                ->append($bytes);
        } catch (FsException $unwritable) {
            $this->logAgentError("Cannot append to upload {$upload->clientUploadId} of {$upload->acceptKey}: {$unwritable->getMessage()}");
            $this->fail($upload, UploadFailureCode::WRITE_ERROR, self::MESSAGE_WRITE_ERROR);

            return;
        }
        $this->receivedBytes[$key] = $received;
        ($this->hashes[$key] ?? null)?->update($bytes);

        if ($received === $upload->declaredSize) {
            $this->finish($upload);

            return;
        }

        $now = microtime(true);
        if ($upload->phase === UploadPhase::READY || $now - ($this->writtenAt[$key] ?? 0.0) >= self::PROGRESS_MIN_INTERVAL_SECONDS) {
            $upload->actions->advance($received);
            $this->writtenAt[$key] = $now;
            $this->sendState($upload->acceptKey, UploadStateSignalData::fromUpload($upload));
        }
    }

    /**
     * Judges the whole received file and completes or fails the upload.
     *
     * Picture metadata is stripped before fingerprinting and sniffing. The fingerprint and the
     * sniffed type are written onto the row before the checks run, so every check - a
     * project's included - reads them there; the row does not become complete until they all
     * let it through.
     *
     * @param HilosUpload $upload Upload whose declared bytes have all arrived
     * @throws HilosException Whatever writing the upload row or deleting its file raises
     */
    private function finish(HilosUpload $upload): void
    {
        try {
            // TODO: the framework decides for every project that a received picture loses its
            // metadata (owner, HIL-1171). Stripping stays the default, but a project must be able
            // to keep it - a photo gallery whose value is the camera data - for instance per upload target.
            $metadata = $this->longOperation(
                'inspect upload metadata',
                max(1.0, ceil($upload->declaredSize / self::INSPECTION_FLOOR_BYTES_PER_SECOND)),
                fn (): ImageMetadataStripResult => $this->stripMetadata($upload),
            );
        } catch (AgentException | FsException $failure) {
            $this->logAgentError(
                "Cannot strip upload {$upload->clientUploadId} of {$upload->acceptKey}: {$failure->getMessage()}",
            );
            $this->fail($upload, UploadFailureCode::STORAGE_ERROR, self::MESSAGE_CANNOT_FINISH);

            return;
        }
        $hash = $metadata->outcome === ImageMetadataOutcome::STRIPPED
            ? ($metadata->contentHash ?? throw new LogicException('Stripped picture has no fingerprint'))
            : $this->fingerprint($upload);
        if ($hash === null) {
            $this->fail($upload, UploadFailureCode::STORAGE_ERROR, self::MESSAGE_CANNOT_FINISH);

            return;
        }

        $detected = null;
        if ($this->targets[$upload->target]->sniffsContent()) {
            $detected = $this->sniff($upload);
            if ($detected === null) {
                $this->fail($upload, UploadFailureCode::STORAGE_ERROR, self::MESSAGE_CANNOT_FINISH);

                return;
            }
        }
        $upload->actions->inspect($hash, $detected);

        foreach ($this->checks[$upload->target] as $check) {
            $refusal = $check->checkReceived($upload);
            if ($refusal !== null) {
                $this->fail($upload, $refusal->code, $refusal->message);

                return;
            }
        }

        $upload->actions->complete();
        $this->forgetMemory($upload);
        $this->sendState($upload->acceptKey, UploadStateSignalData::fromUpload($upload));
    }

    /**
     * Strips private picture metadata on arrival so the stored bytes, content hash, and duplicate
     * check agree even when someone downloads an original and uploads it again. This keeps the
     * work off the files library (docs/agents/architecture/uploads.md, "Picture Metadata").
     *
     * @param HilosUpload $upload Upload whose declared bytes have all arrived
     * @return ImageMetadataStripResult Cleaned bytes or a reason to keep the original
     * @throws FsException When reading, writing, replacing, or cleaning a temporary file fails
     * @throws LogicException When the output digest has already been finalized
     */
    private function stripMetadata(HilosUpload $upload): ImageMetadataStripResult
    {
        $tmp = $this->tmp();
        $source = $tmp[$upload->tmpIndex ?? throw new DirectoryNotFoundException('The upload has no temporary file')]->getPath();
        $result = ImageMetadataStripper::strip($source, $tmp);
        if ($result->outcome === ImageMetadataOutcome::MALFORMED) {
            $this->logAgentWarning(
                "Upload {$upload->clientUploadId} of {$upload->acceptKey} keeps its metadata: {$result->reason}",
            );
        }
        if ($result->outcome === ImageMetadataOutcome::STRIPPED) {
            $cleaned = $tmp[$result->tmpIndex ?? throw new LogicException('Stripped picture has no temporary file')];
            try {
                FsPath::move($cleaned->getPath(), $source);
            } catch (FsException $failure) {
                try {
                    $cleaned->unlink();
                } catch (FsException) {
                    // Keep the original replacement failure as the refusal.
                }
                throw $failure;
            }
            unset($this->hashes[StateHilosUpload::keyFor($upload->acceptKey, $upload->clientUploadId)]);
        }

        return $result;
    }

    /**
     * Takes the fingerprint of a received file, counted while its chunks arrived.
     *
     * An upload with no running fingerprint in memory should not occur - a row does not outlive
     * the start of the agent that opened it - and is fingerprinted from its file instead.
     *
     * @param HilosUpload $upload Upload whose file is whole
     * @return ?string Fingerprint, or null when the file could not be read
     */
    private function fingerprint(HilosUpload $upload): ?string
    {
        $key = StateHilosUpload::keyFor($upload->acceptKey, $upload->clientUploadId);
        $hash = $this->hashes[$key] ?? null;
        if ($hash !== null) {
            unset($this->hashes[$key]);

            return $hash->finish();
        }

        try {
            $path = $this->tmp()[$upload->tmpIndex ?? throw new DirectoryNotFoundException('The upload has no temporary file')]->getPath();

            return $this->longOperation(
                'fingerprint upload',
                max(1.0, ceil($upload->declaredSize / self::INSPECTION_FLOOR_BYTES_PER_SECOND)),
                static fn (): string => ContentHash::ofFile($path),
            );
        } catch (AgentException | FsException $unreadable) {
            $this->logAgentError("Cannot fingerprint upload {$upload->clientUploadId} of {$upload->acceptKey}: {$unreadable->getMessage()}");

            return null;
        }
    }

    /**
     * Reads the type of a received file from the head of its content.
     *
     * @param HilosUpload $upload Upload whose file is whole
     * @return ?string Detected type, or null when the file could not be read
     */
    private function sniff(HilosUpload $upload): ?string
    {
        try {
            $path = $this->tmp()[$upload->tmpIndex ?? throw new DirectoryNotFoundException('The upload has no temporary file')]
                ->getPath();
            $head = FsPath::readWith($path, static fn($handle): string|false => fread($handle, self::SNIFF_HEAD_BYTES));
        } catch (FsException $unreadable) {
            $this->logAgentError("Cannot read upload {$upload->clientUploadId} of {$upload->acceptKey}: {$unreadable->getMessage()}");

            return null;
        }

        if ($head === false) {
            $this->logAgentError("Cannot read upload {$upload->clientUploadId} of {$upload->acceptKey}");

            return null;
        }

        $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer($head);

        return $detected === false ? null : $detected;
    }

    /**
     * Fails the upload, deleting its file, and tells its connection.
     *
     * @param HilosUpload $upload Upload that fails
     * @param string $code Stable error code
     * @param string $message Sentence shown to the person
     * @throws HilosException Whatever writing the upload row or deleting its file raises
     */
    private function fail(HilosUpload $upload, string $code, string $message): void
    {
        $upload->actions->fail($code, $message);
        $this->forgetMemory($upload);
        $this->sendState($upload->acceptKey, UploadStateSignalData::fromUpload($upload));
    }

    /**
     * Removes one upload with its file and what this agent remembers about it.
     *
     * @param HilosUpload $upload Upload to drop
     * @throws HilosException Whatever removing the upload row or deleting its file raises
     */
    private function forget(HilosUpload $upload): void
    {
        $upload->actions->forgetWithFile();
        $this->forgetMemory($upload);
    }

    /**
     * Drops every upload with its file and tells each connection still here that its upload is gone.
     *
     * @throws HilosException Whatever wiping the collection and its files raises
     * @throws InvalidArgumentException When the state frame cannot be named
     * @throws NativeLogicException When the runtime item factory rejects an upload
     */
    private function dropAllAndNotify(): void
    {
        $connections = Hilos::$rt->connectionsSource();
        foreach (Hilos::$rt->hilosUploads->actions->clearAllWithFiles() as $upload) {
            if ($connections === null || $connections->get($upload->acceptKey) !== null) {
                $this->sendState($upload->acceptKey, UploadStateSignalData::gone($upload->clientUploadId));
            }
        }
    }

    /**
     * @param HilosUpload $upload Upload that no longer receives
     */
    private function forgetMemory(HilosUpload $upload): void
    {
        $key = StateHilosUpload::keyFor($upload->acceptKey, $upload->clientUploadId);
        unset($this->receivedBytes[$key], $this->writtenAt[$key], $this->hashes[$key]);
    }

    /**
     * Sends one connection the state of one of its uploads.
     *
     * @param string $acceptKey Connection the upload belongs to
     * @param UploadStateSignalData $state Whole state, or the gone frame
     * @throws InvalidArgumentException When the state frame cannot be named
     */
    private function sendState(string $acceptKey, UploadStateSignalData $state): void
    {
        $this->sendToUser(HilosSignalConstants::HILOS_UPLOAD_STATE, $acceptKey, $state);
    }

    /**
     * @return FsTmpDirectory The tmp directory the chunks are kept in
     * @throws DirectoryNotFoundException When the project configures no FS context or no tmp directory
     */
    private function tmp(): FsTmpDirectory
    {
        return (Hilos::$fs ?? throw new DirectoryNotFoundException('FS context is not configured'))->getTmp();
    }

    /**
     * Lists the checks of one target in the order they run: size, declared type, the storage
     * limit where the project keeps files, content, the project's.
     *
     * @param AbstractUploadTarget $target Target to check for
     * @return list<UploadCheckInterface> Its checks
     */
    private function checksOf(AbstractUploadTarget $target): array
    {
        $checks = [
            new SizeLimitCheck($target),
            new DeclaredMimeCheck($target->acceptedMimeTypes()),
        ];
        if (Hilos::hasFeature(HilosFeature::FILES)) {
            $checks[] = new StorageLimitCheck();
        }
        if ($target->sniffsContent() && $target->acceptedMimeTypes() !== []) {
            $checks[] = new AllowedContentCheck($target->acceptedMimeTypes());
        }

        return [...$checks, ...$target->extraChecks()];
    }
}
