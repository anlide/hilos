<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Users\AbstractHilosUsersPage;
use Hilos\Pages\Users\AbstractHilosUserSessionsPage;
use Hilos\Pages\Users\HilosUserActingSessionsBrowserList;
use Hilos\Pages\Users\HilosUserSessionsBrowserList;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Generator;
use Hilos\Auth\AccountOperation\AccountMergeChoice;
use Hilos\Auth\AccountOperation\AccountOperationCircle;
use Hilos\Auth\AccountOperation\AccountOperationOutcome;
use Hilos\Auth\AccountOperation\AccountOperationAssignmentPayload;
use Hilos\Auth\AccountOperation\AccountOperationOwnerAddress;
use Hilos\Auth\AccountOperation\AccountOperationResultPayload;
use Hilos\Constants\HilosAgentType;
use Hilos\Database\Object\Item\AccountOperation as ObjectAccountOperation;
use Hilos\Database\Object\Item\AccountOperationAssignment as ObjectAccountOperationAssignment;
use Hilos\Database\Object\Item\AccountOperationResult as ObjectAccountOperationResult;
use Hilos\Database\View\Item\AccountOperation;
use Hilos\Users\AccountMergeAvailabilityResolver;
use Hilos\Users\AccountMergeSourceChange;
use Hilos\Users\AccountMergeProgressResolver;
use Hilos\Pages\Users\AccountStandingAudience;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableProgressDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections as StateHilosSessionConnections;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosSessionConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\DTO\HilosUserPresenceSummary;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Tables\Users\AbstractHilosUsersTable;
use Hilos\Tables\Users\HilosUserTableRow;
use Hilos\Tables\Users\HilosMergeCandidatesTable;
use Hilos\TruthSource\RtTruthSourceRegistry;

require_once __DIR__ . '/MergeTableOwnerFrames.php';

/**
 * The framework users table over the framework's own people (HIL-1201).
 *
 * The table reads the people of `hilos_user` itself, so the cases seed them past every action -
 * they are the ground the rows stand on - and read the rows back through the table. Presence
 * comes from a connections collection the fixture project names by key, the one thing a project
 * says to the table; the defaults that read presence and find a connection's person are the
 * framework's, and so is the refusal when the key names a collection that reports no presence.
 */
final class HilosUsersTableIntegrationTest extends HilosSessionIntegrationTestCase
{
    use MergeTableOwnerFrames;

    public function testRealPreparationCancellationAndReleaseRefreshOccupancyWithoutChangingConnectionSlots(): void
    {
        $this->withMergeOwners(function (): void {
            $survivor = self::seedPerson('Survivor');
            $loser = self::seedPerson('Loser');
            $operation = $this->openTableMerge($survivor, $loser);
            $table = $this->table();
            $this->assertMergeBars($survivor, $loser, 0, 2, 'preparing');
            self::assertSame(['reserved' => false, 'available' => true],
                $table->getPage(new TableQueryDTO())->rows[0]->accountMergeAvailability->toArray());
            $asks = $this->mergeFrames();
            $this->deliverMergeFrame($asks[0]);
            $this->assertMergeBars($survivor, $loser, 1, 2, 'preparing');
            self::assertSame(['reserved' => true, 'available' => false], AccountMergeAvailabilityResolver::of($survivor)->toArray());
            self::assertTrue(AccountMergeAvailabilityResolver::of($loser)->available);
            $result = Hilos::$db->accountOperationResults->byAssignment($asks[0]->data->data->assignmentId);
            self::assertNotNull(Database::sql('SELECT `id` FROM `hilos_account_operation_result` WHERE `id` = ?', [$result->id])->row());
            foreach ([
                SourceChange::dbUpdated(HilosDbContext::accountOperations, (string) $operation->id, []),
                SourceChange::dbUpdated(HilosDbContext::accountOperationAssignments, (string) $result->assignmentId, []),
                SourceChange::dbCreated(HilosDbContext::accountOperationResults, (string) $result->id, []),
            ] as $event) {
                $mutations = $table->buildMutationsForSourceEvent($event);
                self::assertEqualsCanonicalizing([$survivor, $loser], array_column($mutations, 'rowKey'));
                self::assertCount(2, $mutations);
                foreach ($mutations as $mutation) {
                    $wire = $table->browserRow($mutation->row);
                    self::assertSame(['users', 'connections', 'merge'], array_keys($wire[BrowserPageSignalData::sources]));
                    self::assertSame(['merged', 'accountMergeAvailability'], array_keys($wire[BrowserPageSignalData::sources]['merge']));
                    self::assertSame(0, $wire[BrowserPageSignalData::sources]['connections']['openSessionCount']);
                    self::assertArrayNotHasKey('accountMergeAvailability', $wire[BrowserPageSignalData::sources]['users']);
                }
            }
            $this->asMergeHolder(fn () => $this->mergeHolder->cancelMerge($operation));
            self::assertTrue(AccountMergeAvailabilityResolver::of($survivor)->reserved);
            $releases = $this->mergeFrames();
            foreach ($releases as $release) {
                $this->deliverMergeFrame($release);
                foreach ($this->mergeFrames() as $answer) {
                    $this->deliverMergeFrame($answer);
                }
            }
            self::assertSame(['reserved' => false, 'available' => true], AccountMergeAvailabilityResolver::of($survivor)->toArray());
            self::assertTrue(AccountMergeAvailabilityResolver::of($loser)->available);
            self::assertSame('not_started', Database::sql('SELECT `outcome` FROM `hilos_account_operation` WHERE `id` = ?',
                [$operation->id])->row()['outcome']);
            self::assertTrue($table->getPage(new TableQueryDTO())->rows[0]->accountMergeAvailability->available);
            self::assertSame([], $this->mergeSnapshot());
            self::assertSame('not_started', AccountMergeProgressResolver::of($survivor)->outcome);
        });
    }

