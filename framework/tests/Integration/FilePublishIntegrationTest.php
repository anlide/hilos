<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\Definition\UploadsFeature;
use Hilos\Core\Feature\Exception\FeatureNotDeclaredException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Files\DTO\FilePublishSignalData;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Files\FileVisibility;
use Hilos\Files\FilesSettingsCatalog;
use Hilos\Files\HilosFiles;
use Hilos\Files\Library\AbstractFilesLibraryAgent;
use Hilos\Files\Storage\LocalFilesStorage;
use Hilos\Files\Upload\AbstractUploadTarget;
use Hilos\Files\Upload\Check\DuplicateContentCheck;
use Hilos\Files\Upload\DTO\UploadHoldSettleSignalData;
use Hilos\Files\Upload\DTO\UploadInitActionDTO;
use Hilos\Files\Upload\DTO\UploadPublishSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Files\Upload\UploadCheckInterface;
use Hilos\Files\Upload\UploadHoldOutcome;
use Hilos\Files\Upload\UploadPhase;
use Hilos\Files\Upload\UploadsAgent;
use Hilos\Files\Upload\UploadsAgentDaemon;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\AgentLogStream;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections;
use Hilos\Runtime\State\Item\HilosConnection;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosUpload;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

/**
 * A publication end to end: the uploads agent hands complete uploads over, the files library keeps
 * and registers them, and the asker hears the answer under its own name (HIL-136).
 *
 * Both agents are driven directly, as their own cases drive them: the request is handed to the
 * uploads agent's onSignalAgent(), the frame it queues for the library is taken off the queue and
 * handed to the library's, and the answer is read off the queue. The registry is the real
 * hilos_file table, the tmp and files directories are real directories, and each agent writes
 * under its own identity, so a write by the wrong one is refused as it would be in production.
 */
final class FilePublishIntegrationTest extends FrameworkIntegrationTestCase
{
    /** Framework tables the cases raise, in dependency order. */
    private const array TABLES = [
        'hilos_user',
        'hilos_setting',
        'hilos_file',
        'hilos_file_variant',
    ];

    private const string GUEST = 'ak-publish-guest';

    private const string SIGNED_IN = FilePublishTestKeys::SIGNED_IN;

    private const int SIGNED_IN_USER = FilePublishTestKeys::SIGNED_IN_USER;

    /** A second signed-in person, on a connection of their own. */
    private const string OTHER = FilePublishTestKeys::OTHER;

    /** Name the asker gives its answer. */
    private const string REPLY = 'gallery_published';

    private const string HOLD_TOKEN = 'original-attempt';

    private const string HOLD_REFUSAL = 'This file is not approved for publication; try again';

    /** A 1x1 PNG: the smallest content libmagic names image/png. */
    private const string PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private ?DbContext $previousDb = null;

    private ?SettingsAccessor $previousSetting = null;

    private ?FsContext $previousFs = null;

    private ?FilePublishTestFsContext $libraryFs = null;

    private ?HilosFiles $previousFiles = null;

    private ?RtContext $previousRt = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?BrowserContext $previousBrowser = null;

    private string $previousAppClass = Hilos::class;

    private string $tmpPath = '';

    private string $filesPath = '';

    private string $logPath = '';

    private FilePublishTestBrowserContext $browser;

    private UploadsAgent $uploads;

    private FilePublishTestLibrary $library;

    /** @var list<array{0: ?string, 1: string}> Connection and upload id of every gone frame seen */
    private array $goneFrames = [];

    /** Whether the library was handed a frame by the last publication. */
    private bool $libraryAsked = false;

