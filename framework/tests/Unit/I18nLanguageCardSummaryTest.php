<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\I18n\DTO\LanguageCardSummary;
use PHPUnit\Framework\TestCase;

/** Pins the visible deletion verdict without requiring a database. */
final class I18nLanguageCardSummaryTest extends TestCase
{
    public function testDeletionReasonUsesDefaultChosenLocalesThenManualNames(): void
    {
        $default = new LanguageCardSummary(true, false, 2, 0, 4, null, true, true, 0);
        self::assertSame(LanguageCardSummary::DELETE_DEFAULT, $default->deleteReason);
        self::assertFalse($default->canDelete);

        $defaultChosen = new LanguageCardSummary(true, false, 0, 0, 0, null, false, false, 3);
        self::assertSame(LanguageCardSummary::DELETE_DEFAULT, $defaultChosen->deleteReason);
        self::assertNull($defaultChosen->dependencyReason);
        self::assertFalse($defaultChosen->canDelete);

        $chosenWithDependencies = new LanguageCardSummary(false, true, 1, 0, 0, false, true, true, 2);
        self::assertSame(LanguageCardSummary::DELETE_CHOSEN, $chosenWithDependencies->deleteReason);
        self::assertSame(LanguageCardSummary::DELETE_LOCALES, $chosenWithDependencies->dependencyReason);
        self::assertFalse($chosenWithDependencies->canDelete);

        $chosenNamesOnly = new LanguageCardSummary(false, true, 0, 0, 0, null, true, false, 1);
        self::assertSame(LanguageCardSummary::DELETE_CHOSEN, $chosenNamesOnly->deleteReason);
        self::assertSame(LanguageCardSummary::DELETE_NAMES, $chosenNamesOnly->dependencyReason);

        $chosen = new LanguageCardSummary(false, true, 0, 0, 0, null, false, false, 1);
        self::assertSame(LanguageCardSummary::DELETE_CHOSEN, $chosen->deleteReason);
        self::assertNull($chosen->dependencyReason);
        self::assertFalse($chosen->canDelete);
        self::assertSame([
            'isDefault' => false,
            'isOwn' => true,
            'localeCount' => 0,
            'enabledLocaleCount' => 0,
            'nameCount' => 0,
            'countrylessLocale' => LanguageCardSummary::COUNTRYLESS_MISSING,
            'canDelete' => false,
            'deleteReason' => LanguageCardSummary::DELETE_CHOSEN,
        ], $chosen->toArray());

        $locales = new LanguageCardSummary(false, true, 1, 0, 0, false, true, true, 0);
        self::assertSame(LanguageCardSummary::DELETE_LOCALES, $locales->deleteReason);
        self::assertSame(LanguageCardSummary::DELETE_LOCALES, $locales->dependencyReason);

        $languageName = new LanguageCardSummary(false, true, 0, 0, 0, null, true, false, 0);
        self::assertSame(LanguageCardSummary::DELETE_NAMES, $languageName->deleteReason);
        self::assertSame(LanguageCardSummary::DELETE_NAMES, $languageName->dependencyReason);

        $countryName = new LanguageCardSummary(false, true, 0, 0, 0, null, false, true, 0);
        self::assertSame(LanguageCardSummary::DELETE_NAMES, $countryName->deleteReason);

        $empty = new LanguageCardSummary(false, true, 0, 0, 0, null, false, false, 0);
        self::assertNull($empty->deleteReason);
        self::assertNull($empty->dependencyReason);
        self::assertTrue($empty->canDelete);
        self::assertSame([
            'isDefault' => false,
            'isOwn' => true,
            'localeCount' => 0,
            'enabledLocaleCount' => 0,
            'nameCount' => 0,
            'countrylessLocale' => LanguageCardSummary::COUNTRYLESS_MISSING,
            'canDelete' => true,
            'deleteReason' => null,
        ], $empty->toArray());
    }

    public function testEnabledLocaleCountIsSerializedWithoutChangingTheDeletionVerdict(): void
    {
        $summary = new LanguageCardSummary(false, true, 3, 2, 4, true, false, false, 0);
        self::assertSame(2, $summary->enabledLocaleCount);
        self::assertSame([
            'isDefault' => false,
            'isOwn' => true,
            'localeCount' => 3,
            'enabledLocaleCount' => 2,
            'nameCount' => 4,
            'countrylessLocale' => LanguageCardSummary::COUNTRYLESS_ON,
            'canDelete' => false,
            'deleteReason' => LanguageCardSummary::DELETE_LOCALES,
        ], $summary->toArray());
    }

    public function testCountrylessLocaleStates(): void
    {
        self::assertSame(
            LanguageCardSummary::COUNTRYLESS_MISSING,
            new LanguageCardSummary(false, true, 0, 0, 0, null, false, false, 0)->countrylessLocale,
        );
        self::assertSame(
            LanguageCardSummary::COUNTRYLESS_OFF,
            new LanguageCardSummary(false, true, 0, 0, 0, false, false, false, 0)->countrylessLocale,
        );
        self::assertSame(
            LanguageCardSummary::COUNTRYLESS_ON,
            new LanguageCardSummary(false, true, 0, 0, 0, true, false, false, 0)->countrylessLocale,
        );
    }
}