    /** A lawful whole-circle result repaints both consumers without introducing a nullable row key. */
    public function testWholeCircleResultReachesBothRowsOfBothMergeTables(): void
    {
        $this->withMergeOwners(function (): void {
            $first = self::seedPerson('Circle root');
            $second = self::seedPerson('Circle member');
            self::seedPerson('Outside circle');
            $deletion = $this->requestTableDeletion($first);
            $assignment = $this->asMergeHolder(function () use ($deletion, $first, $second) {
                $operation = Hilos::$db->accountOperations->actions->recordErasure(
                    $deletion->id, $first, AccountOperationCircle::fromArray([$second, $first], $first),
                );

                return Hilos::$db->accountOperationAssignments->actions->record(
                    $operation->id, $operation->stage, 'whole-circle',
                    new AccountOperationOwnerAddress(HilosAgentType::HILOS_USER, (string) $first),
                    null, AccountOperationAssignmentPayload::fromJson('{}'),
                );
            });
            $result = $this->asPerson($first, static function () use ($assignment) {
                Database::transactionStart();
                try {
                    $result = Hilos::$db->accountOperationResults->actions->record(
                        $assignment, AccountOperationResultPayload::fromJson('{}'),
                    );
                    Database::transactionCommit();

                    return $result;
                } catch (HilosException $failure) {
                    Database::transactionRollback();
                    throw $failure;
                }
            });
            $saved = Database::sql('SELECT r.*, a.user_id FROM hilos_account_operation_result r'
                . ' JOIN hilos_account_operation_assignment a ON a.id = r.assignment_id WHERE r.id = ?', [$result->id])->row();
            self::assertNotNull($saved);
            self::assertNull($saved['user_id']);
            self::assertSame($assignment->id, (int) $saved['assignment_id']);
            $event = SourceChange::dbCreated(HilosDbContext::accountOperationResults, (string) $result->id, $saved);
            self::assertEqualsCanonicalizing([$first, $second], AccountMergeSourceChange::userIds($event));
            foreach ([$this->table(), new HilosMergeCandidatesTable()] as $table) {
                $mutations = $table->buildMutationsForSourceEvent($event);
                self::assertCount(2, $mutations);
                self::assertEqualsCanonicalizing([$first, $second], array_column($mutations, 'rowKey'));
                foreach ($mutations as $mutation) {
                    self::assertSame(TableMutationType::Update, $mutation->type);
                    self::assertFalse($mutation->row->accountMergeAvailability->available);
                    self::assertSame(['reserved' => false, 'available' => false],
                        $table->browserRow($mutation->row)[BrowserPageSignalData::sources]['merge']['accountMergeAvailability']);
                }
            }
        });
    }

    public function testARealPreparationRefusalKeepsTheOtherSidesReservationUntilItsRelease(): void
    {
        $this->withMergeOwners(function (): void {
            $survivor = self::seedPerson('Survivor');
            $loser = self::seedPerson('Loser');
            $operation = $this->openTableMerge($survivor, $loser,
                new AccountMergeChoice(null, null, true, false));
            foreach (array_reverse($this->mergeFrames()) as $ask) {
                $this->deliverMergeFrame($ask);
                foreach ($this->mergeFrames() as $answer) {
                    $this->deliverMergeFrame($answer);
                }
            }
            self::assertSame('cancelling', $operation->stage);
            $this->assertMergeBars($survivor, $loser, 2, 4, 'refusal');
            self::assertTrue(AccountMergeAvailabilityResolver::of($loser)->reserved);
            $row = $this->table()->getPage(new TableQueryDTO())->rows[1];
            self::assertSame(['reserved' => true, 'available' => false], $row->accountMergeAvailability->toArray());
            $releases = $this->mergeFrames();
            self::assertCount(2, $releases);
            foreach ($releases as $release) {
                $this->deliverMergeFrame($release);
                foreach ($this->mergeFrames() as $answer) {
                    $this->deliverMergeFrame($answer);
                }
            }
            self::assertSame(['reserved' => false, 'available' => true], AccountMergeAvailabilityResolver::of($loser)->toArray());
            self::assertSame([], $this->mergeSnapshot());
            self::assertSame('not_started', Database::sql('SELECT `outcome` FROM `hilos_account_operation` WHERE `id` = ?',
                [$operation->id])->row()['outcome']);
        });
    }

