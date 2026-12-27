<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Hilos;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpSource;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureEnvironment;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;

/**
 * Whom the fixture operations admit when the rights are read from the stored people, and what the
 * executor does with an admitted call.
 *
 * A refused call is built together with its execution, so an admission given by mistake would reach
 * the executor and show.
 */
#[IntegrationTest]
final class McpAdmissionIntegrationTest extends McpWriteFixtureEnvironment
{
    use PersonAgentFrames;

    private const string NEW_LABEL = 'New label';

    public function testAGuestSeesFindAndCountAndIsAskedToSignInToChange(): void
    {
        $guest = McpCaller::guest(McpAddress::SITE);

        self::assertSame([McpWriteFixtureHilos::FIND, McpWriteFixtureHilos::COUNT], self::visibleNames($guest));
        $this->assertRefused(McpOutcome::SIGN_IN_REQUIRED, fn () => $this->execute(self::changeCall($guest, $this->recordId)));
    }

    public function testAPersonSeesTheSiteOperationsAndChangesTheRecordByADirectCall(): void
    {
        $person = McpCaller::person(McpAddress::SITE, self::USER_ID);

        self::assertSame(
            [McpWriteFixtureHilos::CHANGE, McpWriteFixtureHilos::DELETE, McpWriteFixtureHilos::FIND, McpWriteFixtureHilos::COUNT],
            self::visibleNames($person),
        );
        $this->execute(self::changeCall($person, $this->recordId));

        self::assertSame([['id' => $this->recordId, 'label' => self::NEW_LABEL]], $this->storedRecord($this->recordId));
    }

    public function testADeleteCalledByItsOwnNameIsAnsweredWrongLevelAndRunsAtTheDeleteLevel(): void
    {
        $person = McpCaller::person(McpAddress::SITE, self::USER_ID);
        $arguments = ['id' => $this->recordId];

        $this->assertRefused(McpOutcome::WRONG_LEVEL, fn () => $this->execute(
            McpAdmittedCall::direct(Hilos::mcpOperations(), $person, McpWriteFixtureHilos::DELETE, $arguments),
        ));
        $this->execute(self::deleteCall($person, $this->recordId));

        self::assertSame([], $this->storedRecord($this->recordId));
    }

    public function testAChangeRunAtTheReadLevelIsAnsweredWrongLevel(): void
    {
        $this->assertRefused(McpOutcome::WRONG_LEVEL, fn () => $this->execute(McpAdmittedCall::run(
            Hilos::mcpOperations(),
            McpCaller::person(McpAddress::SITE, self::USER_ID),
            McpLevel::READ,
            McpWriteFixtureHilos::CHANGE,
            ['id' => $this->recordId, 'label' => self::NEW_LABEL],
        )));
    }

    public function testAMistypedParameterNameIsAnsweredInvalidParameters(): void
    {
        $refusal = $this->assertRefused(McpOutcome::INVALID_PARAMETERS, fn () => $this->execute(McpAdmittedCall::direct(
            Hilos::mcpOperations(),
            McpCaller::person(McpAddress::SITE, self::USER_ID),
            McpWriteFixtureHilos::CHANGE,
            ['id' => $this->recordId, 'lable' => self::NEW_LABEL],
        )));

        self::assertSame(['Parameter "label" is required.', 'Parameter "lable" is not declared.'], $refusal->errors);
    }

    public function testAnIdWrittenAsTextIsAnsweredInvalidParameters(): void
    {
        $refusal = $this->assertRefused(McpOutcome::INVALID_PARAMETERS, fn () => $this->execute(McpAdmittedCall::direct(
            Hilos::mcpOperations(),
            McpCaller::person(McpAddress::SITE, self::USER_ID),
            McpWriteFixtureHilos::CHANGE,
            ['id' => (string)$this->recordId, 'label' => self::NEW_LABEL],
        )));

        self::assertSame(['Parameter "id" must be of type integer.'], $refusal->errors);
    }

    public function testOnlyAnAdministratorInspectsTheRecordAndOnlyInTheAdmin(): void
    {
        $administrator = McpCaller::person(McpAddress::ADMIN, self::ADMIN_USER_ID);
        $person = McpCaller::person(McpAddress::ADMIN, self::USER_ID);
        $guest = McpCaller::guest(McpAddress::ADMIN);

        self::assertSame([McpWriteFixtureHilos::INSPECT], self::visibleNames($administrator));
        self::assertSame(
            ['id' => $this->recordId, 'label' => self::INITIAL_LABEL],
            $this->execute(self::inspectCall($administrator, $this->recordId)),
        );

        self::assertSame([], self::visibleNames($person));
        $this->assertRefused(McpOutcome::FORBIDDEN, fn () => $this->execute(self::inspectCall($person, $this->recordId)));
        self::assertSame([], self::visibleNames($guest));
        $this->assertRefused(McpOutcome::SIGN_IN_REQUIRED, fn () => $this->execute(self::inspectCall($guest, $this->recordId)));

        $administratorOnTheSite = McpCaller::person(McpAddress::SITE, self::ADMIN_USER_ID);
        $this->assertRefused(
            McpOutcome::NOT_FOUND,
            fn () => $this->execute(self::inspectCall($administratorOnTheSite, $this->recordId)),
        );
    }

