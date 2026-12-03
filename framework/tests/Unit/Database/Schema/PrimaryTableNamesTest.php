<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\Schema;

use Hilos\Database\Schema\PrimaryTableNames;
use PHPUnit\Framework\TestCase;

final class PrimaryTableNamesTest extends TestCase
{
    /** A case-sensitive schema can contain two distinct names that differ only by case. */
    public function testExactLookupKeepsDifferentlyCasedTablesDistinct(): void
    {
        $index = PrimaryTableNames::index(['event_message', 'Event_Message'], foldCase: false);

        self::assertSame('event_message', PrimaryTableNames::resolve('event_message', $index, foldCase: false));
        self::assertSame('Event_Message', PrimaryTableNames::resolve('Event_Message', $index, foldCase: false));
        self::assertNull(PrimaryTableNames::resolve('EVENT_MESSAGE', $index, foldCase: false));
    }

    /** Matching ignores case while the returned name keeps the live table's spelling. */
    public function testFoldedLookupReturnsTheLiveSpelling(): void
    {
        $index = PrimaryTableNames::index(['event_message', 'AuditEvent'], foldCase: true);

        self::assertSame('event_message', PrimaryTableNames::resolve('EVENT_MESSAGE', $index, foldCase: true));
        self::assertSame('AuditEvent', PrimaryTableNames::resolve('auditevent', $index, foldCase: true));
        self::assertNull(PrimaryTableNames::resolve('absent_table', $index, foldCase: true));
    }
}