    public function testRealGiveReceiptAndEndReleaseOnlyTheSurvivorAndNeverReviveTheLoser(): void
    {
        $this->withMergeOwners(function (): void {
            $survivor = self::seedPerson('Survivor');
            $loser = self::seedPerson('Loser');
            $operation = $this->openTableMerge($survivor, $loser);
            foreach ($this->mergeFrames() as $ask) {
                $this->deliverMergeFrame($ask);
                foreach ($this->mergeFrames() as $answer) {
                    $this->deliverMergeFrame($answer);
                }
            }
            [$give] = $this->mergeFrames();
            self::assertTrue(AccountMergeAvailabilityResolver::of($survivor)->reserved);
            self::assertTrue(AccountMergeAvailabilityResolver::of($loser)->reserved);
            $this->deliverMergeFrame($give);
            $given = $this->mergeSnapshot();
            self::assertSame([(string) $survivor, (string) $loser], array_column($given, 'rowKey'));
            self::assertTrue($given[0]->detail['given']);
            self::assertFalse($given[0]->detail['received']);
            self::assertFalse($given[0]->ended);
            self::assertSame($survivor, (int) Database::sql('SELECT `survivor_user_id` FROM `hilos_user_merge` WHERE `user_id` = ?',
                [$loser])->row()['survivor_user_id']);
            self::assertFalse(AccountMergeAvailabilityResolver::of($loser)->available);
            self::assertTrue(AccountMergeAvailabilityResolver::of($survivor)->reserved);
            [$handover, $giveAnswer] = $this->mergeFrames();
            $this->deliverMergeFrame($handover);
            self::assertTrue($this->mergeSnapshot()[0]->detail['received']);
            self::assertFalse($this->mergeSnapshot()[0]->ended);
            self::assertSame(['reserved' => false, 'available' => true], AccountMergeAvailabilityResolver::of($survivor)->toArray());
            self::assertFalse(AccountMergeAvailabilityResolver::of($loser)->available);
            $candidates = new HilosMergeCandidatesTable();
            self::assertFalse($candidates->containsRow($loser, new TableQueryDTO()));
            self::assertTrue($candidates->containsRow($survivor, new TableQueryDTO()));
            $candidate = $candidates->getPage(new TableQueryDTO())->rows[0];
            self::assertSame(['reserved' => false, 'available' => true], $candidate->accountMergeAvailability->toArray());
            $lateResult = Hilos::$db->accountOperationResults->byAssignment($give->data->data->assignmentId);
            $mutations = $candidates->buildMutationsForSourceEvent(SourceChange::dbCreated(
                HilosDbContext::accountOperationResults, (string) $lateResult->id, []));
            $loserMutation = array_values(array_filter($mutations, static fn ($mutation): bool => $mutation->rowKey === $loser))[0];
            self::assertSame(TableMutationType::Delete, $loserMutation->type);
            self::assertNull($loserMutation->row);
            $pending = [...$this->mergeFrames(), $giveAnswer];
            for ($round = 0; $round < 20 && $pending !== []; $round++) {
                foreach ($pending as $frame) {
                    $this->deliverMergeFrame($frame);
                }
                $pending = $this->mergeFrames();
            }
            self::assertSame([], $pending);
            self::assertSame('completed', Database::sql('SELECT `outcome` FROM `hilos_account_operation` WHERE `id` = ?',
                [$operation->id])->row()['outcome']);
            $rows = $this->table()->getPage(new TableQueryDTO())->rows;
            self::assertTrue($rows[0]->accountMergeAvailability->available);
            self::assertFalse($rows[1]->accountMergeAvailability->available);
            self::assertSame([], $this->mergeSnapshot());
            self::assertSame('completed', AccountMergeProgressResolver::of($survivor)->outcome);
        });
    }

    public function testNewListBeforeTickSharesTheSentPictureAndAllAnsweredPartsStillStayOpen(): void
    {
        $this->withMergeOwners(function (): void {
            $survivor = self::seedPerson('Survivor');
            $loser = self::seedPerson('Loser');
            $operation = $this->openTableMerge($survivor, $loser);
            AccountStandingAudience::addListSubscriber('first');
            $first = $this->table()->progressSnapshot();
            $answers = [];
            foreach ($this->mergeFrames() as $ask) {
                $this->deliverMergeFrame($ask);
                array_push($answers, ...$this->mergeFrames());
            }
            self::assertSame('preparing', Database::sql('SELECT `stage` FROM `hilos_account_operation` WHERE `id` = ?',
                [$operation->id])->row()['stage']);
            AccountStandingAudience::addListSubscriber('late');
            self::assertSame($first, $this->table()->progressSnapshot());
            AccountStandingAudience::onAgentTick($this->createStub(PageAgentInterface::class));
            $this->assertMergeBars($survivor, $loser, 2, 2, 'preparing');
            foreach ($answers as $answer) {
                $this->deliverMergeFrame($answer);
            }
            AccountStandingAudience::onAgentTick($this->createStub(PageAgentInterface::class));
            $bars = $this->table()->progressSnapshot();
            self::assertSame('wait', $bars[0]->detail['state']);
            self::assertSame(7, $bars[0]->total);
            self::assertNull($bars[0]->detail['outcome']);
            self::assertFalse($bars[0]->ended);
        });
    }

