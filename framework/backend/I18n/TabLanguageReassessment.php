<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Library\I18nLibraryAgent;

/**
 * Carries a switch of a language, a locale or a country to the tabs that are open now (HIL-2315).
 *
 * A switch in the reference reaches an open tab at once, without a click or a reload ("Switching Off" in
 * docs/agents/architecture/language-and-region.md): after any committed write of the three tables the
 * library's next tick decides the language of every open tab again from what its row remembers, and asks
 * the sessions library to restate the sessions of the tabs whose outcome moved; the project answers each
 * of them with a new handshake response, and writes the row in it. Nothing is written here.
 *
 * Any write of the three tables starts the pass, not only a switch: the pass finds the tabs it touches by
 * itself, and a write that moves nobody ends with no frame. The names of languages and countries, the
 * reflow's own record and a remote write applied here move no tab's ladder and start nothing.
 *
 * The flag is a static of the class: it marks that this tick of one process has work, and holds nothing
 * anybody else reads. The tables have one writer, the i18n library, so a local write happens only in its
 * process; a restart loses nothing, because every tab connects again and is decided on its handshake.
 *
 * A new rung of the ladder owes the pass its input: what a tab's row does not remember, the pass cannot see.
 * Such a rung keeps its input on the row beside the others, as the browser's request, the country of the
 * connection and the language of the page's address are kept.
 */
final class TabLanguageReassessment implements SourceChangeSubscriberInterface
{
    private static bool $dirty = false;

    /**
     * Only a write made in this process counts: the library that wrote the rows runs the pass.
     *
     * @param SourceChange $change Committed source fact
     * @param SourceChangeProvenance $provenance Origin used to ignore applied remote writes
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($change->isDb() && $provenance === SourceChangeProvenance::LocalWrite && in_array($change->sourceKey, [
            HilosDbContext::languages,
            HilosDbContext::locales,
            HilosDbContext::countries,
        ], true)) {
            self::$dirty = true;
        }
    }

    /** Forgets a pending pass when the library stops. */
    public static function reset(): void
    {
        self::$dirty = false;
    }

    /**
     * Runs the pending pass once, however many writes queued it, and asks for one restate of every tab it
     * moved. The flag is cleared before the pass: a pass that fails is not repeated on the next tick, which
     * would fail the same way until the next write.
     *
     * @param I18nLibraryAgent $agent The reference's writer, which sends the ask
     * @throws EnvException When the default language key is absent from the environment catalog
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws ItemNotFoundException When a reference row vanishes between its lookup and its read
     * @throws DatabaseException When the reference, a person or a session row cannot be read
     * @throws InvalidArgumentException When a loaded row has the wrong type or the signal name is empty
     * @throws LogicException When collection classes are not configured or the catalog has no locale of the default language
     * @throws HilosException When a locale's language or country, or a country's default locale, cannot be read
     */
    public static function onAgentTick(I18nLibraryAgent $agent): void
    {
        if (!self::$dirty) {
            return;
        }
        self::$dirty = false;

        $acceptKeys = self::changedTabs();
        if ($acceptKeys === []) {
            return;
        }

        $agent->sendToAgent(HilosSignalConstants::HILOS_TAB_SESSIONS_RESTATE, new TabSessionsRestateSignalData($acceptKeys));
    }

    /**
     * Decides each open tab again the way its handshake response decides a tab that sent no headers: from
     * the person's choice and the browser's request, the country and the address language its row keeps.
     *
     * @return list<string> Tabs whose language or region differs from what their row keeps
     * @throws EnvException When the default language key is absent from the environment catalog
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws ItemNotFoundException When a reference row vanishes between its lookup and its read
     * @throws DatabaseException When the reference, a person or a session row cannot be read
     * @throws InvalidArgumentException When a loaded row has the wrong type
     * @throws LogicException When collection classes are not configured or the catalog has no locale of the default language
     * @throws HilosException When a locale's language or country, or a country's default locale, cannot be read
     */
    private static function changedTabs(): array
    {
        $connections = Hilos::$rt?->sessionConnectionsSource();
        if ($connections === null) {
            return [];
        }

        $acceptKeys = [];
        foreach ($connections as $acceptKey => $row) {
            if ($row->sessionToken === null || $row->sessionToken === '') {
                continue;
            }
            $choice = TabLanguageChoice::of($row->userId, $row->sessionToken);
            $tab = TabLanguageLadder::resolve(
                $choice?->languageId,
                $choice?->localeId,
                BrowserLanguages::fromStored($row->browserLanguages),
                $row->connectionCountry,
                $row->addressLanguage,
            );
            if ($tab?->languageId !== $row->languageId || $tab?->localeId !== $row->localeId) {
                $acceptKeys[] = (string)$acceptKey;
            }
        }

        return $acceptKeys;
    }
}
