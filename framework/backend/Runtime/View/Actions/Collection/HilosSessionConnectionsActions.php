<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\HilosException;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\Runtime\Exception\Actions\RtActionsCallbackNotSetException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsItemClassException;
use Hilos\Runtime\Exception\Actions\RtActionsStateClassException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Runtime\View\Actions\Item\HilosSessionConnectionActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Item\HilosConnection;
use LogicException;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Runtime\Exception\RtWriteBackpressureException;

/**
 * Write API for the connections runtime collection — the session stage (HIL-509).
 *
 * The collection registers a socket with its initial session reference. It also
 * exposes accept-key writes for token rotation (HIL-582) and tab language (HIL-109).
 * Projects using session-stage item actions apply the accepted identity to a live
 * row through {@see HilosSessionConnectionActions::applySessionIdentity()}.
 *
 * @template TItem of HilosSessionConnection
 * @template TCollection of HilosSessionConnections
 * @extends HilosConnectionsActions<TItem, TCollection>
 */
abstract class HilosSessionConnectionsActions extends HilosConnectionsActions
{
    /**
     * Registers a new socket with its initial session id, token and user.
     *
     * @param string $acceptKey WebSocket accept key (connection id)
     * @param ?int $userId Authenticated user id, or null for an anonymous session
     * @param ?string $sessionToken Session cookie token this socket belongs to, or null when it belongs to none
     * @param ?int $sessionId Database session row id, or null when this socket belongs to no session
     * @return HilosConnection View item for the new connection
     *
     * @throws RtActionsCallbackNotSetException When the runtime item factory callback is not configured
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtActionsItemClassException When the item factory returns a non-connection item
     * @throws RtActionsStateClassException When the mounted collection names a non-session state class
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws SourceChangeSubscriberException Whatever a subscriber to the collection's announcement raises
     * @throws HilosException Whatever preparing the RT write's immutable operation raises
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws LogicException When the runtime item factory rejects a session connection
     */
    public function register(
        string $acceptKey,
        ?int $userId,
        ?string $sessionToken = null,
        ?int $sessionId = null,
    ): HilosConnection
    {
        /** @var class-string<StateHilosSessionConnection> $stateClass */
        $stateClass = $this->connectionStateClass(StateHilosSessionConnection::class);
        $state = $stateClass::create($acceptKey, $userId, $sessionToken, $sessionId);
        $this->addStateToCollection($state);

        return $this->createRtItemFromState($state);
    }

    /**
     * Applies a session reference by accept key on the token-rotation path (HIL-582).
     *
     * This write covers projects that apply the rotated token and bind the user separately.
     * For one write of the full accepted identity on a loaded row, use the session-stage
     * item action.
     *
     * Called for the connection that initiated the login and no other. The session's
     * remaining sockets are not re-pointed: they are dropped once the browser holds the
     * new cookie, and they come back naming the rotated session themselves.
     *
     * A connection this collection does not hold is a silent no-op — the socket died
     * between the login and this write, which is exactly the outcome a dead socket
     * should have.
     *
     * @param string $acceptKey Accept key of the connection to re-point
     * @param string $newToken Session token the row now belongs to
     * @param ?int $sessionId Database session row id the connection now belongs to
     *
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     * @throws HilosException Whatever the project's read of its own connection fields raises
     */
    public function repointSessionToken(string $acceptKey, string $newToken, ?int $sessionId): void
    {
        $this->ensureCanWrite();

        $state = $this->getStateCollection()->get($acceptKey);
        if ($state === null) {
            return;
        }

        $this->applyDiffToState($state, [
            StateHilosSessionConnection::sessionToken => $newToken,
            StateHilosSessionConnection::sessionId => $sessionId,
        ]);
    }

    /**
     * Writes the language and the region one tab was told on its handshake response (HIL-109),
     * together with what its ladders were decided from: what its browser asked for (HIL-2309), the
     * country of its connection (HIL-2311) and the language of the address of its page (HIL-2313),
     * remembered beside the result.
     *
     * Called where the framework stamps that response, for every tab on every session-state
     * frame. Only a change is written, and only the fields that changed, in one write: a frame
     * that restates the request, the country, the address and the language the row already holds - a re-sent
     * state, a sign-in that leaves the language where it was - leaves the row alone, because a
     * row written is a row synced to every reader of it.
     *
     * A connection this collection does not hold is a silent no-op, as for
     * {@see repointSessionToken()}: the socket died before its response was stamped.
     *
     * @param string $acceptKey Accept key of the tab's connection
     * @param TabLadderInputs $inputs Browser languages, connection country and language of the page's address
     * @param ?int $languageId Primary id of the language the tab shows, or null when none is decided
     * @param ?int $localeId Primary id of the locale the tab shows, or null when no stored locale fits
     *
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     * @throws HilosException Whatever the project's read of its own connection fields raises
     */
    public function setTabLanguage(string $acceptKey, TabLadderInputs $inputs, ?int $languageId, ?int $localeId): void
    {
        $this->ensureCanWrite();

        $state = $this->getStateCollection()->get($acceptKey);
        if ($state === null) {
            return;
        }

        $diff = [];
        $browserLanguages = $inputs->browser->toStored();
        if ($state->browserLanguages !== $browserLanguages) {
            $diff[StateHilosSessionConnection::browserLanguages] = $browserLanguages;
        }
        if ($state->connectionCountry !== $inputs->connectionCountry) {
            $diff[StateHilosSessionConnection::connectionCountry] = $inputs->connectionCountry;
        }
        if ($state->addressLanguage !== $inputs->addressLanguage) {
            $diff[StateHilosSessionConnection::addressLanguage] = $inputs->addressLanguage;
        }
        if ($state->languageId !== $languageId) {
            $diff[StateHilosSessionConnection::languageId] = $languageId;
        }
        if ($state->localeId !== $localeId) {
            $diff[StateHilosSessionConnection::localeId] = $localeId;
        }
        if ($diff === []) {
            return;
        }

        $this->applyDiffToState($state, $diff);
    }
}
