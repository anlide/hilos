<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;

/** Editions of one group update found by reader, each browser frame prepared once for all its recipients. */
final class TranslatedGroupFrames
{
    /** @var array<string, SignalDataInterface> Shared content by the language pair reading it */
    private array $contents = [];

    /** @var array<string, ?DeliveryFrame> Prepared frames by content and, in an answer to the join, its number */
    private array $frames = [];

    /**
     * @param SignalDTO $signal Update whose name the browser knows
     * @param string $group Full group name for an answer to the join
     * @param TranslatedGroupSignalData $update Editions as the writer composed them
     */
    public function __construct(private readonly SignalDTO $signal, private readonly string $group, TranslatedGroupSignalData $update)
    {
        foreach ($update->editions as $edition) {
            foreach ($edition->readers as $reader) {
                $this->contents[self::reader($reader->languageId, $reader->variantLocaleId)] = $edition->data;
            }
        }
    }

    /**
     * @param TabTranslationDecision $decision Language pair of one tab, or the absence of a decision
     * @return bool Whether the writer composed an edition for it
     */
    public function serves(TabTranslationDecision $decision): bool
    {
        return isset($this->contents[self::reader($decision->languageId, $decision->variantLocaleId)]);
    }

    /**
     * @param TabTranslationDecision $decision Decision served by this update
     * @param bool $answersJoin Whether the frame is the join's numbered answer rather than the named update after it
     * @param Closure(SignalDTO): ?DeliveryFrame $prepare Encoder of one browser frame
     * @return ?DeliveryFrame Shared frame, absent when the encoder refused it
     * @throws InvalidArgumentException When the answer cannot be named or numbered
     */
    public function frame(TabTranslationDecision $decision, bool $answersJoin, Closure $prepare): ?DeliveryFrame
    {
        $content = $this->contents[self::reader($decision->languageId, $decision->variantLocaleId)];
        $key = spl_object_id($content) . ($answersJoin ? ":answer:{$decision->revision}" : ':update');
        if (!array_key_exists($key, $this->frames)) {
            $this->frames[$key] = $prepare($answersJoin
                ? new SignalDTO(
                    $this->signal->signalSource, new SignalType(SignalTypeConstants::WS_USER), new SignalName(SignalTypeConstants::GROUP_RESPONSE),
                    new GroupResponseSignalData($this->group, $content, $decision->revision),
                )
                : new SignalDTO($this->signal->signalSource, $this->signal->signalType, $this->signal->signalName, $content));
        }

        return $this->frames[$key];
    }

    /**
     * @param ?int $languageId Language primary id, or null without one
     * @param ?int $variantLocaleId Text variant, or null for base texts
     * @return string Address of the pair inside one update
     */
    private static function reader(?int $languageId, ?int $variantLocaleId): string
    {
        return "{$languageId}:{$variantLocaleId}";
    }
}
