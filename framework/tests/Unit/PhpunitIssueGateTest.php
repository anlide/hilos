<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Fs\FsPath;
use Hilos\Testing\ProcessEnvironment\ProcessEnvironmentExtension;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Testing\TimeLimit\TestTimeLimitExtension;
use Hilos\Utils\Helpers\RandomHelper;
use PhpParser\Modifiers;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias as TraitMethodAlias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence as TraitMethodPrecedence;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpToken;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Unit test for the issue gate every PHPUnit configuration in the repository must carry.
 *
 * A deprecation, a notice or a warning is reported by PHPUnit but does not fail the run unless
 * the configuration asks it to, so a run counting them stays green and the count is read by
 * nobody. That is how a real defect stayed in the tree until it cost a wrong session (HIL-673).
 * The required attributes turn the count into a verdict, and this test keeps them on: a suite that
 * loses them, or a demo born without them, is caught here instead of going quiet.
 * The same list requires process environment restoration and the fixed 60-second test limit.
 * PHPUnit's configurable timeout mechanism must stay off; extension warnings fail the run too.
 */
final class PhpunitIssueGateTest extends TestCase
{
    /**
     * The attributes a configuration is required to set, all of them to "true".
     */
    private const REQUIRED_ATTRIBUTES = ['failOnDeprecation', 'failOnNotice', 'failOnWarning', 'failOnPhpunitWarning'];

    private const METHOD_ISOLATED = 'isolated';
    private const METHOD_ABSTRACT = 'abstract';
    private const METHOD_NAME = 'name';
    private const METHOD_PUBLIC = 'public';
    private const METHOD_TEST_ATTRIBUTE = 'testAttribute';

    public function testEveryPhpunitConfigFailsOnIssues(): void
    {
        foreach ($this->phpunitConfigs() as $config) {
            $this->assertFileExists($config);

            $xml = simplexml_load_file($config);
            $this->assertNotFalse($xml, "cannot parse {$config}");

            foreach (self::REQUIRED_ATTRIBUTES as $attribute) {
                $value = $xml[$attribute];
                $this->assertNotNull($value, "{$config} does not set {$attribute}");
                $this->assertSame('true', (string)$value, "{$config} sets {$attribute} to a value other than true");
            }
        }
    }

    /**
     * Each watched configuration registers both required process extensions.
     */
    public function testEveryPhpunitConfigRegistersRequiredExtensions(): void
    {
        foreach ($this->phpunitConfigs() as $config) {
            $this->assertFileExists($config);

            $xml = simplexml_load_file($config);
            $this->assertNotFalse($xml, "cannot parse {$config}");

            foreach ([ProcessEnvironmentExtension::class, TestTimeLimitExtension::class] as $requiredClass) {
                $registrations = 0;
                foreach ($xml->extensions->bootstrap as $bootstrap) {
                    if ((string)$bootstrap['class'] === $requiredClass) {
                        $registrations++;
                        if ($requiredClass === TestTimeLimitExtension::class) {
                            $this->assertCount(0, $bootstrap->parameter, "{$config} configures the fixed time limit");
                        }
                    }
                }

                $this->assertSame(1, $registrations, "{$config} must register {$requiredClass} exactly once");
            }
        }
    }

    /** Keeps PHPUnit's separate, size-dependent timeout mechanism disabled. */
    public function testEveryPhpunitConfigOmitsPhpunitTimeoutAttributes(): void
    {
        foreach ($this->phpunitConfigs() as $config) {
            $xml = simplexml_load_file($config);
            $this->assertNotFalse($xml, "cannot parse {$config}");

            foreach ([
                'enforceTimeLimit',
                'defaultTimeLimit',
                'timeoutForSmallTests',
                'timeoutForMediumTests',
                'timeoutForLargeTests',
            ] as $attribute) {
                $this->assertNull($xml[$attribute], "{$config} sets PHPUnit timeout attribute {$attribute}");
            }
        }
    }

    /** Each isolated test class needs the child-side hooks as well as the XML extension in its parent. */
    public function testIsolatedPhpunitClassesUseTheTimeLimitTrait(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        self::assertSame(
            [],
            $this->isolatedClassesMissingTimeLimitInConfigs($parser, $this->phpunitConfigs()),
            'Isolated test classes must use ' . IsolatedTestTimeLimit::class,
        );
    }

