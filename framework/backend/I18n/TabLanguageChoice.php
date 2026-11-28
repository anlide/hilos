<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\I18n\DTO\LanguageChoice;

/**
 * The language a tab's person chose, read by one rule wherever a tab's language is decided (HIL-2315).
 *
 * A signed-in person's choice is the account's (HIL-2298) - under impersonation the account of the person
 * the administrator took over, since that is the person the session holds - and a guest's is the browser
 * session's row (HIL-2299); the session row of a signed-in person is not read, and a person whose row is gone
 * reads as a guest, as the handshake's identity does ({@see AbstractAgent::handshakeIdentity()}). The handshake
 * response and the i18n library's pass over the open tabs after a reference switch both ask here, so that the
 * pass finds the same choice the response would hand the ladder.
 *
 * The pair is handed over as stored: a language switched off or deleted since still reads as the one that
 * was chosen, and the ladder that receives it finds it unavailable and goes down. Nothing is written here.
 */
final class TabLanguageChoice
{
    /**
     * @param ?int $userId Person the tab's session holds, or null for a guest
     * @param string $sessionToken The tab's session cookie token, read only for a guest
     * @return ?LanguageChoice Stored choice; null when nothing was chosen or the project lacks the I18N feature
     * @throws DatabaseException When the person or the session row cannot be read
     * @throws LogicException When the user or session collection is not configured
     * @throws InvalidArgumentException When a loaded person or session row does not match its collection
     */
    public static function of(?int $userId, string $sessionToken): ?LanguageChoice
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            return null;
        }
        $user = $userId === null ? null : (Hilos::$db->users[$userId] ?? null);
        if ($user !== null) {
            return $user->languageId === null ? null : new LanguageChoice($user->languageId, $user->localeId);
        }
        $session = Hilos::$db->sessions->findByToken($sessionToken);
        if ($session?->languageId === null) {
            return null;
        }

        return new LanguageChoice($session->languageId, $session->localeId);
    }
}
