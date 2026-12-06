<?php

declare(strict_types=1);

namespace Hilos\Notification\Library;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\Command\AbstractLibraryCommands;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\DeferredNoticesSentSignalData;
use Hilos\Backup\DeferredQueueHandover;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Exception\EmptyValueException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\Exception\FramePopOrderException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\HandoverGatekeeperTrait;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\TableNotActivatedException;
use Hilos\Database\Object\Collection\NotificationDeliveries as ObjectNotificationDeliveries;
use Hilos\Database\Object\Collection\Notifications as ObjectNotifications;
use Hilos\Database\Object\Item\Notification as ObjectNotification;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\View\Item\Notification;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Notification\Delivery\AbstractDeliveryChannelAgent;
use Hilos\Notification\Delivery\DeliveryOwnerResolver;
use Hilos\Notification\Delivery\DTO\NotificationDeliveryRetrySignalData;
use Hilos\Notification\Delivery\NotificationDispatcher;
use Hilos\Notification\DeferredNotificationQueue;
use Hilos\Notification\DTO\DeferredNotificationHandoverSignalData;
use Hilos\Notification\DTO\DeliveryRetrySignalData;
use Hilos\Notification\DTO\NotificationChannelPreferenceActionDTO;
use Hilos\Notification\DTO\NotificationCreatedSignalData;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\DTO\NotificationMarkAllReadPayloadDTO;
use Hilos\Notification\DTO\NotificationMarkReadPayloadDTO;
use Hilos\Notification\HilosNotifier;
use Hilos\Notification\NotificationAction;
use Hilos\Notification\NotificationCommandConstants;
use Hilos\Notification\NotificationDraft;
use Hilos\Notification\NotificationGroup;
use Hilos\Notification\NotificationPreferenceAction;
use Hilos\Notification\NotificationSeverity;
use Hilos\Notification\NotificationSignalName;
use Hilos\Pages\Communications\AbstractHilosCommunicationsDeliveriesPage;
use Hilos\Push\DTO\PushSubscribeActionDTO;
use Hilos\Push\DTO\PushRemoveActionDTO;
use Hilos\Push\DTO\PushUnsubscribeActionDTO;
use Hilos\Push\PushSubscriptionAction;
use Hilos\Push\PushSubscriptionIdentity;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Users\AddressablePerson;
use Hilos\Users\DTO\UserNotificationChannelSetSignalData;
use Hilos\Users\DTO\UserNotificationReadSignalData;
use Hilos\Users\DTO\UserNotificationTestCleanupSignalData;
use Hilos\Users\DTO\UserPushReleaseDoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use Hilos\Users\DTO\UserPushRemoveSignalData;
use Hilos\Users\DTO\UserPushSubscribeSignalData;
use Hilos\Users\DTO\UserPushUnsubscribeSignalData;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use Hilos\WiringRefusal;
use Throwable;

/**
 * The notifications library: creation and the operations over the set live here, an edit of one
 * person is that person's agent's, and the channel settings are only read (HIL-771, HIL-1408).
 *
 * An entity library in the sense of docs/agents/architecture/entity-libraries.md, and the
 * third one in code after users (HIL-622) and sessions (HIL-710). What it writes is the
 * notification rows it creates, the delivery journal and the browsers' push endpoints, together
 * with the ceremony that fills a new letter: write the row, tell the recipient's open tabs, hand
 * the row to the channels.
 *
 * Marking a letter read, choosing a channel and dropping a device are judged here and written by
 * the person's agent. The channel settings are read at emit time and never claimed.
 *
 * Before it existed the notification tables had no owner at all. {@see HilosNotifier} was
 * declared a seam "any process calls", which held only while the process that called it also
 * happened to host an agent claiming those tables - true by accident of placement, never by
 * design, and the defect this library closes. The emit seam is now a door: it sends
 * {@see HilosSignalConstants::HILOS_NOTIFICATION_EMIT} here and the write happens in one
 * place.
 *
 * It is abstract by convention alone, like {@see AbstractSessionsLibraryAgent} and
 * {@see AbstractUsersLibraryAgent}: every Hilos agent is mounted through a concrete class in the
 * project's registry. Unlike theirs, its project half is empty - no claim over a project's own
 * tables, no rows of its own to add - so a subclass usually adds nothing but its name.
 *
 * The library creates delivery rows and nothing more of them: an admin retry is passed on to the
 * channel or shard that owns the row ({@see AbstractDeliveryChannelAgent}), which resets it, as it
 * updates its own attempts and removes its expired terminal rows; retention never runs through this
 * library.
 */
abstract class AbstractNotificationsLibraryAgent extends AbstractAgent
{
    use HandoverGatekeeperTrait;

    /**
     * Creating a notification and its delivery rows, and a push subscription brought into being.
     *
     * Nothing may write a framework collection until somebody says who owns it, so a project that
     * never registers this agent simply has no notifications - rather than notifications written
     * in whichever process happened to hold the owner of something else.
     *
     * An edit of one person's own rows is not here. Marking read, choosing a channel and removing
     * a device are that person's agent's. The channel settings are not claimed at all: this
     * library only reads them ({@see self::READS_DB}).
     *
     * Delivery rows are only created here. Their channel or shard updates attempts, resets a
     * failed row an admin retries and removes expired terminal rows; this library has neither an
     * Update nor a Remove grant over them. Push subscriptions are likewise only created here:
     * renewal, expiry and removal belong to the personal owner, and an endpoint another person
     * holds is first released by that person's agent, so the row this library creates is always a
     * new one (HIL-1906).
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::notifications => [TruthSourceOperation::Add],
        HilosDbContext::notificationDeliveries => [TruthSourceOperation::Add],
        HilosDbContext::pushSubscriptions => [TruthSourceOperation::Add],
    ];

    /**
     * Channel settings, read while a letter is sent and written by the person's agent (HIL-1408).
     *
     * A declared read of this library, not a process-wide one: the dispatcher asks whether a
     * recipient muted a channel while this library is the one emitting
     * ({@see NotificationDispatcher}).
     *
     * @var list<string>
     */
    public const array READS_DB = [HilosDbContext::notificationPreferences];

