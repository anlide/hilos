<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\WholeCollectionOwner;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class WholeCollectionOwnerTest extends TestCase
{
    /**
     * @param class-string<Hilos> $app Topology read through the facade
     * @param string $collection Collection to resolve
     * @param ?string $owner Expected agent type
     */
    #[DataProvider('topologies')]
    public function testResolvesOnlyOneWholeCollectionAddress(string $app, string $collection, ?string $owner): void
    {
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previous = Hilos::appClass();
        $appClass->setValue(null, $app);
        try {
            self::assertSame($owner, WholeCollectionOwner::typeOf($collection));
        } finally {
            $appClass->setValue(null, $previous);
        }
    }

    /** @return iterable<string, array{class-string<Hilos>, string, ?string}> Topology, collection and expected owner */
    public static function topologies(): iterable
    {
        yield 'inherited whole claim' => [WholeCollectionOwnerFixtureApp::class, 'invoices', 'journal-recipient'];
        yield 'declared whole claim' => [WholeCollectionOwnerFixtureApp::class, 'drafts', 'journal-recipient'];
        yield 'shared collection' => [WholeCollectionOwnerFixtureApp::class, 'sharedInvoices', null];
        yield 'row claim only' => [WholeCollectionOwnerFixtureApp::class, 'invoiceLines', null];
        yield 'set claim only' => [WholeCollectionOwnerFixtureApp::class, 'invoiceTags', null];
        yield 'no claim' => [WholeCollectionOwnerFixtureApp::class, 'unknown', null];
        yield 'two registered types using one worker class' => [WholeCollectionOwnerAmbiguousApp::class, 'invoices', null];
        yield 'creator beside a row owner' => [WholeCollectionOwnerWithCreatorApp::class, 'invoiceLines', null];
        yield 'creator beside a whole updating owner' => [WholeCollectionOwnerWithCreatorApp::class, 'drafts', 'journal-recipient'];
        yield 'empty registry' => [WholeCollectionOwnerEmptyApp::class, 'invoices', null];
    }
}

abstract class WholeCollectionOwnerFixtureApp extends Hilos
{
    public const array AGENTS = ['journal-recipient' => [AgentRegistryKey::WORKER => WholeCollectionOwnerFixtureWorker::class]];
    public const array SHARED_DB_OWNERS = ['sharedInvoices' => ['HIL-2425']];
}

abstract class WholeCollectionOwnerAmbiguousApp extends Hilos
{
    public const array AGENTS = [
        ...WholeCollectionOwnerFixtureApp::AGENTS,
        'other-recipient' => [AgentRegistryKey::WORKER => WholeCollectionOwnerFixtureWorker::class],
    ];
}

abstract class WholeCollectionOwnerWithCreatorApp extends Hilos
{
    public const array AGENTS = [
        ...WholeCollectionOwnerFixtureApp::AGENTS,
        'invoice-creator' => [AgentRegistryKey::WORKER => WholeCollectionOwnerCreator::class],
    ];
}

abstract class WholeCollectionOwnerEmptyApp extends Hilos
{
    public const array AGENTS = [];
}

abstract class WholeCollectionOwnerFixtureBaseWorker extends AbstractAgent
{
    public const array OWNS_DB = [
        'invoices' => [TruthSourceOperation::Update],
        'sharedInvoices' => [TruthSourceOperation::Update],
    ];

    public function onStop(): void
    {
    }
}

final class WholeCollectionOwnerFixtureWorker extends WholeCollectionOwnerFixtureBaseWorker
{
    public const array OWNS_DB = ['drafts' => [TruthSourceOperation::Update, TruthSourceOperation::Remove]];
    public const array OWNS_DB_ROWS = ['invoiceLines' => [TruthSourceOperation::Update]];
    public const array OWNS_DB_SET = ['invoiceTags' => [TruthSourceOperation::Update]];
}

final class WholeCollectionOwnerCreator extends AbstractAgent
{
    public const array OWNS_DB = [
        'invoiceLines' => [TruthSourceOperation::Add],
        'drafts' => [TruthSourceOperation::Add],
    ];

    public function onStop(): void
    {
    }
}