    /**
     * @throws DatabaseException When a stub statement or the schema reset fails
     * @throws HilosException When a context cannot be configured or an agent cannot start
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);
        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Owner'), (?, 'Other')",
            [FilePublishTestKeys::SIGNED_IN_USER, FilePublishTestKeys::OTHER_USER],
        );
        Schema::reset();
        Schema::initialize();

        $this->previousDb = Hilos::$db;
        $this->previousSetting = Hilos::$setting;
        $this->previousFs = Hilos::$fs;
        $this->previousFiles = Hilos::$files;
        $this->previousRt = Hilos::$rt;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousAppClass = Hilos::appClass();

        Hilos::$db = new FilePublishTestDbContext();
        Hilos::$db->configure();
        Hilos::$setting = new SettingsAccessor(FilesSettingsCatalog::class);
        $base = sys_get_temp_dir() . '/hilos-publish-' . bin2hex(random_bytes(6));
        $this->tmpPath = $base . '-tmp';
        $this->filesPath = $base . '-files';
        $this->logPath = $base . '-logs';
        mkdir($this->logPath);
        Logger::setLogFile($this->logPath . '/main.log');
        Hilos::$fs = new FilePublishTestFsContext($this->tmpPath, $this->filesPath);
        Hilos::$fs->configure();
        Hilos::$files = new HilosFiles(new LocalFilesStorage());
        Hilos::$sr = new FilePublishTestSignalRouter();
        $this->browser = new FilePublishTestBrowserContext();
        Hilos::$browser = $this->browser;
        self::bindAppClass(FilePublishTestHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());

        $rt = new FilePublishTestRtContext();
        $rt->mountFeatureRuntime([new UploadsFeature()]);
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        foreach ([self::GUEST, self::SIGNED_IN, self::OTHER] as $acceptKey) {
            Hilos::$rt->connectionsSource()?->add(FilePublishTestConnection::create($acceptKey, null));
        }

        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_FILES_LIBRARY);
        $this->library = new FilePublishTestLibrary();
        OwnershipDeclaration::claimAll($this->library);
        $this->library->onStart();

        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        $this->uploads = new UploadsAgent();
        OwnershipDeclaration::claimAll($this->uploads);
        $this->uploads->onStart();
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregister(StateHilosUpload::RT_COLLECTION, HilosAgentType::HILOS_UPLOADS);
        TruthSourceRegistry::unregisterAgent(HilosAgentType::HILOS_FILES_LIBRARY);
        ExecutionContext::clear();
        SourceChangeBus::reset();
        Logger::resetLogFile();

        foreach ([$this->tmpPath . '-node-b', $this->filesPath . '-node-b'] as $link) {
            if (is_link($link)) {
                unlink($link);
            }
        }

        foreach ([$this->tmpPath, $this->filesPath, $this->logPath] as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        self::bindAppClass($this->previousAppClass);
        Hilos::$browser = $this->previousBrowser;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$rt = $this->previousRt;
        Hilos::$files = $this->previousFiles;
        Hilos::$fs = $this->previousFs;
        Hilos::$setting = $this->previousSetting;
        Hilos::$db = $this->previousDb;
        self::runStubs(down: true);
        Schema::reset();

        parent::tearDown();
    }

    public function testACompleteUploadBecomesAnUnboundRowWithItsFileMovedIntoTheStorage(): void
    {
        $declarations = [];
        $record = static function (string $what, float $seconds) use (&$declarations): void {
            $declarations[] = [$what, $seconds];
        };
        $this->uploads->bindLongOperation($record);
        $this->library->bindLongOperation($record);
        $this->complete(self::SIGNED_IN, 'u1', 'hello');
        $tmp = $this->tmpFile(self::SIGNED_IN, 'u1');

        $answer = $this->publish(self::SIGNED_IN, ['u1']);

        self::assertSame([['inspect upload metadata', 1.0], ['store registry file', 1.0]], $declarations);
        self::assertNull($answer->error);
        self::assertSame(self::SIGNED_IN, $answer->getAcceptKey());
        self::assertSame(['u1'], $answer->clientUploadIds);
        self::assertCount(1, $answer->fileIds);
        $row = self::row($answer->fileIds[0]);
        self::assertSame(0, (int)$row['bound']);
        self::assertSame('u1.txt', $row['filename']);
        self::assertSame('text/plain', $row['mime_type']);
        self::assertSame(5, (int)$row['size']);
        self::assertSame(hash('sha256', 'hello'), $row['content_hash']);
        self::assertSame(self::SIGNED_IN_USER, (int)$row['owner_user_id']);
        self::assertSame(FileVisibility::OWNER->value, $row['visibility']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\.txt\z/', (string)$row['stored_name']);
        self::assertSame('hello', file_get_contents($this->filesPath . '/' . $row['stored_name']));
        self::assertFileDoesNotExist($tmp);
        self::assertNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u1'));
        self::assertSame([[self::SIGNED_IN, 'u1']], $this->goneFrames);
    }

    /**
     * Publication sets an epoch millisecond integer creation moment between nowMs before and after.
     */
    public function testPublishedFileCarriesNumericCreationMomentInMilliseconds(): void
    {
        $before = TimeHelper::nowMs();
        $this->complete(self::SIGNED_IN, 'u1', 'hello');
        $answer = $this->publish(self::SIGNED_IN, ['u1']);
        $after = TimeHelper::nowMs();

        self::assertCount(1, $answer->fileIds);
        $fileId = $answer->fileIds[0];
        $row = self::row($fileId);
        self::assertNotNull($row);
        self::assertIsNumeric($row['created_at']);
        $createdAtRow = (int)$row['created_at'];
        self::assertGreaterThanOrEqual($before, $createdAtRow);
        self::assertLessThanOrEqual($after, $createdAtRow);

        $file = Hilos::$db->files[$fileId];
        self::assertNotNull($file);
        self::assertIsInt($file->createdAt);
        self::assertSame($createdAtRow, $file->createdAt);
        self::assertGreaterThanOrEqual($before, $file->createdAt);
        self::assertLessThanOrEqual($after, $file->createdAt);
    }

    /** The frame carries a tmp index; the library resolves it under its own mount path. */
    public function testTheLibraryOnAnotherNodeKeepsWhatTheUploadsAgentAssembled(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'hello from node a');
        $tmp = $this->tmpFile(self::SIGNED_IN, 'u1');
        Hilos::$fs->getDirectory(FsContext::FILES)->ensureDirectory();
        symlink($this->tmpPath, $this->tmpPath . '-node-b');
        symlink($this->filesPath, $this->filesPath . '-node-b');
        $this->libraryFs = new FilePublishTestFsContext($this->tmpPath . '-node-b', $this->filesPath . '-node-b');
        $this->libraryFs->configure();

        $answer = $this->publish(self::SIGNED_IN, ['u1']);