    public const string AGENT_TYPE = HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY;

    /**
     * The frames this library is addressed by.
     *
     * Routing takes the destination from whoever declares a name here, so the first line IS
     * the move: an emit that used to be a write in the calling worker is now a frame that
     * arrives where the tables are owned.
     *
     * The second is the admin retry, and it arrives as a frame for a different reason: the
     * action stayed on {@see AbstractHilosCommunicationsDeliveriesPage}, because the ADMIN
     * level closing it lives on a page and an agent action has none. So that page keeps the
     * door, this library names the row's owner, and the retry crosses on to it.
     *
     * The third is sent by {@see BackupAgent} (HIL-846): the letters a restore left while nobody
     * could be told, offered from the backup directory they were written to, because in a cluster
     * that directory need not be on this library's node.
     * {@see HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT} is absent: it is the receipt this
     * library sends back, and the backup agent declares it.
     * The fourth is the person's agent answering a write this library forwarded (HIL-1408):
     * the browser action waiting on it is resumed here.
     * The fifth is the prior owner of a push endpoint answering the release this library asked
     * for (HIL-1906): the subscribe waiting on it is resumed here from the request it carries.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_NOTIFICATION_EMIT => NotificationEmitSignalData::class,
        HilosSignalConstants::HILOS_DELIVERY_RETRY => DeliveryRetrySignalData::class,
        HilosSignalConstants::HILOS_NOTIFICATION_HANDOVER => DeferredNotificationHandoverSignalData::class,
        HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE => HandoverAnswerSignalData::class,
        HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE => UserPushReleaseDoneSignalData::class,
    ];

    /**
     * The page-independent controls of a person's own notifications, by wire name (HIL-771).
     *
     * Every one of them used to be a page action: the first two on the notification centre,
     * the last three on a project's profile page. What they have in common is what moved them
     * - they are judged here, and the five that edit one person's rows are written by that
     * person's agent; a new device is created here, and a known one is renewed by its owner. None needs the page
     * it was declared on: the recipient is resolved from the ACTING connection, never from the
     * payload, so a client can only ever mark, mute or subscribe for itself.
     *
     * The wire names are unchanged, which is what keeps the frontend out of this move
     * entirely: the router picks an action's destination by name, so a name declared here is
     * simply routed to this agent instead of to whichever page hosted it.
     */
    public const array AGENT_ACTIONS = [
        NotificationAction::MARK_READ => NotificationMarkReadPayloadDTO::class,
        NotificationAction::MARK_ALL_READ => NotificationMarkAllReadPayloadDTO::class,
        NotificationPreferenceAction::CHANNEL_SET => NotificationChannelPreferenceActionDTO::class,
        PushSubscriptionAction::SUBSCRIBE => PushSubscribeActionDTO::class,
        PushSubscriptionAction::UNSUBSCRIBE => PushUnsubscribeActionDTO::class,
        PushSubscriptionAction::REMOVE => PushRemoveActionDTO::class,
    ];

    /**
     * All six, because all six are about somebody's own notifications.
     *
     * The pages they came off were closed by {@see PageAccessLevel::AUTHENTICATED}, which
     * gated their actions along with the subscription. An agent action carries no page level,
     * so without this list the whole set would have opened to a guest the moment it moved -
     * and a guest reaching them would not merely be refused deeper in, since each handler
     * resolves its user from the connection and an anonymous one has none.
     */
    public const array AUTH_ACTIONS = [
        NotificationAction::MARK_READ,
        NotificationAction::MARK_ALL_READ,
        NotificationPreferenceAction::CHANNEL_SET,
        PushSubscriptionAction::SUBSCRIBE,
        PushSubscriptionAction::UNSUBSCRIBE,
        PushSubscriptionAction::REMOVE,
    ];

    /**
     * The test-only emit, mounted here because this is where an emit happens now (HIL-771).
     *
     * It stood on {@see AbstractHilosIndexAgent} for exactly one reason - there was no
     * notification-owned agent to put it on - and the reason is gone. The wire name and the
     * reply are unchanged, including the id: the caller is answered by the agent that wrote
     * the row, so it can still report which one it wrote.
     *
     * What keeps the emit off a production node is its `test:` prefix, which the command
     * socket reads through {@see TestOnlyCommandRegistry}: the socket authenticates nobody,
     * so the name has to say what the command may do.
     */
    public const array AGENT_COMMANDS = [
        CliCommands::NOTIFICATION_TEST_EMIT,
        CliCommands::NOTIFICATION_TEST_INSPECT,
        CliCommands::NOTIFICATION_TEST_CLEANUP,
    ];

    /**
     * @var array<string, true> Ids of the handed-over batches this instance has applied, so a
     *     repeated frame of one is answered and not applied again
     */
    private array $appliedHandoverBatches = [];

    /**
     * @param NotificationDispatcher $dispatcher Channel-delivery dispatcher this library fans through
     */
    public function __construct(
        private readonly NotificationDispatcher $dispatcher = new NotificationDispatcher(),
    ) {
    }

    /**
     * The library holds nothing across a stop: its state is the four collections above, which
     * outlive the process that owns them, and the ids of the applied handed-over batches, which die
     * with the instance intentionally - a restart between two frames of one batch applies it again,
     * a cost the handover design accepts (P-318).
     */
    public function onStop(): void
    {
    }

