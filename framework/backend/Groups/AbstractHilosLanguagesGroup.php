<?php

declare(strict_types=1);

namespace Hilos\Groups;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\Exception\TranslationCatalogException;
use Hilos\I18n\Exception\TranslationDeclarationException;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TabTranslations;

/**
 * The live list of available languages, its countries named in the subscribing tab's language.
 *
 * A project activates it by registering a subclass with SUBSCRIPTION_AGENT_TYPE
 * set to the i18n library that builds the snapshot.
 */
abstract class AbstractHilosLanguagesGroup extends AbstractGroup
{
    public const string GROUP = 'hilos_languages';

    private readonly string $acceptKey;

    /**
     * Every connection, including a guest's, may join. The list is public, and only the country names and their order differ between tabs.
     *
     * @param string $acceptKey Connection to read when the join is confirmed
     * @param array<string, string> $params Ignored subscription parameters
     */
    protected function assertSubscribable(string $acceptKey, array $params): void
    {
        $this->acceptKey = $acceptKey;
    }

    /**
     * The tab's language can change while the join is pending. A tab without a decision reads the default language.
     *
     * @param array<string, string> $params Ignored subscription parameters
     * @return AvailableLanguagesSignalData Full list for the join response
     * @throws TranslationCatalogException When the project's catalog provider cannot be read
     * @throws TranslationDeclarationException When a catalog declaration is invalid
     * @throws EnvException When the default language key is missing
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws DatabaseException When the reference cannot be read
     * @throws InvalidArgumentException When a loaded object has the wrong type or a tag is invalid
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When a reference collection is missing
     * @throws DbCollectionNotReadableException When a reference collection is unreadable
     * @throws ItemNotFoundException When a required reference row is missing
     * @throws HilosException When a locale's language or country cannot be read
     */
    protected function buildGroupPayload(array $params): AvailableLanguagesSignalData
    {
        $decision = TabTranslationDecision::capture($this->acceptKey);
        $this->translationRevision = $decision?->revision;
        $catalog = Hilos::translationCatalog();

        return Hilos::$db->languages->available(
            $catalog === null ? null : TabTranslations::forDecision($catalog, $decision?->languageId, $decision?->variantLocaleId),
        );
    }
}