    /**
     * @param int $survivor Existing survivor
     * @param int $loser Existing loser
     * @param int $current Answered real duties
     * @param int $total Recorded real duties
     * @param string $state Expected observation state
     */
    private function assertMergeBars(int $survivor, int $loser, int $current, int $total, string $state): void
    {
        $bars = $this->mergeSnapshot();
        self::assertSame([(string) $survivor, (string) $loser], array_column($bars, 'rowKey'));
        foreach ($bars as $bar) {
            self::assertSame('hilos-account-merge', $bar->progressKey);
            self::assertSame($current, $bar->current);
            self::assertSame($total, $bar->total);
            self::assertSame($state, $bar->detail['state']);
            self::assertFalse($bar->ended);
            self::assertSame(AccountMergeProgressResolver::of($survivor)->toArray(), $bar->detail);
        }
    }

    /** @return list<TableProgressDTO> List progress read after the audience observes the latest owner commit */
    private function mergeSnapshot(): array
    {
        AccountStandingAudience::onAgentTick($this->createStub(PageAgentInterface::class));

        return $this->table()->progressSnapshot();
    }

    /** Agent that holds the fixture connections, the way a project's connection holder does. */
    private const string CONNECTIONS_OWNER_AGENT_ID = 'test-agent:connections-owner';

    private const int LAST_ACTIVITY = 1790762400000;

    private const string FIRST_TAB = 'accept-1';

    private const string SECOND_TAB = 'accept-2';

    /** @var ?RtContext Runtime context to restore after the test */
    private ?RtContext $previousRt = null;

    /**
     * @throws HilosException When the schema reset or the runtime context build fails
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousRt = Hilos::$rt;
        $rt = new UsersTableTestRtContext();
        $rt->mountFeatureRuntime([]);
        $rt->configure();
        $rt->bindStateCollectionNames();
        SourceChangeBus::reset();
        Hilos::$rt = $rt;
        RtTruthSourceRegistry::register(
            UsersTableTestRtContext::connections,
            TruthSourceKeys::all(),
            self::CONNECTIONS_OWNER_AGENT_ID,
        );
        ExecutionContext::setCurrentAgentId(self::CONNECTIONS_OWNER_AGENT_ID);
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        ExecutionContext::setCurrentAgentId(null);
        RtTruthSourceRegistry::unregisterAgent(self::CONNECTIONS_OWNER_AGENT_ID);
        SourceChangeBus::reset();
        Hilos::$rt = $this->previousRt;

        parent::tearDown();
    }

    /**
     * A person created or changed becomes a row carrying the name and the last activity.
     *
     * @throws HilosException On database or runtime error
     */
    public function testACreatedOrChangedPersonBecomesARowWithTheNameAndTheLastActivity(): void
    {
        $ann = self::seedPerson('Ann', self::LAST_ACTIVITY);

        foreach ([
            SourceChange::dbCreated(HilosDbContext::users, (string) $ann, []),
            SourceChange::dbUpdated(HilosDbContext::users, (string) $ann, []),
        ] as $change) {
            $row = self::userRow($this->table()->buildMutationForSourceEvent($change), $change->mutationType, $ann);

            $this->assertSame('Ann', $row->name);
            $this->assertSame(1790762400000, $row->lastActivity);
            $this->assertFalse($row->admin);
            $this->assertFalse($row->block);
        }
    }

    public function testUsersListPageWireContract(): void
    {
        self::seedPerson('Ann', self::LAST_ACTIVITY);
        WireContract::read('page/hilos_users.json')->prove([
            'subscribed' => fn (WireContractCase $case) => $this->assertUsersPageAnswer($case, UsersListWirePage::class, []),
        ]);
    }

    public function testUserCardPageWireContract(): void
    {
        $userId = self::seedPerson('Ann', self::LAST_ACTIVITY);
        WireContract::read('page/hilos_user.json')->prove([
            'subscribed' => fn (WireContractCase $case) =>
                $this->assertUsersPageAnswer($case, UserCardWirePage::class, ['userId' => (string)$userId]),
        ]);
    }

