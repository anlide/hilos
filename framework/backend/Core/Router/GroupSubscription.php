<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Hilos\Core\Daemon\BrowserDeliveryTarget;

/** One local membership incarnation, even when a later join carries equal params. */
final readonly class GroupSubscription
{
    /**
     * @param array<string, mixed> $params Membership route params
     * @param int $membershipGeneration Generation admitted by the connection's worker
     * @param ?BrowserDeliveryTarget $target Exact locally owned address, absent in a legacy mirror
     * @param ?string $groupOperationId Exact join order that admitted this record
     * @param ?int $paramsRevision Sequence of the last parameter change, when updated since joining
     * @param ?string $pageScope Page key this membership is bound to, absent for independent groups
     * @param ?string $pageOpeningId Exact socket opening token this membership is bound to, absent for independent groups
     * @param ?GroupTranslationDelivery $translations Local delivery state of an accepted join of a translated group
     */
    public function __construct(
        public array $params,
        public int $membershipGeneration,
        public ?BrowserDeliveryTarget $target = null,
        public ?string $groupOperationId = null,
        public ?int $paramsRevision = null,
        public ?string $pageScope = null,
        public ?string $pageOpeningId = null,
        public ?GroupTranslationDelivery $translations = null,
    ) {
    }

    /**
     * @param array<string, mixed> $params Params to merge
     * @param int $paramsRevision Sequence of the change for captured publication cohorts
     * @return self Replacement params for the same membership
     */
    public function withMergedParams(array $params, int $paramsRevision): self
    {
        return new self(
            array_merge($this->params, $params),
            $this->membershipGeneration,
            $this->target,
            $this->groupOperationId,
            $paramsRevision,
            $this->pageScope,
            $this->pageOpeningId,
            $this->translations,
        );
    }
}
