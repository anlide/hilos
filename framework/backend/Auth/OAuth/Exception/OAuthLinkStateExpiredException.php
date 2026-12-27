<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth\Exception;

use Hilos\Core\Exception\PersonFacingFailure;

/** A verified profile link attempt has passed its deadline. */
final class OAuthLinkStateExpiredException extends OAuthStateException implements PersonFacingFailure
{
    public const string ERROR_CODE = 'oauth_link_expired';
    public const string MESSAGE = 'Linking was not completed. Return to your original profile and try again.';
}