    /**
     * Writes what another process asked this library to write.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one this library declares
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws HilosException When the notification cannot be written or delivered
     * @throws InvalidArgumentException When the retry ask or refusal, or a hand-over receipt, cannot be named or queued
     * @throws FramePopOrderException When a resumed subscribe leaves the execution frame stack imbalanced
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_NOTIFICATION_EMIT:
                $notice = $data->data;
                if (!$notice instanceof NotificationEmitSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, NotificationEmitSignalData::class, $notice);
                }
                $this->emit($notice->toDraft());

                return;

            case HilosSignalConstants::HILOS_NOTIFICATION_HANDOVER:
                $handover = $data->data;
                if (!$handover instanceof DeferredNotificationHandoverSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DeferredNotificationHandoverSignalData::class, $handover);
                }
                $this->emitHandedOverNotices($handover);

                return;

            case HilosSignalConstants::HILOS_DELIVERY_RETRY:
                $retry = $data->data;
                if (!$retry instanceof DeliveryRetrySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DeliveryRetrySignalData::class, $retry);
                }
                $this->retryDelivery($retry);

                return;

            case HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE:
                $answer = $data->data;
                if (!$answer instanceof HandoverAnswerSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, HandoverAnswerSignalData::class, $answer);
                }
                $this->answerHandover($answer);

                return;

            case HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE:
                $done = $data->data;
                if (!$done instanceof UserPushReleaseDoneSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, UserPushReleaseDoneSignalData::class, $done);
                }
                $this->resumeRelease($done);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Passes one admin retry on to the channel or shard that owns the delivery row (HIL-1910).
     *
     * The library writes nothing here. It reads the identity the row was saved with, asks
     * {@see DeliveryOwnerResolver::forRetry()} whose row that is now, and sends the owner a
     * {@see NotificationDeliveryRetrySignalData} carrying that snapshot and the admin's request
     * unchanged; the owner judges the row, resets it and answers the page itself
     * ({@see AbstractDeliveryChannelAgent}). Whether the row is failed is the owner's question,
     * asked of the row it is about to write, not of anything read here.
     *
     * The library answers only a request it could not pass on - a row that is not there, a channel
     * with no owner to take it - and once the ask has left it owes the page nothing: one answer per
     * request, from whichever side ends it. Neither refusal is an exception - the request came in
     * as a frame, and a throw here would answer the page with silence.
     *
     * @param DeliveryRetrySignalData $retry Which delivery to retry, and who is waiting
     * @throws InvalidArgumentException When the ask or the refusal cannot be named or queued
     */
    private function retryDelivery(DeliveryRetrySignalData $retry): void
    {
        $refusal = $this->passRetryOn($retry);
        if ($refusal !== null) {
            $this->sendToAgent($retry->replySignal, HandoverAnswerSignalData::to($retry, $refusal));
        }
    }

    /**
     * Addresses the retry to the current owner of the saved row, or says why it cannot be.
     *
     * The ask is built inside the judgement and sent outside it, so a failure to queue it is not
     * mistaken for a refusal the page would then be told on top of the owner's answer. An expected
     * refusal is said; a failure becomes the refusal a page may read, and one held back from the
     * page is logged here.
     *
     * @param DeliveryRetrySignalData $retry Which delivery to retry, and who is waiting
     * @return ?ActionRefusal Why the retry was not passed on, or null when the owner has it
     * @throws InvalidArgumentException When the ask cannot be named or queued
     */
    private function passRetryOn(DeliveryRetrySignalData $retry): ?ActionRefusal
    {
        try {
            $saved = Hilos::$db->notificationDeliveries->readIdentity($retry->deliveryId);
            if ($saved === null) {
                return ActionRefusal::said("Unknown delivery: {$retry->deliveryId}");
            }
            $owner = DeliveryOwnerResolver::forRetry($saved);
            $descriptor = Hilos::notificationChannelRegistryClass()::get($saved->channel);
            if ($owner === null || $descriptor === null) {
                return ActionRefusal::said('Delivery channel is unavailable');
            }
            $ask = new NotificationDeliveryRetrySignalData(
                $saved->deliveryId,
                $saved->notificationId,
                $saved->channel,
                $saved->routingKey,
                $owner->index === null ? null : (int)$owner->index,
                $retry->replySignal,
                $retry->acceptKey,
                $retry->requestId,
                $retry->action,
                $retry->successMessage,
            );
        } catch (WiringRefusal $refusal) {
            // Answered rather than raised, like the failures below: the page waits on this answer. The
            // refusal's own words name a collection nobody here reads, so they ride only as the detail.
            return $this->retryFailure($retry, $refusal);
        } catch (Throwable $e) {
            return $this->retryFailure($retry, $e);
        }

        $this->sendToAgent($descriptor->retrySignalName(), $ask);

        return null;
    }

    /**
     * Reduces a retry that failed before it was passed on to the refusal the page may read.
     *
     * @param DeliveryRetrySignalData $retry Request that failed
     * @param Throwable $e Failure raised while reading the row or naming its owner
     * @return ActionRefusal Refusal to answer the page with
     */
    private function retryFailure(DeliveryRetrySignalData $retry, Throwable $e): ActionRefusal
    {
        $refusal = ActionRefusal::fromThrowable($e);
        if ($refusal->isInternal()) {
            $this->logAgentError("Delivery retry failed for #{$retry->deliveryId}: {$e->getMessage()}");
        }

        return $refusal;
    }

    /**
     * Persists a notification, fans it live to the recipient's connections, and dispatches channels.
     *
     * The body {@see HilosNotifier::emit()} used to run in whatever worker called it, moved
     * here whole and in the same order: the durable row first, then the live in-app frame to
     * the recipient's group, then the channel fan. Persistence is authoritative and the live
     * frame is a convenience - a recipient who was offline at emit time recovers the state
     * from the unread count.
     *
     * @param NotificationDraft $draft The notification to persist and deliver
     * @return int The persisted notification id
     * @throws EmptyValueException When the draft type or title is empty
     * @throws DatabaseException When the notification cannot be persisted
     * @throws LogicException When the notifications object collection is unavailable
     * @throws InvalidArgumentException When the live or channel signal cannot be named or queued
     * @throws SettingException When the settings accessor refuses a channel's enablement key
     * @throws DbCollectionNotReadableException When nothing here reads the notifications, deliveries or preferences collection, or its readiness is
     *   on its way
     * @throws HilosException When channel dispatch refuses delivery creation, pool configuration or the handoff payload
     */
    public function emit(NotificationDraft $draft): int
    {
        $severity = NotificationSeverity::isValid($draft->severity)
            ? $draft->severity
            : NotificationSeverity::INFO;

        $notification = $this->notifications()->createFor(
            $draft->userId,
            $draft->type,
            $severity,
            $draft->title,
            $draft->body,
            $this->encodeData($draft->data),
        );

        $id = $notification->id;
        if ($id === null) {
            throw new DatabaseException('Notification insert did not assign an id');
        }

        $this->fan(
            $draft->userId,
            NotificationSignalName::CREATED,
            $this->rowFor($notification),
        );

        $this->dispatcher->dispatch($notification, $draft->channels);

        return $id;
    }

