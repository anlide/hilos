<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog\Archive;

use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeLogBatchReturnRefusalTest extends TestCase
{
    #[DataProvider('refusalWords')]
    public function testStoredCodeHasTheExpectedWords(string $code, string $words): void
    {
        self::assertSame($words, ChangeLogBatchReturnRefusal::from($code)->words('2026-08', '2026-08.v2.jsonl.gz'));
    }

    public function testUnknownCodeHasNoRefusal(): void
    {
        self::assertNull(ChangeLogBatchReturnRefusal::tryFrom('unknown'));
    }

    /** @return iterable<string, array{string, string}> Persisted codes and exact wording */
    public static function refusalWords(): iterable
    {
        yield 'missing file' => ['file_missing', 'Month 2026-08 stays in the archive: its file 2026-08.v2.jsonl.gz is missing'];
        yield 'damaged file' => ['file_damaged', 'Month 2026-08 stays in the archive: its file 2026-08.v2.jsonl.gz is damaged'];
        yield 'file schema' => [
            'file_schema',
            'Month 2026-08 stays in the archive: its file was written for another form of the journal tables',
        ];
        yield 'database' => ['database', 'Month 2026-08 stays in the archive: the journal database did not take its rows'];
    }
}
