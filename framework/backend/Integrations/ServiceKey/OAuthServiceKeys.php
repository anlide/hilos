<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthConfigSource;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/**
 * Lists each project's OAuth client secrets by provider.
 */
final class OAuthServiceKeys implements ServiceKeyOwnerInterface
{
    private const string PROVIDER_ID = 'providerId';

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
            );
        }

        return $rows;
    }
}
