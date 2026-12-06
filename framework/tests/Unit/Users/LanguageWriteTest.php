<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use Hilos\Users\DTO\UserSessionsRestateSignalData;
use Hilos\Users\DTO\UserThemePickWriteSignalData;
use PHPUnit\Framework\TestCase;

/** The owner writes before announcing; announcement failure cannot refuse a completed write. */
final class LanguageWriteTest extends TestCase
{
    private ?HilosDbContext $previousDb = null;

    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        Hilos::$db = new PersonWriteTestDb();
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;

        parent::tearDown();
    }

    /** The sequence and the address survive both a language with locale and a language alone. */
    public function testSuccessfulWritingRestatesThePersonAndReturnsTheUnchangedAsk(): void
    {
        foreach ([
            [1, 10],
            [1, null],
        ] as [$languageId, $localeId]) {
            $agent = new LanguageWriteTestAgent('42');
            $ask = $this->ask($languageId, $localeId);
            $before = $ask->toArray();
            $this->write($agent, $ask);

            self::assertSame($languageId, $agent->writtenLanguageId);
            self::assertSame($localeId, $agent->writtenLocaleId);
            self::assertSame(['write', HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, 'language_done'], $agent->events);
            self::assertSame([HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, 'language_done'], array_keys($agent->sent));
            self::assertInstanceOf(UserSessionsRestateSignalData::class, $agent->sent[HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE]);
            self::assertSame(42, $agent->sent[HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE]->userId);
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $agent->sent['language_done']);
            self::assertNull($agent->sent['language_done']->error);
            self::assertNull($agent->sent['language_done']->errorType);
            self::assertNull($agent->sent['language_done']->errorDetail);
            self::assertSame($ask, $agent->sent['language_done']->ask);
            self::assertSame($before, $agent->sent['language_done']->ask->toArray());
        }
    }

    /** A rejected write answers the same ask with public words and announces nothing. */
    public function testARefusedWriteDoesNotRestate(): void
    {
        $agent = new LanguageWriteTestAgent('42');
        $agent->refuseWrite = true;
        $ask = $this->ask(1, 10);
        $this->write($agent, $ask);

        self::assertNull($agent->writtenLanguageId);
        self::assertNull($agent->writtenLocaleId);
        self::assertSame(['write', 'language_done'], $agent->events);
        self::assertSame(['language_done'], array_keys($agent->sent));
        self::assertSame('Language refused', $agent->sent['language_done']->error);
        self::assertSame($ask, $agent->sent['language_done']->ask);
    }

    /** A failed restate attempt is logged, then the coordinator still receives success. */
    public function testARefusedRestateIsLoggedAndKeepsTheSuccessfulAnswer(): void
    {
        $agent = new LanguageWriteTestAgent('42');
        $agent->refuseRestate = true;
        $ask = $this->ask(1, 10);
        $this->write($agent, $ask);

        self::assertSame(1, $agent->writtenLanguageId);
        self::assertSame(10, $agent->writtenLocaleId);
        self::assertSame(['write', HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE, 'log', 'language_done'], $agent->events);
        self::assertSame(['language_done'], array_keys($agent->sent));
        self::assertNull($agent->sent['language_done']->error);
        self::assertSame($ask, $agent->sent['language_done']->ask);
        self::assertSame(['Language restate for #42 failed: Restate transport refused'], $agent->errors);
    }

    /** An incompatible DTO cannot reach the writer. */
    public function testTheWriteSignalRefusesAnotherPayloadType(): void
    {
        $agent = new LanguageWriteTestAgent('42');
        try {
            $agent->onSignalAgent(
                new AgentSignalData(data: new UserThemePickWriteSignalData(42, 'dark', 'theme_done', 'key', null, 'theme', null)),
                '',
                HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE,
            );
            self::fail('The language signal must reject a theme DTO');
        } catch (InvalidAgentSignalPayloadException) {
            self::assertSame([], $agent->events);
            self::assertSame([], $agent->sent);
        }
    }

    /** A mismatched address is refused before any write or answer. */
    public function testAnotherPersonCannotRetargetTheOwner(): void
    {
        $agent = new LanguageWriteTestAgent('41');
        try {
            $this->write($agent, $this->ask(1, 10));
            self::fail('The owner must reject an ask naming another person');
        } catch (AgentException $refusal) {
            self::assertStringContainsString('user #42 reached the agent of user #41', $refusal->getMessage());
            self::assertSame([], $agent->events);
            self::assertSame([], $agent->sent);
        }
    }

    /**
     * @param int $languageId Requested language
     * @param ?int $localeId Requested locale
     * @return UserLanguageWriteSignalData Ask with the coordinator's continuation intact
     */
    private function ask(int $languageId, ?int $localeId): UserLanguageWriteSignalData
    {
        return new UserLanguageWriteSignalData(42, $languageId, $localeId, 'language_done', 'key', 'request-1', 'language', 'Saved');
    }

    /**
     * @param LanguageWriteTestAgent $agent Owner under test
     * @param UserLanguageWriteSignalData $ask Requested choice and continuation
     */
    private function write(LanguageWriteTestAgent $agent, UserLanguageWriteSignalData $ask): void
    {
        $agent->onSignalAgent(new AgentSignalData(data: $ask), '', HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE);
    }
}

/** Replaces persistence and transport while retaining the production owner's outcome handling. */
final class LanguageWriteTestAgent extends AbstractUserAgent
{
    public ?int $writtenLanguageId = null;
    public ?int $writtenLocaleId = null;
    public bool $refuseWrite = false;
    public bool $refuseRestate = false;
    /** @var array<string, SignalDataInterface> Frames successfully queued, in order */
    public array $sent = [];
    /** @var list<string> Write, transport and logging attempts, in order */
    public array $events = [];
    /** @var list<string> Announcement failures */
    public array $errors = [];

    /**
     * @param string $signalName Frame name
     * @param SignalDataInterface $data Frame payload
     * @param ?string $commandAttemptId Parking identity explicitly passed by the sender
     * @return int Send number for the captured signal
     */
    public function sendToAgent(string $signalName, SignalDataInterface $data, ?string $commandAttemptId = null): int
    {
        $this->events[] = $signalName;
        if ($this->refuseRestate && $signalName === HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE) {
            throw new InvalidArgumentException('Restate transport refused');
        }
        $this->sent[$signalName] = $data;
        return count($this->events);
    }

    /**
     * @param int $languageId
     * @param ?int $localeId
     */
    protected function writeLanguage(int $languageId, ?int $localeId): void
    {
        $this->events[] = 'write';
        if ($this->refuseWrite) {
            throw new ValidationException('Language refused');
        }
        $this->writtenLanguageId = $languageId;
        $this->writtenLocaleId = $localeId;
    }

    /** @param string $message Failure to record */
    protected function logAgentError(string $message): void
    {
        $this->events[] = 'log';
        $this->errors[] = $message;
    }
}
