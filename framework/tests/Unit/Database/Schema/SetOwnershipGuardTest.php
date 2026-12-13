<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\Schema;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\UndeclaredSetOwnershipException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\SetOwnershipGuard;
use Hilos\Hilos;
use Hilos\Tests\Unit\FrameworkEntitySetOwnershipTest;
use Hilos\Database\Database;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the startup gate that asks whose set a mounted table is part of.
 *
 * The gate is judged over made-up Entities rather than over the framework's own, because what is
 * worth pinning is the shape of a refusal: which declarations it demands, what it does with a
 * column that is not a column, and that it names everything at fault in one breath instead of
 * stopping at the first. The framework's real Entities are checked for having the declarations at
 * all by {@see FrameworkEntitySetOwnershipTest}, which needs no installation.
 *
 * Every case mounts a context of its own, because the gate reads the collections an installation
 * mounted and nothing else.
 */
final class SetOwnershipGuardTest extends TestCase
{
    use IsolatedTestTimeLimit;

    protected function tearDown(): void
    {
        Hilos::$db = null;

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    public function testARootOnAnotherDatabaseCannotApproveTheLocalParent(): void
    {
        $this->configureNamedDatabases();
        $this->mount([NamedSetNonRoots::class, NamedSetRemoteRoots::class, NamedSetChildren::class]);
        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage(NamedSetChildEntity::class . ' hangs its set on named_set_root');
        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    #[RunInSeparateProcess]
    public function testANonRootOnAnotherDatabaseDoesNotReplaceTheLocalRoot(): void
    {
        $this->configureNamedDatabases();
        $this->mount([NamedSetRoots::class, NamedSetRemoteNonRoots::class, NamedSetChildren::class]);
        SetOwnershipGuard::assertMountedSetsDeclared();
        $this->assertSame(2, Database::getCurrentIndex());
    }

    #[RunInSeparateProcess]
    public function testAChainAcrossTwoDatabasesDoesNotInventACycle(): void
    {
        $this->configureNamedDatabases();
        $this->mount([NamedSetChildren::class, NamedSetCycleRoots::class]);
        SetOwnershipGuard::assertMountedSetsDeclared();
        $this->assertSame(2, Database::getCurrentIndex());
    }

    #[RunInSeparateProcess]
    public function testAPrimaryNamesakeCannotHideARealSecondaryCycle(): void
    {
        $this->configureNamedDatabases();
        $this->mount([NamedSetCycleRoots::class, NamedSetRemoteChildren::class, NamedSetRoots::class]);
        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage('named_set_root -> named_set_child -> named_set_root');
        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    #[RunInSeparateProcess]
    public function testAliasesOfTheSamePhysicalSchemaShareTheirRootMap(): void
    {
        Database::configure(database: 'main_schema');
        Database::configure(index: 2, database: 'main_schema', password: 'other-credentials');
        Database::registerDatabase('named_set_remote', 2);
        $this->mount([NamedSetNonRoots::class, NamedSetRemoteChildren::class]);
        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage('does not declare itself a set root');
        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testAnInstallationThatMountedNothingIsNotJudged(): void
    {
        $this->expectNotToPerformAssertions();

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testTheFrameworksOwnCollectionsPassItsOwnGate(): void
    {
        $this->expectNotToPerformAssertions();

        // The one case not made of fixtures, and the reason it is here: the sibling test asks
        // whether each framework Entity declares its pair, while this asks the gate the question
        // a starting node asks - including the cross-check between two of them.
        Hilos::$db = new SetGuardFrameworkDbContext();
        Hilos::$db->configure();

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testAProperlyDeclaredSetPasses(): void
    {
        $this->expectNotToPerformAssertions();

        $this->mount([SetGuardParents::class, SetGuardChildren::class]);

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testATableDeclaringNeitherHalfIsRefused(): void
    {
        $this->mount([SetGuardSilents::class]);

        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage(SetGuardSilentEntity::class . ' declares no ' . Entity::META_SET_VIA);

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testAnOwnerColumnTheTableDoesNotHaveIsRefused(): void
    {
        $this->mount([SetGuardStrangeColumns::class]);

        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage(
            SetGuardStrangeColumnEntity::class . " names column 'owner_id' in " . Entity::META_SET_VIA,
        );

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testANonBooleanRootIsRefused(): void
    {
        $this->mount([SetGuardLooseRoots::class]);

        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage(
            SetGuardLooseRootEntity::class . ' declares a non-boolean ' . Entity::META_SET_ROOT,
        );

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testASoundShortPathPasses(): void
    {
        $this->expectNotToPerformAssertions();

        $this->mount([SetGuardParents::class, SetGuardShortcuts::class]);

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testEveryCrookedShortPathIsNamed(): void
    {
        $this->mount([
            SetGuardParents::class,
            SetGuardNumericShortPaths::class,
            SetGuardStrangeShortPaths::class,
            SetGuardSetViaShortPaths::class,
            SetGuardStandaloneShortPaths::class,
        ]);

        $message = '';
        try {
            SetOwnershipGuard::assertMountedSetsDeclared();
            $this->fail('A mounted context of four crooked short paths was accepted');
        } catch (UndeclaredSetOwnershipException $refusal) {
            $message = $refusal->getMessage();
        }

        $this->assertStringContainsString(
            SetGuardNumericShortPathEntity::class . ' declares a non-string ' . Entity::META_SET_SHORT_PATH,
            $message,
        );
        $this->assertStringContainsString(
            SetGuardStrangeShortPathEntity::class . " names column 'top_id' in " . Entity::META_SET_SHORT_PATH
            . ', which is not among its ' . Entity::META_COLUMNS,
            $message,
        );
        $this->assertStringContainsString(
            SetGuardSetViaShortPathEntity::class . ' names its ' . Entity::META_SET_VIA . " column 'parent_id' as "
            . Entity::META_SET_SHORT_PATH . ': a short path is another column that carries the top of the set tree',
            $message,
        );
        $this->assertStringContainsString(
            SetGuardStandaloneShortPathEntity::class . ' declares ' . Entity::META_SET_SHORT_PATH
            . " on a table that belongs to nobody's set (Entity::SET_STANDALONE)",
            $message,
        );
    }

    public function testAChainOfParentsThatReturnsToItsTableIsRefused(): void
    {
        $this->mount([SetGuardLoopFirsts::class, SetGuardLoopSeconds::class]);

        $message = '';
        try {
            SetOwnershipGuard::assertMountedSetsDeclared();
            $this->fail('A chain of set columns running in a circle was accepted');
        } catch (UndeclaredSetOwnershipException $refusal) {
            $message = $refusal->getMessage();
        }

        $this->assertStringContainsString(
            SetGuardLoopFirstEntity::class . ' hangs its set on a chain that returns to itself: '
            . 'set_guard_loop_first -> set_guard_loop_second -> set_guard_loop_first',
            $message,
        );
        $this->assertStringContainsString(
            SetGuardLoopSecondEntity::class . ' hangs its set on a chain that returns to itself: '
            . 'set_guard_loop_second -> set_guard_loop_first -> set_guard_loop_second',
            $message,
        );
    }

    public function testASetHungOnATableThatIsNoRootIsRefused(): void
    {
        $this->mount([SetGuardLeaves::class, SetGuardStrays::class]);

        $this->expectException(UndeclaredSetOwnershipException::class);
        $this->expectExceptionMessage(
            SetGuardStrayEntity::class . ' hangs its set on set_guard_leaf, which does not declare itself a set root',
        );

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testTheCrossCheckFollowsTheForeignEntryAndNotTheColumnName(): void
    {
        $this->expectNotToPerformAssertions();

        // The child's column is called `leaf_id` while its `_foreign` hangs it on the parent, and
        // only the parent declares itself a root. Reading the column name would refuse this.
        $this->mount([SetGuardParents::class, SetGuardLeaves::class, SetGuardMisnamedColumns::class]);

        SetOwnershipGuard::assertMountedSetsDeclared();
    }

    public function testEveryFindingArrivesInOneRefusal(): void
    {
        $this->mount([SetGuardSilents::class, SetGuardStrangeColumns::class, SetGuardLooseRoots::class]);

        $message = '';
        try {
            SetOwnershipGuard::assertMountedSetsDeclared();
            $this->fail('A mounted context of three broken tables was accepted');
        } catch (UndeclaredSetOwnershipException $refusal) {
            $message = $refusal->getMessage();
        }

        $this->assertStringContainsString(SetGuardSilentEntity::class, $message);
        $this->assertStringContainsString(SetGuardStrangeColumnEntity::class, $message);
        $this->assertStringContainsString(SetGuardLooseRootEntity::class, $message);
    }

    /** Configures metadata only; no test endpoint is reachable or queried. */
    private function configureNamedDatabases(): void
    {
        Database::configure(database: 'main_schema');
        Database::configure(index: 2, host: 'remote.invalid', database: 'main_schema');
        Database::registerDatabase('named_set_remote', 2);
        Database::useConnection(2);
    }

    /**
     * Mounts a context carrying exactly the given object collections.
     *
     * @param list<class-string<Objects>> $collectionClasses Collections this installation declares
     */
    private function mount(array $collectionClasses): void
    {
        Hilos::$db = new SetGuardDbContext($collectionClasses);
        Hilos::$db->configure();
    }
}

/**
 * DB context fixture mounting the framework's own collections and nothing else.
 */
final class SetGuardFrameworkDbContext extends HilosDbContext
{
}

/**
 * DB context fixture mounting whichever collections a case names, and nothing else.
 */
final class SetGuardDbContext extends HilosDbContext
{
    /**
     * @param list<class-string<Objects>> $collectionClasses Collections to mount, in the given order
     */
    public function __construct(private readonly array $collectionClasses = [])
    {
        parent::__construct();
    }

    /**
     * Mounts the named collections under their own class names as keys.
     */
    public function configure(): void
    {
        foreach ($this->collectionClasses as $collectionClass) {
            $this->_objectCollections[$collectionClass] = $collectionClass::initDB(Objects::LAZY_STRATEGY_KEY);
        }
    }
}

/**
 * A root: standalone rows of its own, and other tables may hang their sets off it.
 */
final class SetGuardParentEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_parent';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];

    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = true;
}

/**
 * A well-declared child: its set is cut by a column it has, hung on a table that is a root.
 */
final class SetGuardChildEntity extends Entity
{
    public const string id = 'id';
    public const string parent_id = 'parent_id';

    public const string _table = 'set_guard_child';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::parent_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::parent_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::parent_id => SetGuardParentEntity::_table];

    public const string _setVia = self::parent_id;
    public const bool _setRoot = false;
}

/**
 * A table that declares neither half.
 */
final class SetGuardSilentEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_silent';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];
}

/**
 * A table cutting its set by a column that is not among its own.
 */
final class SetGuardStrangeColumnEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_strange_column';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];

    public const string _setVia = 'owner_id';
    public const bool _setRoot = false;
}

/**
 * A table answering the root question with something that is not a yes or a no.
 */
final class SetGuardLooseRootEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_loose_root';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];

    public const string _setVia = Entity::SET_STANDALONE;
    public const string _setRoot = 'yes';
}

/**
 * A table that is nobody's root, used as the wrong thing to hang a set on.
 */
final class SetGuardLeafEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_leaf';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];

    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = false;
}

/**
 * A child hanging its set on a table that never declared itself a root.
 */
final class SetGuardStrayEntity extends Entity
{
    public const string id = 'id';
    public const string leaf_id = 'leaf_id';

    public const string _table = 'set_guard_stray';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::leaf_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::leaf_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::leaf_id => SetGuardLeafEntity::_table];

    public const string _setVia = self::leaf_id;
    public const bool _setRoot = false;
}

/**
 * A child whose column is named after one table while its foreign entry names another.
 */
final class SetGuardMisnamedColumnEntity extends Entity
{
    public const string id = 'id';
    public const string leaf_id = 'leaf_id';

    public const string _table = 'set_guard_misnamed_column';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::leaf_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::leaf_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::leaf_id => SetGuardParentEntity::_table];

    public const string _setVia = self::leaf_id;
    public const bool _setRoot = false;
}

/**
 * @extends Object_<SetGuardParentEntity>
 */
final class SetGuardParent extends Object_
{
    public const string ENTITY_CLASS = SetGuardParentEntity::class;
}

/**
 * @extends Object_<SetGuardChildEntity>
 */
final class SetGuardChild extends Object_
{
    public const string ENTITY_CLASS = SetGuardChildEntity::class;
}

/**
 * @extends Object_<SetGuardSilentEntity>
 */
final class SetGuardSilent extends Object_
{
    public const string ENTITY_CLASS = SetGuardSilentEntity::class;
}

/**
 * @extends Object_<SetGuardStrangeColumnEntity>
 */
final class SetGuardStrangeColumn extends Object_
{
    public const string ENTITY_CLASS = SetGuardStrangeColumnEntity::class;
}

/**
 * @extends Object_<SetGuardLooseRootEntity>
 */
final class SetGuardLooseRoot extends Object_
{
    public const string ENTITY_CLASS = SetGuardLooseRootEntity::class;
}

/**
 * @extends Object_<SetGuardLeafEntity>
 */
final class SetGuardLeaf extends Object_
{
    public const string ENTITY_CLASS = SetGuardLeafEntity::class;
}

/**
 * @extends Object_<SetGuardStrayEntity>
 */
final class SetGuardStray extends Object_
{
    public const string ENTITY_CLASS = SetGuardStrayEntity::class;
}

/**
 * @extends Object_<SetGuardMisnamedColumnEntity>
 */
final class SetGuardMisnamedColumn extends Object_
{
    public const string ENTITY_CLASS = SetGuardMisnamedColumnEntity::class;
}

/**
 * @extends Objects<SetGuardParent>
 */
final class SetGuardParents extends Objects
{
    public const string OBJECT_CLASS = SetGuardParent::class;
}

/**
 * @extends Objects<SetGuardChild>
 */
final class SetGuardChildren extends Objects
{
    public const string OBJECT_CLASS = SetGuardChild::class;
}

/**
 * @extends Objects<SetGuardSilent>
 */
final class SetGuardSilents extends Objects
{
    public const string OBJECT_CLASS = SetGuardSilent::class;
}

/**
 * @extends Objects<SetGuardStrangeColumn>
 */
final class SetGuardStrangeColumns extends Objects
{
    public const string OBJECT_CLASS = SetGuardStrangeColumn::class;
}

/**
 * @extends Objects<SetGuardLooseRoot>
 */
final class SetGuardLooseRoots extends Objects
{
    public const string OBJECT_CLASS = SetGuardLooseRoot::class;
}

/**
 * @extends Objects<SetGuardLeaf>
 */
final class SetGuardLeaves extends Objects
{
    public const string OBJECT_CLASS = SetGuardLeaf::class;
}

/**
 * @extends Objects<SetGuardStray>
 */
final class SetGuardStrays extends Objects
{
    public const string OBJECT_CLASS = SetGuardStray::class;
}

/**
 * @extends Objects<SetGuardMisnamedColumn>
 */
final class SetGuardMisnamedColumns extends Objects
{
    public const string OBJECT_CLASS = SetGuardMisnamedColumn::class;
}

/**
 * A child that also carries the top of its set tree on the row, declared as a short path.
 */
final class SetGuardShortcutEntity extends Entity
{
    public const string id = 'id';
    public const string parent_id = 'parent_id';
    public const string top_id = 'top_id';

    public const string _table = 'set_guard_shortcut';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::parent_id, self::top_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::parent_id => PhpType::INTEGER->value,
        self::top_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::parent_id => SetGuardParentEntity::_table];

    public const string _setVia = self::parent_id;
    public const string _setShortPath = self::top_id;
    public const bool _setRoot = false;
}

/**
 * A short path named by something that is not a column name at all.
 */
final class SetGuardNumericShortPathEntity extends Entity
{
    public const string id = 'id';
    public const string parent_id = 'parent_id';

    public const string _table = 'set_guard_numeric_short_path';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::parent_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::parent_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::parent_id => SetGuardParentEntity::_table];

    public const string _setVia = self::parent_id;
    public const int _setShortPath = 7;
    public const bool _setRoot = false;
}

/**
 * A short path naming a column the table does not have.
 */
final class SetGuardStrangeShortPathEntity extends Entity
{
    public const string id = 'id';
    public const string parent_id = 'parent_id';

    public const string _table = 'set_guard_strange_short_path';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::parent_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::parent_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::parent_id => SetGuardParentEntity::_table];

    public const string _setVia = self::parent_id;
    public const string _setShortPath = 'top_id';
    public const bool _setRoot = false;
}

/**
 * A short path naming the set column itself, which is a path around nothing.
 */
final class SetGuardSetViaShortPathEntity extends Entity
{
    public const string id = 'id';
    public const string parent_id = 'parent_id';

