<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvSource;
use Hilos\Environment\EnvResolution;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\Exception\EnvMutationNotSupportedException;
use Hilos\Environment\Exception\EnvNotInCatalogException;
use Hilos\Environment\Exception\EnvTypeMismatchException;
use Hilos\Environment\Exception\MissingEnvironmentVariableException;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for catalog-backed environment access.
 */
final class EnvAccessorTest extends TestCase
{
    private const string STRING_KEY = 'HILOS_TEST_ENV_STRING';
    private const string INTEGER_KEY = 'HILOS_TEST_ENV_INTEGER';
    private const string FLOAT_KEY = 'HILOS_TEST_ENV_FLOAT';
    private const string BOOLEAN_KEY = 'HILOS_TEST_ENV_BOOLEAN';
    private const string REQUIRED_KEY = 'HILOS_TEST_ENV_REQUIRED';
    private const string SECOND_REQUIRED_KEY = 'HILOS_TEST_ENV_REQUIRED_SECOND';
    private const string EMPTY_ALLOWED_KEY = 'HILOS_TEST_ENV_EMPTY_ALLOWED';

    /** @var ?string Directory holding the .env and .env.example written by a test */
    private ?string $envRoot = null;

    protected function tearDown(): void
    {
        foreach ([
            self::STRING_KEY,
            self::INTEGER_KEY,
            self::FLOAT_KEY,
            self::BOOLEAN_KEY,
            self::REQUIRED_KEY,
            self::SECOND_REQUIRED_KEY,
            self::EMPTY_ALLOWED_KEY,
        ] as $key) {
            putenv($key);
        }

        if ($this->envRoot !== null) {
            foreach (array_diff(scandir($this->envRoot) ?: [], ['.', '..']) as $name) {
                unlink($this->envRoot . '/' . $name);
            }
            rmdir($this->envRoot);
            $this->envRoot = null;
        }

        parent::tearDown();
    }

    public function testArrayAccessReturnsStringDefault(): void
    {
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);

