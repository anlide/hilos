<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Verification\VerificationDeliverable;
use Hilos\Auth\Verification\VerificationDeliverer;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Verification\VerificationType;
use Hilos\Testing\IntegrationTest;

/** Mounts the verification table and the claim of the agent that issues the codes. */
abstract class MagicLinkPrimaryOriginEnvironment extends StubTablesRollbackEnvironment
{
    protected const string VERIFICATION_WRITER = 'magic-link-origin-test';

    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->createStubTables('hilos_user_verification');
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::verifications, TruthSourceKeys::all(), self::VERIFICATION_WRITER);
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            TruthSourceRegistry::unregisterAgent(self::VERIFICATION_WRITER);
        } finally {
            parent::releaseIntegrationEnvironment();
        }
    }
}

/** The mailed sign-in link opens the installation's primary address, read anew for each issue. */
#[IntegrationTest]
final class MagicLinkPrimaryOriginIntegrationTest extends MagicLinkPrimaryOriginEnvironment
{
    private const string EMAIL = 'user+tag@example.org';
    private const string RETIRED_SETTING = 'HILOS_MAGIC_LINK_URL';

    public function testTheLinkOpensTheFirstOriginAndBothHalvesOfTheLetterSignIn(): void
    {
        $this->withEnvironment(
            [EnvConstants::HILOS_ORIGINS->name => 'https://new.example.net:8443,https://de.example.org'],
            function (): void {
                $service = new CapturingVerificationService();
                $letter = $this->issue($service, self::EMAIL);

                self::assertNotNull($letter->link);
                self::assertSame(1, preg_match(
                    '~^https://new\.example\.net:8443/auth/magic\?email=user%2Btag%40example\.org&token=([0-9a-f]{64})$~D',
                    $letter->link,
                    $match,
                ), $letter->link);
                self::assertMatchesRegularExpression('/^[0-9]{6}$/D', $letter->code);
                self::assertTrue($this->verify($service, VerificationType::MAGIC_LINK, $match[1]));
                self::assertTrue($this->verify($service, VerificationType::MAGIC_LINK_CODE, $letter->code));
            },
        );
    }

    /** The second letter goes to another address because the first one is still in its resend cooldown. */
    public function testTheRetiredSettingChangesNothingAndAReorderedListMovesTheNextLink(): void
    {
        $this->withEnvironment(
            [
                self::RETIRED_SETTING => 'https://legacy.example.org:9443/custom',
                EnvConstants::HILOS_ORIGINS->name => 'https://new.example.net:8443,https://moved.example.org:9443',
            ],
            function (): void {
                $service = new CapturingVerificationService();
                $first = $this->issue($service, self::EMAIL);
                putenv(EnvConstants::HILOS_ORIGINS->name . '=https://moved.example.org:9443,https://new.example.net:8443');
                $second = $this->issue($service, 'other@example.org');

                self::assertStringStartsWith('https://new.example.net:8443/auth/magic?email=user%2Btag%40example.org&token=', (string)$first->link);
                self::assertStringStartsWith('https://moved.example.org:9443/auth/magic?email=other%40example.org&token=', (string)$second->link);
            },
        );
    }

    /**
     * @param CapturingVerificationService $service Service that keeps the letter instead of sending it
     * @param string $email Address the link is ordered for
     * @return VerificationDeliverable Content of the one letter this issue produced
     */
    private function issue(CapturingVerificationService $service, string $email): VerificationDeliverable
    {
        $before = count($service->letters);
        $outcome = ExecutionContext::run(
            new ExecutionFrame(agentId: self::VERIFICATION_WRITER),
            static fn () => $service->issue(VerificationType::MAGIC_LINK, $email, null),
        );
        self::assertTrue($outcome->sent);
        self::assertCount($before + 1, $service->letters);

        return $service->letters[$before];
    }

    /**
     * @param CapturingVerificationService $service Service that issued the letter
     * @param string $type Half of the letter being answered
     * @param string $secret Token of the link or the companion code
     * @return bool True when the secret was accepted
     */
    private function verify(CapturingVerificationService $service, string $type, string $secret): bool
    {
        return ExecutionContext::run(
            new ExecutionFrame(agentId: self::VERIFICATION_WRITER),
            static fn (): bool => $service->verifyCode($type, self::EMAIL, $secret),
        );
    }

    /**
     * @param array<string, string> $values Process environment for the case
     * @param callable(): void $prove Case body run under it
     */
    private function withEnvironment(array $values, callable $prove): void
    {
        $previous = [];
        foreach ($values as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        try {
            $prove();
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }
}

/** Keeps every letter in memory instead of handing it to a transport. */
final class CapturingVerificationService extends VerificationService implements VerificationDeliverer
{
    /** @var list<VerificationDeliverable> Letters in the order they were issued */
    public array $letters = [];

    /**
     * @param string $identifier Normalized target of the letter
     * @param string $type Verification type (see VerificationType)
     * @param VerificationDeliverable $deliverable Plaintext content of the letter
     * @param ?string $progressTicket Unused here - nobody watches this send
     */
    public function deliver(
        string $identifier,
        string $type,
        VerificationDeliverable $deliverable,
        ?string $progressTicket = null,
    ): void {
        $this->letters[] = $deliverable;
    }

    /** @return VerificationDeliverer This service itself */
    protected function createDeliverer(): VerificationDeliverer
    {
        return $this;
    }
}