        self::assertNull($answer->error, implode("\n", $this->library->errors));
        self::assertCount(1, $answer->fileIds);
        $row = self::row($answer->fileIds[0]);
        self::assertSame('hello from node a', file_get_contents($this->filesPath . '/' . $row['stored_name']));
        self::assertFileDoesNotExist($tmp);
    }

    public function testATargetThatReadsTheContentRegistersTheTypeItRead(): void
    {
        $png = (string)base64_decode(self::PNG_BASE64, true);
        $this->complete(self::SIGNED_IN, 'u1', $png, target: FilePublishTestHilos::SNIFFING, mimeType: 'application/octet-stream');

        $answer = $this->publish(self::SIGNED_IN, ['u1'], target: FilePublishTestHilos::SNIFFING);

        self::assertNull($answer->error);
        $row = self::row($answer->fileIds[0]);
        self::assertSame('image/png', $row['mime_type']);
        self::assertStringEndsWith('.png', (string)$row['stored_name']);
        self::assertSame(hash('sha256', $png), $row['content_hash']);
    }

    public function testPublicationKeepsCleanJpegBytesAndMeasuresTheirStoredSize(): void
    {
        $original = self::jpegWithGps();
        $this->complete(self::SIGNED_IN, 'u1', $original, mimeType: 'image/jpeg');
        $upload = Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u1');
        self::assertSame(strlen($original), $upload?->declaredSize);

        $answer = $this->publish(self::SIGNED_IN, ['u1']);

        self::assertNull($answer->error);
        $row = self::row($answer->fileIds[0]);
        $stored = (string)file_get_contents($this->filesPath . '/' . $row['stored_name']);
        self::assertStringNotContainsString('GPS-SECRET', $stored);
        self::assertStringNotContainsString('PRIVATE-TAIL', $stored);
        self::assertLessThan(strlen($original), strlen($stored));
        self::assertSame(strlen($stored), (int)$row['size']);
        self::assertSame(hash('sha256', $stored), $row['content_hash']);
    }

    public function testSeveralUploadsArePublishedTogetherInTheOrderTheyAreNamed(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'first');
        $this->complete(self::SIGNED_IN, 'u2', 'second');

        $answer = $this->publish(self::SIGNED_IN, ['u2', 'u1']);

        self::assertNull($answer->error);
        self::assertSame(['u2', 'u1'], $answer->clientUploadIds);
        self::assertCount(2, $answer->fileIds);
        self::assertSame('u2.txt', self::row($answer->fileIds[0])['filename']);
        self::assertSame('u1.txt', self::row($answer->fileIds[1])['filename']);
        self::assertSame([[self::SIGNED_IN, 'u2'], [self::SIGNED_IN, 'u1']], $this->goneFrames);
    }

    public function testAConsumerApprovalQueuedBeforePublicationHandsOverExactlyTheHeldFiles(): void
    {
        $deadlineAt = TimeHelper::nowMs() + 60000;
        foreach (['u1' => 'original first', 'u2' => 'original second'] as $id => $bytes) {
            $this->complete(self::SIGNED_IN, $id, $bytes, FilePublishTestHilos::HELD);
            Hilos::$rt->hilosUploads->find(self::SIGNED_IN, $id)->actions->hold(self::HOLD_TOKEN, $deadlineAt);
        }
        $answer = $this->publish(self::SIGNED_IN, ['u2', 'u1'], FilePublishTestHilos::HELD,
            new UploadHoldSettleSignalData(self::SIGNED_IN, self::HOLD_TOKEN, UploadHoldOutcome::APPROVED), self::HOLD_TOKEN);
        self::assertNull($answer->error);
        self::assertSame(self::HOLD_TOKEN, $answer->uploadHoldId);
        self::assertSame(['u2', 'u1'], $answer->clientUploadIds);
        self::assertCount(2, $answer->fileIds);
        foreach ($answer->fileIds as $i => $fileId) {
            $row = self::row($fileId);
            self::assertSame(hash('sha256', $i === 0 ? 'original second' : 'original first'), $row['content_hash']);
        }
        self::assertNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u1'));
        self::assertNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u2'));
    }

    /** @return iterable<string, array{string}> Owner states that must never reach the files library */
    public static function refusedHoldStates(): iterable
    {
        foreach (['unheld', 'unapproved', 'expired', 'released', 'mixed-token', 'replacement', 'wrong-request'] as $state) {
            yield $state => [$state];
        }
    }

    /** @param string $state Authoritative owner condition immediately before handover */
    #[DataProvider('refusedHoldStates')]
    public function testAnOptedInTargetRefusesEveryUnapprovedOrLostHold(string $state): void
    {
        $deadlineAt = TimeHelper::nowMs() + 60000;
        foreach (['u1', 'u2'] as $id) {
            $this->complete(self::SIGNED_IN, $id, 'original ' . $id, FilePublishTestHilos::HELD);
            if ($state === 'unheld') {
                continue;
            }
            $token = $state === 'mixed-token' && $id === 'u2' ? 'other-attempt' : self::HOLD_TOKEN;
            Hilos::$rt->hilosUploads->find(self::SIGNED_IN, $id)->actions->hold($token, $deadlineAt);
            if ($state !== 'unapproved') {
                Hilos::$rt->hilosUploads->find(self::SIGNED_IN, $id)->actions->approveHold($token);
            }
        }
        if ($state === 'expired') {
            RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(StateHilosUpload::RT_COLLECTION,
                StateHilosUpload::keyFor(self::SIGNED_IN, 'u2'), [StateHilosUpload::uploadHoldDeadlineAt => TimeHelper::nowMs() - 1]), false);
        } elseif ($state === 'released') {
            Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u2')->actions->releaseHold(self::HOLD_TOKEN);
        } elseif ($state === 'replacement') {
            // Internal cleanup can end a hold; recreating that id does not inherit its approval.
            Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u2')->actions->forgetWithFile();
            $this->complete(self::SIGNED_IN, 'u2', 'replacement', FilePublishTestHilos::HELD);
        }
        $this->assertRefusedAndUntouched(
            self::HOLD_REFUSAL, self::SIGNED_IN, ['u1', 'u2'], ['u1', 'u2'], FilePublishTestHilos::HELD,
            $state === 'wrong-request' ? 'older-publication' : self::HOLD_TOKEN,
        );
    }

    public function testAnUploadThatIsNotThereIsRefusedAsGone(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'kept');

        $this->assertRefusedAndUntouched('This file is gone; upload it again', self::SIGNED_IN, ['u1', 'nope'], ['u1']);
    }

    public function testAFailedUploadIsRefusedAsGone(): void
    {
        $this->declare(self::SIGNED_IN, 'u1', size: 2);
        $this->chunk(self::SIGNED_IN, 'u1', 'too long');
        self::assertSame(UploadPhase::FAILED, Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u1')?->phase);

        $this->assertRefusedAndUntouched('This file is gone; upload it again', self::SIGNED_IN, ['u1'], []);
    }

    public function testRefusedInspectionFailsTheUploadAndReleasesItsTemporaryFile(): void
    {
        $this->declare(self::SIGNED_IN, 'u1', size: 4);
        $this->uploads->bindLongOperation(static function (string $what): void {
            self::assertSame('inspect upload metadata', $what);
            throw new AgentException('Cannot send long operation declaration');
        });
        $this->chunk(self::SIGNED_IN, 'u1', 'done');

        self::assertSame(UploadPhase::FAILED, Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u1')?->phase);
        self::assertSame([], glob($this->tmpPath . '/*'));
        $this->assertRefusedAndUntouched('This file is gone; upload it again', self::SIGNED_IN, ['u1'], []);
    }

    public function testAnUploadStillArrivingIsRefused(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'done');
        $this->declare(self::SIGNED_IN, 'u2', size: 4);
        $this->chunk(self::SIGNED_IN, 'u2', 'ha');

        $this->assertRefusedAndUntouched('This file has not finished uploading', self::SIGNED_IN, ['u1', 'u2'], ['u1', 'u2']);
        self::assertSame(UploadPhase::UPLOADING, Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u2')?->phase);
    }

    public function testAnUploadOfAnotherTargetIsRefused(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'plain');

        $this->assertRefusedAndUntouched(
            'This file was uploaded for something else',
            self::SIGNED_IN,
            ['u1'],
            ['u1'],
            target: FilePublishTestHilos::SNIFFING,
        );
    }

    public function testAGuestUploadIsRefused(): void
    {
        $this->complete(self::GUEST, 'u1', 'anonymous');

        $this->assertRefusedAndUntouched('Sign in to keep this file', self::GUEST, ['u1'], ['u1']);
    }

    public function testAGuestDraftBecomesTheFileOfWhoeverSignedInSince(): void
    {
        $this->complete(self::GUEST, 'u1', 'anonymous');
        $this->browser->seat(self::GUEST, self::SIGNED_IN_USER);

        $answer = $this->publish(self::GUEST, ['u1']);

        self::assertNull($answer->error);
        self::assertCount(1, $answer->fileIds);
        self::assertSame(self::SIGNED_IN_USER, (int)self::row($answer->fileIds[0])['owner_user_id']);
        self::assertSame([[self::GUEST, 'u1']], $this->goneFrames);
    }

    public function testADraftAnotherPersonDeclaredIsGoneForWhoeverIsSignedInNow(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'theirs');
        $this->browser->seat(self::SIGNED_IN, FilePublishTestKeys::OTHER_USER);

        $this->assertRefusedAndUntouched('This file is gone; upload it again', self::SIGNED_IN, ['u1'], ['u1']);
        self::assertStringContainsString(
            'Refused to publish upload u1 of ' . self::SIGNED_IN . ': user ' . self::SIGNED_IN_USER
                . ' declared it, user ' . FilePublishTestKeys::OTHER_USER . ' is signed in now',
            $this->uploadsLog(),
        );
    }

    public function testAGuestDraftDuplicatingABoundFileOfWhoeverSignedInRefusesTheWholeRequest(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');
        $this->bind($this->publish(self::SIGNED_IN, ['u1'])->fileIds[0]);
        $this->complete(self::GUEST, 'u1', 'other bytes', FilePublishTestHilos::DEDUP);
        $this->complete(self::GUEST, 'u2', 'same bytes', FilePublishTestHilos::DEDUP);
        $this->browser->seat(self::GUEST, self::SIGNED_IN_USER);

        $this->assertRefusedAndUntouched(
            'This file is already uploaded',
            self::GUEST,
            ['u1', 'u2'],
            ['u1', 'u2'],
            target: FilePublishTestHilos::DEDUP,
        );
    }

    public function testAGuestDraftDuplicatingACompleteUploadOfWhoeverSignedInIsRefused(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');
        $this->complete(self::GUEST, 'u1', 'same bytes', FilePublishTestHilos::DEDUP);
        $this->browser->seat(self::GUEST, self::SIGNED_IN_USER);

        $this->assertRefusedAndUntouched(
            'This file is already uploaded',
            self::GUEST,
            ['u1'],
            ['u1'],
            target: FilePublishTestHilos::DEDUP,
        );
    }

    public function testAGuestDraftWithNothingToDuplicateIsPublishedWhereDuplicatesAreRefused(): void
    {
        $this->complete(self::GUEST, 'u1', 'fresh bytes', FilePublishTestHilos::DEDUP);
        $this->browser->seat(self::GUEST, self::SIGNED_IN_USER);

        $answer = $this->publish(self::GUEST, ['u1'], target: FilePublishTestHilos::DEDUP);

        self::assertNull($answer->error);
        self::assertCount(1, $answer->fileIds);
        self::assertSame(self::SIGNED_IN_USER, (int)self::row($answer->fileIds[0])['owner_user_id']);
    }

    public function testAProjectThatKeepsNoFilesIsRefused(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'nowhere');
        self::bindAppClass(FilePublishUploadsOnlyTestHilos::class);

        $this->assertRefusedAndUntouched('Files are not kept here', self::SIGNED_IN, ['u1'], ['u1']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFailureOnTheSecondFileUndoesTheWholeRequest(bool $refuseDeclaration): void
    {
        $deadline = TimeHelper::nowMs() + 60000;
        foreach (['u1' => 'first', 'u2' => 'second', 'u3' => 'third'] as $id => $bytes) {
            $this->complete(self::SIGNED_IN, $id, $bytes, FilePublishTestHilos::HELD);
            Hilos::$rt->hilosUploads->find(self::SIGNED_IN, $id)->actions->hold(self::HOLD_TOKEN, $deadline);
        }
        if ($refuseDeclaration) {
            $calls = 0;
            $this->library->bindLongOperation(function () use (&$calls): void {
                if (++$calls === 2) {
                    self::assertSame(1, self::rowCount());
                    self::assertCount(1, glob($this->filesPath . '/*'));
                    throw new AgentException('Cannot send long operation declaration');
                }
            });
        } else {
            unlink($this->tmpFile(self::SIGNED_IN, 'u2'));
        }

        $answer = $this->publish(
            self::SIGNED_IN, ['u1', 'u2', 'u3'], FilePublishTestHilos::HELD,
            new UploadHoldSettleSignalData(self::SIGNED_IN, self::HOLD_TOKEN, UploadHoldOutcome::APPROVED), self::HOLD_TOKEN,
        );

        self::assertTrue($this->libraryAsked);
        self::assertSame(self::HOLD_TOKEN, $answer->uploadHoldId);
        self::assertSame('Cannot keep the file', $answer->error);
        self::assertSame([], $answer->fileIds);
        self::assertSame(0, self::rowCount());
        self::assertSame([], glob($this->filesPath . '/*'));
        self::assertSame([], glob($this->tmpPath . '/*'), 'No temporary file is left behind');
        self::assertCount(1, $this->library->errors);
        self::assertStringStartsWith('Cannot publish upload u2 of ' . self::SIGNED_IN . ': ', $this->library->errors[0]);
    }

    public function testWithoutALimitTheStorageTakesAnything(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', str_repeat('x', 1000));
        $this->publish(self::SIGNED_IN, ['u1']);

        $this->declare(self::SIGNED_IN, 'u2', size: 1000);

        self::assertNotNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u2'));
    }

    public function testTheLimitCountsTheRegistryAndEveryUploadHoldingAFile(): void
    {
        Hilos::$setting = new SettingsAccessor(FilePublishLimitedSettingsCatalog::class);
        $this->complete(self::SIGNED_IN, 'u1', str_repeat('a', 8));
        $this->publish(self::SIGNED_IN, ['u1']);
        $this->complete(self::OTHER, 'u1', str_repeat('b', 5));
        $this->declare(self::GUEST, 'u1', size: 2);
        $this->declare(self::GUEST, 'u2', size: 3);
        $this->chunk(self::GUEST, 'u2', 'too long');
        self::assertSame(UploadPhase::FAILED, Hilos::$rt->hilosUploads->find(self::GUEST, 'u2')?->phase, 'A failed upload holds nothing');

        $this->declare(self::SIGNED_IN, 'u2', size: FilePublishLimitedSettingsCatalog::LIMIT - 8 - 5 - 2);

        try {
            $this->declare(self::SIGNED_IN, 'u3', size: 1);
            self::fail('One byte past the limit is refused');
        } catch (ValidationException $refused) {
            self::assertSame('Storage limit would be exceeded', $refused->getMessage());
        }
        self::assertNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u3'));
    }

    /** Image copies consume the same storage budget as originals and pending uploads. */
    public function testTheLimitIncludesImageVariants(): void
    {
        Hilos::$setting = new SettingsAccessor(FilePublishLimitedSettingsCatalog::class);
        $this->complete(self::SIGNED_IN, 'u1', str_repeat('a', 8));
        $answer = $this->publish(self::SIGNED_IN, ['u1']);
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_FILES_LIBRARY);
        Hilos::$db->fileVariants->actions->create($answer->fileIds[0], 'thumb', '1234abcd', 'thumb.webp', 'image/webp', 7);
        self::assertSame(15, Hilos::$db->files->totalSize());

        $this->declare(self::SIGNED_IN, 'u2', size: 5);

        try {
            $this->declare(self::SIGNED_IN, 'u3', size: 1);
            self::fail('The next byte after the original, copy and pending upload must be refused');
        } catch (ValidationException $refused) {
            self::assertSame('Storage limit would be exceeded', $refused->getMessage());
        }
        self::assertNull(Hilos::$rt->hilosUploads->find(self::SIGNED_IN, 'u3'));
    }

    public function testTheSamePersonCannotUploadAFileTheyAlreadyPublished(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');
        $this->bind($this->publish(self::SIGNED_IN, ['u1'])->fileIds[0]);

        $this->declare(self::SIGNED_IN, 'u2', FilePublishTestHilos::DEDUP, size: strlen('same bytes'));
        $this->chunk(self::SIGNED_IN, 'u2', 'same bytes');

        $this->assertFailedAsDuplicate(self::SIGNED_IN, 'u2');
    }

    public function testTheDownloadedCleanOriginalIsAContentDuplicate(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', self::jpegWithGps(), mimeType: 'image/jpeg');
        $answer = $this->publish(self::SIGNED_IN, ['u1']);
        $this->bind($answer->fileIds[0]);
        $row = self::row($answer->fileIds[0]);
        $stored = (string)file_get_contents($this->filesPath . '/' . $row['stored_name']);

        $this->declare(self::SIGNED_IN, 'u2', FilePublishTestHilos::DEDUP, 'image/jpeg', strlen($stored));
        $this->chunk(self::SIGNED_IN, 'u2', $stored);

        $this->assertFailedAsDuplicate(self::SIGNED_IN, 'u2');
    }

    public function testAPublishedFileNothingBoundIsNotADuplicate(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');
        $this->publish(self::SIGNED_IN, ['u1']);

        $this->complete(self::SIGNED_IN, 'u2', 'same bytes', FilePublishTestHilos::DEDUP);
    }

    /**
     * After a dropped socket the browser sends the same file again on its new connection, while
     * the old connection's complete row waits for the sweep: an upload whose connection is gone
     * is no copy the person keeps, and must not refuse the resend (HIL-144).
     */
    public function testAnUploadOfAConnectionThatIsGoneIsNotADuplicate(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes', FilePublishTestHilos::DEDUP);
        Hilos::$rt->connectionsSource()?->remove(self::SIGNED_IN);
        $this->browser->seat(self::GUEST, self::SIGNED_IN_USER);

        $this->complete(self::GUEST, 'u1', 'same bytes', FilePublishTestHilos::DEDUP);

        $this->declare(self::GUEST, 'u2', FilePublishTestHilos::DEDUP, size: strlen('same bytes'));
        $this->chunk(self::GUEST, 'u2', 'same bytes');
        $this->assertFailedAsDuplicate(self::GUEST, 'u2');
    }

    public function testTheSamePersonCannotUploadWhatAnotherOfTheirUploadsHolds(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');

        $this->declare(self::SIGNED_IN, 'u2', FilePublishTestHilos::DEDUP, size: strlen('same bytes'));
        $this->chunk(self::SIGNED_IN, 'u2', 'same bytes');

        $this->assertFailedAsDuplicate(self::SIGNED_IN, 'u2');
    }

    public function testAnotherPersonAndAGuestMayUploadTheSameFile(): void
    {
        $this->complete(self::SIGNED_IN, 'u1', 'same bytes');
        $this->publish(self::SIGNED_IN, ['u1']);
        $this->complete(self::SIGNED_IN, 'u2', 'same bytes');

        $this->complete(self::OTHER, 'u1', 'same bytes', FilePublishTestHilos::DEDUP);
        $this->complete(self::GUEST, 'u1', 'same bytes', FilePublishTestHilos::DEDUP);
    }

    public function testTheDuplicateCheckIsOnlyForAProjectThatKeepsFiles(): void
    {
        self::bindAppClass(FilePublishUploadsOnlyTestHilos::class);

        $this->expectException(FeatureNotDeclaredException::class);
        $this->expectExceptionMessage('HilosFeature::FILES');

        new UploadsAgent()->onStart();
    }

    /**
     * @param string $acceptKey Connection
     * @param string $clientUploadId Upload id
     */
    private function assertFailedAsDuplicate(string $acceptKey, string $clientUploadId): void
    {
        $upload = Hilos::$rt->hilosUploads->find($acceptKey, $clientUploadId);
        self::assertInstanceOf(HilosUpload::class, $upload);
        self::assertSame(UploadPhase::FAILED, $upload->phase);
        self::assertSame(DuplicateContentCheck::CODE, $upload->errorCode);
        self::assertSame('This file is already uploaded', $upload->errorMessage);
    }

    /**
     * Asks for a publication and asserts it is refused before anything moved.
     *
     * @param string $message Sentence the answer is expected to carry
     * @param string $acceptKey Connection the uploads belong to
     * @param list<string> $clientUploadIds Uploads to publish
     * @param list<string> $untouched Uploads expected to still hold their temporary files
     * @param string $target Target to publish for
     * @param ?string $uploadHoldId Hold in the request whose refusal is checked
     * @throws HilosException When an agent fails to handle a frame
     */
    private function assertRefusedAndUntouched(
        string $message,
        string $acceptKey,
        array $clientUploadIds,
        array $untouched,
        string $target = FilePublishTestHilos::OPEN,
        ?string $uploadHoldId = null,
    ): void {
        $tmp = array_map(fn(string $clientUploadId): string => $this->tmpFile($acceptKey, $clientUploadId), $untouched);
        $rows = self::rowCount();

        $answer = $this->publish($acceptKey, $clientUploadIds, target: $target, uploadHoldId: $uploadHoldId);

        self::assertSame($message, $answer->error);
        self::assertSame($uploadHoldId, $answer->uploadHoldId);
        self::assertSame([], $answer->fileIds);
        self::assertSame($clientUploadIds, $answer->clientUploadIds);
        self::assertFalse($this->libraryAsked, 'Nothing reaches the library');
        self::assertSame([], $this->goneFrames, 'No upload is dropped');
        self::assertSame($rows, self::rowCount(), 'No row is registered');
        foreach ($tmp as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * Declares one upload and sends its whole content in one chunk.
     *
     * @param string $acceptKey Connection sending
     * @param string $clientUploadId Upload id
     * @param string $bytes Whole content
     * @param string $target Target name
     * @param string $mimeType Declared type
     * @throws HilosException When the declaration is refused or a chunk cannot be written
     */
    private function complete(
        string $acceptKey,
        string $clientUploadId,
        string $bytes,
        string $target = FilePublishTestHilos::OPEN,
        string $mimeType = 'text/plain',
    ): void {
        $this->declare($acceptKey, $clientUploadId, $target, $mimeType, strlen($bytes));
        $this->chunk($acceptKey, $clientUploadId, $bytes);
        self::assertSame(UploadPhase::COMPLETE, Hilos::$rt->hilosUploads->find($acceptKey, $clientUploadId)?->phase);
    }

    /**
     * @param string $acceptKey Connection declaring
     * @param string $clientUploadId Upload id
     * @param string $target Target name
     * @param string $mimeType Declared type
     * @param int $size Declared size
     * @throws HilosException When the declaration is refused
     */
    private function declare(
        string $acceptKey,
        string $clientUploadId,
        string $target = FilePublishTestHilos::OPEN,
        string $mimeType = 'text/plain',
        int $size = 1,
    ): void {
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        $this->uploads->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_UPLOAD_INIT,
            new UploadInitActionDTO($target, $clientUploadId, $clientUploadId . '.txt', $mimeType, $size),
        );
        $this->drain();
    }

    /**
     * @param string $acceptKey Connection sending
     * @param string $clientUploadId Upload the chunk is signed with
     * @param string $bytes Chunk bytes
     * @throws HilosException When the chunk cannot be written
     */
    private function chunk(string $acceptKey, string $clientUploadId, string $bytes): void
    {
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        $this->uploads->onSignalFrameBinary(
            new WebSocketFrameBinarySignalDTO($acceptKey, chr(strlen($clientUploadId)) . $clientUploadId . $bytes),
            SignalSource::WEBSOCKET,
            '',
        );
        $this->drain();
    }

    /**
     * Hands a publication request to the uploads agent and carries every frame it causes to its
     * destination, until the answer comes back.
     *
     * @param string $acceptKey Connection the uploads belong to
     * @param list<string> $clientUploadIds Uploads to publish
     * @param string $target Target to publish for
     * @param ?UploadHoldSettleSignalData $settlement Optional approval queued before publication
     * @param ?string $uploadHoldId Hold named on the publication request
     * @return FilesPublishedSignalData The answer under the asker's name
     * @throws HilosException When an agent fails to handle a frame
     */
    private function publish(
        string $acceptKey,
        array $clientUploadIds,
        string $target = FilePublishTestHilos::OPEN,
        ?UploadHoldSettleSignalData $settlement = null,
        ?string $uploadHoldId = null,
    ): FilesPublishedSignalData {
        $this->goneFrames = [];
        $this->libraryAsked = false;

        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        $consumer = new FilePublishTestConsumer();
        if ($settlement !== null) {
            $consumer->sendToAgent(HilosSignalConstants::HILOS_UPLOAD_HOLD_SETTLE, $settlement);
        }
        $consumer->sendToAgent(HilosSignalConstants::HILOS_UPLOAD_PUBLISH,
            new UploadPublishSignalData($acceptKey, $target, $clientUploadIds, self::REPLY, $uploadHoldId));

        $answer = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $name = $signal->signalName->getName();
            if ($name === HilosSignalConstants::HILOS_UPLOAD_HOLD_SETTLE || $name === HilosSignalConstants::HILOS_UPLOAD_PUBLISH) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                self::assertEquals([new AgentDestination(HilosAgentType::HILOS_UPLOADS)], Hilos::$sr->getDestinations($signal));
                $parsed = Hilos::$sr->createAgentSignalPayloadDTO($name, AgentSignalData::fromArray($signal->data->toArray()));
                $this->uploads->onSignalAgent($parsed, $consumer->getId(), $name);
            } elseif ($name === HilosSignalConstants::HILOS_UPLOAD_STATE
                && $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof UploadStateSignalData
                && $signal->data->data->phase === null) {
                $this->goneFrames[] = [$signal->data->targetAcceptKey, $signal->data->data->clientUploadId];
            } elseif ($name === HilosSignalConstants::HILOS_FILE_PUBLISH && $signal->data instanceof AgentSignalData) {
                self::assertInstanceOf(FilePublishSignalData::class, $signal->data->data);
                $this->libraryAsked = true;
                ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_FILES_LIBRARY);
                $uploadFs = Hilos::$fs;
                try {
                    if ($this->libraryFs !== null) {
                        Hilos::$fs = $this->libraryFs;
                    }
                    $this->library->onSignalAgent(new AgentSignalData(FilePublishSignalData::fromArray($signal->data->data->toArray())),
                        '', HilosSignalConstants::HILOS_FILE_PUBLISH);
                } finally {
                    Hilos::$fs = $uploadFs;
                    ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
                }
            } elseif ($name === self::REPLY && $signal->data instanceof AgentSignalData) {
                self::assertNull($answer, 'The asker is answered once');
                self::assertInstanceOf(FilesPublishedSignalData::class, $signal->data->data);
                $answer = FilesPublishedSignalData::fromArray($signal->data->data->toArray());
            }
        }

        self::assertNotNull($answer, 'The asker is answered');

        return $answer;
    }

    /**
     * Links a registered file, as the project does once its record points at it.
     *
     * @param int $fileId Row id
     * @throws HilosException When the row cannot be read or written
     */
    private function bind(int $fileId): void
    {
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_FILES_LIBRARY);
        Hilos::$db->files[$fileId]->actions->markBound();
        ExecutionContext::setCurrentAgentId(HilosAgentType::HILOS_UPLOADS);
        self::assertSame(1, (int)self::row($fileId)['bound']);
    }

    /**
     * @return string What the uploads agent wrote to its main log stream
     */
    private function uploadsLog(): string
    {
        $path = AgentLogStream::pathFor($this->logPath, $this->uploads->getId(), false);
        self::assertFileExists($path, 'The uploads agent wrote to its log');

        return (string)file_get_contents($path);
    }

    /**
     * Empties the queue of the frames a declaration or a chunk sent to the browser.
     */
    private function drain(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() instanceof SignalDTO) {
            continue;
        }
    }

    /**
     * @param string $acceptKey Connection
     * @param string $clientUploadId Upload id
     * @return string Path of the upload's temporary file
     */
    private function tmpFile(string $acceptKey, string $clientUploadId): string
    {
        $upload = Hilos::$rt->hilosUploads->find($acceptKey, $clientUploadId);
        self::assertInstanceOf(HilosUpload::class, $upload);
        self::assertNotNull($upload->tmpIndex);

        return $this->tmpPath . '/' . $upload->tmpIndex;
    }

    /** @return string JPEG with a GPS IFD, a scan, and trailing private data */
    private static function jpegWithGps(): string
    {
        $ifd = pack('v', 2) . pack('vvVvv', 0x0112, 3, 1, 6, 0)
            . pack('vvVV', 0x8825, 4, 1, 38) . pack('V', 0);
        $gps = pack('v', 1) . pack('vvVV', 1, 2, 11, 56) . pack('V', 0) . 'GPS-SECRET';
        $exif = "Exif\0\0II" . pack('vV', 42, 8) . $ifd . $gps;

        return "\xff\xd8\xff\xe1" . pack('n', strlen($exif) + 2) . $exif
            . "\xff\xda\x00\x02pixels\xff\xd9PRIVATE-TAIL";
    }

    /**
     * @param int $id Row id
     * @return array<string, mixed> The registry row
     * @throws DatabaseException When the query fails
     */
    private static function row(int $id): array
    {
        $row = Database::sql('SELECT * FROM `hilos_file` WHERE `id` = ?', [$id])->firstRow();
        self::assertNotNull($row, "Row {$id} is in the registry");

        return $row;
    }

    /**
     * @return int Rows in the registry
     * @throws DatabaseException When the query fails
     */
    private static function rowCount(): int
    {
        return (int)(Database::sql('SELECT COUNT(*) AS `count` FROM `hilos_file`')->firstRow()['count'] ?? -1);
    }

    /**
     * Creates or drops the tables the cases read.
     *
     * @param bool $down Whether to run the teardown half of each stub
     * @throws DatabaseException When a stub statement fails
     */
    private static function runStubs(bool $down): void
    {
        // external-boundary: the neutral element of the name being built - the up file carries no suffix
        $suffix = $down ? '_down' : '';
        $tables = $down ? array_reverse(self::TABLES) : self::TABLES;
        foreach ($tables as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /**
     * @param class-string<Hilos> $hilosClass Facade the agents read their features and targets from
     */
    private static function bindAppClass(string $hilosClass): void
    {
        // Reflection sets the facade the process spine would have captured; a case has no spine.
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $hilosClass);
    }
}