        $this->assertSame('fallback', $env[self::STRING_KEY]->string());
        $this->assertTrue(isset($env[self::STRING_KEY]));
    }

    /** @return iterable<string, array{EnvConstants, int}> Public Status interval defaults */
    public static function statusIntervals(): iterable
    {
        yield 'poll' => [EnvConstants::STATUS_POLL_INTERVAL_SECONDS, 30];
        yield 'stale' => [EnvConstants::STATUS_STALE_AFTER_SECONDS, 120];
    }

    /**
     * @param EnvConstants $key Interval key read through the facade's normal typed reader
     * @param int $default Expected catalog default in seconds
     */
    #[DataProvider('statusIntervals')]
    public function testStatusIntervalDefaultsAndPositiveOverrides(EnvConstants $key, int $default): void
    {
        $previousEnv = Hilos::$env;
        $previousValue = getenv($key->name);
        Hilos::$env = new EnvAccessor();
        try {
            putenv($key->name);
            self::assertSame($default, Hilos::$env[$key]->int());
            putenv($key->name . '=');
            self::assertSame($default, Hilos::$env[$key]->int());
            foreach ([1, 47] as $seconds) {
                putenv($key->name . '=' . $seconds);
                self::assertSame($seconds, Hilos::$env[$key]->int());
            }
        } finally {
            putenv($previousValue === false ? $key->name : $key->name . '=' . $previousValue);
            Hilos::$env = $previousEnv;
        }
    }

    /** @return iterable<string, array{EnvConstants, string}> Nonpositive and noninteger interval overrides */
    public static function invalidStatusIntervals(): iterable
    {
        foreach ([EnvConstants::STATUS_POLL_INTERVAL_SECONDS, EnvConstants::STATUS_STALE_AFTER_SECONDS] as $key) {
            foreach (['0', '-1', '-120', '0.5', '30.0', '1e2', 'not-an-integer', 'true'] as $value) {
                yield $key->name . ':' . $value => [$key, $value];
            }
        }
    }

    /**
     * @param EnvConstants $key Interval key whose catalog requires a positive integer
     * @param string $value Invalid process override
     */
    #[DataProvider('invalidStatusIntervals')]
    public function testStatusIntervalsRejectInvalidValues(EnvConstants $key, string $value): void
    {
        $previousValue = getenv($key->name);
        putenv($key->name . '=' . $value);
        try {
            $this->expectException(EnvInvalidValueException::class);
            $this->expectExceptionMessage($key->name);
            (new EnvAccessor())[$key]->int();
        } finally {
            putenv($previousValue === false ? $key->name : $key->name . '=' . $previousValue);
        }
    }

    public function testIntegerMinimumRejectsAnInvalidCatalogDefault(): void
    {
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 0) + [
                EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1,
            ],
        ]);

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(self::INTEGER_KEY);
        $env[self::INTEGER_KEY]->int();
    }

    public function testIntegerMinimumAllowsItsBoundaryAndLeavesUnboundedIntegersAlone(): void
    {
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, -4) + [
                EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => -4,
            ],
            self::SECOND_REQUIRED_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, -10),
        ]);

        self::assertSame(-4, $env[self::INTEGER_KEY]->int());
        self::assertSame(-10, $env[self::SECOND_REQUIRED_KEY]->int());
    }

    public function testEmptyIsMissingUsesCatalogDefault(): void
    {
        putenv(self::STRING_KEY . '=');
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);

        $this->assertSame('fallback', $env[self::STRING_KEY]->string());
        $this->assertSame(EnvSource::CATALOG_DEFAULT, $env->resolutionFor(self::STRING_KEY)->source);
    }

    public function testResolutionNamesProcessFileExampleDefaultAndMissing(): void
    {
        putenv(self::FLOAT_KEY . '=from-process');
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=from-file',
            '.env.example' => self::INTEGER_KEY . '=from-example',
        ]);
        $env = $this->env([
            self::FLOAT_KEY => $this->entry(EnvCatalogConstants::TYPE_FLOAT, 1.5),
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'default'),
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 2),
            self::BOOLEAN_KEY => $this->entry(EnvCatalogConstants::TYPE_BOOLEAN, true),
            self::REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
        ]);
        $env->init($root);

        $this->assertSame(EnvSource::PROCESS, $env->resolutionFor(self::FLOAT_KEY)->source);
        $this->assertSame(EnvSource::ENV_FILE, $env->resolutionFor(self::STRING_KEY)->source);
        $this->assertSame(EnvSource::EXAMPLE, $env->resolutionFor(self::INTEGER_KEY)->source);
        $this->assertSame(EnvSource::CATALOG_DEFAULT, $env->resolutionFor(self::BOOLEAN_KEY)->source);
        $this->assertSame(EnvSource::MISSING, $env->resolutionFor(self::REQUIRED_KEY)->source);
        $this->assertNull($env->resolutionFor(self::REQUIRED_KEY)->value);
        $this->assertSame(array_keys(EnvAccessorTestCatalog::$catalog), $env->catalogKeys());
        $this->assertTrue($env->requiredFor(self::REQUIRED_KEY));
        $this->assertFalse($env->declaredByFramework(self::REQUIRED_KEY));
        $this->assertTrue((new EnvAccessor())->declaredByFramework(EnvConstants::DB_HOST));
    }

    public function testFreshDiskReadNeverMutatesTheProcessCache(): void
    {
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=first',
            '.env.example' => self::STRING_KEY . '=example',
        ]);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'default'),
        ]);
        $env->init($root);
        $this->assertSame([$root], $env->watchedFileDirectories());

        file_put_contents($root . '/.env', self::STRING_KEY . "=second\n");
        $files = $env->readFilesFromDisk();
        $this->assertSame('first', $env->resolutionFor(self::STRING_KEY)->value);
        $this->assertSame('second', $env->resolutionOnDisk(self::STRING_KEY, $files)->value);

        unlink($root . '/.env');
        $files = $env->readFilesFromDisk();
        $this->assertSame(EnvSource::EXAMPLE, $env->resolutionOnDisk(self::STRING_KEY, $files)->source);
        $this->assertSame('first', $env->resolutionFor(self::STRING_KEY)->value);
    }

    public function testInitAndReloadCaptureTheExampleBeforeTheFirstRead(): void
    {
        $root = $this->envRootWith([]);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);
        $env->init($root);

        file_put_contents($root . '/.env.example', self::STRING_KEY . "=first\n");
        $this->assertSame('fallback', $env[self::STRING_KEY]->string());

        $env->reload();
        file_put_contents($root . '/.env.example', self::STRING_KEY . "=second\n");
        $this->assertSame('first', $env[self::STRING_KEY]->string());
        $this->assertSame('second', $env->resolutionOnDisk(self::STRING_KEY, $env->readFilesFromDisk())->value);
        $this->assertSame('first', $env[self::STRING_KEY]->string());

        $env->clearCache();
        $this->assertSame('second', $env[self::STRING_KEY]->string());
    }

    public function testReloadAcceptsMissingFilesAnEmptyFileAndAReadableSymlink(): void
    {
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=active',
            '.env.example' => self::STRING_KEY . '=example',
        ]);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);
        $env->init($root);

        unlink($root . '/.env');
        unlink($root . '/.env.example');
        $env->reload();
        self::assertSame('fallback', $env[self::STRING_KEY]->string());

        file_put_contents($root . '/.env', '');
        file_put_contents($root . '/example.env', self::STRING_KEY . '=linked');
        symlink('example.env', $root . '/.env.example');
        $env->reload();
        self::assertSame('linked', $env[self::STRING_KEY]->string());
        self::assertSame(EnvSource::EXAMPLE, $env->resolutionFor(self::STRING_KEY)->source);
    }

    /** @return iterable<string, array{string}> Misconfigured example link targets */
    public static function unresolvedExampleLinkTargets(): iterable
    {
        yield 'self-referencing target' => ['.env.example'];
        yield 'missing target' => ['missing.env'];
    }

    #[DataProvider('unresolvedExampleLinkTargets')]
    public function testReloadRefusesUnresolvedExampleLinkAndKeepsBothCaches(string $target): void
    {
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=active',
            '.env.example' => self::INTEGER_KEY . '=42',
        ]);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 0),
        ]);
        $env->init($root);

        file_put_contents($root . '/.env', self::STRING_KEY . "=edited\n");
        $example = $root . '/.env.example';
        unlink($example);
        symlink($target, $example);

        try {
            $env->reload();
            self::fail('An example link with an unresolved target must refuse reload');
        } catch (EnvException $error) {
            self::assertStringContainsString($example, $error->getMessage());
        }
        self::assertSame('active', $env[self::STRING_KEY]->string());
        self::assertSame(42, $env[self::INTEGER_KEY]->int());
    }

    public function testReloadRefusesLookupUnderAFileAndAcceptsMissingAncestor(): void
    {
        $root = $this->envRootWith(['.env.example' => self::STRING_KEY . '=example']);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);
        $env->init($root);
        $directory = $root . '/active';
        $path = $directory . '/.env';
        mkdir($directory);
        try {
            file_put_contents($path, self::STRING_KEY . "=active\n");
            $env->load($path);
        } finally {
            unlink($path);
            rmdir($directory);
        }

        file_put_contents($directory, 'Replaced directory');
        $previousHandler = get_error_handler();
        try {
            $env->reload();
            self::fail('Looking up an env file under a regular file must refuse reload');
        } catch (EnvException $error) {
            self::assertStringContainsString($path, $error->getMessage());
            self::assertStringContainsString('linkinfo(): ' . posix_strerror(SOCKET_ENOTDIR), $error->getMessage());
        }
        self::assertSame($previousHandler, get_error_handler());
        self::assertSame('active', $env[self::STRING_KEY]->string());

        unlink($directory);
        $env->reload();
        self::assertSame('example', $env[self::STRING_KEY]->string());
        self::assertSame(EnvSource::EXAMPLE, $env->resolutionFor(self::STRING_KEY)->source);
    }

    public function testReloadAcceptsMissingExampleInSearchableDirectoryWithoutReadPermission(): void
    {
        $root = $this->envRootWith(['.env' => self::STRING_KEY . '=original']);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);
        $env->init($root);

        $path = $root . '/.env';
        file_put_contents($path, self::STRING_KEY . "=updated\n");
        self::assertTrue(chmod($path, 0644));
        $originalUid = posix_geteuid();
        $unprivilegedUid = $originalUid;
        if ($originalUid === 0) {
            $nobody = posix_getpwnam('nobody');
            self::assertIsArray($nobody);
            $unprivilegedUid = $nobody['uid'];
            self::assertNotSame(0, $unprivilegedUid);
        }

        try {
            self::assertTrue(chmod($root, 0111));
            self::assertTrue(posix_seteuid($unprivilegedUid));
            $env->reload();
        } finally {
            $restored = posix_seteuid($originalUid);
            if ($restored) {
                self::assertTrue(chmod($root, 0700));
            }
            self::assertTrue($restored);
        }

        self::assertSame('updated', $env[self::STRING_KEY]->string());
    }

    public function testPreparedHeadTimeoutKeepsItsSourceUntilTheActiveFileIsReloaded(): void
    {
        $key = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
        $root = $this->envRootWith([
            '.env' => $key->name . '=3000',
            '.env.example' => $key->name . '=4000',
            'active.env' => $key->name . '=2000',
        ]);
        $original = getenv($key->name);
        putenv($key->name);

        try {
            $env = new EnvAccessor();
            $env->init($root);
            $env->load($root . '/active.env');
            $env->prepareHttpRequestHeadTimeout();
            self::assertSame(2_000, $env[$key]->int());
            self::assertSame('2000', $env->resolutionFor($key)->value);
            self::assertSame(EnvSource::ENV_FILE, $env->resolutionFor($key)->source);

            unlink($root . '/active.env');
            $env->clearCache();
            self::assertSame(2_000, $env[$key]->int());
            self::assertSame('4000', $env->resolutionOnDisk($key, $env->readFilesFromDisk())->value);

            $env->reload();
            self::assertSame(4_000, $env[$key]->int());
            self::assertSame(EnvSource::EXAMPLE, $env->resolutionFor($key)->source);
        } finally {
            putenv($original === false ? $key->name : $key->name . '=' . $original);
        }
    }

    public function testInvalidCatalogDefaultCannotBeReportedAsAPresentValue(): void
    {
        foreach ([null, []] as $default) {
            $env = $this->env([
                self::STRING_KEY => [
                    EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                    EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $default,
                ],
            ]);
            try {
                $env->resolutionFor(self::STRING_KEY);
                $this->fail('A null or nonscalar default was reported as a value');
            } catch (EnvInvalidValueException $e) {
                $this->assertStringContainsString(self::STRING_KEY, $e->getMessage());
            }
        }

        $this->expectException(EnvInvalidValueException::class);
        new EnvResolution(EnvSource::MISSING, 'present');
    }

    public function testEmptyCanBeARealValue(): void
    {
        putenv(self::EMPTY_ALLOWED_KEY . '=');
        $env = $this->env([
            self::EMPTY_ALLOWED_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);

        $this->assertSame('', $env[self::EMPTY_ALLOWED_KEY]->string());
    }

    public function testRequiredMissingValueThrows(): void
    {
        $env = $this->env([
            self::REQUIRED_KEY => [
                EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING,
                EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => true,
                EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => true,
            ],
        ]);

        $this->expectException(MissingEnvironmentVariableException::class);

        $env[self::REQUIRED_KEY]->string();
    }

    public function testTypedReadersValidateCatalogType(): void
    {
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7),
        ]);

        $this->expectException(EnvTypeMismatchException::class);

        $env[self::INTEGER_KEY]->string();
    }

    public function testIssetAnswersForTheKeysOwnCatalogType(): void
    {
        // The door used to ask whether the key resolves as a STRING, so it said no about every
        // key the catalog types as something else. It asks for the key's own type now.
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7),
        ]);

        $this->assertTrue(isset($env[self::INTEGER_KEY]));
    }

    public function testTheReaderAnswersFromTheAccessorItCameFrom(): void
    {
        // The one departure from the settings model, pinned because it is the kind of thing a
        // later simplification would undo silently: SettingValue reaches the global accessor,
        // EnvValue carries the one it was taken from. The global here is a plain accessor on the
        // framework catalog, which does not declare this key at all - a reader that went there
        // would refuse instead of answering.
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $reader = $env[self::STRING_KEY];
        $previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();

        try {
            $this->assertSame('fallback', $reader->string());
        } finally {
            Hilos::$env = $previousEnv;
        }
    }

    public function testIntegerReaderParsesStrictInteger(): void
    {
        putenv(self::INTEGER_KEY . '=42');
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7, emptyIsMissing: true),
        ]);

        $this->assertSame(42, $env[self::INTEGER_KEY]->int());
    }

    public function testIntegerReaderRejectsInvalidValue(): void
    {
        putenv(self::INTEGER_KEY . '=abc');
        $env = $this->env([
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7, emptyIsMissing: true),
        ]);

        $this->expectException(EnvInvalidValueException::class);

        $env[self::INTEGER_KEY]->int();
    }

    public function testFloatReaderParsesNumericString(): void
    {
        putenv(self::FLOAT_KEY . '=3.5');
        $env = $this->env([
            self::FLOAT_KEY => $this->entry(EnvCatalogConstants::TYPE_FLOAT, 1.0, emptyIsMissing: true),
        ]);

        $this->assertSame(3.5, $env[self::FLOAT_KEY]->float());
    }

    public function testBooleanReaderParsesKnownValues(): void
    {
        putenv(self::BOOLEAN_KEY . '=yes');
        $env = $this->env([
            self::BOOLEAN_KEY => $this->entry(EnvCatalogConstants::TYPE_BOOLEAN, false, emptyIsMissing: true),
        ]);

        $this->assertTrue($env[self::BOOLEAN_KEY]->bool());
    }

    public function testUnknownKeyThrows(): void
    {
        $this->expectException(EnvNotInCatalogException::class);

        $this->env([])[self::STRING_KEY];
    }

    public function testProcessEnvironmentOutranksEnvFile(): void
    {
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=from-file',
            '.env.example' => self::STRING_KEY . '=from-example',
        ]);
        putenv(self::STRING_KEY . '=from-process');
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $env->init($root);

        $this->assertSame('from-process', $env[self::STRING_KEY]->string());
    }

    public function testEnvFileOutranksExample(): void
    {
        $root = $this->envRootWith([
            '.env' => self::STRING_KEY . '=from-file',
            '.env.example' => self::STRING_KEY . '=from-example',
        ]);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $env->init($root);

        $this->assertSame('from-file', $env[self::STRING_KEY]->string());
    }

    public function testInitDoesNotCreateEnvFile(): void
    {
        $root = $this->envRootWith(['.env.example' => self::STRING_KEY . '=from-example']);
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $env->init($root);

        $this->assertFileDoesNotExist($root . '/.env');
        $this->assertSame('from-example', $env[self::STRING_KEY]->string());
    }

    public function testEmptyProcessValueAnswersInsteadOfLettingTheEnvFileSpeak(): void
    {
        $root = $this->envRootWith(['.env' => self::STRING_KEY . '=from-file']);
        putenv(self::STRING_KEY . '=');
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $env->init($root);

        $this->assertSame('fallback', $env[self::STRING_KEY]->string());
    }

    public function testExplicitlyLoadedFileStaysBelowProcessEnvironment(): void
    {
        $root = $this->envRootWith(['tests.env' => self::STRING_KEY . '=from-loaded']);
        putenv(self::STRING_KEY . '=from-process');
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
        ]);
        $env->load($root . '/tests.env');

        $this->assertSame('from-process', $env[self::STRING_KEY]->string());
    }

    public function testMutationIsRejected(): void
    {
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);

        $this->expectException(EnvMutationNotSupportedException::class);

        $env[self::STRING_KEY] = 'changed';
    }

    public function testMissingRequiredNamesEveryAbsentNameInCatalogOrder(): void
    {
        // The whole point of the check: an operator gets the list in one pass instead of the
        // first name in the way, and in the order the catalog (and .env.example) declares.
        $env = $this->env([
            self::SECOND_REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
            self::REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
        ]);

        $this->assertSame([self::SECOND_REQUIRED_KEY, self::REQUIRED_KEY], $env->missingRequired());
    }

    public function testMissingRequiredAcceptsWhateverTheRuntimeWouldRead(): void
    {
        // The check has no rule of its own: a value only .env.example names is a value the
        // daemon will read, so the name is not missing.
        $root = $this->envRootWith(['.env.example' => self::REQUIRED_KEY . '=from-example']);
        $env = $this->env([
            self::REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
            self::SECOND_REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
        ]);
        $env->init($root);

        $this->assertSame([self::SECOND_REQUIRED_KEY], $env->missingRequired());
    }

    public function testLoadOfAPathThatIsNotAFileLeavesTheEnvEmpty(): void
    {
        // file_exists() lets a directory through to the parser, whose read then fails: the
        // failure is an empty env, not the end of the process that asked for it.
        $root = $this->envRootWith([]);
        $env = $this->env([
            self::REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
        ]);
        $env->load($root);

        $this->assertSame([self::REQUIRED_KEY], $env->missingRequired());
    }

    public function testMissingRequiredCountsAnEmptyProcessValueAsAbsent(): void
    {
        // A stack that exports the name with nothing in it has answered nothing, and the
        // daemon would refuse on the first read anyway; emptyIsMissing is what says so.
        putenv(self::REQUIRED_KEY . '=');
        $env = $this->env([
            self::REQUIRED_KEY => $this->required(EnvCatalogConstants::TYPE_STRING),
        ]);

        $this->assertSame([self::REQUIRED_KEY], $env->missingRequired());
    }

    public function testMissingRequiredIgnoresOptionalNames(): void
    {
        // An optional name with no value falls back to its catalog default, which is an
        // answer. Listing it would turn the refusal into noise nobody can act on.
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback', emptyIsMissing: true),
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7),
            self::EMPTY_ALLOWED_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback'),
        ]);

        $this->assertSame([], $env->missingRequired());
    }

    public function testMetadataReadersReturnDeclarationsAndCloseUnknownKeys(): void
    {
        $env = $this->env([
            self::STRING_KEY => $this->entry(EnvCatalogConstants::TYPE_STRING, 'fallback') + [
                EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
                EnvCatalogConstants::CATALOG_ENTRY_PER_NODE => true,
            ],
            self::INTEGER_KEY => $this->entry(EnvCatalogConstants::TYPE_INTEGER, 7) + [
                EnvCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
            ],
        ]);

        $this->assertTrue($env->sensitiveFor(self::STRING_KEY));
        $this->assertTrue($env->perNodeFor(self::STRING_KEY));
        $this->assertFalse($env->visibleInAdminViewMode(self::STRING_KEY));
        $this->assertFalse($env->sensitiveFor(self::INTEGER_KEY));
        $this->assertFalse($env->perNodeFor(self::INTEGER_KEY));
        $this->assertTrue($env->visibleInAdminViewMode(self::INTEGER_KEY));
        $this->assertTrue($env->sensitiveFor('UNKNOWN_KEY'));
        $this->assertFalse($env->perNodeFor('UNKNOWN_KEY'));
        $this->assertFalse($env->visibleInAdminViewMode('UNKNOWN_KEY'));
    }

    public function testMetadataReadDoesNotResolveAnEnvironmentValue(): void
    {
        putenv(self::INTEGER_KEY . '=not-an-integer');
        $env = $this->env([
            self::INTEGER_KEY => $this->required(EnvCatalogConstants::TYPE_INTEGER) + [
                EnvCatalogConstants::CATALOG_ENTRY_PER_NODE => true,
            ],
        ]);

        $this->assertTrue($env->perNodeFor(self::INTEGER_KEY));
        $this->assertFalse($env->visibleInAdminViewMode(self::INTEGER_KEY));
    }

    public function testWholeCatalogIsValidatedBeforeAnyMetadataIsReturned(): void
    {
        $base = $this->entry(EnvCatalogConstants::TYPE_STRING, 'value');
        $invalid = [
            [$base + ['unexpected_field' => true], 'unexpected_field'],
            [array_replace($base, [EnvCatalogConstants::CATALOG_ENTRY_TYPE => 'unknown']), 'type'],
            [array_replace($base, [EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => 'yes']), 'empty_is_missing'],
            [array_replace($base, [EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => 1]), 'throw_if_missing'],
            [$base + [EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => 'yes'], 'sensitive'],
            [$base + [EnvCatalogConstants::CATALOG_ENTRY_PER_NODE => 1], 'per_node'],
            [$base + [EnvCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => null], 'admin_view_visible'],
            [$base + [EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => 1], 'min_value'],
            [$this->entry(EnvCatalogConstants::TYPE_INTEGER, 1) + [
                EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => '1',
            ], 'min_value'],
            [$this->entry(EnvCatalogConstants::TYPE_INTEGER, 1) + [
                EnvCatalogConstants::CATALOG_ENTRY_MIN_VALUE => null,
            ], 'min_value'],
            [$base + [
                EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE => true,
                EnvCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
            ], 'admin_view_visible'],
        ];

        foreach ($invalid as [$entry, $field]) {
            $env = $this->env([
                self::STRING_KEY => $base,
                self::INTEGER_KEY => $entry,
            ]);
            try {
                $env->sensitiveFor(self::STRING_KEY);
                $this->fail("Catalog field '{$field}' was accepted");
            } catch (EnvInvalidValueException $exception) {
                $this->assertStringContainsString(self::INTEGER_KEY, $exception->getMessage());
                $this->assertStringContainsString($field, $exception->getMessage());
            }
        }
    }

    /**
     * Writes env files into a throwaway directory removed by {@see tearDown()}.
     *
     * @param array<string, string> $files File name inside the directory => its contents
     * @return string Path of the directory
     */
    private function envRootWith(array $files): string
    {
        $this->envRoot = sys_get_temp_dir() . '/hilos-env-' . uniqid();
        mkdir($this->envRoot);
        foreach ($files as $name => $contents) {
            file_put_contents($this->envRoot . '/' . $name, $contents . "\n");
        }

        return $this->envRoot;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog Env catalog
     */
    private function env(array $catalog): EnvAccessor
    {
        EnvAccessorTestCatalog::$catalog = $catalog;

        return new EnvAccessor(EnvAccessorTestCatalog::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function required(string $type): array
    {
        return [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => true,
            EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $type, mixed $default, bool $emptyIsMissing = false): array
    {
        return [
            EnvCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $default,
            EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING => $emptyIsMissing,
            EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING => false,
        ];
    }
}

/**
 * Catalog provider for EnvAccessor unit tests.
 */
final class EnvAccessorTestCatalog implements CatalogProviderInterface
{
    /** @var array<string, array<string, mixed>> Env catalog */
    public static array $catalog = [];

    /**
     * Returns the current test catalog.
     *
     * @return array<string, array<string, mixed>> Catalog keyed by env variable name
     */
    public static function getCatalog(): array
    {
        return self::$catalog;
    }
}