    public const string _table = 'set_guard_set_via_short_path';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::parent_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::parent_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::parent_id => SetGuardParentEntity::_table];

    public const string _setVia = self::parent_id;
    public const string _setShortPath = self::parent_id;
    public const bool _setRoot = false;
}

/**
 * A short path on a table whose rows belong to nobody's set, so there is no top to carry.
 */
final class SetGuardStandaloneShortPathEntity extends Entity
{
    public const string id = 'id';

    public const string _table = 'set_guard_standalone_short_path';
    public const string _primary = self::id;
    public const array _columns = [self::id];
    public const array _types = [self::id => PhpType::INTEGER->value];

    public const string _setVia = Entity::SET_STANDALONE;
    public const string _setShortPath = self::id;
    public const bool _setRoot = false;
}

/**
 * One half of a circle: hangs its set on the second table, which hangs its set back on this one.
 */
final class SetGuardLoopFirstEntity extends Entity
{
    public const string id = 'id';
    public const string second_id = 'second_id';

    public const string _table = 'set_guard_loop_first';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::second_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::second_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::second_id => 'set_guard_loop_second'];

    public const string _setVia = self::second_id;
    public const bool _setRoot = true;
}

/**
 * The other half of the circle.
 */
final class SetGuardLoopSecondEntity extends Entity
{
    public const string id = 'id';
    public const string first_id = 'first_id';