/**
 * Facade of a project that keeps files and receives uploads, with two targets.
 */
class FilePublishTestHilos extends Hilos
{
    public const string OPEN = 'open';

    public const string SNIFFING = 'sniffing';

    public const string DEDUP = 'dedup';

    public const string HELD = 'held';

    protected const array FEATURES = [HilosFeature::FILES, HilosFeature::UPLOADS];

    public const array AGENTS = [
        HilosAgentType::HILOS_UPLOADS => [AgentRegistryKey::WORKER => UploadsAgent::class, AgentRegistryKey::DAEMON => UploadsAgentDaemon::class],
    ];

    public const array UPLOAD_TARGETS = [
        self::OPEN => FilePublishTestOpenTarget::class,
        self::SNIFFING => FilePublishTestSniffingTarget::class,
        self::DEDUP => FilePublishTestDedupTarget::class,
        self::HELD => FilePublishTestHeldTarget::class,
    ];

    /**
     * @return HilosDbContext Never configured, never queried
     */
    protected static function createDb(): HilosDbContext
    {
        return new FilePublishTestDbContext();
    }
}

/**
 * The same project, but one that receives uploads and keeps no files.
 */
final class FilePublishUploadsOnlyTestHilos extends FilePublishTestHilos
{
    protected const array FEATURES = [HilosFeature::UPLOADS];
}