    public function testARightWithdrawnAfterTheListWasShownRefusesTheNextCallOfTheSameCaller(): void
    {
        $caller = McpCaller::person(McpAddress::ADMIN, self::ADMIN_USER_ID);
        self::assertSame([McpWriteFixtureHilos::INSPECT], self::visibleNames($caller));

        try {
            $this->asPerson(self::ADMIN_USER_ID, static fn () => Hilos::$db->users[self::ADMIN_USER_ID]->actions->setAdmin(false));

            $this->assertRefused(McpOutcome::FORBIDDEN, fn () => $this->execute(self::inspectCall($caller, $this->recordId)));
            self::assertSame([], self::visibleNames($caller));
        } finally {
            $this->releasePersonAgents();
        }
    }

    public function testAnAdmittedCallForARecordThatIsNotThereIsAnsweredNotFoundByTheExecutor(): void
    {
        $person = McpCaller::person(McpAddress::SITE, self::USER_ID);
        $administrator = McpCaller::person(McpAddress::ADMIN, self::ADMIN_USER_ID);
        $missingId = $this->recordId + 1;

        $calls = [
            self::changeCall($person, $missingId),
            self::deleteCall($person, $missingId),
            self::inspectCall($administrator, $missingId),
        ];

        foreach ($calls as $call) {
            $this->assertRefused(McpOutcome::NOT_FOUND, fn () => $this->execute($call));
        }
    }

    public function testAFindWithoutAMatchIsAnEmptyListAndNotARefusal(): void
    {
        $guest = McpCaller::guest(McpAddress::SITE);

        self::assertSame(
            [['id' => $this->recordId, 'label' => self::INITIAL_LABEL]],
            $this->execute(self::findCall($guest, self::INITIAL_LABEL)),
        );
        self::assertSame([], $this->execute(self::findCall($guest, self::NEW_LABEL)));
    }

    /**
     * @param McpCaller $caller Who asks
     * @return list<string> Fixture operations the caller sees, in declaration order
     */
    private static function visibleNames(McpCaller $caller): array
    {
        return array_column(
            array_filter(
                Hilos::mcpOperations()->visibleTo($caller),
                static fn (McpOperationDefinition $operation): bool => $operation->source === McpSource::PROJECT,
            ),
            'name',
        );
    }

    /**
     * @param McpCaller $caller Who calls
     * @param int $id Record to give the new label
     * @return McpAdmittedCall Direct change
     */
    private static function changeCall(McpCaller $caller, int $id): McpAdmittedCall
    {
        return McpAdmittedCall::direct(
            Hilos::mcpOperations(),
            $caller,
            McpWriteFixtureHilos::CHANGE,
            ['id' => $id, 'label' => self::NEW_LABEL],
        );
    }

    /**
     * @param McpCaller $caller Who calls
     * @param int $id Record to delete
     * @return McpAdmittedCall Delete run at its own level
     */
    private static function deleteCall(McpCaller $caller, int $id): McpAdmittedCall
    {
        return McpAdmittedCall::run(Hilos::mcpOperations(), $caller, McpLevel::DELETE, McpWriteFixtureHilos::DELETE, ['id' => $id]);
    }

    /**
     * @param McpCaller $caller Who calls
     * @param string $label Label to look for
     * @return McpAdmittedCall Find run at its own level
     */
    private static function findCall(McpCaller $caller, string $label): McpAdmittedCall
    {
        return McpAdmittedCall::run(Hilos::mcpOperations(), $caller, McpLevel::READ, McpWriteFixtureHilos::FIND, ['label' => $label]);
    }

    /**
     * @param McpCaller $caller Who calls
     * @param int $id Record to read
     * @return McpAdmittedCall Direct inspect
     */
    private static function inspectCall(McpCaller $caller, int $id): McpAdmittedCall
    {
        return McpAdmittedCall::direct(Hilos::mcpOperations(), $caller, McpWriteFixtureHilos::INSPECT, ['id' => $id]);
    }

    /**
     * Has the fixture's executor perform an admitted call under its own frame and a receipt of the agent channel.
     *
     * @param McpAdmittedCall $call Call to perform
     * @return mixed Reply of a reading operation, null after a write
     */
    private function execute(McpAdmittedCall $call): mixed
    {
        $arguments = $call->arguments;

        return $this->asAgent(fn (): mixed => JournalReceiptScope::run(
            JournalReceiptData::agent($call->operation->name, $this->agent->getId()),
            fn (): mixed => match ($call->operation->name) {
                McpWriteFixtureHilos::CHANGE => $this->agent->change($arguments['id'], $arguments['label']),
                McpWriteFixtureHilos::DELETE => $this->agent->delete($arguments['id']),
                McpWriteFixtureHilos::FIND => $this->agent->find($arguments['label']),
                McpWriteFixtureHilos::INSPECT => $this->agent->inspect($arguments['id']),
            },
        ));
    }

    /**
     * Requires the call to be refused and the record to stand as it was created.
     *
     * @param McpOutcome $outcome Expected outcome
     * @param callable(): mixed $call Call under test, with its execution
     * @return McpCallRefusedException The refusal
     */
    private function assertRefused(McpOutcome $outcome, callable $call): McpCallRefusedException
    {
        try {
            $call();
            self::fail("Expected the call to be refused with {$outcome->value}.");
        } catch (McpCallRefusedException $refusal) {
            self::assertSame($outcome, $refusal->outcome);
        }
        self::assertSame([['id' => $this->recordId, 'label' => self::INITIAL_LABEL]], $this->storedRecord($this->recordId));

        return $refusal;
    }
}
