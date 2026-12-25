<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Unit;

use Demo\HilosWebsite\Fs\HilosWebsiteFsContext;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the hilos-website filesystem context (HIL-1240).
 *
 * The export agent, the Status publisher and the change log archiver may move between nodes, so the
 * directories they write are the cluster's and the start accepts the declaration; the analytics
 * journal stays on its node.
 */
final class HilosWebsiteFsContextTest extends TestCase
{
    public function testTheDataExportDirectoryBelongsToTheCluster(): void
    {
        $context = new HilosWebsiteFsContext();
        $context->configure();

        self::assertSame(
            [FsContext::ANALYTICS_JOURNAL, FsContext::DATA_EXPORT, FsContext::STATUS, FsContext::CHANGE_LOG_ARCHIVE],
            array_keys($context->getDirectories()),
        );
        self::assertSame(DirectoryScope::NODE, $context->getDirectory(FsContext::ANALYTICS_JOURNAL)->getScope());
        self::assertSame(DirectoryScope::CLUSTER, $context->getDirectory(FsContext::DATA_EXPORT)->getScope());
        self::assertSame([], $context->declarationErrors());
    }

    public function testStatusUsesItsOwnSharedDataDirectory(): void
    {
        $context = new HilosWebsiteFsContext();
        $context->configure();

        self::assertTrue($context->hasDirectory(FsContext::STATUS));
        self::assertSame(dirname(__DIR__, 2) . '/data/status', $context->status->getPath());
        self::assertSame(DirectoryScope::CLUSTER, $context->status->getScope());
        self::assertSame(
            [
                FsContext::DATA_EXPORT => dirname(__DIR__, 2) . '/data/data_export',
                FsContext::STATUS => dirname(__DIR__, 2) . '/data/status',
                FsContext::CHANGE_LOG_ARCHIVE => dirname(__DIR__, 2) . '/data/change_log_archive',
            ],
            $context->clusterDirectories(),
        );
    }
}
