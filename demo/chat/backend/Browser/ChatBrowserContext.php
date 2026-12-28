<?php

declare(strict_types=1);

namespace Demo\Chat\Browser;

use Demo\Chat\Core\Router\DTO\SelfConnectionSignalData;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Chat\Pages\Hilos\ProfileAgreementsPage;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Object\Item\Identity;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Users\Agent\UserProfileMemory;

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
     * Selects personal pages whose legal acceptances or notification addresses may have changed.
     *
     * @param string $page Page name from the subscription mirror
     * @param string $acceptKey Subscriber connection whose session and serving agent must agree
     * @param SourceChange $change Grouped DB or RT fact
     * @return bool Whether this owner's subscription needs a new full answer
     * @throws DatabaseException When resolving the owner of an address update fails in storage
     * @throws InvalidArgumentException When a loaded address row does not match its collection
     * @throws LogicException When an address collection lacks its configured class links
     * @throws RtActionsStateCollectionNullException When runtime connection state is unavailable
     * @throws RtCollectionNotReadableException When the runtime connections collection is unreadable
     */
    protected function observesOwnPageChange(string $page, string $acceptKey, SourceChange $change): bool
    {
        $affectsPage = match ($page) {
            ProfileAgreementsPage::PAGE,
            ProfileAgreementsHistoryPage::PAGE => $change->isDb() && $change->sourceKey === HilosDbContext::legalAcceptances,
            ProfileNotificationsPage::PAGE => ProfileNotificationsPage::observesAddressChange($change),
            default => false,
        };
        if (!$affectsPage) {
            return false;
        }

        $subscription = Hilos::$sr?->pageSubscription($acceptKey);
        if ($subscription?->page !== $page) {
            return false;
        }

        try {
            $connection = Hilos::$rt?->connections[$acceptKey];
        } catch (RtCollectionNotFoundException) {
            return false;
        }

        if ($connection === null || $connection->staleSince() !== null || $connection->userId === null) {
            return false;
        }

        $userId = $connection->userId;
        if (
            $subscription->agentType !== HilosAgentType::HILOS_USER
            || $subscription->agentIndex !== (string)$userId
        ) {
            return false;
        }

        if ($change->mutationType === TableMutationType::Clear) {
            return true;
        }

        $people = UserProfileMemory::peopleNamed($change->row, $change->previous);
        if ($people !== []) {
            return in_array($userId, $people, true);
        }

        if ($page === ProfileNotificationsPage::PAGE && $change->mutationType === TableMutationType::Update) {
            $addressOwner = self::notificationAddressOwner($change);

            return $addressOwner === null || $addressOwner === $userId;
        }

        return true;
    }

    /**
     * Resolves the owner omitted by an address update that carries no ownership edit.
     * The keyed lookup reuses the loaded ORM row and can load a cold key for routing.
     *
     * @param SourceChange $change Significant identity or push-subscription update with no named owner
     * @return ?int Current row owner, or null when the fact must be handled conservatively
     * @throws DatabaseException When the keyed lookup fails in storage
     * @throws InvalidArgumentException When a loaded address row does not match its collection
     * @throws LogicException When an address collection lacks its configured class links
     */
    private static function notificationAddressOwner(SourceChange $change): ?int
    {
        $id = (int)$change->sourceId;
        $fields = $change->row + $change->previous;
        if ($id <= 0 || (string)$id !== $change->sourceId
            || array_key_exists(UserProfileMemory::PERSON_COLUMN, $fields)
            || array_key_exists(Identity::userId, $fields)
        ) {
            return null;
        }

        try {
            return match ($change->sourceKey) {
                HilosDbContext::identities => (Hilos::$db?->identities[$id] ?? null)?->userId,
                HilosDbContext::pushSubscriptions => (Hilos::$db?->pushSubscriptions[$id] ?? null)?->userId,
                default => null,
            };
        } catch (CollectionNotFoundException|DbCollectionNotReadableException) {
            return null;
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