/** Routes both consumer signals through the fixture's uploads declaration. */
final class FilePublishTestSignalRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology */
    protected function hilosClass(): string
    {
        return FilePublishTestHilos::class;
    }
}

/** A consumer sending approval and publication on its ordinary FIFO agent channel. */
final class FilePublishTestConsumer extends AbstractAgent
{
    public const string AGENT_TYPE = 'publication_consumer';

    /** This sender owns no resources to release. */
    public function onStop(): void
    {
    }
}

/** Generic opt-in target; existing targets keep the base's false default. */
final class FilePublishTestHeldTarget extends AbstractUploadTarget
{
    /** @return int A kilobyte */
    public function maxBytes(): int
    {
        return 1024;
    }

    /** @return PageAccessLevel AUTHENTICATED: signed-in people only */
    public function accessLevel(): PageAccessLevel
    {
        return PageAccessLevel::AUTHENTICATED;
    }

    /** @return FileVisibility Only the owner reads the published file */
    public function visibility(): FileVisibility
    {
        return FileVisibility::OWNER;
    }

    /** @return bool Require both the owner hold and final consumer approval */
    public function requiresUploadHoldForPublication(): bool
    {
        return true;
    }
}

/**
 * Target anyone may upload any type to, up to a kilobyte.
 */
