<?php

declare(strict_types=1);

namespace Demo\Chat\Browser;

use Demo\Chat\Core\Router\DTO\SelfConnectionSignalData;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeSet;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Throwable;

/**
 * Chat demo browser-facing context.
 *
 * Supplies the chat-specific computed browser fields — the self-connection state —
 * over the framework source fan-out. A person's presence and session count, the
 * password fields and the scheduled deletion's date are the framework's, and the chat
 * lists that name them are served by the same framework branches (HIL-1254). Settings
 * rows are delivered by the framework self-snapshot path (HilosSettingsTable), not here.
 */
final class ChatBrowserContext extends BrowserContext
{
    /** Worker-local result of reading a created bot: persisted integer, null on miss, or the failed read. */
    public const string BOT_CREATE_MESSAGE_COUNT = 'botCreateMessageCount';
    private const int BOT_COUNT_BATCH_SIZE = 256;

    /**
     * Reads counts for the surviving bot creates once per batch before any viewport consumes them.
     */
    protected function groupSourceChanges(): void
    {
        parent::groupSourceChanges();
        $changes = $this->changes->all();
        $createIds = [];
        foreach ($changes as $index => $change) {
            if ($change->isDb() && $change->sourceKey === ChatDbContext::bots
                && $change->mutationType === TableMutationType::Create && (int) $change->sourceId > 0) {
                $createIds[$index] = (int) $change->sourceId;
            }
        }
        if ($createIds === []) {
            return;
        }

        $counts = $this->createdBotMessageCounts(array_values(array_unique($createIds)));
        $this->changes = new SourceChangeSet();
        foreach ($changes as $index => $change) {
            if (isset($createIds[$index])) {
                $row = $change->row;
                $row[self::BOT_CREATE_MESSAGE_COUNT] = $counts[$createIds[$index]] ?? null;
                $change = SourceChange::dbCreated(
                    $change->sourceKey, $change->sourceId, $row, $change->origin, $change->originRequestId,
                );
            }
            $this->changes->add($change);
        }
    }

    /**
     * @param list<int> $ids Unique bot keys from the grouped creates
     * @return array<int, int|Throwable> Stored counts or the failure a viewport must handle, absent on a successful miss
     */
    private function createdBotMessageCounts(array $ids): array
    {
        try {
            $bots = Hilos::$db->bots;
        } catch (CollectionNotFoundException|DbCollectionNotReadableException $failure) {
            return array_fill_keys($ids, $failure);
        }

        $counts = [];
        foreach (array_chunk($ids, self::BOT_COUNT_BATCH_SIZE) as $batch) {
            try {
                $counts += $bots->storedMessageCounts($batch);
            } catch (Throwable $failure) {
                $counts += array_fill_keys($batch, $failure);
            }
        }
        return $counts;
    }

    /**
     * @param string $page Subscribed page
     * @param string $acceptKey Connection holding the window
     * @param TableViewportSubscription $viewport Requested window
     * @return TableViewportSubscription Held window with the same sort the bots table actually serves
     */
    public function viewportForViewer(string $page, string $acceptKey, TableViewportSubscription $viewport): TableViewportSubscription
    {
        $viewport = parent::viewportForViewer($page, $acceptKey, $viewport);
        if (
            $viewport->tableKey === ChatTableContext::bots
            && $viewport->sort !== null
            && Hilos::$table->bots->windowSort($viewport->sort, $viewport->shownFields) === null
        ) {
            return $viewport->withViewerScope(null, $viewport->shownFields);
        }

        return $viewport;
    }

    /**
     * Computes chat browser fields named by page/table configs.
     *
     * @param string $browserKey Browser table key
     * @param string $field Computed field name from the mirrored browser config
     * @param int|string $rowKey Logical browser table row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params for this page subscription
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return mixed Computed browser field value, or null when unavailable
     * @throws PageInternalErrorException When a computed field cannot be resolved
     * @throws RtActionsStateCollectionNullException When runtime connection state is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function computeBrowserField(
        string $browserKey,
        string $field,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $sources,
    ): mixed {
        if (
            $field === SelfConnectionSignalData::messageRateLimitSecondsRemaining
            || $field === SelfConnectionSignalData::outboundModerationState
        ) {
            return $this->computeSelfConnectionField($field, $acceptKey);
        }

        return parent::computeBrowserField(
            $browserKey,
            $field,
            $rowKey,
            $acceptKey,
            $pageParams,
            $browserParams,
            $sources,
        );
    }

    /**
     * Resolves who is behind an accept key from the chat runtime connection registry,
     * where the handshake records the acceptKey -> user mapping. Lets the ACCESS
     * browser guard and the page access gate identify the subscriber.
     *
     * A registry row is written for every connection the handshake sees, guest or
     * not, so no row means the row has not crossed the RT sync into this worker yet
     * rather than "nobody is there" - the frame waits instead of being refused as
     * anonymous (HIL-599). A demo that mounts no registry at all answers a settled nobody:
     * there is nothing to wait for.
     *
     * Fail-closed stops there, and that is a change of behavior (HIL-575). It belongs where
     * the question is who this connection is; it does not belong to a read that was refused,
     * which says nothing about the connection and everything about the wiring. Answered
     * "anonymous", a refusal signed everybody out of a node that was merely wired wrong.
     *
     * @param string $acceptKey Subscriber accept key
     * @return ConnectionIdentity User behind the connection, or the pending state
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        try {
            $connections = Hilos::$rt?->connections;
            if ($connections === null) {
                return ConnectionIdentity::resolved(null);
            }

            $connection = $connections[$acceptKey];

            return $connection === null
                ? ConnectionIdentity::pending()
                : ConnectionIdentity::resolved($connection->userId);
        } catch (RtCollectionNotFoundException) {
            return ConnectionIdentity::resolved(null);
        }
    }

    /**
     * Computes current-connection fields for one subscribed accept key.
     *
     * @param string $field Self-connection field name
     * @param string $acceptKey Subscriber accept key
     * @return mixed Self-connection field value, or null when the connection is gone
     * @throws PageInternalErrorException When the refused picture's upload cannot be read
     */
    private function computeSelfConnectionField(string $field, string $acceptKey): mixed
    {
        try {
            $connection = Hilos::$rt?->connections[$acceptKey] ?? null;
        } catch (RtCollectionNotFoundException) {
            return null;
        }

        if ($connection === null) {
            return null;
        }

        try {
            $payload = SelfConnectionBrowserPayload::forConnection($connection);
        } catch (HilosException $e) {
            throw new PageInternalErrorException(
                'Cannot read the refused picture while building the moderation field',
                $e,
            );
        }

        return $payload[$field] ?? null;
    }
}