    /**
     * Maps a persisted notification to its client row (the CREATED signal shape).
     *
     * @param ObjectNotification $notification Persisted notification
     * @return NotificationCreatedSignalData Client row for the live signal
     */
    protected function rowFor(ObjectNotification $notification): NotificationCreatedSignalData
    {
        return new NotificationCreatedSignalData(
            id: $notification->id ?? 0,
            userId: $notification->userId,
            type: $notification->type,
            severity: $notification->severity,
            title: $notification->title,
            body: $notification->body,
            data: $notification->decodedData(),
            readAt: $notification->readAt,
            createdAt: $notification->createdAt,
        );
    }

    /**
     * Sends the letters a restore left while this library could not be told (HIL-771), from the
     * batch the agent holding them handed over (HIL-846).
     *
     * A restore emits with the node frozen or the daemon down, so its drafts wait in
     * {@see DeferredNotificationQueue} and {@see BackupAgent} offers them here until this library
     * answers. The library never reads that file itself: it lies on the disk of the node that ran
     * the restore, and in a cluster this library may run on another.
     *
     * Contained on purpose, one letter at a time: the drafts come from a restore that has already
     * happened. A letter that cannot be sent is logged and counted as dropped, and the next one is
     * tried. The receipt goes back after every pass, whatever became of each letter - the batch is
     * this library's once it has been through here, and unanswered it would be offered forever.
     *
     * A frame of a batch this instance has already applied sends no letters and only answers with
     * a receipt carrying two zeros; letters that could not be sent on the first pass are not
     * retried by the repeat - the batch is this library's once it has been through here. The
     * delivery and deduplication contract is described in {@see DeferredQueueHandover}.
     *
     * @param DeferredNotificationHandoverSignalData $handover The batch and the id its receipt names
     * @throws InvalidArgumentException When the receipt cannot be named
     */
    private function emitHandedOverNotices(DeferredNotificationHandoverSignalData $handover): void
    {
        if (isset($this->appliedHandoverBatches[$handover->batch])) {
            $this->sendToAgent(
                HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT,
                new DeferredNoticesSentSignalData($handover->batch, 0, 0),
            );
            return;
        }

        $sent = 0;
        $dropped = 0;
        foreach ($handover->notifications as $draft) {
            try {
                $this->emit($draft);
                $sent++;
            } catch (Throwable $e) {
                $dropped++;
                $this->logAgentError(
                    "Deferred notification for userId={$draft->userId} could not be sent: {$e->getMessage()}",
                );
            }
        }

        $this->appliedHandoverBatches[$handover->batch] = true;

        $this->sendToAgent(
            HilosSignalConstants::BACKUP_AGENT_NOTICES_SENT,
            new DeferredNoticesSentSignalData($handover->batch, $sent, $dropped),
        );
    }