    public function testUserSessionsPageWireContract(): void
    {
        $userId = self::seedPerson('Ann', self::LAST_ACTIVITY);
        self::seedSession('00000000000000000000000000000001', $userId, self::LAST_ACTIVITY, null);
        WireContract::read('page/hilos_user_sessions.json')->prove([
            'subscribed' => fn (WireContractCase $case) =>
                $this->assertUsersPageAnswer($case, UserSessionsWirePage::class, ['userId' => (string)$userId]),
        ]);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testARemovedPersonIsARowDeletion(): void
    {
        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::dbDeleted(HilosDbContext::users, '5'));

        $this->assertNotNull($mutation);
        $this->assertSame(TableMutationType::Delete, $mutation->type);
        $this->assertSame(5, $mutation->rowKey);
        $this->assertNull($mutation->row);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testAChangeOfAPersonWhoIsNoLongerThereIsIgnored(): void
    {
        $this->assertNull(
            $this->table()->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::users, '999', [])),
        );
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testAnIdBelowOneIsNotAPerson(): void
    {
        $this->assertNull(
            $this->table()->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::users, '0', [])),
        );
    }

    /**
     * The window carries every person, is searched by the name, and is sorted by it.
     *
     * @throws HilosException On database or runtime error
     */
    public function testTheWindowCarriesEveryPersonSearchedAndSortedByTheName(): void
    {
        $carol = self::seedPerson('Carol');
        $ann = self::seedPerson('Ann');
        $bob = self::seedPerson('Bob');
        $table = $this->table();

        $this->assertSame([$carol, $ann, $bob], self::rowKeys($table->getPage(new TableQueryDTO())->rows));
        $this->assertSame([$bob], self::rowKeys($table->getPage(new TableQueryDTO(search: 'bo'))->rows));
        $this->assertSame(
            [$ann, $bob, $carol],
            self::rowKeys($table->getPage(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO(HilosUserTableRow::name)),
            ))->rows),
        );
    }

    public function testActivityUsesNumericSortAndAnchorsAcrossEqualAndNullMoments(): void
    {
        $never = self::seedPerson('Never');
        $earlier = self::seedPerson('Earlier', 1790676000000);
        $equalFirst = self::seedPerson('Equal first', self::LAST_ACTIVITY);
        $equalLast = self::seedPerson('Equal last', self::LAST_ACTIVITY);
        $table = $this->table();
        $sort = TableSortOrderDTO::of(new TableSortDTO(HilosUserTableRow::lastActivity));
        $first = $table->getPage(new TableQueryDTO(sort: $sort, limit: 2));

        $this->assertSame([$earlier, $equalFirst], self::rowKeys($first->rows));
        $this->assertSame([1790676000000, 1790762400000], array_map(
            static fn(AbstractTableRow $row): mixed => $row->toArray()[HilosUserTableRow::lastActivity],
            $first->rows,
        ));
        $this->assertSame(['lastActivity' => 1790676000000, 'id' => $earlier], $first->firstAnchor?->toArray());
        $this->assertSame(['lastActivity' => 1790762400000, 'id' => $equalFirst], $first->lastAnchor?->toArray());
        $next = $table->getPage(new TableQueryDTO(sort: $sort, limit: 2, anchor: $first->lastAnchor));
        $this->assertSame([$equalLast, $never], self::rowKeys($next->rows));
        $this->assertSame(['lastActivity' => 1790762400000, 'id' => $equalLast], $next->firstAnchor?->toArray());
        $this->assertSame(['lastActivity' => null, 'id' => $never], $next->lastAnchor?->toArray());
    }

    /**
     * The presence of a row is read out of the collection the project named by its key.
     *
     * @throws HilosException On database or runtime error
     */
    public function testPresenceIsReadFromTheCollectionTheProjectNamed(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann);
        $this->connections()->actions->register(self::SECOND_TAB, $ann);

        $row = self::userRow(
            $this->table()->buildMutationForSourceEvent(SourceChange::dbUpdated(HilosDbContext::users, (string) $ann, [])),
            TableMutationType::Update,
            $ann,
        );

        $this->assertSame(2, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_ONLINE, $row->presence);
    }

    public function testDistinctSessionCountsSortIndependentlyOfTabCountsWithStableAnchors(): void
    {
        $twoSessions = self::seedPerson('Two sessions');
        $oneSessionFirst = self::seedPerson('One session first');
        $oneSessionLast = self::seedPerson('One session last');
        $offline = self::seedPerson('Offline');
        $this->connections()->actions->register('two-a', $twoSessions, sessionId: 11);
        $this->connections()->actions->register('two-b', $twoSessions, sessionId: 12);
        $this->connections()->actions->register('one-a', $oneSessionFirst, sessionId: 21);
        $this->connections()->actions->register('one-b', $oneSessionFirst, sessionId: 21);
        $this->connections()->actions->register('one-c', $oneSessionFirst, sessionId: 21);
        $this->connections()->actions->register('other-a', $oneSessionLast, sessionId: 31);
        $table = $this->table();
        $sort = TableSortOrderDTO::of(new TableSortDTO(HilosUserTableRow::openSessionCount));
        $first = $table->getPage(new TableQueryDTO(sort: $sort, limit: 2));

        $this->assertSame([$offline, $oneSessionFirst], self::rowKeys($first->rows));
        $this->assertSame(['openSessionCount' => 0, 'id' => $offline], $first->firstAnchor?->toArray());
        $this->assertSame(['openSessionCount' => 1, 'id' => $oneSessionFirst], $first->lastAnchor?->toArray());
        $next = $table->getPage(new TableQueryDTO(sort: $sort, limit: 2, anchor: $first->lastAnchor));
        $this->assertSame([$oneSessionLast, $twoSessions], self::rowKeys($next->rows));
        $this->assertSame(['openSessionCount' => 2, 'id' => $twoSessions], $next->lastAnchor?->toArray());
        $this->assertSame(
            [$offline, $oneSessionLast, $twoSessions, $oneSessionFirst],
            self::rowKeys($table->getPage(new TableQueryDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO(HilosUserTableRow::onlineSessionCount)),
            ))->rows),
        );
        $row = self::userRow($table->buildMutationForSourceEvent(
            SourceChange::dbUpdated(HilosDbContext::users, (string)$oneSessionFirst, []),
        ), TableMutationType::Update, $oneSessionFirst);
        $this->assertSame(3, $row->onlineSessionCount);
        $this->assertSame(1, $row->openSessionCount);
        $this->assertSame(
            [
                HilosUserTableRow::presence => HilosUserPresenceSummary::PRESENCE_ONLINE,
                HilosUserTableRow::onlineSessionCount => 3,
                HilosUserTableRow::openSessionCount => 1,
            ],
            $table->browserRow($row)[BrowserPageSignalData::sources][AbstractHilosUsersTable::SLOT_CONNECTIONS],
        );
    }

    public function testConnectionUpdatesAndLastCloseRebuildDistinctSessionCount(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann, sessionId: 11);
        $this->connections()->actions->register(self::SECOND_TAB, $ann, sessionId: 11);
        $this->connections()[self::FIRST_TAB]->actions->setProbablyOffline(true);
        $this->connections()[self::SECOND_TAB]->actions->setProbablyOffline(true);
        $table = $this->table();
        $row = self::userRow($table->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::SECOND_TAB,
            [StateHilosConnection::probablyOffline => true],
        )), TableMutationType::Update, $ann);

        $this->assertSame(1, $row->openSessionCount);
        $this->assertSame(2, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_PROBABLY_OFFLINE, $row->presence);

        $this->connections()[self::FIRST_TAB]->actions->unregister();
        $this->connections()[self::SECOND_TAB]->actions->unregister();
        $row = self::userRow($table->buildMutationForSourceEvent(SourceChange::rtDeleted(
            UsersTableTestRtContext::connections,
            self::SECOND_TAB,
            [StateHilosConnection::userId => $ann],
        )), TableMutationType::Update, $ann);

        $this->assertSame(0, $row->openSessionCount);
        $this->assertSame(0, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_OFFLINE, $row->presence);
    }

    /**
     * A connection change that carries its person names the row to refresh.
     *
     * @throws HilosException On database or runtime error
     */
    public function testAConnectionChangeCarryingItsPersonRefreshesThatPersonsRow(): void
    {
        $ann = self::seedPerson('Ann');

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::FIRST_TAB,
            [StateHilosConnection::userId => $ann],
        ));

        self::userRow($mutation, TableMutationType::Update, $ann);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testSigningOutOnAnOpenConnectionRefreshesTheLeaversRowAsOffline(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, null);

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::FIRST_TAB,
            [StateHilosConnection::userId => null],
            previous: [StateHilosConnection::userId => $ann],
        ));

        $row = self::userRow($mutation, TableMutationType::Update, $ann);
        $this->assertSame(0, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_OFFLINE, $row->presence);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testSigningOutOnOneOfTwoTabsKeepsTheLeaverOnline(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, null);
        $this->connections()->actions->register(self::SECOND_TAB, $ann);

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::FIRST_TAB,
            [StateHilosConnection::userId => null],
            previous: [StateHilosConnection::userId => $ann],
        ));

        $row = self::userRow($mutation, TableMutationType::Update, $ann);
        $this->assertSame(1, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_ONLINE, $row->presence);
    }

    /**
     * A narrow diff carries no person, and the live connection row answers instead.
     *
     * @throws HilosException On database or runtime error
     */
    public function testAConnectionChangeWithoutItsPersonIsAnsweredByTheLiveRow(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann);

        $mutation = $this->table()->buildMutationForSourceEvent(
            SourceChange::rtUpdated(UsersTableTestRtContext::connections, self::FIRST_TAB, []),
        );

        self::userRow($mutation, TableMutationType::Update, $ann);
    }

    /**
     * A connection falling silent changes nothing but its doubt, so the diff carries no person and
     * the live row names whose row to refresh; with every connection doubted the row says the
     * person is probably offline and still counts both tabs (HIL-1566).
     *
     * @throws HilosException On database or runtime error
     */
    public function testDoubtingEveryConnectionRefreshesThePersonAsProbablyOffline(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann);
        $this->connections()->actions->register(self::SECOND_TAB, $ann);
        $this->connections()[self::FIRST_TAB]->actions->setProbablyOffline(true);
        $this->connections()[self::SECOND_TAB]->actions->setProbablyOffline(true);

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::SECOND_TAB,
            [StateHilosConnection::probablyOffline => true],
            previous: [StateHilosConnection::probablyOffline => false],
        ));

        $row = self::userRow($mutation, TableMutationType::Update, $ann);
        $this->assertSame(2, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_PROBABLY_OFFLINE, $row->presence);
        $this->assertSame(
            [
                HilosUserTableRow::presence => HilosUserPresenceSummary::PRESENCE_PROBABLY_OFFLINE,
                HilosUserTableRow::onlineSessionCount => 2,
                HilosUserTableRow::openSessionCount => 0,
            ],
            $this->table()->browserRow($row)[BrowserPageSignalData::sources][AbstractHilosUsersTable::SLOT_CONNECTIONS],
            'the presence rides the connections slot it always did, and the flag itself does not',
        );
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testOneConnectionStillHeardKeepsThePersonOnline(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann);
        $this->connections()->actions->register(self::SECOND_TAB, $ann);
        $this->connections()[self::FIRST_TAB]->actions->setProbablyOffline(true);

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::FIRST_TAB,
            [StateHilosConnection::probablyOffline => true],
            previous: [StateHilosConnection::probablyOffline => false],
        ));

        $row = self::userRow($mutation, TableMutationType::Update, $ann);
        $this->assertSame(2, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_ONLINE, $row->presence);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testHearingADoubtedConnectionAgainRefreshesThePersonAsOnline(): void
    {
        $ann = self::seedPerson('Ann');
        $this->connections()->actions->register(self::FIRST_TAB, $ann);
        $this->connections()[self::FIRST_TAB]->actions->setProbablyOffline(true);
        $this->connections()[self::FIRST_TAB]->actions->setProbablyOffline(false);

        $mutation = $this->table()->buildMutationForSourceEvent(SourceChange::rtUpdated(
            UsersTableTestRtContext::connections,
            self::FIRST_TAB,
            [StateHilosConnection::probablyOffline => false],
            previous: [StateHilosConnection::probablyOffline => true],
        ));

        $row = self::userRow($mutation, TableMutationType::Update, $ann);
        $this->assertSame(1, $row->onlineSessionCount);
        $this->assertSame(HilosUserPresenceSummary::PRESENCE_ONLINE, $row->presence);
    }

    /**
     * @throws HilosException On database or runtime error
     */
    public function testAConnectionChangeNoPersonCanBeFoundForIsIgnored(): void
    {
        $this->assertNull($this->table()->buildMutationForSourceEvent(
            SourceChange::rtUpdated(UsersTableTestRtContext::connections, self::FIRST_TAB, []),
        ));
    }

    /**
     * A key naming a collection that reports no presence is refused loudly, not read as nobody online.
     *
     * @throws HilosException On database or runtime error
     */
    public function testAKeyNamingACollectionThatReportsNoPresenceIsRefusedWithTheKey(): void
    {
        $ann = self::seedPerson('Ann');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(StateHilosClusterNode::RT_COLLECTION);

        $this->table(StateHilosClusterNode::RT_COLLECTION)->buildMutationForSourceEvent(
            SourceChange::dbUpdated(HilosDbContext::users, (string) $ann, []),
        );
    }

    /**
     * @param WireContractCase $case Expected complete first answer
     * @param class-string<AbstractPage> $pageClass Subscribed page
     * @param array<string, string> $params Route parameters
     */
    private function assertUsersPageAnswer(WireContractCase $case, string $pageClass, array $params): void
    {
        $previousApp = Hilos::appClass();
        $previousBrowser = Hilos::$browser;
        $previousSettings = Hilos::$setting;
        $previousRouter = Hilos::$sr;
        $previousTable = Hilos::$table;
        $previousRt = Hilos::$rt;
        $acceptKey = 'users-wire-reader';
        try {
            UsersPagesWireApp::initBrowser(new IdentityTestBrowser(7, true));
            Hilos::$setting = null;
            Hilos::$sr = new class extends SignalRouter {
                /** @return class-string<Hilos> Test project serving the Users pages */
                protected function hilosClass(): string
                {
                    return UsersPagesWireApp::class;
                }
            };
            Hilos::$rt = new UsersTableTestRtContext(HilosUserDetailBrowserTable::CONNECTIONS);
            Hilos::$rt->mountFeatureRuntime([]);
            Hilos::$rt->configure();
            Hilos::$rt->bindStateCollectionNames();
            Hilos::$table = new class extends TableContext {
                public function configure(): void
                {
                    $this->register(UsersPagesWireApp::USERS_TABLE, new UsersTableTestTable(HilosUserDetailBrowserTable::CONNECTIONS));
                }
            };
            Hilos::$table->configure();

            $page = $pageClass::PAGE;
            $agent = $this->createStub(PageAgentInterface::class);
            $agent->method('getId')->willReturn('users-wire-index');
            $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
            Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $params));
            new $pageClass($agent)->onSubscribe($acceptKey, new PageRouteParams($params));

            $responses = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                    $responses[] = $signal;
                }
            }
            self::assertCount(1, $responses);
            $response = $responses[0];
            self::assertInstanceOf(WebSocketSignalData::class, $response->data);
            self::assertSame($acceptKey, $response->data->targetAcceptKey);
            self::assertInstanceOf(PageResponseSignalData::class, $response->data->data);
            self::assertSame($page, $response->data->data->pageKey);
            self::assertSame([], $response->data->data->payload->refusedWindows);
            $case->assertSent(WireContractServer::frame($response));
        } finally {
            $previousApp::initBrowser($previousBrowser);
            if ($previousBrowser === null) {
                Hilos::resetBrowser();
            }
            Hilos::$setting = $previousSettings;
            Hilos::$sr = $previousRouter;
            Hilos::$table = $previousTable;
            Hilos::$rt = $previousRt;
        }
    }

    /**
     * @param string $presenceKey Runtime key the fixture project names as its connections
     * @return UsersTableTestTable Users table of the fixture project
     */
    private function table(string $presenceKey = UsersTableTestRtContext::connections): UsersTableTestTable
    {
        return new UsersTableTestTable($presenceKey);
    }

    /**
     * @return UsersTableTestConnections Live connections of the mounted context
     */
    private function connections(): UsersTableTestConnections
    {
        $connections = Hilos::$rt->connectionsRegistry();
        $this->assertInstanceOf(UsersTableTestConnections::class, $connections);

        return $connections;
    }

    /**
     * @param ?TableRowMutationDTO $mutation Mutation the table built
     * @param TableMutationType $type Mutation type expected
     * @param int $userId Person the row is expected for
     * @return HilosUserTableRow The row the mutation carries
     */
    private static function userRow(?TableRowMutationDTO $mutation, TableMutationType $type, int $userId): HilosUserTableRow
    {
        self::assertNotNull($mutation);
        self::assertSame($type, $mutation->type);
        self::assertSame($userId, $mutation->rowKey);
        self::assertInstanceOf(HilosUserTableRow::class, $mutation->row);

        return $mutation->row;
    }

    /**
     * @param list<AbstractTableRow> $rows Rows of a window
     * @return list<int|string> Their keys, in the window's order
     */
    private static function rowKeys(array $rows): array
    {
        return array_map(static fn(AbstractTableRow $row): int|string => $row->getRowKey(), $rows);
    }

    /**
     * @param string $name Name the row carries
     * @param ?int $lastActivity Last activity in epoch milliseconds, or null when the person never acted
     * @return int Id of the inserted person
     * @throws DatabaseException When the insert fails
     */
    private static function seedPerson(string $name, ?int $lastActivity = null): int
    {
        Database::sql('INSERT INTO `hilos_user` (`name`, `last_activity`) VALUES (?, ?)', [$name, $lastActivity]);

        return Database::lastInsertId();
    }
}

