<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\Validation\ContactsIntroLineRule;
use Hilos\Database\Settings\Exception\SettingValueRefusedException;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\Validation\SettingValueRules;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ContactsSettingsCatalog and ContactsIntroLineRule.
 */
final class ContactsSettingsCatalogTest extends TestCase
{
    private ?SettingsAccessor $previousSettings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSettings = Hilos::$setting;
        Hilos::$setting = new SettingsAccessor(ContactsSettingsCatalog::class);
    }

    protected function tearDown(): void
    {
        Hilos::$setting = $this->previousSettings;

        parent::tearDown();
    }

    public function testCatalogDeclaresIntroLineEntry(): void
    {
        $this->assertSame('contacts.intro_line', ContactsSettingsCatalog::INTRO_LINE_KEY);
        $this->assertSame('', ContactsSettingsCatalog::DEFAULT_INTRO_LINE);
        $this->assertSame(500, ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS);

        $catalog = ContactsSettingsCatalog::getCatalog();
        $this->assertSame([ContactsSettingsCatalog::INTRO_LINE_KEY], array_keys($catalog));

        $entry = $catalog[ContactsSettingsCatalog::INTRO_LINE_KEY];
        $this->assertSame(SettingsCatalogConstants::TYPE_STRING, $entry[SettingsCatalogConstants::CATALOG_ENTRY_TYPE]);
        $this->assertSame('', $entry[SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE]);
        $this->assertTrue($entry[SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE]);
        $this->assertSame(ContactsIntroLineRule::class, $entry[SettingsCatalogConstants::CATALOG_ENTRY_RULE]);
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedIntroLines(): iterable
    {
        yield 'empty string' => [''];
        yield 'ordinary line' => ['Questions, ideas or work together — write to the author.'];
        yield '500 ascii characters' => [str_repeat('a', 500)];
        yield '500 multibyte utf-8 characters' => [str_repeat('Ж', 500)];
    }

    #[DataProvider('acceptedIntroLines')]
    public function testRuleAcceptsValidIntroLines(string $value): void
    {
        $this->assertNull(ContactsIntroLineRule::validate($value));
        $this->assertSame(
            $value,
            SettingValueRules::normalizeForWrite(
                ContactsSettingsCatalog::INTRO_LINE_KEY,
                SettingsCatalogConstants::TYPE_STRING,
                $value,
            ),
        );
    }

    /** @return iterable<string, array{mixed}> */
    public static function refusedIntroLines(): iterable
    {
        yield '501 ascii characters' => [str_repeat('a', 501)];
        yield '501 multibyte utf-8 characters' => [str_repeat('Ж', 501)];
        yield 'line feed' => ["First line\nSecond line"];
        yield 'carriage return' => ["First line\rSecond line"];
        yield 'crlf' => ["First line\r\nSecond line"];
        yield 'tab character' => ["First\tSecond"];
        yield 'null byte' => ["First\0Second"];
        yield 'low control character' => ["First\x1fSecond"];
        yield 'delete control character' => ["First\x7fSecond"];
        yield 'invalid utf-8 bytes' => ["\xFF\xFE"];
        yield 'integer' => [42];
        yield 'boolean true' => [true];
        yield 'boolean false' => [false];
        yield 'array' => [['intro']];
        yield 'null' => [null];
    }

    #[DataProvider('refusedIntroLines')]
    public function testRuleRefusesInvalidIntroLines(mixed $value): void
    {
        $refusal = ContactsIntroLineRule::validate($value);
        $this->assertIsString($refusal);
        $this->assertNotSame('', trim($refusal));
    }

    public function testSettingWriteGateRefusesWithRuleMessage(): void
    {
        $this->expectException(SettingValueRefusedException::class);
        $this->expectExceptionMessage('Intro line must be a single line without control characters.');

        SettingValueRules::normalizeForWrite(
            ContactsSettingsCatalog::INTRO_LINE_KEY,
            SettingsCatalogConstants::TYPE_STRING,
            "Line 1\nLine 2",
        );
    }
}