    /** A trait imported for one class does not cover other classes in the same file. */
    public function testDetectsMissingTraitOnTheClassThatDeclaresIsolation(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit as ChildLimit;
use PHPUnit\Framework\Attributes\{RunClassInSeparateProcess as ClassIsolation, RunInSeparateProcess as MethodIsolation};

#[ClassIsolation]
class Covered
{
    use ChildLimit;
}

class MissingMethodLimit
{
    #[MethodIsolation]
    public function testMethod(): void {}
}

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class MissingClassLimit {}

#[ClassIsolation]
class MissingWholeClassLimit {}

$fixture = <<<'FIXTURE'
#[ClassIsolation]
class Fixture {}
FIXTURE;
PHP;

        self::assertSame(
            [
                'FixtureTest.php — Tests\\MissingMethodLimit',
                'FixtureTest.php — Tests\\MissingClassLimit',
                'FixtureTest.php — Tests\\MissingWholeClassLimit',
            ],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** The gate follows an isolated test method imported from a separate suite file. */
    public function testDetectsMissingTimeLimitForAnImportedTraitMethod(): void
    {
        $methods = <<<'PHP'
<?php
namespace Tests\Support;

use PHPUnit\Framework\Attributes\RunInSeparateProcess as Isolated;

trait IsolatedMethods
{
    #[Isolated]
    public function testMethod(): void {}
}
PHP;
        $classes = <<<'PHP'
<?php
namespace Tests;

use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit as ChildLimit;
use PHPUnit\Framework\TestCase;
use Tests\Support\IsolatedMethods as Methods;

class MissingLimit extends TestCase
{
    use Methods;
}

class Covered extends TestCase
{
    use Methods;
    use ChildLimit;
}
PHP;

        $parser = (new ParserFactory())->createForHostVersion();
        self::assertSame(['FixtureTest.php — Tests\\MissingLimit'], $this->isolatedClassesMissingTimeLimit($parser, [
            'FixtureTest.php' => $classes,
            'Support/IsolatedMethods.php' => $methods,
        ]));
    }

    /** Isolation follows the method PHP selects, including when a trait overrides another trait. */
    public function testOverridingAnIsolatedTraitMethodUsesTheOverrideAttributes(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

trait IsolatedMethods
{
    #[RunInSeparateProcess]
    public function testWrites(): void {}
}

trait NestedMethods
{
    use IsolatedMethods;
}

trait OrdinaryMethods
{
    use IsolatedMethods;

    public function testWrites(): void {}
}

class DirectOverride extends TestCase
{
    use IsolatedMethods;

    public function testWrites(): void {}
}

class NestedOverride extends TestCase
{
    use NestedMethods;

    public function testWRITES(): void {}
}

class TraitOverride extends TestCase
{
    use OrdinaryMethods;
}

#[RunTestsInSeparateProcesses]
class IsolatedClass extends TestCase
{
    use NestedMethods;

    public function testWrites(): void {}
}

class IsolatedOverride extends TestCase
{
    use OrdinaryMethods;

    #[RunInSeparateProcess]
    public function testWrites(): void {}
}
PHP;

        self::assertSame(
            ['FixtureTest.php — Tests\\IsolatedClass', 'FixtureTest.php — Tests\\IsolatedOverride'],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** Aliasing an isolated method preserves its attribute when the class overrides the original name. */
    public function testAliasedIsolatedTraitMethodNeedsTheTimeLimit(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

trait IsolatedMethods
{
    #[RunInSeparateProcess]
    public function testWrites(): void {}
}

trait ChildLimit
{
    use IsolatedTestTimeLimit;
}

class MissingLimit extends TestCase
{
    use IsolatedMethods { testWrites as testWritesIsolated; }

    public function testWrites(): void {}
}

class Covered extends TestCase
{
    use IsolatedMethods { testWrites as testWritesIsolated; }
    use ChildLimit;

    public function testWrites(): void {}
}
PHP;

        self::assertSame(
            ['FixtureTest.php — Tests\\MissingLimit'],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** A class may keep a trait's isolated implementation as a private helper. */
    public function testPrivateAliasOfAnOverriddenTraitTestDoesNotNeedTheTimeLimit(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

trait IsolatedMethods
{
    #[RunInSeparateProcess]
    public function testWrites(): void {}
}

class WritesTest extends TestCase
{
    use IsolatedMethods { testWrites as private testWritesForSetup; }

    public function testWrites(): void {}
}
PHP;

        self::assertSame(
            [],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** Visibility can change at each level of import, independently for the original name and its aliases. */
    public function testTraitVisibilityAdaptationsControlIsolation(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

trait IsolatedMethods
{
    #[RunInSeparateProcess]
    public function testWrites(): void {}
}

trait ProtectedMethods
{
    use IsolatedMethods { testWrites as protected; }
}

class PrivateOriginal extends TestCase
{
    use IsolatedMethods { testWrites as private; }
}

class ProtectedAlias extends TestCase
{
    use ProtectedMethods { testWrites as testWritesForSetup; }
}

class PublicOriginal extends TestCase
{
    use ProtectedMethods { TESTWRITES as public; }
}

class PublicAlias extends TestCase
{
    use ProtectedMethods { testWrites as public testWritesIsolated; }
}

class AliasKeepsSourceVisibility extends TestCase
{
    use IsolatedMethods {
        testWrites as private;
        testWrites as testWritesIsolated;
    }
}
PHP;

        self::assertSame(
            [
                'FixtureTest.php — Tests\\PublicOriginal',
                'FixtureTest.php — Tests\\PublicAlias',
                'FixtureTest.php — Tests\\AliasKeepsSourceVisibility',
            ],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** The effective method name and the original Test attribute can each make a public alias discoverable. */
    public function testPhpunitDiscoversTraitAliasesByTheirFinalNameOrTestAttribute(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test as IsTest;
use PHPUnit\Framework\TestCase;

trait IsolatedHelpers
{
    #[RunInSeparateProcess]
    public function write(): void {}

    #[RunInSeparateProcess]
    protected function testWrite(): void {}
}

trait AttributedMethods
{
    #[RunInSeparateProcess, IsTest]
    protected function write(): void {}
}

trait NestedMethods
{
    use AttributedMethods { write as writeFixture; }
}

class OrdinaryHelper extends TestCase
{
    use IsolatedHelpers { testWrite as public writeFixture; }
}

class UppercaseAlias extends TestCase
{
    use IsolatedHelpers { write as TestWrites; }
}

class TestNamedAlias extends TestCase
{
    use IsolatedHelpers { write as testWrites; }
}

class AttributedAlias extends TestCase
{
    use NestedMethods { writeFixture as public; }
}

class AnnotatedHelper extends TestCase
{
    /** @test */
    #[RunInSeparateProcess]
    public function write(): void {}
}
PHP;

        self::assertSame(
            ['FixtureTest.php — Tests\\TestNamedAlias', 'FixtureTest.php — Tests\\AttributedAlias'],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** A nested trait can retain an excluded method under its own alias. */
    public function testTraitPrecedenceKeepsAnExplicitAliasOfTheExcludedMethod(): void
    {
        $source = <<<'PHP'
<?php
namespace Tests\Support;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;

trait IsolatedMethods
{
    #[RunInSeparateProcess]
    public function testWrites(): void {}
}

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tests\Support\IsolatedMethods as Isolated;

trait OrdinaryMethods
{
    public function testWrites(): void {}
}

trait BothVersions
{
    use OrdinaryMethods, Isolated {
        OrdinaryMethods::testWRITES insteadof Isolated;
        Isolated::testWrites as testWritesIsolated;
    }
}

class OrdinaryChoice extends TestCase
{
    use OrdinaryMethods, Isolated { OrdinaryMethods::testWrites insteadof Isolated; }
}

class MissingLimit extends TestCase
{
    use BothVersions;
}

class AliasOverride extends TestCase
{
    use BothVersions;

    public function testWRITESISOLATED(): void {}
}
PHP;

        self::assertSame(
            ['FixtureTest.php — Tests\\MissingLimit'],
            $this->isolatedClassesMissingTimeLimit((new ParserFactory())->createForHostVersion(), ['FixtureTest.php' => $source]),
        );
    }

    /** Each configuration resolves its own traits across all of its suite roots. */
    public function testSeparatePhpunitConfigsResolveTheirOwnTraits(): void
    {
        $xml = <<<'XML'
<phpunit>
    <testsuites>
        <testsuite name="unit"><directory>Unit</directory></testsuite>
        <testsuite name="support"><directory>Support</directory></testsuite>
    </testsuites>
</phpunit>
XML;
        $class = <<<'PHP'
<?php
namespace Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\SharedMethods;

class WritesTest extends TestCase
{
    use SharedMethods;

    #[RunInSeparateProcess]
    public function testWrites(): void {}
}
PHP;
        $withoutLimit = <<<'PHP'
<?php
namespace Tests\Support;

trait SharedMethods {}
PHP;
        $withLimit = <<<'PHP'
<?php
namespace Tests\Support;

use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;

trait SharedMethods
{
    use IsolatedTestTimeLimit;
}
PHP;
        $root = sys_get_temp_dir() . '/phpunit-issue-gate-' . RandomHelper::hex(8);
        $configs = [$root . '/missing/phpunit.xml', $root . '/covered/phpunit.xml'];
        $files = [
            $configs[0] => $xml,
            $root . '/missing/Unit/WritesTest.php' => $class,
            $root . '/missing/Support/SharedMethods.php' => $withoutLimit,
            $configs[1] => $xml,
            $root . '/covered/Unit/WritesTest.php' => $class,
            $root . '/covered/Support/SharedMethods.php' => $withLimit,
        ];
        try {
            foreach ($files as $path => $source) {
                FsPath::ensureDirectory(dirname($path));
                FsPath::write($path, $source);
            }

            self::assertSame(
                [$root . '/missing/Unit/WritesTest.php — Tests\\WritesTest'],
                $this->isolatedClassesMissingTimeLimitInConfigs((new ParserFactory())->createForHostVersion(), $configs),
            );
        } finally {
            foreach (array_keys($files) as $path) {
                FsPath::delete($path);
            }
            foreach ($configs as $config) {
                FsPath::removeDirectory(dirname($config) . '/Unit');
                FsPath::removeDirectory(dirname($config) . '/Support');
                FsPath::removeDirectory(dirname($config));
            }
            FsPath::removeDirectory($root);
        }
    }

    /**
     * The named PHPUnit configurations this gate watches.
     *
     * Spelled out rather than globbed: a demo added without its gate must fail here, and a
     * glob would simply not see it. A new demo is added to this list.
     *
     * @return list<string> Absolute paths of the watched configurations
     */
    private function phpunitConfigs(): array
    {
        $root = dirname(__DIR__, 3);

        return [
            $root . '/framework/tests/phpunit.xml',
            $root . '/demo/binance-btc-tracker/tests/phpunit.xml',
            $root . '/demo/chat/tests/phpunit.xml',
            $root . '/demo/concert-tickets/tests/phpunit.xml',
            $root . '/demo/ecommerce-shop/tests/phpunit.xml',
            $root . '/demo/file-gallery-manager/tests/phpunit.xml',
            $root . '/demo/hilos-website/tests/phpunit.xml',
            $root . '/demo/online-testing/tests/phpunit.xml',
            $root . '/demo/pmd/tests/phpunit.xml',
            $root . '/demo/polls/tests/phpunit.xml',
            $root . '/demo/preferans/tests/phpunit.xml',
            $root . '/demo/roblox-game-server/tests/phpunit.xml',
            $root . '/demo/solar-system-model/tests/phpunit.xml',
            $root . '/demo/tasks/tests/phpunit.xml',
        ];
    }

    /**
     * @param Parser $parser Parser for this PHP version
     * @param list<string> $configs Absolute paths of PHPUnit configurations
     * @return list<string> Paths and class names where isolation has no time limit trait
     */
    private function isolatedClassesMissingTimeLimitInConfigs(Parser $parser, array $configs): array
    {
        $missing = [];
        foreach ($configs as $config) {
            array_push($missing, ...$this->isolatedClassesMissingTimeLimit($parser, $this->phpunitSources($config)));
        }

        return $missing;
    }

    /**
     * @param string $config Absolute path of one PHPUnit configuration
     * @return iterable<string, string> PHP sources keyed by path across its suite roots
     */
    private function phpunitSources(string $config): iterable
    {
        $xml = simplexml_load_file($config);
        $this->assertNotFalse($xml, "cannot parse {$config}");
        $this->assertNull($xml['processIsolation'], "{$config} must declare isolation with test attributes");

        foreach ($xml->testsuites->testsuite as $suite) {
            foreach ($suite->directory as $directory) {
                $root = dirname($config) . '/' . (string)$directory;
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
                foreach ($files as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $path = $file->getPathname();
                        $source = file_get_contents($path);
                        self::assertNotFalse($source);
                        yield $path => $source;
                    }
                }
            }
        }
    }

    /**
     * @param Parser $parser Parser for this PHP version
     * @param iterable<string, string> $sources PHP sources keyed by path for one configuration
     * @return list<string> Paths and class names where isolation has no time limit trait
     */
    private function isolatedClassesMissingTimeLimit(Parser $parser, iterable $sources): array
    {
        $finder = new NodeFinder();
        $classes = [];
        $traits = [];
        foreach ($sources as $path => $source) {
            if (!$this->mayDeclareOrUseIsolation($source)) {
                continue;
            }

            $nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse($source) ?? []);
            foreach ($finder->findInstanceOf($nodes, ClassLike::class) as $declaration) {
                if ($declaration instanceof Trait_) {
                    $traits[$declaration->namespacedName->toLowerString()] = [
                        $this->declaredMethods($declaration),
                        $declaration->getTraitUses(),
                    ];
                } elseif ($declaration instanceof Class_ && !$declaration->isAnonymous()) {
                    $classes[$path][$declaration->namespacedName->toString()] = [
                        $this->declaresIsolation($declaration->attrGroups),
                        $this->declaredMethods($declaration),
                        $declaration->getTraitUses(),
                    ];
                }
            }
        }

        $missing = [];
        $limitTrait = strtolower(IsolatedTestTimeLimit::class);
        foreach ($classes as $path => $fileClasses) {
            foreach ($fileClasses as $class => [$classIsolation, $directMethods, $directTraits]) {
                [$usedTraits, $traitMethods] = $this->composedTraits($directTraits, $traits);
                if (isset($usedTraits[$limitTrait])) {
                    continue;
                }

                // PHPUnit 11.5 discovers public methods by name or Test metadata.
                // Method isolation attributes take precedence over PHPDoc annotations.
                if ($classIsolation || array_any(
                    $directMethods + $traitMethods,
                    static fn(array $method): bool => $method[self::METHOD_ISOLATED]
                        && $method[self::METHOD_PUBLIC]
                        && (str_starts_with($method[self::METHOD_NAME], 'test') || $method[self::METHOD_TEST_ATTRIBUTE]),
                )) {
                    $missing[] = $path . ' — ' . $class;
                }
            }
        }

        return $missing;
    }

    /**
     * A class or trait may compose an isolated method without naming the attribute in its own file.
     * A use token after a declaration is enough to send the file to the AST check.
     *
     * @param string $source Contents of a PHP suite file
     * @return bool Whether the file may declare isolation or use a trait
     */
    private function mayDeclareOrUseIsolation(string $source): bool
    {
        if (stripos($source, 'SeparateProcess') !== false) {
            return true;
        }

        $seenDeclaration = false;
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->is([T_CLASS, T_TRAIT])) {
                $seenDeclaration = true;
            } elseif ($seenDeclaration && $token->is(T_USE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A trait's own methods take precedence over methods it imports from other traits.
     * Adaptations apply to the direct traits of this class or trait, including their imported methods.
     *
     * @param list<TraitUse> $uses Direct trait use statements with resolved names
     * @param array<string, array{
     *     array<string, array{isolated: bool, abstract: bool, name: string, public: bool, testAttribute: bool}>,
     *     list<TraitUse>
     * }> $traits Index by trait name
     * @param array<string, true> $ancestors Traits already being resolved in this chain
     * @return array{
     *     array<string, true>,
     *     array<string, array{isolated: bool, abstract: bool, name: string, public: bool, testAttribute: bool}>
     * } Used traits and effective trait methods
     */
    private function composedTraits(array $uses, array $traits, array $ancestors = []): array
    {
        $usedTraits = [];
        $methodsByName = [];
        $adaptations = [];
        foreach ($uses as $use) {
            array_push($adaptations, ...$use->adaptations);
            foreach ($use->traits as $name) {
                $trait = $name->toLowerString();
                if (isset($ancestors[$trait])) {
                    continue;
                }

                [$directMethods, $nested] = $traits[$trait] ?? [[], []];
                [$nestedTraits, $nestedMethods] = $this->composedTraits($nested, $traits, $ancestors + [$trait => true]);
                $usedTraits += [$trait => true] + $nestedTraits;
                foreach ($directMethods + $nestedMethods as $methodName => $method) {
                    $methodsByName[$methodName][$trait] = $method;
                }
            }
        }

        return [$usedTraits, $this->adaptTraitMethods($methodsByName, $adaptations)];
    }

    /**
     * A named alias takes its source from the original imports. Precedence excludes only original names.
     *
     * @param array<string, array<string, array{isolated: bool, abstract: bool, name: string, public: bool, testAttribute: bool}>>
     *     $methodsByName Methods by name, then by direct trait
     * @param list<TraitUseAdaptation> $adaptations Adaptations declared by the class or trait
     * @return array<string, array{isolated: bool, abstract: bool, name: string, public: bool, testAttribute: bool}>
     *     Selected methods by lowercase name
     */
    private function adaptTraitMethods(array $methodsByName, array $adaptations): array
    {
        $originalsByName = $methodsByName;
        $excluded = [];
        $candidatesByName = [];
        foreach ($adaptations as $adaptation) {
            $methodName = $adaptation->method->toLowerString();
            if ($adaptation instanceof TraitMethodPrecedence) {
                foreach ($adaptation->insteadof as $excludedTrait) {
                    $excluded[$methodName][$excludedTrait->toLowerString()] = true;
                }
                continue;
            }
            if (!$adaptation instanceof TraitMethodAlias) {
                continue;
            }

            $sources = $methodsByName[$methodName] ?? [];
            $sourceTrait = $adaptation->trait?->toLowerString();
            if ($sourceTrait === null && count($sources) === 1) {
                $sourceTrait = array_key_first($sources);
            }
            if ($sourceTrait === null || !isset($sources[$sourceTrait])) {
                continue;
            }

            $method = $sources[$sourceTrait];
            $visibility = ($adaptation->newModifier ?? 0) & Modifiers::VISIBILITY_MASK;
            if ($visibility !== 0) {
                $method[self::METHOD_PUBLIC] = $visibility === Modifiers::PUBLIC;
            }

            if ($adaptation->newName !== null) {
                $method[self::METHOD_NAME] = $adaptation->newName->toString();
                $candidatesByName[$adaptation->newName->toLowerString()][] = $method;
            } elseif ($visibility !== 0) {
                $originalsByName[$methodName][$sourceTrait] = $method;
            }
        }

        foreach ($originalsByName as $name => $sources) {
            foreach (array_diff_key($sources, $excluded[$name] ?? []) as $method) {
                $candidatesByName[$name][] = $method;
            }
        }

        $methods = [];
        foreach ($candidatesByName as $name => $candidates) {
            foreach ($candidates as $method) {
                $methods[$name] ??= $method;
                if (!$method[self::METHOD_ABSTRACT]) {
                    $methods[$name] = $method;
                    break;
                }
            }
        }

        return $methods;
    }

    /**
     * @param ClassLike $declaration Class or trait with resolved names
     * @return array<string, array{isolated: bool, abstract: bool, name: string, public: bool, testAttribute: bool}>
     *     Direct method metadata keyed by lowercase name
     */
    private function declaredMethods(ClassLike $declaration): array
    {
        $methods = [];
        foreach ($declaration->getMethods() as $method) {
            $methods[$method->name->toLowerString()] = [
                self::METHOD_ISOLATED => $this->declaresIsolation($method->attrGroups),
                self::METHOD_ABSTRACT => $method->isAbstract(),
                self::METHOD_NAME => $method->name->toString(),
                self::METHOD_PUBLIC => $method->isPublic(),
                self::METHOD_TEST_ATTRIBUTE => array_any(
                    $method->attrGroups,
                    static fn(AttributeGroup $group): bool => array_any(
                        $group->attrs,
                        static fn(Attribute $attribute): bool => $attribute->name->toString() === Test::class,
                    ),
                ),
            ];
        }

        return $methods;
    }

    /**
     * @param list<AttributeGroup> $attributeGroups Resolved class and method attribute groups
     * @return bool Whether an attribute asks PHPUnit to use an isolated process
     */
    private function declaresIsolation(array $attributeGroups): bool
    {
        foreach ($attributeGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array($attribute->name->toLowerString(), [
                    strtolower(RunInSeparateProcess::class),
                    strtolower(RunTestsInSeparateProcesses::class),
                    strtolower(RunClassInSeparateProcess::class),
                ], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