/**
 * A project's users table: it names its connections and leaves the rest to the framework.
 */
final class UsersTableTestTable extends AbstractHilosUsersTable
{
    public function __construct(private readonly string $presenceKey)
    {
        parent::__construct();
    }

    /**
     * @return string Runtime key of the fixture project's connections
     */
    protected function presenceSourceKey(): string
    {
        return $this->presenceKey;
    }
}

/**
 * Session-stage row with nothing of its own, so cases can distinguish sessions from tabs.
 */
final class UsersTableTestConnection extends StateHilosSessionConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row (nothing of its own to read)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update (nothing of its own to apply)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * @extends StateHilosSessionConnections<UsersTableTestConnection>
 */
final class UsersTableTestStates extends StateHilosSessionConnections
{
    public const string STATE_CLASS = UsersTableTestConnection::class;
}

/**
 * @extends HilosSessionConnection<UsersTableTestConnection>
 */
final class UsersTableTestItem extends HilosSessionConnection
{
}

/**
 * @extends HilosConnectionActions<UsersTableTestItem>
 */
final class UsersTableTestItemActions extends HilosConnectionActions
{
}

/**
 * @extends HilosSessionConnectionsActions<UsersTableTestItem, UsersTableTestConnections>
 */
final class UsersTableTestCollectionActions extends HilosSessionConnectionsActions
{
}