    public const string _table = 'set_guard_loop_second';
    public const string _primary = self::id;
    public const array _columns = [self::id, self::first_id];
    public const array _types = [
        self::id => PhpType::INTEGER->value,
        self::first_id => PhpType::INTEGER->value,
    ];
    public const array _foreign = [self::first_id => SetGuardLoopFirstEntity::_table];

    public const string _setVia = self::first_id;
    public const bool _setRoot = true;
}

/**
 * @extends Object_<SetGuardShortcutEntity>
 */
final class SetGuardShortcut extends Object_
{
    public const string ENTITY_CLASS = SetGuardShortcutEntity::class;
}

/**
 * @extends Objects<SetGuardShortcut>
 */
final class SetGuardShortcuts extends Objects
{
    public const string OBJECT_CLASS = SetGuardShortcut::class;
}

/**
 * @extends Object_<SetGuardNumericShortPathEntity>
 */
final class SetGuardNumericShortPath extends Object_
{
    public const string ENTITY_CLASS = SetGuardNumericShortPathEntity::class;
}

/**
 * @extends Objects<SetGuardNumericShortPath>
 */
final class SetGuardNumericShortPaths extends Objects
{
    public const string OBJECT_CLASS = SetGuardNumericShortPath::class;
}

/**
 * @extends Object_<SetGuardStrangeShortPathEntity>
 */
