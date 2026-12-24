<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\MagicLink;

use Hilos\Auth\MagicLink\MagicLinkUrl;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvCatalogStub;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the clickable address a magic-link letter carries (HIL-417).
 *
 * The link is assembled once, before either deliverer sees it, so what these lock
 * is the only thing a recipient ever gets: the fixed sign-in path on the primary
 * origin, its port included, with the address and its token appended - whatever
 * characters the address holds.
 */
final class MagicLinkUrlTest extends TestCase
{
    public function testBuildsTheLinkOnAnOriginWithTheDefaultPort(): void
    {
        $url = MagicLinkUrl::build('https://app.example.com', 'user@example.com', 'abc123');

        self::assertSame('https://app.example.com/auth/magic?email=user%40example.com&token=abc123', $url);
    }

    public function testKeepsTheExplicitPortOfTheOrigin(): void
    {
        $url = MagicLinkUrl::build('https://new.example.net:8443', 'user@example.org', 'abc123');

        self::assertSame('https://new.example.net:8443/auth/magic?email=user%40example.org&token=abc123', $url);
    }

    public function testEscapesAnAddressWhoseCharactersWouldRewriteTheQuery(): void
    {
        $url = MagicLinkUrl::build('https://app.example.com', 'a+b&token=evil@example.com', 'abc123');

        self::assertSame(
            'https://app.example.com/auth/magic?email=a%2Bb%26token%3Devil%40example.com&token=abc123',
            $url,
        );
    }

    public function testTheRetiredAddressSettingIsNotDeclared(): void
    {
        $catalog = EnvCatalogStub::getCatalog();
        $declared = array_column(EnvConstants::cases(), 'name');

        self::assertArrayHasKey('HILOS_ORIGINS', $catalog);
        self::assertContains('HILOS_ORIGINS', $declared);
        self::assertArrayNotHasKey('HILOS_MAGIC_LINK_URL', $catalog);
        self::assertNotContains('HILOS_MAGIC_LINK_URL', $declared);
    }
}