final class FilePublishTestOpenTarget extends AbstractUploadTarget
{
    /**
     * @return int A kilobyte
     */
    public function maxBytes(): int
    {
        return 1024;
    }

    /**
     * @return PageAccessLevel PUBLIC: guests upload too
     */
    public function accessLevel(): PageAccessLevel
    {
        return PageAccessLevel::PUBLIC;
    }

    /** @return FileVisibility Only its owner may read a published file */
    public function visibility(): FileVisibility
    {
        return FileVisibility::OWNER;
    }
}

/**
 * Target that reads the type of the content and accepts any.
 */
final class FilePublishTestSniffingTarget extends AbstractUploadTarget
{
    /**
     * @return int A kilobyte
     */
    public function maxBytes(): int
    {
        return 1024;
    }

    /**
     * @return PageAccessLevel PUBLIC: guests upload too
     */
    public function accessLevel(): PageAccessLevel
    {
        return PageAccessLevel::PUBLIC;
    }

    /** @return FileVisibility A signed-in person may read a published file */
    public function visibility(): FileVisibility
    {
        return FileVisibility::AUTHENTICATED;
    }

    /**
     * @return bool True: the type is read from the content
     */
    public function sniffsContent(): bool
    {
        return true;
    }
}

/**
 * Target anyone may upload any type to, which refuses a person's second copy of a file.
 */
