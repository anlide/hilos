<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\HilosException;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\Exception\TranslationVariantException;
use Hilos\I18n\Translation\TabTranslations;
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
 * The collection registers a socket with its initial session reference and writes
 * a tab's language by accept key (HIL-109). The accepted identity goes onto a live
 * row through its own actions, {@see HilosSessionConnectionActions::applySessionIdentity()}.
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
     * Writes the language and the region one tab was told on its handshake response (HIL-109),
     * together with what its ladders were decided from: what its browser asked for (HIL-2309), the
     * country of its connection (HIL-2311) and the language of the address of its page (HIL-2313),
     * remembered beside the result.
     *
     * The first decision starts at one, even if the default language has no row yet. The revision
     * advances with a change of language, regional translation variant or membership generation.
     * Format and input changes can share a revision. One diff carries all changed fields.
     *
     * A connection this collection does not hold is a silent no-op: the socket died
     * before its response was stamped.
     *
     * @param string $acceptKey Accept key of the tab's connection
     * @param TabLadderInputs $inputs Browser languages, connection country and language of the page's address
     * @param ?int $languageId Primary id of the language the tab shows, or null when none is decided
     * @param ?int $localeId Primary id of the locale the tab shows, or null when no stored locale fits
     * @return ?int Revision written or confirmed by this call, or null for a missing connection
     *
     * @throws TranslationVariantException When the locale reference cannot be read
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the caller is not the truth source
     * @throws RtWriteBackpressureException When the source's ordinary RT FIFO has no room; nothing was written
     * @throws InvalidArgumentException When the queued RT-sync signal cannot be named
     * @throws HilosException Whatever the project's read of its own connection fields raises
     */
    public function setTabLanguage(string $acceptKey, TabLadderInputs $inputs, ?int $languageId, ?int $localeId): ?int
    {
        $this->ensureCanWrite();

        $state = $this->getStateCollection()->get($acceptKey);
        if ($state === null) {
            return null;
        }

        try {
            $variantId = TabTranslations::variantLocale($languageId, $localeId)?->id;
        } catch (HilosException $exception) {
            throw new TranslationVariantException('Cannot read the translation variant: ' . $exception->getMessage(), previous: $exception);
        }

        $diff = [];
        if ($state->languageId !== $languageId) {
            $diff[StateHilosSessionConnection::languageId] = $languageId;
        }
        if ($state->translationVariantId !== $variantId) {
            $diff[StateHilosSessionConnection::translationVariantId] = $variantId;
        }
        if ($state->translationGeneration !== $state->membershipGeneration) {
            $diff[StateHilosSessionConnection::translationGeneration] = $state->membershipGeneration;
        }

        $revision = $state->translationRevision ?? 0;
        if ($revision === 0 || $diff !== []) {
            $revision++;
            $diff[StateHilosSessionConnection::translationRevision] = $revision;
        }

        // A locale used only for formats and the inputs to the ladders can change within one revision.
        if ($state->localeId !== $localeId) {
            $diff[StateHilosSessionConnection::localeId] = $localeId;
        }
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
        if ($diff !== []) {
            $this->applyDiffToState($state, $diff);
        }

        return $revision;
    }
}