final class SetGuardStrangeShortPath extends Object_
{
    public const string ENTITY_CLASS = SetGuardStrangeShortPathEntity::class;
}

/**
 * @extends Objects<SetGuardStrangeShortPath>
 */
final class SetGuardStrangeShortPaths extends Objects
{
    public const string OBJECT_CLASS = SetGuardStrangeShortPath::class;
}

/**
 * @extends Object_<SetGuardSetViaShortPathEntity>
 */
final class SetGuardSetViaShortPath extends Object_
{
    public const string ENTITY_CLASS = SetGuardSetViaShortPathEntity::class;
}

/**
 * @extends Objects<SetGuardSetViaShortPath>
 */
final class SetGuardSetViaShortPaths extends Objects
{
    public const string OBJECT_CLASS = SetGuardSetViaShortPath::class;
}

/**
 * @extends Object_<SetGuardStandaloneShortPathEntity>
 */
final class SetGuardStandaloneShortPath extends Object_
{
    public const string ENTITY_CLASS = SetGuardStandaloneShortPathEntity::class;
}

/**
 * @extends Objects<SetGuardStandaloneShortPath>
 */
final class SetGuardStandaloneShortPaths extends Objects
{
    public const string OBJECT_CLASS = SetGuardStandaloneShortPath::class;
}

