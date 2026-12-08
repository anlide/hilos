<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Runtime\View\Context\RtContext;
use LogicException;
use WeakReference;

/** Records upload membership and its removal even within a single master drain. */
final readonly class UploadMemoryDeclarationObserver implements SourceChangeSubscriberInterface
{
    /**
     * @param WeakReference<RtContext> $runtime Mounted replica that supplies these openings
     * @param WeakReference<UploadMemoryMaster> $master Socket owner for this process
     */
    public function __construct(private WeakReference $runtime, private WeakReference $master)
    {
    }

    /**
     * @param SourceChange $change Committed membership fact
     * @param SourceChangeProvenance $provenance Local and replicated declarations carry the same file identity
     * @throws InvalidFormatException When a committed upload row cannot be read as a field map
     * @throws LogicException When the committed row lease has closed
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws RtCollectionNotReadableException When the collection is unreadable
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($change->isRt() && $change->sourceKey === HilosUpload::RT_COLLECTION
            && Hilos::$rt !== null && $this->runtime->get() === Hilos::$rt) {
            $this->master->get()?->observeDeclaration($change);
        }
    }
}