/**
 * @extends HilosSessionConnections<UsersTableTestItem, UsersTableTestCollectionActions>
 */
final class UsersTableTestConnections extends HilosSessionConnections
{
    /**
     * @param RtState $state Backing state row
     * @return UsersTableTestItem View item over the row
     */
    protected function createRtItem(RtState $state): UsersTableTestItem
    {
        /** @var UsersTableTestConnection $state */
        return new UsersTableTestItem($state);
    }
}

/**
 * Runtime context of a project that mounts its connections under a key of its own.
 */
final class UsersTableTestRtContext extends RtContext
{
    public const string connections = 'usersTableTestConnections';

    /** @param string $connectionsKey Runtime name used by the projection under test */
    public function __construct(private readonly string $connectionsKey = self::connections)
    {
        parent::__construct();
    }

    /**
     * Mounts the connections collection and gives it the write API the cases seed it through.
     */
    public function configure(): void
    {
        $this->_stateCollections[$this->connectionsKey] = UsersTableTestStates::init();
        $this->setRepresent(
            $this->connectionsKey,
            UsersTableTestConnections::class,
            UsersTableTestCollectionActions::class,
            UsersTableTestItemActions::class,
        );
    }
}

/** Serves the framework Users pages with their standard window, detail and session projections. */
abstract class UsersPagesWireApp extends Hilos
{
    public const string USERS_TABLE = 'hilosUsers';