/**
 * @extends Object_<SetGuardLoopFirstEntity>
 */
final class SetGuardLoopFirst extends Object_
{
    public const string ENTITY_CLASS = SetGuardLoopFirstEntity::class;
}

/**
 * @extends Objects<SetGuardLoopFirst>
 */
final class SetGuardLoopFirsts extends Objects
{
    public const string OBJECT_CLASS = SetGuardLoopFirst::class;
}

/**
 * @extends Object_<SetGuardLoopSecondEntity>
 */
final class SetGuardLoopSecond extends Object_
{
    public const string ENTITY_CLASS = SetGuardLoopSecondEntity::class;
}

/**
 * @extends Objects<SetGuardLoopSecond>
 */
final class SetGuardLoopSeconds extends Objects
{
    public const string OBJECT_CLASS = SetGuardLoopSecond::class;
}

class NamedSetRootEntity extends Entity
{
    public const string _table = 'named_set_root';
    public const string _setVia = Entity::SET_STANDALONE;
    public const bool _setRoot = true;
}

final class NamedSetNonRootEntity extends NamedSetRootEntity
{
    public const bool _setRoot = false;
}

class NamedSetRemoteRootEntity extends NamedSetRootEntity
{
    public const string _database = 'named_set_remote';
}

final class NamedSetRemoteNonRootEntity extends NamedSetRemoteRootEntity
{
    public const bool _setRoot = false;
}