final class FilePublishTestDedupTarget extends AbstractUploadTarget
{
    /**
     * @return int A kilobyte
     */
    public function maxBytes(): int
    {
        return 1024;
    }

    /**
     * @return PageAccessLevel PUBLIC: guests upload too
     */
    public function accessLevel(): PageAccessLevel
    {
        return PageAccessLevel::PUBLIC;
    }

    /** @return FileVisibility A signed-in person may read a published file */
    public function visibility(): FileVisibility
    {
        return FileVisibility::AUTHENTICATED;
    }

    /**
     * @return list<UploadCheckInterface> The ready duplicate check
     * @throws FeatureNotDeclaredException When the project keeps no files
     */
    public function extraChecks(): array
    {
        return [new DuplicateContentCheck()];
    }
}

/**
 * The files settings with a storage limit of a few bytes.
 */
final class FilePublishLimitedSettingsCatalog implements CatalogProviderInterface
{
    /** Bytes the storage of the case may hold. */
    public const int LIMIT = 20;

    /**
     * @return array<string, array<string, mixed>> The files settings, the limit set
     */
    public static function getCatalog(): array
    {
        return array_replace(FilesSettingsCatalog::getCatalog(), [
            FilesSettingsCatalog::MAX_TOTAL_BYTES_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => self::LIMIT,
            ],
        ]);
    }
}

