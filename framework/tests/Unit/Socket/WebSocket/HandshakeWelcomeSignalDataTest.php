<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\WebSocket;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\WebSocket\DTO\HandshakeWelcomeSignalData;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the handshake welcome payload (HIL-267 slice 6).
 *
 * Pins the wire shape the master sends behind the 101 response: the build timestamp plus the
 * nested protectedMode block the frontend reads to learn it is locked out by a cluster freeze -
 * the active flag and, since HIL-268, the words to say so. The master's runtime read that fills
 * the block is exercised by the Playwright protected-mode specs, on one node; the cluster stands
 * do not read the block. Here we lock the serialized shape so the frame never drifts.
 */
final class HandshakeWelcomeSignalDataTest extends TestCase
{
    public function testWelcomeDefaultsToProtectedModeInactive(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
        );

        $this->assertSame(
            [
                HandshakeWelcomeSignalData::BUILD => 'dev',
                HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
                HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN => null,
                HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
                'analyticsEnabled' => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE => [
                    HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_OPERATION => null,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_TITLE => null,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_MESSAGE => null,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
                    HandshakeWelcomeSignalData::PROTECTED_MODE_BANNER_MESSAGE => null,
                ],
            ],
            $welcome->toArray(),
        );
    }

    public function testWelcomeCarriesTheBannerSentenceForAnAdmittedConnection(): void
    {
        // The mirror of the locked-out welcome: no surface copy, because this connection renders
        // no surface, and the sentence of the banner it does render instead.
        $welcome = new HandshakeWelcomeSignalData(
            build: '20260101',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
            protectedModeActive: false,
            protectedModeOperation: 'restore',
            protectedModeAcceptsPass: true,
            protectedModeBannerMessage: 'The restore is being verified.',
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertFalse($restored->protectedModeActive);
        $this->assertTrue($restored->protectedModeAcceptsPass);
        $this->assertNull($restored->protectedModeTitle);
        $this->assertNull($restored->protectedModeMessage);
        $this->assertSame('The restore is being verified.', $restored->protectedModeBannerMessage);
    }

    public function testWelcomeCarriesTheActiveFreezeFlag(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: '20260101',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
            protectedModeActive: true,
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertSame('20260101', $restored->build);
        $this->assertTrue($restored->protectedModeActive);
    }

    public function testWelcomeCarriesTheMaintenanceCopyOfTheRunningOperation(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: '20260101',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
            protectedModeActive: true,
            protectedModeOperation: 'restore',
            protectedModeTitle: 'Maintenance in progress',
            protectedModeMessage: 'The application is briefly unavailable.',
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertSame('restore', $restored->protectedModeOperation);
        $this->assertSame('Maintenance in progress', $restored->protectedModeTitle);
        $this->assertSame('The application is briefly unavailable.', $restored->protectedModeMessage);
    }

    public function testWelcomeNamesTheSessionCookieOfTheDeployment(): void
    {
        // The one thing on the frame the frontend needs in order to WRITE a cookie rather
        // than read one: without the name, a rotation ticket has nowhere to go (HIL-582).
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'renamed_session',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertSame('renamed_session', $restored->sessionCookieName);
    }

    public function testWelcomeFromArrayReadsAbsentCopyOffAFreezeThatHoldsNone(): void
    {
        // No freeze holds, so the three copy fields are genuinely absent - that is the
        // one shape in which they may be missing, and it arrives as null.
        $restored = HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
            ],
        ]);

        $this->assertFalse($restored->protectedModeActive);
        $this->assertFalse($restored->analyticsEnabled);
        $this->assertNull($restored->protectedModeTitle);
        $this->assertNull($restored->protectedModeMessage);
    }

    public function testWelcomeCarriesEnabledAnalyticsThroughTheWirePayload(): void
    {
        $welcome = new HandshakeWelcomeSignalData('dev', 'hilos_session_token', null, 'UTC', analyticsEnabled: true);

        $this->assertTrue(HandshakeWelcomeSignalData::fromArray($welcome->toArray())->analyticsEnabled);
    }

    public function testWelcomeRefusesNonBooleanAnalyticsFlag(): void
    {
        $welcome = new HandshakeWelcomeSignalData('dev', 'hilos_session_token', null, 'UTC');
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage('analyticsEnabled');

        HandshakeWelcomeSignalData::fromArray([...$welcome->toArray(), 'analyticsEnabled' => null]);
    }

    public function testWelcomeFromArrayRefusesCopyThatIsNotText(): void
    {
        // A block that arrived half-built used to put the unusable field down as absent,
        // which handed the frontend a freeze with no words and no way to tell why.
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::PROTECTED_MODE_TITLE);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => true,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_TITLE => 42,
            ],
        ]);
    }

    public function testWelcomeFromArrayRefusesAFrameWithoutItsProtectedModeBlock(): void
    {
        // A welcome that does not say whether a freeze holds is not a welcome saying
        // none does: read as inactive, it would paint the app over a locked-out node.
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::PROTECTED_MODE);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
        ]);
    }

    public function testWelcomeFromArrayRefusesAMalformedProtectedMode(): void
    {
        $this->expectException(InvalidFormatException::class);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => 'not-an-array',
        ]);
    }

    public function testWelcomeCarriesBothVerificationBits(): void
    {
        // A connection arriving mid-window learns two different things from the same block:
        // that the window is open at all, and whether it has a code to take yet.
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
            protectedModeActive: true,
            protectedModeAcceptsPass: true,
            protectedModePassIssued: true,
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertTrue($restored->protectedModeAcceptsPass);
        $this->assertTrue($restored->protectedModePassIssued);
    }

    public function testWelcomeInsideAnEmptyWindowSaysNothingIsMinted(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
            protectedModeActive: true,
            protectedModeAcceptsPass: true,
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertTrue($restored->protectedModeAcceptsPass);
        $this->assertFalse($restored->protectedModePassIssued);
    }

    public function testWelcomeFromArrayRefusesABlockWithoutTheMintedFlag(): void
    {
        // Read as absent it would default to "nothing minted", which is the safe direction on a
        // stub but the wrong one for a verifier holding a key: he would be shown the sentence
        // that says to wait while the field he needs is one bit away.
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => true,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => true,
            ],
        ]);
    }

    public function testWelcomeRoundTripsTheProjectTimeZone(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'Europe/Kyiv',
        );

        $restored = HandshakeWelcomeSignalData::fromArray($welcome->toArray());

        $this->assertSame('Europe/Kyiv', $restored->projectTimeZone);
        $this->assertSame(
            'Europe/Kyiv',
            $restored->toArray()[HandshakeWelcomeSignalData::PROJECT_TIME_ZONE],
        );
    }

    public function testWelcomeRoundTripsTheSessionCookieDomain(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: 'example.org',
            projectTimeZone: 'UTC',
        );

        $payload = $welcome->toArray();
        $restored = HandshakeWelcomeSignalData::fromArray($payload);

        $this->assertSame('example.org', $payload[HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN]);
        $this->assertSame('example.org', $restored->sessionCookieDomain);
        $this->assertSame(
            'example.org',
            $restored->toArray()[HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN],
        );
    }

    public function testWelcomeRoundTripsANullSessionCookieDomain(): void
    {
        $welcome = new HandshakeWelcomeSignalData(
            build: 'dev',
            sessionCookieName: 'hilos_session_token',
            sessionCookieDomain: null,
            projectTimeZone: 'UTC',
        );

        $payload = $welcome->toArray();
        $restored = HandshakeWelcomeSignalData::fromArray($payload);

        $this->assertArrayHasKey(HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN, $payload);
        $this->assertNull($payload[HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN]);
        $this->assertNull($restored->sessionCookieDomain);
    }

    public function testWelcomeFromArrayRefusesAnEmptySessionCookieDomain(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN => '',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
            ],
        ]);
    }

    public function testWelcomeFromArrayRefusesASessionCookieDomainThatIsNotText(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::SESSION_COOKIE_DOMAIN => 42,
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 'UTC',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
            ],
        ]);
    }

    public function testWelcomeFromArrayRefusesAFrameWithoutItsProjectTimeZone(): void
    {
        // A welcome that does not name a zone is not a welcome saying UTC: the
        // installation's answer is what the frame carries, and a missing field is
        // a broken frame.
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::PROJECT_TIME_ZONE);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
            ],
        ]);
    }

    public function testWelcomeFromArrayRefusesAProjectTimeZoneThatIsNotText(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(HandshakeWelcomeSignalData::PROJECT_TIME_ZONE);

        HandshakeWelcomeSignalData::fromArray([
            HandshakeWelcomeSignalData::BUILD => 'dev',
            HandshakeWelcomeSignalData::SESSION_COOKIE_NAME => 'hilos_session_token',
            HandshakeWelcomeSignalData::PROJECT_TIME_ZONE => 42,
            HandshakeWelcomeSignalData::PROTECTED_MODE => [
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACTIVE => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_ACCEPTS_PASS => false,
                HandshakeWelcomeSignalData::PROTECTED_MODE_PASS_ISSUED => false,
            ],
        ]);
    }
}