class NamedSetChildEntity extends Entity
{
    public const string _table = 'named_set_child';
    public const array _columns = ['root_id'];
    public const array _foreign = ['root_id' => NamedSetRootEntity::_table];
    public const string _setVia = 'root_id';
    public const bool _setRoot = true;
}

final class NamedSetRemoteChildEntity extends NamedSetChildEntity
{
    public const string _database = 'named_set_remote';
}

final class NamedSetCycleRootEntity extends NamedSetRemoteRootEntity
{
    public const array _columns = ['child_id'];
    public const array _foreign = ['child_id' => NamedSetChildEntity::_table];
    public const string _setVia = 'child_id';
}

final class NamedSetRootObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetRootEntity::class;
}

final class NamedSetRoots extends Objects
{
    public const string OBJECT_CLASS = NamedSetRootObject::class;
}

final class NamedSetNonRootObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetNonRootEntity::class;
}

final class NamedSetNonRoots extends Objects
{
    public const string OBJECT_CLASS = NamedSetNonRootObject::class;
}

final class NamedSetRemoteRootObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetRemoteRootEntity::class;
}

final class NamedSetRemoteRoots extends Objects
{
    public const string OBJECT_CLASS = NamedSetRemoteRootObject::class;
}

final class NamedSetRemoteNonRootObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetRemoteNonRootEntity::class;
}

final class NamedSetRemoteNonRoots extends Objects
{
    public const string OBJECT_CLASS = NamedSetRemoteNonRootObject::class;
}

final class NamedSetChildObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetChildEntity::class;
}

final class NamedSetChildren extends Objects
{
    public const string OBJECT_CLASS = NamedSetChildObject::class;
}

final class NamedSetRemoteChildObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetRemoteChildEntity::class;
}

final class NamedSetRemoteChildren extends Objects
{
    public const string OBJECT_CLASS = NamedSetRemoteChildObject::class;
}

final class NamedSetCycleRootObject extends Object_
{
    public const string ENTITY_CLASS = NamedSetCycleRootEntity::class;
}

final class NamedSetCycleRoots extends Objects
{
    public const string OBJECT_CLASS = NamedSetCycleRootObject::class;
}
