<?php

declare(strict_types=1);

namespace Hilos\Auth\Library;

/** What the sessions library remembers about one tab until its connection row arrives (HIL-3030). */
final readonly class ConnectingTab
{
    /**
     * @param string $sessionToken Session token the tab was last told
     * @param ?string $acceptLanguage Accept-Language header of the tab's handshake, or null when it carried none
     * @param ?string $connectionCountry Country of the tab's connection, ISO 3166-1 alpha-2, or null when it is unknown
     * @param ?string $pageOrigin Origin header of the tab's handshake, or null when it carried none
     * @param float $deadline Moment in seconds from which the tab is no longer remembered
     */
    public function __construct(
        public string $sessionToken,
        public ?string $acceptLanguage,
        public ?string $connectionCountry,
        public ?string $pageOrigin,
        public float $deadline,
    ) {
    }

    /**
     * @param string $sessionToken Session token the tab has just been told
     * @return self The same tab under that token, with its deadline unmoved
     */
    public function withSessionToken(string $sessionToken): self
    {
        return new self($sessionToken, $this->acceptLanguage, $this->connectionCountry, $this->pageOrigin, $this->deadline);
    }
}
