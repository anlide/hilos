<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\Method\EnabledAuthMethods;
use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthConfigSource;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\OAuthProvider;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Logger;
use SensitiveParameter;
use Throwable;

/**
 * Lists and writes the client secret for each declared OAuth provider.
 */
final class OAuthServiceKeys implements ServiceKeyWritableOwnerInterface
{
    private const string PROVIDER_ID = 'providerId';
    private const int CLIENT_SECRET_MAX_LENGTH = 255;

    /**
     * @return list<ServiceKeyRow> Client secret rows in provider directory order
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When a provider's environment configuration is invalid
     * @throws LogicException When the OAuth collections or provider declaration are misconfigured
     * @throws InvalidArgumentException When a provider row lookup is invalid
     */
    public function rows(): array
    {
        $rows = [];
        $resolver = new OAuthConfigResolver();
        $page = HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER;
        $servesProviderPage = isset(Hilos::appClass()::getPageRoutes()[$page]);

        foreach (Hilos::oauthProviderDirectoryClass()::all() as $descriptor) {
            $source = $resolver->resolve($descriptor, OAuthConfigField::CLIENT_SECRET)->source;
            $envKey = $descriptor->envClientSecretKey;
            $section = $servesProviderPage ? new ServiceKeySection(
                $page,
                [self::PROVIDER_ID => substr($descriptor->key, strlen(AuthMethodKey::OAUTH_PREFIX))],
                'Security · OAuth providers',
            ) : null;

            $rows[] = new ServiceKeyRow(
                $descriptor->key,
                OAuthConfigField::CLIENT_SECRET->label() . ' · ' . $descriptor->label,
                'Sign-in with ' . $descriptor->label,
                $section,
                match ($source) {
                    OAuthConfigSource::DB => ServiceKeySource::HERE,
                    OAuthConfigSource::ENV => ServiceKeySource::ENV,
                    OAuthConfigSource::DEFAULT => ServiceKeySource::NONE,
                },
                $envKey instanceof EnvConstants ? $envKey->name : $envKey,
                settable: true,
            );
        }

        return $rows;
    }

    /**
     * @param string $code Declared OAuth provider key
     * @param string $value New client secret, trimmed by the catalog
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the provider or value is refused, or the secret cannot be stored
     * @throws InvalidArgumentException When the changed methods cannot be announced
     */
    public function set(string $code, #[SensitiveParameter] string $value, SignalSourceInterface $source): void
    {
        if (Hilos::oauthProviderDirectoryClass()::get($code) === null) {
            throw new TableActionException('This OAuth provider is unknown.');
        }
        if (mb_strlen($value) > self::CLIENT_SECRET_MAX_LENGTH) {
            throw new TableActionException('The OAuth client secret cannot be longer than ' . self::CLIENT_SECRET_MAX_LENGTH . ' characters.');
        }

        $methodsBefore = $this->offeredMethods();
        try {
            Database::transaction(OAuthProvider::getDatabaseName(), static function () use ($code, $value): void {
                $row = Hilos::$db->oauthProviders[$code] ?? Hilos::$db->oauthProviders->actions->add($code);
                $row->actions->writeClientSecret($value);
            });
        } catch (Throwable $failure) {
            // The database driver can include the submitted value in a failed write's diagnostic.
            Logger::error('OAuth client secret write failed.', ['exception' => $failure::class]);
            throw new TableActionException('The OAuth client secret could not be saved.');
        }

        $this->announceMethodChanges($methodsBefore, $source);
    }

    /**
     * @param string $code Declared OAuth provider key
     * @return ServiceKeyResetInfo Effective source and what removing its local secret would change
     * @throws TableActionException When the provider is unknown
     * @throws HilosException When the provider configuration or enabled methods cannot be read
     */
    public function resetInfo(string $code): ServiceKeyResetInfo
    {
        $descriptor = Hilos::oauthProviderDirectoryClass()::get($code);
        if ($descriptor === null) {
            throw new TableActionException('This OAuth provider is unknown.');
        }

        $resolver = new OAuthConfigResolver();
        $current = $resolver->resolve($descriptor, OAuthConfigField::CLIENT_SECRET);
        if ($current->source === OAuthConfigSource::ENV) {
            return ServiceKeyResetInfo::withoutOverride(ServiceKeySource::ENV, 'This key comes from the environment. No local override is stored.');
        }
        if ($current->source === OAuthConfigSource::DEFAULT) {
            return ServiceKeyResetInfo::withoutOverride(ServiceKeySource::NONE, 'This key has no configured value.');
        }

        $default = $resolver->resolveDefault($descriptor, OAuthConfigField::CLIENT_SECRET);
        $afterSource = $default->source === OAuthConfigSource::ENV ? ServiceKeySource::ENV : ServiceKeySource::NONE;
        $warning = null;
        if ($afterSource === ServiceKeySource::NONE && EnabledAuthMethods::isEnabled($code) && $resolver->isReady($descriptor)) {
            $warning = 'Sign-in with ' . $descriptor->label . ' will no longer be offered.';
        }

        return ServiceKeyResetInfo::withOverride($afterSource, $warning);
    }

    /**
     * @param string $code Declared OAuth provider key
     * @param ServiceKeySource $expectedAfterSource Default source shown at confirmation
     * @param bool $warningShown Whether confirmation showed the sign-in consequence
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the confirmation has gone stale or the secret cannot be reset
     * @throws InvalidArgumentException When the changed methods cannot be announced
     */
    public function reset(string $code, ServiceKeySource $expectedAfterSource, bool $warningShown, SignalSourceInterface $source): void
    {
        $methodsBefore = $this->offeredMethods();
        try {
            Database::transaction(OAuthProvider::getDatabaseName(), function () use ($code, $expectedAfterSource, $warningShown): void {
                $info = $this->resetInfo($code);
                if ($info->source !== ServiceKeySource::HERE || $info->afterSource !== $expectedAfterSource
                    || ($info->warning !== null) !== $warningShown) {
                    throw new TableActionException('This key has changed. Check the reset details again.');
                }

                Hilos::$db->oauthProviders[$code]->actions->writeClientSecret(null);
            });
        } catch (TableActionException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            Logger::error('OAuth client secret reset failed.', ['exception' => $failure::class]);
            throw new TableActionException('The OAuth client secret could not be reset.');
        }

        $this->announceMethodChanges($methodsBefore, $source);
    }

    /**
     * @param ?AuthMethodsSignalData $methodsBefore Offered methods before the committed write
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws InvalidArgumentException When the changed methods cannot be announced
     */
    private function announceMethodChanges(?AuthMethodsSignalData $methodsBefore, SignalSourceInterface $source): void
    {
        $methodsAfter = $this->offeredMethods();
        if ($methodsBefore !== null && $methodsAfter !== null && $methodsBefore->toArray() !== $methodsAfter->toArray()) {
            Hilos::$sr->queueSignal(
                signalSource: $source,
                signalType: new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
                signalName: new SignalName(HilosSignalConstants::HILOS_AUTH_METHODS),
                signalData: new WebSocketSignalData(data: $methodsAfter),
            );
        }
    }

    /**
     * @return ?AuthMethodsSignalData Current sign-in methods, or null when their state cannot be read
     */
    private function offeredMethods(): ?AuthMethodsSignalData
    {
        try {
            return AuthMethodsSignalData::current();
        } catch (HilosException $failure) {
            Logger::error('Sign-in method set could not be read.', ['exception' => $failure::class]);

            return null;
        }
    }
}
