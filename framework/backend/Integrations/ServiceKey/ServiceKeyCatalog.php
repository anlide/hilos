<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;
use SensitiveParameter;
use Throwable;

/**
 * Resolves the active project's service keys and their owners.
 */
final class ServiceKeyCatalog
{
    /** @var list<ServiceKeyOwnerInterface> Sources in display order */
    private readonly array $sources;

    /**
     * @param ?list<ServiceKeyOwnerInterface> $sources Explicit sources, or null for the built-in catalog
     */
    public function __construct(?array $sources = null)
    {
        $this->sources = $sources ?? [new CatalogServiceKeys(), new ModelProviderServiceKeys(writable: true), new OAuthServiceKeys()];
    }

    /**
     * @return list<ServiceKeyRow> Catalog order followed by OAuth provider order, with OAuth env keys represented once
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function rows(): array
    {
        return array_column($this->entries(), 0);
    }

    /**
     * @param string $code Stable key code
     * @return ?ServiceKeyRow Current row, or null when the code is absent
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function row(string $code): ?ServiceKeyRow
    {
        return $this->entries($code)[$code][0] ?? null;
    }

    /**
     * @param string $code Stable service key code
     * @param string $value New value supplied by the administrator
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the code is unknown, the row is read-only, or the value is refused
     * @throws HilosException When a source cannot read or write its key
     */
    public function set(string $code, #[SensitiveParameter] string $value, SignalSourceInterface $source): void
    {
        $value = trim($value);
        if ($value === '') {
            throw new TableActionException('An empty value does not set the key. To return to the environment value, click ↺.');
        }

        $this->writableOwner($code)->set($code, $value, $source);
    }

    /**
     * @param string $code Stable service key code
     * @return ServiceKeyResetInfo Current source and reset guidance from the visible row's owner
     * @throws TableActionException When the code is unknown or the row is read-only
     * @throws HilosException When a source cannot read its key or the consumer's state
     */
    public function resetInfo(string $code): ServiceKeyResetInfo
    {
        return $this->writableOwner($code)->resetInfo($code);
    }

    /**
     * @param string $code Stable service key code
     * @param ServiceKeySource $expectedAfterSource Default source shown at confirmation
     * @param bool $warningShown Whether confirmation showed a consequence of the reset
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the code is unknown, the row is read-only, or the owner refuses the reset
     * @throws HilosException When a source cannot read or reset its key or announce its consequences
     */
    public function reset(string $code, ServiceKeySource $expectedAfterSource, bool $warningShown, SignalSourceInterface $source): void
    {
        $this->writableOwner($code)->reset($code, $expectedAfterSource, $warningShown, $source);
    }

    /**
     * @param string $code Stable service key code
     * @return ServiceKeyWritableOwnerInterface Owner of the visible settable row
     * @throws TableActionException When the code is unknown or the row is read-only
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    private function writableOwner(string $code): ServiceKeyWritableOwnerInterface
    {
        $entry = $this->entries($code)[$code] ?? null;
        if ($entry === null) {
            throw new TableActionException('This service key is unknown.');
        }

        [$row, $owner] = $entry;
        if (!$row->settable || !$owner instanceof ServiceKeyWritableOwnerInterface) {
            throw new TableActionException('This service key cannot be set here.');
        }

        return $owner;
    }

    /**
     * @param ?string $code Select one visible entry, or null for the full catalog
     * @return array<string, array{ServiceKeyRow, ServiceKeyOwnerInterface}> Visible rows and their owners, keyed by code
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When the environment configuration for a key is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    private function entries(?string $code = null): array
    {
        $sourceRows = [];
        $oauthEnvKeys = [];
        foreach ($this->sources as $index => $owner) {
            try {
                $sourceRows[$index] = $owner instanceof ModelProviderServiceKeys ? $owner->rows($code) : $owner->rows();
            } catch (DatabaseException|EnvException|LogicException|InvalidArgumentException $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw new LogicException('A service key source could not read its rows.', previous: $failure);
            }
            if ($owner instanceof OAuthServiceKeys) {
                foreach ($sourceRows[$index] as $row) {
                    if ($row->envKey !== null) {
                        $oauthEnvKeys[$row->envKey] = true;
                    }
                }
            }
        }

        $entries = [];
        foreach ($this->sources as $index => $owner) {
            foreach ($sourceRows[$index] as $row) {
                if ($code !== null && $row->code !== $code) {
                    continue;
                }
                if (($owner instanceof CatalogServiceKeys || $owner instanceof ModelProviderServiceKeys) && isset($oauthEnvKeys[$row->code])) {
                    continue;
                }
                if ($owner instanceof ModelProviderServiceKeys && ($entries[$row->code][1] ?? null) instanceof CatalogServiceKeys) {
                    // Keep the environment declaration's display position.
                    $entries[$row->code] = [$row, $owner];
                    continue;
                }

                $entries[$row->code] ??= [$row, $owner];
            }
        }

        return $entries;
    }
}
