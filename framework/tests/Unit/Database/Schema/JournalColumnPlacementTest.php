<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\Schema;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JournalColumnPlacementTest extends TestCase
{
    /** A custom trigger placement retains its storage mode and needs no reason. */
    public function testCustomTriggerPlacementAcceptsValuePersonalAndBinaryStorage(): void
    {
        foreach ([JournalColumnMode::VALUE, JournalColumnMode::PERSONAL, JournalColumnMode::BINARY] as $storedAs) {
            $placement = new JournalColumnPlacement(JournalColumnMode::TRIG, storedAs: $storedAs);

            $this->assertSame(JournalColumnMode::TRIG, $placement->mode);
            $this->assertSame($storedAs, $placement->storedAs);
            $this->assertNull($placement->reason);
        }
    }

    /**
     * @param JournalColumnMode $mode Journal mode
     * @param ?JournalColumnMode $storedAs Attempted storage mode
     */
    #[DataProvider('invalidStorageModes')]
    public function testInconsistentStorageModeIsRefused(JournalColumnMode $mode, ?JournalColumnMode $storedAs): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JournalColumnPlacement($mode, storedAs: $storedAs);
    }

    /**
     * @return array<string, array{JournalColumnMode, ?JournalColumnMode}> Invalid mode and storage pairs
     */
    public static function invalidStorageModes(): array
    {
        return [
            'trigger without storage' => [JournalColumnMode::TRIG, null],
            'trigger stored as noise' => [JournalColumnMode::TRIG, JournalColumnMode::NOISE],
            'trigger stored as secret' => [JournalColumnMode::TRIG, JournalColumnMode::SECRET],
            'trigger stored as record key' => [JournalColumnMode::TRIG, JournalColumnMode::RECORD_KEY],
            'trigger stored as trigger' => [JournalColumnMode::TRIG, JournalColumnMode::TRIG],
            'value with explicit storage' => [JournalColumnMode::VALUE, JournalColumnMode::VALUE],
        ];
    }
}
