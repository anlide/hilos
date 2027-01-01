<?php

declare(strict_types=1);

namespace Hilos\Groups;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Group\Exception\GroupSubscriptionException;
use Hilos\Core\Group\GroupErrorCode;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\StringsGroupSignalData;
use Hilos\I18n\Exception\TranslationCatalogException;
use Hilos\I18n\Exception\TranslationDeclarationException;
use Hilos\I18n\Exception\UndeclaredTranslationException;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationGroup;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;

/** Public interface strings for one catalog group in the subscribing tab's language. */
abstract class AbstractHilosStringsGroup extends AbstractGroup
{
    public const string GROUP = 'hilos_strings';

    public const GroupAddressSource ADDRESS = GroupAddressSource::PARAM;

    private readonly string $acceptKey;

    private readonly TranslationCatalog $catalog;

    private readonly TranslationGroup $group;

    /**
     * Guests and signed-in users may join any declared group. The entire suffix is its key.
     *
     * @param string $acceptKey Connection to read when the join is confirmed
     * @param array<string, string> $params Ignored subscription parameters
     * @throws GroupSubscriptionException When the catalog has no group with this key
     * @throws TranslationCatalogException When the project's catalog provider cannot be read
     * @throws TranslationDeclarationException When a catalog declaration is invalid
     */
    protected function assertSubscribable(string $acceptKey, array $params): void
    {
        [, $key] = explode(GroupNameMatch::PARAM_SEPARATOR, $this->fullGroupName(), 2);
        $catalog = Hilos::translationCatalog();
        $this->group = $catalog?->group($key)
            ?? throw new GroupSubscriptionException('Unknown translation group', HttpConstants::HTTP_NOT_FOUND, GroupErrorCode::NOT_SERVED);
        $this->catalog = $catalog;
        $this->acceptKey = $acceptKey;
    }

    /**
     * The tab's language can change while the join is pending. A complete answer counts as use even when the list is empty.
     *
     * @param array<string, string> $params Ignored subscription parameters
     * @return StringsGroupSignalData Public strings for the confirmed join
     * @throws UndeclaredTranslationException When the reader cannot find a declared string
     * @throws EnvException When the default language key is missing
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws DatabaseException When reading the language or locale fails
     * @throws ItemNotFoundException When a reference row disappears during the read
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type or a tag is invalid
     * @throws RtActionsCollectionNameNullException When the usage collection has no name
     * @throws RtActionsStateCollectionNullException When its backing collection is unavailable
     * @throws RtCollectionNotReadableException When the usage collection is unreadable
     * @throws RtTruthSourceWriteNotAllowedException When the serving agent does not own the write
     * @throws RtWriteBackpressureException When the RT queue refuses the first use
     * @throws SourceChangeSubscriberException When a subscriber fails after insertion
     * @throws HilosException When preparing the first-use record or its sync operation fails
     */
    protected function buildGroupPayload(array $params): StringsGroupSignalData
    {
        $decision = TabTranslationDecision::capture($this->acceptKey);
        $this->translationRevision = $decision?->revision;
        $translations = TabTranslations::forDecision($this->catalog, $decision?->languageId, $decision?->variantLocaleId);
        $payload = StringsGroupSignalData::fromGroup($this->group, $translations?->reader);
        Hilos::$rt->hilosUsedStringGroups->actions->markUsed($this->group->key);

        return $payload;
    }
}
