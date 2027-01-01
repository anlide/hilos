<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\CatalogHistory;

use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use PHPUnit\Framework\Assert;

/** Separate ORM, grants and announcement channels for each executor process. */
final class CatalogHistoryExecutor implements SourceChangeSubscriberInterface
{
    public readonly I18nCatalogUpdateAgent $agent;

    private array $reactions = [];

    public function __construct(bool $withSettings = false)
    {
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe($this);
        $this->agent = new I18nCatalogUpdateAgent();
        OwnershipDeclaration::claimAll($this->agent);
        if ($withSettings) {
            TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), $this->agent->getId());
            TruthSourceRegistry::registerCreate(HilosDbContext::settings, $this->agent->getId());
        }
    }

    public function run(callable $dispatch): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: $this->agent->getId()), $dispatch);
    }

    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->reactions[] = [
            'kind' => $change->mutationType->value,
            'collection' => $change->sourceKey,
            'id' => $change->sourceId,
            'previous' => $change->previous,
            'diff' => $change->row,
        ];
    }

    public function takeFacts(): array
    {
        $sync = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            Assert::assertTrue($data instanceof DbSyncCreatedSignalData || $data instanceof DbSyncUpdatedSignalData);
            $sync[] = [
                'kind' => ($data instanceof DbSyncCreatedSignalData ? TableMutationType::Create : TableMutationType::Update)->value,
                'collection' => $data->collectionKey,
                'id' => $data->idString,
                'previous' => $data->previous ?? [],
                'diff' => $data->row,
            ];
        }
        $facts = ['reactions' => $this->reactions, 'sync' => $sync];
        $this->reactions = [];

        return $facts;
    }
}
