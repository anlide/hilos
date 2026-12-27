<?php

declare(strict_types=1);

namespace Hilos\Auth\Library;

/**
 * Tabs whose handshake the sessions library accepted and whose connection row has not reached it yet (HIL-3030).
 *
 * The project registers a tab's row only after it applies the library's first frame, so between the
 * two the connection registry does not name the tab. A tab leaves this memory when its row arrives
 * under the token it was last told, when that row is deleted, or when its time is up.
 */
final class ConnectingTabs
{
    /** Seconds a tab waits for its row; by then its socket has closed before the project registered it. */
    private const float LIFETIME_SECONDS = 60.0;

    /** @var array<string, ConnectingTab> Remembered tabs by accept key, in the order they connected */
    private array $tabs = [];

    /**
     * Remembers a tab whose handshake has just been accepted.
     *
     * @param string $acceptKey Accept key of the tab
     * @param string $sessionToken Session token the tab is told
     * @param ?string $acceptLanguage Accept-Language header of its handshake, or null when it carried none
     * @param ?string $connectionCountry Country of its connection, ISO 3166-1 alpha-2, or null when it is unknown
     * @param ?string $pageOrigin Origin header of its handshake, or null when it carried none
     * @param float $now Current time in seconds
     */
    public function accept(
        string $acceptKey,
        string $sessionToken,
        ?string $acceptLanguage,
        ?string $connectionCountry,
        ?string $pageOrigin,
        float $now,
    ): void {
        $this->dropExpired($now);
        // A repeated key goes to the end, so the deadlines stay in the order of the list.
        unset($this->tabs[$acceptKey]);
        $this->tabs[$acceptKey] = new ConnectingTab(
            $sessionToken,
            $acceptLanguage,
            $connectionCountry,
            $pageOrigin,
            $now + self::LIFETIME_SECONDS,
        );
    }

    /**
     * @param string $sessionToken Session token to look by
     * @param float $now Current time in seconds
     * @return list<string> Accept keys of the remembered tabs last told this token
     */
    public function acceptKeysOf(string $sessionToken, float $now): array
    {
        $this->dropExpired($now);

        return array_keys(array_filter(
            $this->tabs,
            static fn (ConnectingTab $tab): bool => $tab->sessionToken === $sessionToken,
        ));
    }

    /**
     * @param string $acceptKey Accept key of a tab
     * @param float $now Current time in seconds
     * @return ?ConnectingTab The remembered tab, or null when this key is not remembered
     */
    public function find(string $acceptKey, float $now): ?ConnectingTab
    {
        $this->dropExpired($now);

        return $this->tabs[$acceptKey] ?? null;
    }

    /**
     * Notes the token a frame has just told a tab; a key that is not remembered is ignored.
     *
     * @param string $acceptKey Accept key of the tab the frame was addressed to
     * @param string $sessionToken Session token the frame carried
     */
    public function told(string $acceptKey, string $sessionToken): void
    {
        if (isset($this->tabs[$acceptKey])) {
            $this->tabs[$acceptKey] = $this->tabs[$acceptKey]->withSessionToken($sessionToken);
        }
    }

    /**
     * Lets a tab go once its row names the token it was last told. A row still on an earlier token
     * leaves the tab remembered: the frame with the later one has not been applied to it yet.
     *
     * @param string $acceptKey Accept key of the row that arrived
     * @param string $sessionToken Session token that row names
     */
    public function rowArrived(string $acceptKey, string $sessionToken): void
    {
        if (($this->tabs[$acceptKey] ?? null)?->sessionToken === $sessionToken) {
            unset($this->tabs[$acceptKey]);
        }
    }

    /** @param string $acceptKey Accept key of the tab whose row is gone */
    public function forget(string $acceptKey): void
    {
        unset($this->tabs[$acceptKey]);
    }

    /**
     * Removes the tabs whose time is up. The earliest deadline stands first, so the walk stops at the
     * first tab still waiting.
     *
     * @param float $now Current time in seconds
     */
    private function dropExpired(float $now): void
    {
        foreach ($this->tabs as $acceptKey => $tab) {
            if ($tab->deadline > $now) {
                return;
            }
            unset($this->tabs[$acceptKey]);
        }
    }
}