    /**
     * Runs one of the six owned controls and answers the surface that submitted it.
     *
     * Five of them judge the ask and hand the write to the person's agent; the ack waits on
     * that agent's answer. The sixth, subscribing a device, creates the row here only for an
     * endpoint nobody holds; otherwise it waits on the agent of whoever holds it. The refusals of
     * a bad payload are the same objects thrown in the same order, so what a client sees on one
     * has not moved.
     *
     * @param string $acceptKey Accept key of the connection that submitted
     * @param string $action Owned action name from {@see AGENT_ACTIONS}
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Always null: these actions answer with the framework ack alone
     * @throws AgentUnknownActionException When the action is not one this library owns
     * @throws InvalidActionPayloadException When the payload does not match the action name
     * @throws ValidationException When the payload names no channel, endpoint or known notification
     * @throws ItemNotFoundForUpdateException When the acting connection has no resolvable user
     * @throws HilosException When a routed mutation fails
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case NotificationAction::MARK_READ:
                if (!$dto instanceof NotificationMarkReadPayloadDTO) {
                    throw new InvalidActionPayloadException($action, NotificationMarkReadPayloadDTO::class, $dto);
                }
                $this->markRead($acceptKey, $dto);

                break;

            case NotificationAction::MARK_ALL_READ:
                if (!$dto instanceof NotificationMarkAllReadPayloadDTO) {
                    throw new InvalidActionPayloadException($action, NotificationMarkAllReadPayloadDTO::class, $dto);
                }
                $this->markAllRead($acceptKey);

                break;

            case NotificationPreferenceAction::CHANNEL_SET:
                if (!$dto instanceof NotificationChannelPreferenceActionDTO) {
                    throw new InvalidActionPayloadException(
                        $action,
                        NotificationChannelPreferenceActionDTO::class,
                        $dto,
                    );
                }
                $this->setChannelPreference($acceptKey, $dto);

                break;

            case PushSubscriptionAction::SUBSCRIBE:
                if (!$dto instanceof PushSubscribeActionDTO) {
                    throw new InvalidActionPayloadException($action, PushSubscribeActionDTO::class, $dto);
                }
                $this->subscribePush($acceptKey, $dto);

                break;

            case PushSubscriptionAction::UNSUBSCRIBE:
                if (!$dto instanceof PushUnsubscribeActionDTO) {
                    throw new InvalidActionPayloadException($action, PushUnsubscribeActionDTO::class, $dto);
                }
                $this->unsubscribePush($acceptKey, $dto);

                break;

            case PushSubscriptionAction::REMOVE:
                if (!$dto instanceof PushRemoveActionDTO) {
                    throw new InvalidActionPayloadException($action, PushRemoveActionDTO::class, $dto);
                }
                $this->removePush($acceptKey, $dto);

                break;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }

        return null;
    }

    /**
     * Answers test emit, exact inspection and terminal cleanup on the command channel.
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused; the routing is on $data->command)
     * @throws InvalidArgumentException When the command reply carries an empty correlation id
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        switch ($data->command) {
            case CliCommands::NOTIFICATION_TEST_EMIT:
                $this->handleNotificationEmit($data);

                return;

            case CliCommands::NOTIFICATION_TEST_INSPECT:
            case CliCommands::NOTIFICATION_TEST_CLEANUP:
                $this->handleNotificationTestSubject($data);

                return;

            default:
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
        }
    }

    /**
     * Reads one exact test subject, or hands its deletion to the recipient's owner.
     *
     * @param CommandRequestDTO $data Generic command carrying the recipient and exact title
     * @throws InvalidArgumentException When the command reply cannot be queued
     */
    private function handleNotificationTestSubject(CommandRequestDTO $data): void
    {
        try {
            if (!NonProductionGate::admitted()) {
                throw new ValidationException('Notification inspection and cleanup are test-only.');
            }
            $userId = $data->payload[NotificationCommandConstants::FIELD_USER_ID] ?? null;
            $title = $data->payload[NotificationCommandConstants::FIELD_TITLE] ?? null;
            if (!is_int($userId) || $userId <= 0 || !is_string($title) || count($data->payload) !== 2) {
                throw new InvalidFormatException('Notification test commands need exactly a positive userId and a string title');
            }
            $notification = $this->notificationTestSubject($userId, $title);
            if ($data->command === CliCommands::NOTIFICATION_TEST_CLEANUP) {
                if ($notification === null) {
                    $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [NotificationCommandConstants::FIELD_DELETED => false]));

                    return;
                }
                $this->sendToAgent(HilosSignalConstants::HILOS_USER_NOTIFICATION_TEST_CLEANUP, new UserNotificationTestCleanupSignalData(
                    $userId,
                    $notification->id,
                    $title,
                    $data->correlationId,
                ), $data->commandAttemptId);

                return;
            }
            $deliveries = [];
            $queuedChannels = [];
            if ($notification !== null) {
                foreach (Hilos::$db->notificationDeliveries->whereColumnIs('notification_id', $notification->id) as $delivery) {
                    $deliveries[] = [
                        NotificationCommandConstants::FIELD_DELIVERY_ID => $delivery->id,
                        NotificationCommandConstants::FIELD_CHANNEL => $delivery->channel,
                        NotificationCommandConstants::FIELD_STATUS => $delivery->status,
                    ];
                    $queuedChannels[] = $delivery->channel;
                }
            }
            $reply = CommandReplyDTO::ok($data->correlationId, [
                NotificationCommandConstants::FIELD_NOTIFICATION_ID => $notification?->id,
                NotificationCommandConstants::FIELD_QUEUED_CHANNELS => array_values(array_unique($queuedChannels)),
                NotificationCommandConstants::FIELD_DELIVERIES => $deliveries,
            ]);
        } catch (WiringRefusal $failure) {
            $reply = CommandReplyDTO::error($data->correlationId, $failure->getMessage());
        } catch (Throwable $failure) {
            $reply = CommandReplyDTO::error($data->correlationId, $failure->getMessage());
        }
        $this->replyToCommand($reply);
    }

    /**
     * @param int $userId Recipient whose bounded DB set is read
     * @param string $title Exact title, compared without collation folding
     * @return ?Notification The sole matching row, or null when absent
     * @throws ValidationException When more than one notification matches
     * @throws HilosException When the recipient's rows cannot be read
     */
    private function notificationTestSubject(int $userId, string $title): ?Notification
    {
        $match = null;
        foreach (Hilos::$db->notifications->whereColumnIs('user_id', $userId) as $notification) {
            if ($notification->title !== $title) {
                continue;
            }
            if ($match !== null) {
                throw new ValidationException('More than one notification matches the test recipient and title');
            }
            $match = $notification;
        }

        return $match;
    }

    /**
     * Emits one notification from the payload and reports what it produced (HIL-514).
     *
     * The whole point is still that this runs in a worker - the emit writes the durable row,
     * fans the live in-app signal and dispatches channels exactly as a product caller would,
     * which a CLI process could not do. What changed with the move is only which worker: the
     * one that owns the tables, so the reply's id names a row this agent wrote itself.
     *
     * The queued channels are read back from the delivery journal rather than assumed from the
     * dispatch, so the reply reports what the database holds - the difference between "no
     * channel was queued at all" and "the channel was queued and its agent did not deliver".
     *
     * A failed emit and a failed read-back are answered apart on purpose: the second means the
     * notification does exist, and reporting it as an emit failure would send a caller looking
     * for a row that is already there.
     *
     * @param CommandRequestDTO $data Command request carrying the draft fields
     * @throws InvalidArgumentException When the command reply carries an empty correlation id
     */
    private function handleNotificationEmit(CommandRequestDTO $data): void
    {
        $payload = $data->payload;
        $userId = $payload[NotificationCommandConstants::FIELD_USER_ID] ?? null;
        $type = $payload[NotificationCommandConstants::FIELD_TYPE] ?? null;
        $title = $payload[NotificationCommandConstants::FIELD_TITLE] ?? null;
        if (!is_int($userId) || $userId <= 0 || !is_string($type) || $type === '' || !is_string($title) || $title === '') {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Emit needs a positive userId and a non-empty type and title',
            ));

            return;
        }

        $severity = $payload[NotificationCommandConstants::FIELD_SEVERITY] ?? null;
        $body = $payload[NotificationCommandConstants::FIELD_BODY] ?? null;
        $channels = $payload[NotificationCommandConstants::FIELD_CHANNELS] ?? null;

        try {
            $notificationId = $this->emit(new NotificationDraft(
                userId: $userId,
                type: $type,
                title: $title,
                severity: is_string($severity) ? $severity : NotificationSeverity::INFO,
                body: is_string($body) ? $body : null,
                channels: is_array($channels) && $channels !== []
                    ? array_values(array_map(strval(...), $channels))
                    : null,
            ));
        } catch (Throwable $e) {
            // Deliberately does not claim nothing was written: the emit persists the row and
            // fans the in-app signal before it dispatches channels, so a failure here can
            // still leave a notification behind, and a caller told otherwise would retry.
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'Emit did not complete (a notification may already exist): ' . $e->getMessage(),
            ));

            return;
        }

        try {
            $queued = $this->queuedChannels($notificationId);
        } catch (Throwable $e) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                "Notification {$notificationId} was emitted, but its deliveries are unreadable: {$e->getMessage()}",
            ));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            NotificationCommandConstants::FIELD_NOTIFICATION_ID => $notificationId,
            NotificationCommandConstants::FIELD_QUEUED_CHANNELS => $queued,
        ]));
    }

    /**
     * An agent has no page level, so a refusal never carries an administrator's detail.
     *
     * @param string $acceptKey Connection the answer goes to (unused: no page proves an admin here)
     * @return bool Always false
     */
    private function detailAllowed(string $acceptKey): bool
    {
        return false;
    }

    /**
     * Judges one mark-read and hands the write to the person's agent.
     *
     * The row is resolved and ownership-checked against the acting connection's own user, so
     * a client can never mark another user's notification read - the same two checks in the
     * same order the notification centre ran them in before the move. The write itself is the
     * person's agent's.
     *
     * @param string $acceptKey Acting connection accept key
     * @param NotificationMarkReadPayloadDTO $dto Mark-read payload (notification id)
     * @throws ItemNotFoundForUpdateException When the connection has no resolvable user, or there is no such person
     * @throws ValidationException When the notification is missing or owned by another user, or the account was merged
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     * @throws InvalidFormatException When the person id is not positive
     */
    private function markRead(string $acceptKey, NotificationMarkReadPayloadDTO $dto): void
    {
        $userId = $this->requireUserId($acceptKey);

        $notification = Hilos::$db->notifications[$dto->id] ?? null;
        if ($notification === null || $notification->userId !== $userId) {
            throw new ValidationException('Notification not found');
        }

        AddressablePerson::require($userId);
        $this->forward(HilosSignalConstants::HILOS_USER_NOTIFICATION_READ, new UserNotificationReadSignalData(
            userId: $userId,
            notificationId: $dto->id,
            replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: NotificationAction::MARK_READ,
            successMessage: null,
        ));
    }

    /**
     * Judges a mark-all and hands the write to the person's agent.
     *
     * @param string $acceptKey Acting connection accept key
     * @throws ItemNotFoundForUpdateException When the acting connection has no resolvable user, or there is no such person
     * @throws ValidationException When the account was merged into another one
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     * @throws InvalidFormatException When the person id is not positive
     */
    private function markAllRead(string $acceptKey): void
    {
        $userId = $this->requireUserId($acceptKey);

        AddressablePerson::require($userId);
        $this->forward(HilosSignalConstants::HILOS_USER_NOTIFICATION_READ, new UserNotificationReadSignalData(
            userId: $userId,
            notificationId: null,
            replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: NotificationAction::MARK_ALL_READ,
            successMessage: null,
        ));
    }

    /**
     * Judges the signed-in user's opt in/out for one notification channel and hands the write on (HIL-485).
     *
     * Server-authoritative and self-only: the acting user is read from the connection, never
     * from the payload. The person's agent writes the sparse muted row and tells the person's
     * tabs the full channel map.
     *
     * @param string $acceptKey Acting connection accept key
     * @param NotificationChannelPreferenceActionDTO $dto Channel toggle DTO (channel, desired state)
     * @throws ValidationException When the channel name is missing, or the account was merged into another one
     * @throws ItemNotFoundForUpdateException When the acting connection has no resolvable user, or there is no such person
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     * @throws InvalidFormatException When the person id is not positive
     */
    private function setChannelPreference(string $acceptKey, NotificationChannelPreferenceActionDTO $dto): void
    {
        if (!$dto->isValid()) {
            throw new ValidationException('Notification channel is required');
        }

        $userId = $this->requireUserId($acceptKey);

        AddressablePerson::require($userId);
        $this->forward(HilosSignalConstants::HILOS_USER_NOTIFICATION_CHANNEL_SET, new UserNotificationChannelSetSignalData(
            userId: $userId,
            channel: $dto->channel,
            enabled: $dto->enabled,
            replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: NotificationPreferenceAction::CHANNEL_SET,
            successMessage: null,
        ));
    }

    /**
     * Judges the acting device's web-push opt-in and sends it where the endpoint belongs now.
     *
     * The judging is the entry's alone: the payload, the acting person, and that person being
     * addressable. Where the subscription goes from there is {@see routeSubscription()}, which an
     * answered release runs again ({@see resumeRelease()}).
     *
     * @param string $acceptKey Acting connection
     * @param PushSubscribeActionDTO $dto Browser subscription keys
     * @throws HilosException When validation, lookup, persistence or handover refuses the request
     */
    private function subscribePush(string $acceptKey, PushSubscribeActionDTO $dto): void
    {
        if (!$dto->isValid()) {
            throw new ValidationException('Push subscription endpoint and keys are required');
        }

        $userId = $this->requireUserId($acceptKey);
        AddressablePerson::require($userId);
        $this->routeSubscription($acceptKey, $userId, $dto->endpoint, $dto->p256dh, $dto->auth, $dto->userAgent);
    }

    /**
     * Sends one subscribe the way the endpoint's fresh identity says (HIL-1905, HIL-1906).
     *
     * Three ways, read off the row as it is now. No row: this library creates it, and the press
     * is answered once the insert is done. The subscriber's own row: their agent renews it.
     * Another person's row: that person's agent is asked to release it, with the whole waiting
     * press on the ask, and the press resumes on the answer. Both hand-overs defer a tracked
     * answer. The prior owner is not checked for being addressable: a folded person is still
     * served, and an erased one can hold no row. A resumed press that reads again the very row it
     * was released from is refused instead: that owner has already answered for it.
     *
     * @param string $acceptKey Connection that pressed, and the one answered
     * @param int $userId Person who subscribes
     * @param string $endpoint Browser push endpoint URL
     * @param string $p256dh Client public key
     * @param string $auth Client auth secret
     * @param ?string $userAgent Device user agent, or null
     * @param ?PushSubscriptionIdentity $released Row the resumed press was released from, or null for a fresh press
     * @throws ValidationException When the resumed press reads again the row it was released from
     * @throws HilosException When the lookup, the insert or a hand-over refuses the request
     */
    private function routeSubscription(
        string $acceptKey,
        int $userId,
        string $endpoint,
        string $p256dh,
        string $auth,
        ?string $userAgent,
        ?PushSubscriptionIdentity $released = null,
    ): void {
        $identity = Hilos::$db->pushSubscriptions->readIdentityByEndpoint($endpoint);
        if ($identity === null) {
            Hilos::$db->pushSubscriptions->actions->subscribe($userId, $endpoint, $p256dh, $auth, $userAgent);

            return;
        }
        if ($identity->userId === $userId) {
            $this->forward(HilosSignalConstants::HILOS_USER_PUSH_SUBSCRIBE, new UserPushSubscribeSignalData(
                userId: $userId,
                subscriptionId: $identity->subscriptionId,
                endpoint: $endpoint,
                p256dh: $p256dh,
                auth: $auth,
                userAgent: $userAgent,
                replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
                acceptKey: $acceptKey,
                requestId: $this->currentActionRequestId(),
                action: PushSubscriptionAction::SUBSCRIBE,
                successMessage: null,
            ));

            return;
        }
        if ($released !== null && $identity->subscriptionId === $released->subscriptionId && $identity->userId === $released->userId) {
            throw new ValidationException('This device is already gone');
        }

        $this->forward(HilosSignalConstants::HILOS_USER_PUSH_RELEASE, new UserPushReleaseSignalData(
            userId: $identity->userId,
            subscriptionId: $identity->subscriptionId,
            endpoint: $endpoint,
            subscriberUserId: $userId,
            p256dh: $p256dh,
            auth: $auth,
            userAgent: $userAgent,
            replySignal: HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: PushSubscriptionAction::SUBSCRIBE,
            successMessage: null,
        ));
    }

    /**
     * Resumes the subscribe that waited on a released endpoint, as the press it was (HIL-1906).
     *
     * The request comes back whole, so nothing waited here - no pending list, no timer. The
     * dispatch of that press is put back: its request id, and its connection as the origin of
     * every write, so the row created now reads as that press of that button. A refusal of the
     * prior owner refuses the press in the owner's words, and nothing is written here. A release
     * routes the press again over the fresh identity, the subscriber checked again: the endpoint
     * may be free, may be the subscriber's own by a second press, or may have been taken by a
     * third person meanwhile, who is then asked in turn. Another release follows only a row
     * another press really created, so one press takes no more turns than there are presses on
     * the same endpoint at once. The very row the ask named, still there after its owner
     * answered released, refuses the press as a device already gone: the database matched its
     * endpoint to the pressed one, but not byte for byte - another case, say - so the owner,
     * deleting only its own endpoint as saved, kept it, and asking again would never end. A
     * failure to create refuses the press: nothing reports a success that was not written.
     *
     * @param UserPushReleaseDoneSignalData $done The prior owner's answer, carrying the waiting press
     * @throws InvalidArgumentException When an answer or a hand-over frame cannot be named or queued
     * @throws FramePopOrderException When the resumed press leaves the execution frame stack imbalanced
     */
    private function resumeRelease(UserPushReleaseDoneSignalData $done): void
    {
        $request = $done->request;
        $this->beginActionDispatch($request->requestId);
        try {
            ExecutionContext::withOrigin($request->acceptKey, $request->requestId, function () use ($done, $request): void {
                if ($done->error !== null) {
                    $this->answerHandover(new HandoverAnswerSignalData(
                        acceptKey: $request->acceptKey,
                        requestId: $request->requestId,
                        action: $request->action,
                        successMessage: $request->successMessage,
                        error: $done->error,
                        errorType: $done->errorType,
                        errorDetail: $done->errorDetail,
                    ));

                    return;
                }

                try {
                    AddressablePerson::require($request->subscriberUserId);
                    $this->routeSubscription(
                        $request->acceptKey,
                        $request->subscriberUserId,
                        $request->endpoint,
                        $request->p256dh,
                        $request->auth,
                        $request->userAgent,
                        new PushSubscriptionIdentity($request->subscriptionId, $request->userId),
                    );
                } catch (Throwable $e) {
                    $refusal = ActionRefusal::fromThrowable($e);
                    if ($refusal->isInternal()) {
                        $this->logAgentError("Push subscribe of #{$request->subscriberUserId} not resumed: {$e->getMessage()}");
                    }
                    $this->answerHandover(HandoverAnswerSignalData::to($request, $refusal));

                    return;
                }

                if (!$this->actionReplyDeferred()) {
                    $this->answerHandover(HandoverAnswerSignalData::to($request, null));
                }
            });
        } finally {
            $this->endActionDispatch();
        }
    }

    /**
     * Judges the acting device's web-push opt-out and hands the removal to the person's agent (HIL-199).
     *
     * The endpoint alone identifies the row. Self-only - an authenticated session is required so
     * an anonymous client cannot prune subscriptions. The tabs are not told.
     *
     * @param string $acceptKey Acting connection accept key
     * @param PushUnsubscribeActionDTO $dto Unsubscribe DTO (endpoint)
     * @throws ValidationException When the endpoint is missing, or the account was merged into another one
     * @throws ItemNotFoundForUpdateException When the acting connection has no resolvable user, or there is no such person
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person or the merges cannot be loaded
     * @throws InvalidFormatException When the person id is not positive
     */
    private function unsubscribePush(string $acceptKey, PushUnsubscribeActionDTO $dto): void
    {
        if (!$dto->isValid()) {
            throw new ValidationException('Push subscription endpoint is required');
        }

        $userId = $this->requireUserId($acceptKey);
        AddressablePerson::require($userId);
        $this->forward(HilosSignalConstants::HILOS_USER_PUSH_UNSUBSCRIBE, new UserPushUnsubscribeSignalData(
            userId: $userId,
            endpoint: $dto->endpoint,
            replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: PushSubscriptionAction::UNSUBSCRIBE,
            successMessage: null,
        ));
    }

    /**
     * Judges removal of one device owned by the acting user and hands the write to the person's agent.
     *
     * A row that is already gone, or that belongs to someone else, is refused here, before the hop.
     *
     * @param string $acceptKey Acting connection accept key
     * @param PushRemoveActionDTO $dto Subscription row to remove
     * @throws ValidationException When the row is absent or belongs to another user, or the account was merged
     * @throws ItemNotFoundForUpdateException When the acting connection has no resolvable user, or there is no such person
     * @throws LogicException When a collection's class constants are not configured
     * @throws InvalidArgumentException When a stored row is not the collection's object type, or the frame cannot be named or queued
     * @throws DatabaseException When the person, the merges or the subscription cannot be loaded
     * @throws InvalidFormatException When the person id is not positive
     */
    private function removePush(string $acceptKey, PushRemoveActionDTO $dto): void
    {
        $userId = $this->requireUserId($acceptKey);
        $subscription = Hilos::$db->pushSubscriptions[$dto->subscriptionId] ?? null;
        if ($subscription === null || $subscription->userId !== $userId) {
            throw new ValidationException('This device is already gone');
        }

        AddressablePerson::require($userId);
        $this->forward(HilosSignalConstants::HILOS_USER_PUSH_REMOVE, new UserPushRemoveSignalData(
            userId: $userId,
            subscriptionId: $dto->subscriptionId,
            replySignal: HilosSignalConstants::HILOS_USER_NOTIFICATION_WRITE_DONE,
            acceptKey: $acceptKey,
            requestId: $this->currentActionRequestId(),
            action: PushSubscriptionAction::REMOVE,
            successMessage: 'Device removed',
        ));
    }

    /**
     * Resolves the acting connection's user, or refuses the action.
     *
     * Read off the session-carrying connection rather than off {@see Hilos::$rt}'s
     * `selfConnection`, which is what the page handlers used: an agent is not the connection's
     * page host and has no "self" - it is handed an accept key and looks the row up, the same
     * way the sign-in library does ({@see AbstractLibraryCommands::acting()}).
     *
     * The refusal doubles as the guard behind {@see AUTH_ACTIONS}: an anonymous session is
     * turned away by the dispatcher before it gets here, and a connection that went anonymous
     * in between is turned away here.
     *
     * @param string $acceptKey Acting connection accept key
     * @return int Authenticated recipient user id
     * @throws ItemNotFoundForUpdateException When no live connection carries the key, or it is anonymous
     */
    private function requireUserId(string $acceptKey): int
    {
        $userId = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->userId;
        if ($userId === null) {
            throw new ItemNotFoundForUpdateException('User session not found');
        }

        return $userId;
    }

    /**
     * Names the registered channels that received a delivery row for one notification.
     *
     * Asks the journal per registered channel instead of listing the notification's rows,
     * because a delivery is only meaningful against a channel the project still registers.
     * An empty registry short-circuits before the table is touched, so a project that never
     * activated the delivery table answers "nothing queued" rather than raising.
     *
     * @param int $notificationId Notification whose deliveries are read back
     * @return list<string> Channel names holding a delivery row, in registry order
     * @throws DatabaseException When the delivery lookup query fails
     * @throws TableNotActivatedException When a channel is registered but the table is not activated
     */
    private function queuedChannels(int $notificationId): array
    {
        $deliveries = Hilos::$db?->getObjectCollection(HilosDbContext::notificationDeliveries);
        if (!$deliveries instanceof ObjectNotificationDeliveries) {
            return [];
        }

        $queued = [];
        foreach (array_keys(Hilos::notificationChannelRegistryClass()::all()) as $channel) {
            if ($deliveries->findFor($notificationId, $channel) !== null) {
                $queued[] = $channel;
            }
        }

        return $queued;
    }

    /**
     * Queues a server → client signal to a recipient's notification group.
     *
     * Best-effort: when the signal router is not initialized or the recipient has no
     * subscribed connection, the signal simply reaches no one - the durable row already
     * carries the state.
     *
     * @param int $userId Recipient user id (resolves the group name)
     * @param string $signalName Signal name (see NotificationSignalName)
     * @param NotificationCreatedSignalData $data Inner payload
     * @throws InvalidArgumentException When the signal name is empty
     */
    private function fan(int $userId, string $signalName, mixed $data): void
    {
        Hilos::$sr?->queueSignal(
            signalSource: new SignalSource(SignalSource::WORKER),
            signalType: new SignalType(SignalTypeConstants::WS_GROUP),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(
                data: $data,
                targetGroup: NotificationGroup::forUser($userId),
            ),
        );
    }

    /**
     * Encodes the draft's structured data for storage as a JSON string.
     *
     * @param ?array<string, mixed> $data Structured data, or null
     * @return ?string JSON string, or null when there is no data
     */
    private function encodeData(?array $data): ?string
    {
        if ($data === null || $data === []) {
            return null;
        }

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $encoded === false ? null : $encoded;
    }

    /**
     * Resolves the framework-owned notifications object collection.
     *
     * @return ObjectNotifications Notifications persistence primitives
     * @throws LogicException When the collection is missing or misconfigured
     */
    private function notifications(): ObjectNotifications
    {
        $collection = Hilos::$db?->getObjectCollection(HilosDbContext::notifications);
        if (!$collection instanceof ObjectNotifications) {
            throw new LogicException('Notifications object collection is not configured');
        }

        return $collection;
    }
}
