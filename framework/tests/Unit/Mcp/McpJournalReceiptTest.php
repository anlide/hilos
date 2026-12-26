<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Database\ChangeLog\JournalReceiptData;
use PHPUnit\Framework\TestCase;

/** What the journal keeps about one change or deletion made through MCP. */
final class McpJournalReceiptTest extends TestCase
{
    public function testAChangeCalledByItsOwnNameHasThatNameForItsTool(): void
    {
        self::assertSame(
            [
                'actorUserId' => 7,
                'subjectUserId' => null,
                'sessionId' => null,
                'channel' => 'mcp',
                'action' => 'record_change',
                'agent' => 'record_agent',
                'source' => 'tool record_change',
            ],
            get_object_vars(JournalReceiptData::mcp(7, 'record_change', 'record_agent', 'record_change')),
        );
    }

    public function testADeletionThroughTheRunnerKeepsTheOperationApartFromTheTool(): void
    {
        self::assertSame(
            [
                'actorUserId' => 12,
                'subjectUserId' => null,
                'sessionId' => null,
                'channel' => 'mcp',
                'action' => 'order_delete',
                'agent' => 'order_agent',
                'source' => 'tool run_delete',
            ],
            get_object_vars(JournalReceiptData::mcp(12, 'order_delete', 'order_agent', 'run_delete')),
        );
    }
}