/**
 * Files library whose framework behavior is under test; it keeps the errors it logs.
 */
final class FilePublishTestLibrary extends AbstractFilesLibraryAgent
{
    /** @var list<string> Error lines */
    public array $errors = [];

    /**
     * @param string $message Message the library logged
     */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

/**
 * Browser context that knows two signed-in connections, and whoever a case seated since.
 */
final class FilePublishTestBrowserContext extends BrowserContext
{
    /** @var array<string, ?int> Person a case seated on a connection, by accept key; null seats a guest */
    private array $seated = [];

    /**
     * Seats another person - or a guest - on a connection, as a sign-in or a sign-out would.
     *
     * @param string $acceptKey Connection accept key
     * @param ?int $userId Person signed in from now on, or null for a guest
     */
    public function seat(string $acceptKey, ?int $userId): void
    {
        $this->seated[$acceptKey] = $userId;
    }

    /**
     * @param string $acceptKey Connection accept key
     * @return ConnectionIdentity Whoever a case seated there; else a signed-in person on each of two connections, a guest on any other
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        if (array_key_exists($acceptKey, $this->seated)) {
            return ConnectionIdentity::resolved($this->seated[$acceptKey]);
        }

        return ConnectionIdentity::resolved(match ($acceptKey) {
            FilePublishTestKeys::SIGNED_IN => FilePublishTestKeys::SIGNED_IN_USER,
            FilePublishTestKeys::OTHER => FilePublishTestKeys::OTHER_USER,
            default => null,
        });
    }
}

/**
 * The signed-in connections of the case, readable by its browser fixture.
 */
final class FilePublishTestKeys
{
    public const string SIGNED_IN = 'ak-publish-signed-in';

    public const int SIGNED_IN_USER = 42;

    public const string OTHER = 'ak-publish-other';

    public const int OTHER_USER = 43;
}

/**
 * DB context of the case: the framework collections and nothing of a project's.
 */
final class FilePublishTestDbContext extends HilosDbContext
{
}

/**
 * FS context with the tmp and files directories of the case.
 */
final class FilePublishTestFsContext extends FsContext
{
    /**
     * @param string $tmpPath Tmp directory of the case
     * @param string $filesPath Files directory of the case
     */
    public function __construct(
        private readonly string $tmpPath,
        private readonly string $filesPath,
    ) {
    }

    /**
     * Configures both directories.
     */
    public function configure(): void
    {
        $this->setTmpPath($this->tmpPath, DirectoryScope::CLUSTER);
        $this->registerDirectory(FsContext::FILES, $this->filesPath, DirectoryScope::CLUSTER);
    }
}

/**
 * Runtime context holding the feature's uploads and a connections collection.
 */
final class FilePublishTestRtContext extends RtContext
{
    /**
     * Mounts the connections the uploads are held for.
     */
    public function configure(): void
    {
        $this->_stateCollections['connections'] = FilePublishTestConnections::init();
    }
}

/**
 * Connections on the framework base.
 *
 * @extends HilosConnections<FilePublishTestConnection>
 */
final class FilePublishTestConnections extends HilosConnections
{
    public const string STATE_CLASS = FilePublishTestConnection::class;
}

/**
 * Connection row with nothing of its own.
 */
final class FilePublishTestConnection extends HilosConnection
{
    /**
     * Nothing of its own to initialize.
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row (nothing of its own to read)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update (nothing of its own to apply)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}
