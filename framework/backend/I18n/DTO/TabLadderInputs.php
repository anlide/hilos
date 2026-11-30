<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\I18n\BrowserLanguages;
use Hilos\I18n\LanguageAddresses;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Runtime\View\Item\HilosSessionConnection;

/** Inputs the tab's connection remembers for both ladders. */
final readonly class TabLadderInputs
{
    /**
     * @param BrowserLanguages $browser Languages the browser asks for
     * @param ?string $connectionCountry ISO 3166-1 alpha-2 code, or null when unknown
     * @param ?string $addressLanguage Code declared for the page's address, or null on the main address
     */
    public function __construct(
        public BrowserLanguages $browser,
        public ?string $connectionCountry,
        public ?string $addressLanguage,
    ) {
    }

    /**
     * @param HilosSessionConnection|StateHilosSessionConnection|null $row Represented or state connection row, or null when absent
     * @return self Inputs saved on the row, empty when it is absent
     */
    public static function fromRow(HilosSessionConnection|StateHilosSessionConnection|null $row): self
    {
        return new self(
            BrowserLanguages::fromStored($row?->browserLanguages),
            $row?->connectionCountry,
            $row?->addressLanguage,
        );
    }

    /**
     * @param SessionStateSignalData $state Frame carrying the initiating tab's input, when present
     * @param string $acceptKey Accept key of the tab being answered
     * @return self Inputs for the tab, taking the fields present on the frame only for its initiator
     * @throws EnvException When the language-address key is absent from the environment catalog
     * @throws EnvInvalidValueException When the language-address declaration is malformed
     */
    public function overlaidBy(SessionStateSignalData $state, string $acceptKey): self
    {
        if ($acceptKey !== $state->initiatorAcceptKey()) {
            return $this;
        }

        return new self(
            $state->acceptLanguage === null ? $this->browser : BrowserLanguages::fromAcceptLanguage($state->acceptLanguage),
            $state->connectionCountry ?? $this->connectionCountry,
            $state->pageOrigin === null ? $this->addressLanguage : LanguageAddresses::languageOfOrigin($state->pageOrigin),
        );
    }
}
