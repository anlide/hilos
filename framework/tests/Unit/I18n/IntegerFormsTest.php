<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\Catalog\IntegerFormRules;
use Hilos\I18n\IntegerForm;
use Hilos\I18n\IntegerForms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks the PHP API against the shared integer examples and the built-in catalog. */
final class IntegerFormsTest extends TestCase
{
    private const string FIXTURE_DIRECTORY = __DIR__ . '/../../Fixtures/I18n/';

    public function testListsReachableFormsInOrder(): void
    {
        foreach (self::loadFixture('integer-forms.json') as $group) {
            $expected = array_map(IntegerForm::from(...), $group['categories']);
            foreach ($group['tags'] as $tag) {
                self::assertSame($expected, IntegerForms::forms($tag), $tag);
            }
        }
    }

    public function testSelectsTheExpectedListedForm(): void
    {
        foreach (self::loadFixture('integer-forms.json') as $group) {
            foreach ($group['tags'] as $tag) {
                $forms = IntegerForms::forms($tag);
                foreach ($group['samples'] as [$count, $expected]) {
                    $selected = IntegerForms::select($tag, $count);
                    self::assertSame($expected, $selected->value, "$tag, count $count");
                    self::assertContains($selected, $forms, "$tag, count $count");
                }
            }
        }
    }

    public function testBuiltInCatalogTagsHaveExamplesAndCldrRules(): void
    {
        $coveredTags = [];
        foreach (self::loadFixture('integer-forms.json') as $group) {
            foreach ($group['tags'] as $tag) {
                $coveredTags[$tag] = true;
            }
        }

        $cardinalRules = self::loadFixture('plurals.json')['supplemental']['plurals-type-cardinal'];
        foreach ([...BuiltInI18nCatalog::languages(), ...BuiltInI18nCatalog::locales()] as $definition) {
            $tag = $definition->code;
            $sourceTag = isset($cardinalRules[$tag]) ? $tag : explode('-', $tag, 2)[0];

            self::assertArrayHasKey($tag, $coveredTags);
            self::assertArrayHasKey($sourceTag, $cardinalRules, $tag);
            self::assertNotNull(IntegerFormRules::groupForTag($sourceTag), $tag);
        }
    }

    /**
     * @param string $tag Tag supplied by the caller
     * @param ?int $count Count for selection, or null when listing forms
     */
    #[DataProvider('invalidInputs')]
    public function testRefusesInvalidInput(string $tag, ?int $count): void
    {
        $this->expectException(InvalidArgumentException::class);
        if ($count === null) {
            IntegerForms::forms($tag);
        } else {
            IntegerForms::select($tag, $count);
        }
    }

    /** @return iterable<string, array{string, ?int}> Noncanonical tags and counts outside the shared range */
    public static function invalidInputs(): iterable
    {
        foreach ([
            'uppercase language' => 'EN',
            'lowercase region' => 'en-us',
            'underscore separator' => 'en_US',
            'script subtag' => 'kok-Latn',
            'line ending' => "en\n",
        ] as $name => $tag) {
            yield "forms with $name" => [$tag, null];
            yield "selection with $name" => [$tag, 1];
        }

        yield 'above the upper bound' => ['en', 9_007_199_254_740_992];
        yield 'below the lower bound' => ['en', -9_007_199_254_740_992];
        yield 'minimum PHP integer' => ['en', PHP_INT_MIN];
    }

    /**
     * @param string $name JSON fixture name
     * @return array Decoded fixture
     */
    private static function loadFixture(string $name): array
    {
        $raw = file_get_contents(self::FIXTURE_DIRECTORY . $name);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
