<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Contacts\DTO\ContactsTestContactCreateCommandData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\AbstractCommandChannelTestCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecution;
use Hilos\Core\CLI\Commands\ContactsTestBlockClearCommand;
use Hilos\Core\CLI\Commands\ContactsTestBlockCreateCommand;
use Hilos\Core\CLI\Commands\ContactsTestContactClearCommand;
use Hilos\Core\CLI\Commands\ContactsTestContactCreateCommand;
use Hilos\Core\CLI\Commands\DatabaseFreeCommand;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Contracts for the contacts test CLI commands and their four command-channel DTOs. */
final class ContactsTestFixtureCommandsTest extends TestCase
{
    private const string CHANNEL_ADDRESS = '127.0.0.1:8094';

    private ?EnvAccessor $previousEnv = null;
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = Hilos::$env;
        putenv('APP_ENV=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    public function testAllFourCommandsAreRegisteredInCliManager(): void
    {
        $classes = new CliManager(['cli.php'])->commandClasses();

        self::assertSame(ContactsTestBlockCreateCommand::class, $classes[CliCommands::CONTACTS_TEST_BLOCK_CREATE] ?? null);
        self::assertSame(ContactsTestBlockClearCommand::class, $classes[CliCommands::CONTACTS_TEST_BLOCK_CLEAR] ?? null);
        self::assertSame(ContactsTestContactCreateCommand::class, $classes[CliCommands::CONTACTS_TEST_CONTACT_CREATE] ?? null);
        self::assertSame(ContactsTestContactClearCommand::class, $classes[CliCommands::CONTACTS_TEST_CONTACT_CLEAR] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, list<string>, array<string, mixed>, list<string>, array<string, mixed>, array<string, mixed>}>
     */
    public static function validCommandCalls(): iterable
    {
        yield 'block create defaults' => [
            'block:create',
            'test:contacts:block:create',
            ['description', 'position'],
            [],
            ['Support'],
            ['title' => 'Support', 'description' => null, 'position' => null],
            ['id' => 11, 'title' => 'Support', 'description' => null, 'position' => 1],
        ];
        yield 'block create with description and position' => [
            'block:create',
            'test:contacts:block:create',
            ['description', 'position'],
            ['description' => 'Reach us anytime', 'position' => '3'],
            ['Support'],
            ['title' => 'Support', 'description' => 'Reach us anytime', 'position' => 3],
            ['id' => 12, 'title' => 'Support', 'description' => 'Reach us anytime', 'position' => 3],
        ];
        yield 'block create with empty description string' => [
            'block:create',
            'test:contacts:block:create',
            ['description', 'position'],
            ['description' => ''],
            ['Support'],
            ['title' => 'Support', 'description' => '', 'position' => null],
            ['id' => 13, 'title' => 'Support', 'description' => null, 'position' => 1],
        ];
        yield 'block clear by id' => [
            'block:clear',
            'test:contacts:block:clear',
            ['title'],
            [],
            ['11'],
            ['id' => 11],
            ['deletedIds' => [11]],
        ];
        yield 'block clear by title' => [
            'block:clear',
            'test:contacts:block:clear',
            ['title'],
            ['title' => 'Support'],
            [],
            ['title' => 'Support'],
            ['deletedIds' => [11, 12]],
        ];
        yield 'block clear absent' => [
            'block:clear',
            'test:contacts:block:clear',
            ['title'],
            [],
            ['99'],
            ['id' => 99],
            ['deletedIds' => []],
        ];
        yield 'contact create defaults' => [
            'contact:create',
            'test:contacts:contact:create',
            ['label', 'visible', 'position'],
            [],
            ['11', 'email', 'hello@example.com'],
            [
                'blockId' => 11,
                'type' => 'email',
                'value' => 'hello@example.com',
                'label' => null,
                'visible' => true,
                'position' => null,
            ],
            [
                'id' => 21,
                'blockId' => 11,
                'type' => 'email',
                'label' => null,
                'value' => 'hello@example.com',
                'position' => 1,
                'visible' => true,
            ],
        ];
        yield 'contact create all options hidden' => [
            'contact:create',
            'test:contacts:contact:create',
            ['label', 'visible', 'position'],
            ['label' => 'Support desk', 'visible' => '0', 'position' => '4'],
            ['11', 'telegram', '@hilos_team'],
            [
                'blockId' => 11,
                'type' => 'telegram',
                'value' => '@hilos_team',
                'label' => 'Support desk',
                'visible' => false,
                'position' => 4,
            ],
            [
                'id' => 22,
                'blockId' => 11,
                'type' => 'telegram',
                'label' => 'Support desk',
                'value' => '@hilos_team',
                'position' => 4,
                'visible' => false,
            ],
        ];
        yield 'contact clear existing' => [
            'contact:clear',
            'test:contacts:contact:clear',
            [],
            [],
            ['21'],
            ['id' => 21],
            ['id' => 21, 'deleted' => true],
        ];
        yield 'contact clear absent' => [
            'contact:clear',
            'test:contacts:contact:clear',
            [],
            [],
            ['99'],
            ['id' => 99],
            ['id' => 99, 'deleted' => false],
        ];
    }

    /**
     * @param string $kind Command spy key
     * @param string $expectedName Exact CLI command name
     * @param list<string> $declaredOptions Exact OPTIONS contract
     * @param array<string, mixed> $options Parsed CLI options
     * @param list<string> $args Positional CLI arguments
     * @param array<string, mixed> $expectedPayload Exact channel payload
     * @param array<string, mixed> $replyPayload Canned daemon reply payload
     */
    #[DataProvider('validCommandCalls')]
    public function testLiteralWirePayloadOutputAndExecutionBoundary(
        string $kind,
        string $expectedName,
        array $declaredOptions,
        array $options,
        array $args,
        array $expectedPayload,
        array $replyPayload,
    ): void {
        $command = self::spy($kind);
        $command->result = CommandChannelResult::replied(CommandReplyDTO::ok('cid', $replyPayload), self::CHANNEL_ADDRESS);

        self::assertSame($expectedName, $command->getName());
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly($command->getName()));
        self::assertArrayHasKey($command->getName(), ContactsLibraryAgent::AGENT_COMMANDS);
        self::assertInstanceOf(DatabaseFreeCommand::class, $command);
        self::assertEquals(CommandExecution::daemon(), $command->execution());
        self::assertSame($declaredOptions, $command::OPTIONS);
        self::assertStringContainsString($command->getName(), $command->getHelp());

        $this->expectOutputString(json_encode($replyPayload, JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute($options, $args));
        self::assertSame($expectedName, $command->sentCommand);
        self::assertSame($expectedPayload, $command->sentPayload);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<int, mixed>}> */
    public static function malformedInputs(): iterable
    {
        foreach ([[], ['Title', 'extra'], [''], ['   '], [42], [null]] as $index => $args) {
            yield 'block create invalid args ' . $index => ['block:create', [], $args];
        }
        foreach ([true, false, null, 123, []] as $index => $description) {
            yield 'block create non-string description ' . $index => ['block:create', ['description' => $description], ['Support']];
        }
        foreach (['0', '-1', '1.5', '01', ' 2', "2\n", 'abc', str_repeat('9', 30), true, null, []] as $index => $position) {
            yield 'block create invalid position ' . $index => ['block:create', ['position' => $position], ['Support']];
        }

        yield 'block clear neither id nor title' => ['block:clear', [], []];
        yield 'block clear both id and title' => ['block:clear', ['title' => 'Support'], ['11']];
        yield 'block clear extra positional with id' => ['block:clear', [], ['11', '12']];
        foreach (['0', '-1', '1.5', '01', ' 11', "11\n", 'abc', str_repeat('9', 30), true, null, []] as $index => $id) {
            yield 'block clear invalid id ' . $index => ['block:clear', [], [$id]];
        }
        foreach (['', '   ', true, false, null, 11, []] as $index => $title) {
            yield 'block clear invalid title ' . $index => ['block:clear', ['title' => $title], []];
        }

        foreach ([
            [],
            ['11'],
            ['11', 'email'],
            ['11', 'email', 'hello@example.com', 'extra'],
            ['0', 'email', 'hello@example.com'],
            ['-1', 'email', 'hello@example.com'],
            ['1.5', 'email', 'hello@example.com'],
            ['abc', 'email', 'hello@example.com'],
            ['11', '', 'hello@example.com'],
            ['11', '   ', 'hello@example.com'],
            ['11', 'email', ''],
            ['11', 'email', '   '],
            [11, 'email', 'hello@example.com'],
        ] as $index => $args) {
            yield 'contact create invalid args ' . $index => ['contact:create', [], $args];
        }
        foreach ([true, false, null, 123, []] as $index => $label) {
            yield 'contact create non-string label ' . $index => [
                'contact:create',
                ['label' => $label],
                ['11', 'email', 'hello@example.com'],
            ];
        }
        foreach (['2', 'true', 'false', '', '01', ' 1', true, false, 1, 0, null, []] as $index => $visible) {
            yield 'contact create invalid visible ' . $index => [
                'contact:create',
                ['visible' => $visible],
                ['11', 'email', 'hello@example.com'],
            ];
        }
        foreach (['0', '-1', '1.5', '01', ' 2', "2\n", 'abc', str_repeat('9', 30), true, null, []] as $index => $position) {
            yield 'contact create invalid position ' . $index => [
                'contact:create',
                ['position' => $position],
                ['11', 'email', 'hello@example.com'],
            ];
        }

        foreach ([[], ['21', '22'], ['0'], ['-1'], ['1.5'], ['01'], [' 21'], ["21\n"], ['abc'], [str_repeat('9', 30)], [21], [null]] as $i => $args) {
            yield 'contact clear invalid args ' . $i => ['contact:clear', [], $args];
        }
    }

    /**
     * @param string $kind Command spy key
     * @param array<string, mixed> $options Invalid options
     * @param array<int, mixed> $args Invalid positional arguments
     */
    #[DataProvider('malformedInputs')]
    public function testMalformedInputPrintsUsageWithoutOpeningChannel(string $kind, array $options, array $args): void
    {
        $command = self::spy($kind);
        ob_start();
        try {
            self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute($options, $args));
        } finally {
            $output = ob_get_clean();
        }

        self::assertStringContainsString('Usage:', (string)$output);
        self::assertNull($command->sentCommand);
    }

    public function testCliManagerRefusesUndeclaredOptionsBeforeTheChannel(): void
    {
        foreach (['block:create', 'block:clear', 'contact:create', 'contact:clear'] as $kind) {
            $command = self::spy($kind);
            $manager = new ContactsFixtureCliManager(['cli.php', $command->getName(), '--unknown=1'], $command);
            self::assertSame(ExitCode::INVALID_ARGUMENT, $manager->answerWithoutRunning());
            self::assertSame(
                'Unknown option --unknown for ' . $command->getName() . '; see php cli.php help ' . $command->getName(),
                $manager->standardError,
            );
            self::assertNull($command->sentCommand);
        }
    }

    public function testEveryCommandRefusesProductionStagingAndUnsetEnvironment(): void
    {
        foreach ([AppEnv::PROD->value, 'production', AppEnv::STAGING->value, null] as $environment) {
            $environment === null ? putenv('APP_ENV') : putenv('APP_ENV=' . $environment);
            Hilos::$env = new EnvAccessor();

            foreach (['block:create', 'block:clear', 'contact:create', 'contact:clear'] as $kind) {
                $command = self::spy($kind);
                try {
                    $command->execute([], []);
                    self::fail('Production-like or unset environment must refuse ' . $command->getName());
                } catch (TestOnlyCommandOnProductionException) {
                    self::assertNull($command->sentCommand);
                }
            }
        }
    }

    public function testEnvExceptionReturnsConfigError(): void
    {
        $validCalls = [
            'block:create' => [[], ['Support']],
            'block:clear' => [[], ['11']],
            'contact:create' => [[], ['11', 'email', 'hello@example.com']],
            'contact:clear' => [[], ['21']],
        ];

        foreach ($validCalls as $kind => [$options, $args]) {
            $command = self::spy($kind);
            $command->throwOnSend = new EnvException('Missing COMMAND_PORT');
            ob_start();
            try {
                self::assertSame(ExitCode::CONFIG_ERROR, $command->execute($options, $args));
            } finally {
                $output = ob_get_clean();
            }
            self::assertSame("Error: Missing COMMAND_PORT\n", $output);
        }
    }

    public function testChannelFailuresRefusalsAndMalformedRepliesReturnError(): void
    {
        $cases = [
            'block:create' => [
                [],
                ['Support'],
                [
                    [],
                    ['id' => 0, 'title' => 'Support', 'description' => null, 'position' => 1],
                    ['id' => '11', 'title' => 'Support', 'description' => null, 'position' => 1],
                    ['id' => 11, 'title' => 123, 'description' => null, 'position' => 1],
                    ['id' => 11, 'title' => 'Support', 'position' => 1],
                    ['id' => 11, 'title' => 'Support', 'description' => 123, 'position' => 1],
                    ['id' => 11, 'title' => 'Support', 'description' => null, 'position' => 0],
                ],
            ],
            'block:clear' => [
                [],
                ['11'],
                [
                    [],
                    ['deletedIds' => '11'],
                    ['deletedIds' => ['a' => 11]],
                    ['deletedIds' => [0]],
                    ['deletedIds' => ['11']],
                ],
            ],
            'contact:create' => [
                [],
                ['11', 'email', 'hello@example.com'],
                self::malformedContactCreateReplies(),
            ],
            'contact:clear' => [
                [],
                ['21'],
                [
                    [],
                    ['id' => 22, 'deleted' => true],
                    ['id' => '21', 'deleted' => true],
                    ['id' => 21, 'deleted' => 1],
                ],
            ],
        ];

        $refused = CommandChannelResult::replied(
            CommandReplyDTO::error('cid', 'Contact block does not exist.'),
            self::CHANNEL_ADDRESS,
        );

        foreach ($cases as $kind => [$options, $args, $badPayloads]) {
            foreach ([
                [$refused, 'Refused: Contact block does not exist.'],
                [CommandChannelResult::unreachable(self::CHANNEL_ADDRESS), 'Cannot reach the daemon command channel at ' . self::CHANNEL_ADDRESS],
                [CommandChannelResult::timedOut(self::CHANNEL_ADDRESS), 'The daemon did not answer '],
            ] as [$result, $expectedStderr]) {
                $command = self::spy($kind);
                $command->result = $result;
                self::assertSame(ExitCode::ERROR, $command->execute($options, $args));
                self::assertStringContainsString($expectedStderr, $command->standardError);
            }

            foreach ($badPayloads as $badPayload) {
                $command = self::spy($kind);
                $command->result = CommandChannelResult::replied(CommandReplyDTO::ok('cid', $badPayload), self::CHANNEL_ADDRESS);
                ob_start();
                try {
                    self::assertSame(ExitCode::ERROR, $command->execute($options, $args));
                } finally {
                    $output = ob_get_clean();
                }
                self::assertStringContainsString('Command failed:', (string)$output);
            }
        }
    }

    public function testBlockCreateDtoRoundtripAndValidation(): void
    {
        $dto = ContactsTestBlockCreateCommandData::fromArray(['title' => 'Author']);
        self::assertSame('Author', $dto->title);
        self::assertNull($dto->description);
        self::assertNull($dto->position);
        self::assertSame(['title' => 'Author', 'description' => null, 'position' => null], $dto->toArray());

        $full = ContactsTestBlockCreateCommandData::fromArray([
            'title' => 'Author',
            'description' => 'Direct lines',
            'position' => 2,
        ]);
        self::assertSame(
            ['title' => 'Author', 'description' => 'Direct lines', 'position' => 2],
            ContactsTestBlockCreateCommandData::fromArray($full->toArray())->toArray(),
        );

        foreach ([
            [],
            ['title' => 123],
            ['title' => 'Author', 'description' => 123],
            ['title' => 'Author', 'position' => '2'],
            ['title' => 'Author', 'position' => 0],
            ['title' => 'Author', 'position' => -3],
        ] as $invalid) {
            try {
                ContactsTestBlockCreateCommandData::fromArray($invalid);
                self::fail('Invalid block create payload must throw InvalidFormatException.');
            } catch (InvalidFormatException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBlockClearDtoRoundtripAndXorValidation(): void
    {
        $byId = ContactsTestBlockClearCommandData::fromArray(['id' => 7]);
        self::assertSame(7, $byId->id);
        self::assertNull($byId->title);
        self::assertSame(['id' => 7], $byId->toArray());
        self::assertSame(['id' => 7], ContactsTestBlockClearCommandData::fromArray($byId->toArray())->toArray());

        $byTitle = ContactsTestBlockClearCommandData::fromArray(['title' => 'Support']);
        self::assertNull($byTitle->id);
        self::assertSame('Support', $byTitle->title);
        self::assertSame(['title' => 'Support'], $byTitle->toArray());
        self::assertSame(['title' => 'Support'], ContactsTestBlockClearCommandData::fromArray($byTitle->toArray())->toArray());

        foreach ([
            [],
            ['id' => 7, 'title' => 'Support'],
            ['id' => 0],
            ['id' => -1],
            ['id' => '7'],
            ['title' => ''],
            ['title' => '   '],
            ['title' => 123],
        ] as $invalid) {
            try {
                ContactsTestBlockClearCommandData::fromArray($invalid);
                self::fail('Invalid block clear payload must throw InvalidFormatException.');
            } catch (InvalidFormatException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testContactCreateDtoRoundtripAndStrictBoolValidation(): void
    {
        $dto = ContactsTestContactCreateCommandData::fromArray([
            'blockId' => 5,
            'type' => 'email',
            'value' => 'hello@example.com',
            'label' => 'Support',
            'visible' => false,
            'position' => 2,
        ]);
        self::assertSame(5, $dto->blockId);
        self::assertSame('email', $dto->type);
        self::assertSame('hello@example.com', $dto->value);
        self::assertSame('Support', $dto->label);
        self::assertFalse($dto->visible);
        self::assertSame(2, $dto->position);
        self::assertSame(
            $dto->toArray(),
            ContactsTestContactCreateCommandData::fromArray($dto->toArray())->toArray(),
        );

        $minimal = ContactsTestContactCreateCommandData::fromArray([
            'blockId' => 5,
            'type' => 'email',
            'value' => 'hello@example.com',
            'visible' => true,
        ]);
        self::assertNull($minimal->label);
        self::assertNull($minimal->position);
        self::assertTrue($minimal->visible);

        $valid = ['blockId' => 5, 'type' => 'email', 'value' => 'hello@example.com', 'visible' => true];
        foreach ([
            array_diff_key($valid, ['blockId' => true]),
            array_diff_key($valid, ['type' => true]),
            array_diff_key($valid, ['value' => true]),
            array_diff_key($valid, ['visible' => true]),
            [...$valid, 'blockId' => 0],
            [...$valid, 'blockId' => -2],
            [...$valid, 'blockId' => '5'],
            [...$valid, 'type' => 1],
            [...$valid, 'value' => 1],
            [...$valid, 'label' => 1],
            [...$valid, 'visible' => 1],
            [...$valid, 'visible' => '1'],
            [...$valid, 'visible' => null],
            [...$valid, 'position' => 0],
            [...$valid, 'position' => -1],
            [...$valid, 'position' => '2'],
        ] as $invalid) {
            try {
                ContactsTestContactCreateCommandData::fromArray($invalid);
                self::fail('Invalid contact create payload must throw InvalidFormatException.');
            } catch (InvalidFormatException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testContactClearDtoRoundtripAndValidation(): void
    {
        $dto = ContactsTestContactClearCommandData::fromArray(['id' => 19]);
        self::assertSame(19, $dto->id);
        self::assertSame(['id' => 19], $dto->toArray());
        self::assertSame(['id' => 19], ContactsTestContactClearCommandData::fromArray($dto->toArray())->toArray());

        foreach ([[], ['id' => 0], ['id' => -4], ['id' => '19'], ['id' => null]] as $invalid) {
            try {
                ContactsTestContactClearCommandData::fromArray($invalid);
                self::fail('Invalid contact clear payload must throw InvalidFormatException.');
            } catch (InvalidFormatException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param string $kind Command spy key
     * @return ContactsBlockCreateSpy|ContactsBlockClearSpy|ContactsContactCreateSpy|ContactsContactClearSpy
     */
    private static function spy(string $kind): AbstractCommandChannelTestCommand
    {
        return match ($kind) {
            'block:create' => new ContactsBlockCreateSpy(),
            'block:clear' => new ContactsBlockClearSpy(),
            'contact:create' => new ContactsContactCreateSpy(),
            'contact:clear' => new ContactsContactClearSpy(),
        };
    }

    /** @return list<array<string, mixed>> Malformed contact-create replies */
    private static function malformedContactCreateReplies(): array
    {
        $valid = [
            'id' => 21,
            'blockId' => 11,
            'type' => 'email',
            'label' => null,
            'value' => 'hello@example.com',
            'position' => 1,
            'visible' => true,
        ];

        return [
            [],
            [...$valid, 'id' => 0],
            [...$valid, 'blockId' => 0],
            [...$valid, 'type' => 1],
            array_diff_key($valid, ['label' => true]),
            [...$valid, 'label' => 1],
            [...$valid, 'value' => 1],
            [...$valid, 'position' => 0],
            [...$valid, 'visible' => 1],
        ];
    }
}

/** Captures the command channel and stderr boundary for contacts fixture CLI tests. */
trait ContactsFixtureChannelSpy
{
    public ?string $sentCommand = null;

    /** @var ?array<string, mixed> */
    public ?array $sentPayload = null;

    public ?CommandChannelResult $result = null;
    public ?EnvException $throwOnSend = null;
    public string $standardError = '';

    /**
     * @param string $command Wire command name
     * @param array<string, mixed> $payload Wire payload
     * @param ?float $waitSeconds Unused wait budget
     * @return CommandChannelResult Canned reply
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }

        return $this->result ?? CommandChannelResult::replied(CommandReplyDTO::ok('cid', []), '127.0.0.1:1');
    }

    /** @param string $text Refusal or channel failure line */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError .= $text;
    }
}

final class ContactsBlockCreateSpy extends ContactsTestBlockCreateCommand
{
    use ContactsFixtureChannelSpy;
}

final class ContactsBlockClearSpy extends ContactsTestBlockClearCommand
{
    use ContactsFixtureChannelSpy;
}

final class ContactsContactCreateSpy extends ContactsTestContactCreateCommand
{
    use ContactsFixtureChannelSpy;
}

final class ContactsContactClearSpy extends ContactsTestContactClearCommand
{
    use ContactsFixtureChannelSpy;
}

/** Uses the real CLI option parser while capturing stderr and preventing real socket calls. */
final class ContactsFixtureCliManager extends CliManager
{
    public string $standardError = '';

    /**
     * @param list<string> $argv Terminal tokens
     * @param AbstractCommandChannelTestCommand $spy Channel spy registered under the real wire name
     */
    public function __construct(array $argv, public readonly AbstractCommandChannelTestCommand $spy)
    {
        parent::__construct($argv);
    }

    protected function registerProjectCommands(): void
    {
        $this->addCommand($this->spy);
    }

    /** @param string $text Option refusal */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError = $text;
    }
}
