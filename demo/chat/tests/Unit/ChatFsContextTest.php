<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Unit;

use Demo\Chat\Fs\ChatFsContext;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the chat filesystem context (HIL-336, HIL-144).
 *
 * The files registry keeps the chat's attachments where they were published before it, so the
 * attachments published then became registry rows without a byte moving and the web server
 * keeps serving from the same place. The chat's own quarantine and published names are gone
 * with the page upload: chunks are the uploads agent's, in tmp, the cluster's.
 */
final class ChatFsContextTest extends TestCase
{
    public function testTheFilesDirectoryKeepsThePathAttachmentsWerePublishedTo(): void
    {
        $context = new ChatFsContext();
        $context->configure();

        self::assertTrue($context->hasDirectory(FsContext::FILES));
        self::assertStringEndsWith('/chat_attachments/published', $context->files->getPath());
    }

    /**
     * Tmp, the files and the exports are the cluster's; the analytics journal is the node's
     * (HIL-1154), and the start accepts that.
     */
    public function testEveryDirectoryDeclaresItsOwner(): void
    {
        $context = new ChatFsContext();
        $context->configure();

        self::assertSame(DirectoryScope::CLUSTER, $context->tmp->getScope());
        self::assertSame(
            [
                FsContext::FILES => DirectoryScope::CLUSTER,
                FsContext::DATA_EXPORT => DirectoryScope::CLUSTER,
                FsContext::LEGAL_EXPORT => DirectoryScope::CLUSTER,
                FsContext::ANALYTICS_JOURNAL => DirectoryScope::NODE,
                FsContext::STATUS => DirectoryScope::CLUSTER,
                FsContext::IP_COUNTRY => DirectoryScope::CLUSTER,
                FsContext::CHANGE_LOG_ARCHIVE => DirectoryScope::CLUSTER,
            ],
            array_map(static fn(FsDirectory $directory): DirectoryScope => $directory->getScope(), $context->getDirectories()),
        );
        self::assertSame([], $context->declarationErrors());
    }

    public function testStatusUsesItsOwnSharedDataDirectory(): void
    {
        $context = new ChatFsContext();
        $context->configure();

        self::assertTrue($context->hasDirectory(FsContext::STATUS));
        self::assertSame(dirname(__DIR__, 2) . '/data/status', $context->status->getPath());
        self::assertSame(DirectoryScope::CLUSTER, $context->status->getScope());
        self::assertSame(dirname(__DIR__, 2) . '/data/status', $context->clusterDirectories()[FsContext::STATUS]);
    }
}
