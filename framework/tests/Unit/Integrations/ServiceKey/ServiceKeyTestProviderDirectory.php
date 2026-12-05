<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Integrations\ServiceKey;

use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;

final class ServiceKeyTestProviderDirectory extends OAuthProviderDirectory
{
    /**
     * @return array<string, OAuthProviderDescriptor> Two providers in sign-in order
     */
    protected static function providers(): array
    {
        return [
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GOOGLE, 'Google'),
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                envClientSecretKey: EnvConstants::MAIL_SMTP_PASSWORD,
            ),
        ];
    }
}
