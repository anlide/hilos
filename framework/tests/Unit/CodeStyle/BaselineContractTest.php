<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\CodeStyle;

use Hilos\Tests\CodeStyle\Baseline;
use Hilos\Tests\CodeStyle\BaselineScope;
use Hilos\Tests\CodeStyle\BaselineUpdate;
use Hilos\Tests\CodeStyle\RootPiece;
use PHPUnit\Framework\TestCase;

/**
 * Pins the baseline contract on synthetic records: it may only shrink, and every
 * record must name the leaf that will remove it.
 */
final class BaselineContractTest extends TestCase
{
    public function testMatchingRecordIsSilent(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 2 # HIL-521');

        $this->assertSame([], $baseline->reconcile($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 2)));
    }

    /** A well-formed record on a declaration is refused even outside the sample home. */
    public function testWireContractRecordIsAParseProblem(): void
    {
        $key = 'WIRE-CONTRACT framework/backend/FrameReader.php';
        $record = $key . ' 1 # HIL-521';
        $baseline = Baseline::fromText("# Known debt\n" . $record);
        $problem = 'baseline line 2 cannot record WIRE-CONTRACT — delete the line: ' . $record;
        $reported = $this->reported($key, 1);
        $wireScope = BaselineScope::forRules(['WIRE-CONTRACT']);
        $otherScope = BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']);

        $this->assertSame([$problem], $baseline->reconcileUnowned([$wireScope, $otherScope]));
        $this->assertSame([$problem], $baseline->reconcile([]));
        $this->assertSame([$problem, 'line 1'], $baseline->reconcile($reported, $wireScope));
        $this->assertSame(['line 1'], $baseline->reconcile($reported, $wireScope, reportParseProblems: false));

        $update = $baseline->update($reported, $wireScope);
        $this->assertNull($update->text());
        $this->assertStringContainsString($problem, $update->message());

        $unrelatedUpdate = $baseline->update([], $otherScope, reportParseProblems: false);
        $this->assertNull($unrelatedUpdate->text());
        $this->assertStringNotContainsString($problem, $unrelatedUpdate->message());
    }

    public function testRecordWithoutTicketIsRejected(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 2 # later');

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Mail/EmailContent.php" names no owing leaf: later'],
            $baseline->reconcile([]),
        );
    }

    public function testMalformedRecordIsRejected(): void
    {
        $baseline = Baseline::fromText("# a comment\n\nPHPDOC-FQN framework/backend/Mail/EmailContent.php # HIL-521");

        $this->assertSame(
            ['baseline line 3 is malformed: PHPDOC-FQN framework/backend/Mail/EmailContent.php # HIL-521'],
            $baseline->reconcile([]),
        );
    }

    public function testViolationsAboveTheRecordedCountAreReported(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521');

        $this->assertSame(
            ['line 2', 'line 3'],
            $baseline->reconcile($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 3)),
        );
    }

    public function testUnrecordedFileIsReportedInFull(): void
    {
        $baseline = Baseline::fromText('');

        $this->assertSame(
            ['line 1', 'line 2'],
            $baseline->reconcile($this->reported('RT-STATE-REACH framework/backend/Core/Daemon/DaemonManager.php', 2)),
        );
    }

    public function testShrunkRecordAsksForALowerCount(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 3 # HIL-521');

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Mail/EmailContent.php" allows 3, only 1 left — lower the count'],
            $baseline->reconcile($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 1)),
        );
    }

    public function testPaidOffRecordAsksToBeDeleted(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521');

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Mail/EmailContent.php" is paid off — delete the line'],
            $baseline->reconcile([]),
        );
    }

    public function testUpdateWritesThePaidPartOfARecord(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 3 # HIL-521');

        $update = $baseline->update($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 1));

        $this->assertStringContainsString(
            "PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521\n",
            $this->writtenText($update),
        );
        $this->assertSame(
            'Baseline regenerated from the current tree — review the diff before committing it.',
            $update->message(),
        );
    }

    public function testUpdateDropsARecordPaidOffInFull(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 3 # HIL-521');

        $update = $baseline->update([]);

        $this->assertStringNotContainsString('EmailContent.php', $this->writtenText($update));
    }

    public function testUpdateKeepsAGrownRecordAtItsCountAndSaysSo(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521');

        $update = $baseline->update($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 3));

        $this->assertStringContainsString(
            "PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521\n",
            $this->writtenText($update),
        );
        $this->assertStringContainsString(
            'PHPDOC-FQN framework/backend/Mail/EmailContent.php: kept at 1, the tree has 3'
                . " — the update mode never raises a count\n  line 2\n  line 3",
            $update->message(),
        );
    }

    public function testUpdateNeverAddsARecordTheBaselineDoesNotKnow(): void
    {
        $baseline = Baseline::fromText('');

        $update = $baseline->update($this->reported('RT-STATE-REACH framework/backend/Core/Daemon/DaemonManager.php', 2));

        $this->assertStringNotContainsString('DaemonManager.php 2', $this->writtenText($update));
        $this->assertStringContainsString(
            'RT-STATE-REACH framework/backend/Core/Daemon/DaemonManager.php: not written, the tree has 2'
                . " — the update mode never adds a record\n  line 1\n  line 2",
            $update->message(),
        );
    }

    public function testUpdateWritesNothingWhileTheBaselineItselfIsUnreadable(): void
    {
        $baseline = Baseline::fromText('PHPDOC-FQN framework/backend/Mail/EmailContent.php # HIL-521');

        $update = $baseline->update($this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 1));

        $this->assertNull($update->text());
        $this->assertStringContainsString(
            'baseline line 1 is malformed: PHPDOC-FQN framework/backend/Mail/EmailContent.php # HIL-521',
            $update->message(),
        );
    }

    /** A root owns both its scanning rule ids and a complete path segment. */
    public function testRootScopeReconcilesOnlyItsRulesBelowItsExactRoot(): void
    {
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/backend/Mail/EmailContent.php 3 # HIL-521',
            'PHPDOC-FQN framework/backend-extra/Other.php 4 # HIL-522',
            'PHPDOC-FQN demo/chat/backend/Other.php 5 # HIL-523',
            'THROWS-PROPAGATION framework/backend/Mail/EmailContent.php 6 # HIL-524',
        ]));
        $reported = $this->reported('PHPDOC-FQN framework/backend/Mail/EmailContent.php', 1)
            + $this->reported('THROWS-PROPAGATION framework/backend/New.php', 2)
            + $this->reported('PHPDOC-FQN framework/backend-extra/New.php', 2);

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Mail/EmailContent.php" allows 3, only 1 left — lower the count'],
            $baseline->reconcile($reported, BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN'])),
        );
    }

    /** Ownership survives a scan with no findings. */
    public function testEmptyRootReportStillChecksItsPaidOffRecords(): void
    {
        $baseline = Baseline::fromText(
            "PHPDOC-FQN framework/backend/Mail/EmailContent.php 1 # HIL-521\n"
                . "PHPDOC-FQN demo/chat/backend/Other.php 1 # HIL-522\n",
        );

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Mail/EmailContent.php" is paid off — delete the line'],
            $baseline->reconcile([], BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN'])),
        );
    }

    /** A piece of a cut root updates its own records and keeps every record of its sibling pieces verbatim. */
    public function testPieceUpdateLeavesTheRecordsOfOtherPiecesOfItsRootAlone(): void
    {
        [$filesInUnit] = RootPiece::cutAt('framework/tests', 'Unit');
        $siblings = "PHPDOC-FQN framework/tests/Unit/Cluster/Two.php 2 # HIL-522\n"
            . "PHPDOC-FQN framework/tests/Integration/Three.php 3 # HIL-523\n"
            . "PHPDOC-FQN framework/tests/Four.php 4 # HIL-524\n";
        $baseline = Baseline::fromText("PHPDOC-FQN framework/tests/Unit/One.php 2 # HIL-521\n" . $siblings);
        $reported = $this->reported('PHPDOC-FQN framework/tests/Unit/One.php', 1)
            + $this->reported('PHPDOC-FQN framework/tests/Unit/Cluster/Two.php', 5);

        $update = $baseline->update($reported, BaselineScope::forPiece($filesInUnit, ['PHPDOC-FQN']));

        $this->assertSame("PHPDOC-FQN framework/tests/Unit/One.php 1 # HIL-521\n" . $siblings, $this->writtenText($update));
        $this->assertStringNotContainsString('Cluster/Two.php', $update->message());
    }

    /** A piece's empty scan pays off only its own records, never those a sibling piece still owes. */
    public function testPieceReconcilesOnlyTheRecordsAtItsOwnPaths(): void
    {
        [, $subdirectoriesOfUnit] = RootPiece::cutAt('framework/tests', 'Unit');
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/tests/Unit/One.php 1 # HIL-521',
            'PHPDOC-FQN framework/tests/Unit/Cluster/Deep/Two.php 1 # HIL-522',
            'PHPDOC-FQN framework/tests/Integration/Three.php 1 # HIL-523',
        ]));

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/tests/Unit/Cluster/Deep/Two.php" is paid off — delete the line'],
            $baseline->reconcile([], BaselineScope::forPiece($subdirectoriesOfUnit, ['PHPDOC-FQN'])),
        );
    }

    /** The pieces of a cut root together own every path below it, a directory new to it included, and nothing past it. */
    public function testPiecesOfACutRootTogetherOwnTheWholeRoot(): void
    {
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/tests/Unit/One.php 1 # HIL-521',
            'PHPDOC-FQN framework/tests/Unit/Cluster/Deep/Two.php 1 # HIL-522',
            'PHPDOC-FQN framework/tests/Unit.php 1 # HIL-523',
            'PHPDOC-FQN framework/tests/NewSuite/Three.php 1 # HIL-524',
            'PHPDOC-FQN framework/tests-extra/Unit/Four.php 1 # HIL-525',
        ]));

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/tests-extra/Unit/Four.php" has no guard owner — delete or correct the line'],
            $baseline->reconcileUnowned(array_map(
                static fn(RootPiece $piece): BaselineScope => BaselineScope::forPiece($piece, ['PHPDOC-FQN']),
                RootPiece::cutAt('framework/tests', 'Unit'),
            )),
        );
    }

    /** Groups of directories leave no path of the root without an owner, files directly in it included, and claim nothing past it. */
    public function testPiecesOfARootCutWithGroupsTogetherOwnTheWholeRoot(): void
    {
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/backend/Core/One.php 1 # HIL-521',
            'PHPDOC-FQN framework/backend/Core/Deep/Two.php 1 # HIL-522',
            'PHPDOC-FQN framework/backend/Auth/Three.php 1 # HIL-523',
            'PHPDOC-FQN framework/backend/Socket/Four.php 1 # HIL-524',
            'PHPDOC-FQN framework/backend/NewDirectory/Five.php 1 # HIL-525',
            'PHPDOC-FQN framework/backend/Six.php 1 # HIL-526',
            'PHPDOC-FQN framework/backend-extra/Auth/Seven.php 1 # HIL-527',
        ]));

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend-extra/Auth/Seven.php" has no guard owner — delete or correct the line'],
            $baseline->reconcileUnowned(array_map(
                static fn(RootPiece $piece): BaselineScope => BaselineScope::forPiece($piece, ['PHPDOC-FQN']),
                $this->piecesCutWithGroups(),
            )),
        );
    }

    /** One piece holds each path: a group takes a directory by its whole name, and everything unnamed goes to the last piece. */
    public function testEveryPathOfARootCutWithGroupsIsHeldByExactlyOnePiece(): void
    {
        $holders = [];
        foreach ([
            'Core/One.php',
            'Core/Deep/Two.php',
            'Auth/Three.php',
            'Database/Object/Three.php',
            'Socket/Four.php',
            'NewDirectory/Five.php',
            'NewDirectory/Auth/Five.php',
            'DatabaseExtra/Five.php',
            'Six.php',
        ] as $path) {
            $holders[$path] = array_column(
                array_filter($this->piecesCutWithGroups(), static fn(RootPiece $piece): bool => $piece->holds($path)),
                'name',
            );
        }

        $this->assertSame([
            'Core/One.php' => ['framework/backend:files-in-Core'],
            'Core/Deep/Two.php' => ['framework/backend:subdirectories-of-Core'],
            'Auth/Three.php' => ['framework/backend:Database+Auth'],
            'Database/Object/Three.php' => ['framework/backend:Database+Auth'],
            'Socket/Four.php' => ['framework/backend:Cluster+Runtime+Socket'],
            'NewDirectory/Five.php' => ['framework/backend:everything-else'],
            'NewDirectory/Auth/Five.php' => ['framework/backend:everything-else'],
            'DatabaseExtra/Five.php' => ['framework/backend:everything-else'],
            'Six.php' => ['framework/backend:everything-else'],
        ], $holders);
    }

    /** Without groups the last piece is everything outside the cut directory, and its name says so. */
    public function testRootCutWithoutGroupsKeepsItsThreePieces(): void
    {
        $this->assertSame(
            ['framework/tests:files-in-Unit', 'framework/tests:subdirectories-of-Unit', 'framework/tests:outside-Unit'],
            array_column(RootPiece::cutAt('framework/tests', 'Unit'), 'name'),
        );
    }

    /** A group's empty scan pays off only the records in its own directories. */
    public function testGroupPieceReconcilesOnlyTheRecordsOfItsDirectories(): void
    {
        [, , $databaseAndAuth] = $this->piecesCutWithGroups();
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/backend/Core/One.php 1 # HIL-521',
            'PHPDOC-FQN framework/backend/Database/Two.php 1 # HIL-522',
            'PHPDOC-FQN framework/backend/Socket/Three.php 1 # HIL-523',
            'PHPDOC-FQN framework/backend/DatabaseExtra/Four.php 1 # HIL-524',
        ]));

        $this->assertSame(
            ['baseline record "PHPDOC-FQN framework/backend/Database/Two.php" is paid off — delete the line'],
            $baseline->reconcile([], BaselineScope::forPiece($databaseAndAuth, ['PHPDOC-FQN'])),
        );
    }

    /** Unknown rules and paths cannot disappear between the individual pieces' scopes. */
    public function testUnownedRecordsAreStillRejectedByTheParserPiece(): void
    {
        $baseline = Baseline::fromText(implode("\n", [
            'PHPDOC-FQN framework/backend/Owned.php 1 # HIL-521',
            'PHPDOC-FQN framework/backend-extra/Other.php 1 # HIL-522',
            'UNKNOWN framework/backend/Owned.php 1 # HIL-523',
            'THROWS-PROPAGATION demo/chat/backend/Owned.php 1 # HIL-524',
        ]));

        $this->assertSame([
            'baseline record "PHPDOC-FQN framework/backend-extra/Other.php" has no guard owner — delete or correct the line',
            'baseline record "UNKNOWN framework/backend/Owned.php" has no guard owner — delete or correct the line',
        ], $baseline->reconcileUnowned([
            BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']),
            BaselineScope::forRules(['THROWS-PROPAGATION']),
        ]));
    }

    /** An index rule owns its id across roots, including records with no remaining findings. */
    public function testRuleScopeChecksEveryPathOnlyOfItsOwnRules(): void
    {
        $baseline = Baseline::fromText(implode("\n", [
            'THROWS-PROPAGATION framework/backend/One.php 1 # HIL-521',
            'THROWS-PROPAGATION demo/chat/backend/Two.php 1 # HIL-522',
            'THROWS-ORPHAN framework/backend/One.php 2 # HIL-523',
        ]));
        $reported = $this->reported('THROWS-PROPAGATION framework/backend/One.php', 2)
            + $this->reported('THROWS-ORPHAN demo/chat/backend/New.php', 3);

        $this->assertSame([
            'line 2',
            'baseline record "THROWS-PROPAGATION demo/chat/backend/Two.php" is paid off — delete the line',
        ], $baseline->reconcile($reported, BaselineScope::forRules(['THROWS-PROPAGATION'])));
    }

    /** Foreign records retain their spelling, count, ticket and line ending. */
    public function testRootUpdatePreservesAllForeignLinesVerbatim(): void
    {
        $foreign = "  THROWS-PROPAGATION   framework/backend/One.php  7 # HIL-522  \r\n"
            . "PHPDOC-FQN framework/backend-extra/One.php 08 # HIL-523\r\n"
            . 'PHPDOC-FQN demo/chat/backend/One.php 9 # HIL-524';
        $prefix = "# keep this header\r\n\r\n";
        $baseline = Baseline::fromText($prefix
            . "PHPDOC-FQN framework/backend/One.php 3 # HIL-521\n"
            . "PHPDOC-FQN framework/backend/Paid.php 1 # HIL-525\n"
            . $foreign);

        $update = $baseline->update(
            $this->reported('PHPDOC-FQN framework/backend/One.php', 1),
            BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']),
        );

        $this->assertSame($prefix . "PHPDOC-FQN framework/backend/One.php 1 # HIL-521\n" . $foreign, $this->writtenText($update));
    }

    /** Deleting the final owned line must not strip a preceding foreign line's newline. */
    public function testEmptyUpdatePreservesTheForeignLineEnding(): void
    {
        $foreign = "PHPDOC-FQN demo/chat/backend/One.php 2 # HIL-522\r\n";
        $baseline = Baseline::fromText($foreign . 'PHPDOC-FQN framework/backend/Paid.php 1 # HIL-521');

        $update = $baseline->update([], BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']));

        $this->assertSame($foreign, $this->writtenText($update));
    }

    /** Scoped updates keep the same refusal of growth and new keys as whole-file updates. */
    public function testScopedUpdateWithholdsGrowthAndNewRecordsOnlyOfItsOwner(): void
    {
        $foreign = "THROWS-PROPAGATION framework/backend/One.php 7 # HIL-522\n";
        $baseline = Baseline::fromText("PHPDOC-FQN framework/backend/One.php 1 # HIL-521\n" . $foreign);
        $reported = $this->reported('PHPDOC-FQN framework/backend/One.php', 3)
            + $this->reported('PHPDOC-FQN framework/backend/New.php', 2)
            + $this->reported('THROWS-PROPAGATION framework/backend/New.php', 4);

        $update = $baseline->update($reported, BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']));

        $this->assertSame("PHPDOC-FQN framework/backend/One.php 1 # HIL-521\n" . $foreign, $this->writtenText($update));
        $this->assertStringContainsString('2 record(s)', $update->message());
        $this->assertStringContainsString('PHPDOC-FQN framework/backend/One.php: kept at 1, the tree has 3', $update->message());
        $this->assertStringContainsString('PHPDOC-FQN framework/backend/New.php: not written, the tree has 2', $update->message());
        $this->assertStringContainsString("  line 2\n  line 3", $update->message());
        $this->assertStringNotContainsString('THROWS-PROPAGATION', $update->message());
    }

    /** Integration ownership is also rule-wide; a later piece reads the preceding piece's output. */
    public function testSuccessiveDisjointUpdatesKeepEarlierChanges(): void
    {
        $baseline = Baseline::fromText("# original header\n"
            . "PHPDOC-FQN framework/backend/One.php 3 # HIL-521\n"
            . "INTEGRATION-TEST framework/tests/One.php 2 # HIL-522\n"
            . "INTEGRATION-TEST demo/chat/tests/Two.php 1 # HIL-523\n"
            . "THROWS-ORPHAN framework/backend/One.php 4 # HIL-524\n");
        $first = $baseline->update(
            $this->reported('PHPDOC-FQN framework/backend/One.php', 1),
            BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']),
        );

        $second = Baseline::fromText($this->writtenText($first))->update(
            $this->reported('INTEGRATION-TEST framework/tests/One.php', 1),
            BaselineScope::forRules(['INTEGRATION-TEST']),
        );

        $this->assertSame("# original header\n"
            . "PHPDOC-FQN framework/backend/One.php 1 # HIL-521\n"
            . "INTEGRATION-TEST framework/tests/One.php 1 # HIL-522\n"
            . "THROWS-ORPHAN framework/backend/One.php 4 # HIL-524\n", $this->writtenText($second));
    }

    /** Only the parser piece diagnoses corruption, but no piece may overwrite it. */
    public function testParseProblemsHaveOneReporterButRefuseEveryScopedUpdate(): void
    {
        $baseline = Baseline::fromText("PHPDOC-FQN framework/backend/One.php # HIL-521\n"
            . 'THROWS-ORPHAN framework/backend/Two.php 1 # later');
        $problems = [
            'baseline line 1 is malformed: PHPDOC-FQN framework/backend/One.php # HIL-521',
            'baseline record "THROWS-ORPHAN framework/backend/Two.php" names no owing leaf: later',
        ];
        $this->assertSame($problems, $baseline->reconcileUnowned([]));
        foreach ([
            BaselineScope::forPiece(RootPiece::whole('framework/backend'), ['PHPDOC-FQN']),
            BaselineScope::forRules(['THROWS-ORPHAN']),
            BaselineScope::forRules(['INTEGRATION-TEST']),
        ] as $scope) {
            $this->assertSame([], $baseline->reconcile([], $scope, reportParseProblems: false));
            $update = $baseline->update([], $scope, reportParseProblems: false);
            $this->assertNull($update->text());
            foreach ($problems as $problem) {
                $this->assertStringNotContainsString($problem, $update->message());
            }
        }
    }

    /**
     * @return list<RootPiece> A root cut at one directory with two groups of its other directories
     */
    private function piecesCutWithGroups(): array
    {
        return RootPiece::cutAt('framework/backend', 'Core', [['Database', 'Auth'], ['Cluster', 'Runtime', 'Socket']]);
    }

    /**
     * @param BaselineUpdate $update Outcome of pressing the update button
     * @return string Contents the update writes, asserted to exist first
     */
    private function writtenText(BaselineUpdate $update): string
    {
        $text = $update->text();
        $this->assertNotNull($text);

        return $text;
    }

    /**
     * @param string $key Baseline key, "<rule id> <path from repository root>"
     * @param int $count How many violation lines the scan reported for that key
     * @return array<string, array<int, string>> Report shaped the way the guard test builds it
     */
    private function reported(string $key, int $count): array
    {
        $lines = [];
        for ($number = 1; $number <= $count; $number++) {
            $lines[] = 'line ' . $number;
        }

        return [$key => $lines];
    }
}