    public const array PAGES = [
        UsersListWirePage::PAGE => UsersListWirePage::class,
        UserCardWirePage::PAGE => UserCardWirePage::class,
        UserSessionsWirePage::PAGE => UserSessionsWirePage::class,
    ];

    public const array BROWSER_TABLES = [
        HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::class,
    ];

    public const array PAGE_TABLES = [
        UsersListWirePage::PAGE => [self::USERS_TABLE => []],
        UserCardWirePage::PAGE => [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING],
        UserSessionsWirePage::PAGE => [HilosUserDetailBrowserTable::TABLE => HilosUserDetailBrowserTable::BINDING],
    ];

    public const array BROWSER_LISTS = [
        HilosUserSessionsBrowserList::LIST => HilosUserSessionsBrowserList::class,
        HilosUserActingSessionsBrowserList::LIST => HilosUserActingSessionsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        UserSessionsWirePage::PAGE => [
            HilosUserSessionsBrowserList::LIST => HilosUserSessionsBrowserList::BINDING,
            HilosUserActingSessionsBrowserList::LIST => HilosUserActingSessionsBrowserList::BINDING,
        ],
    ];
}

final class UsersListWirePage extends AbstractHilosUsersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public const array BROWSER = [BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_USERS];
}

final class UserCardWirePage extends AbstractHilosUserPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public const array BROWSER = [BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_USER];
}

final class UserSessionsWirePage extends AbstractHilosUserSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}
