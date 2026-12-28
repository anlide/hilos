<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\I18n\DTO\TranslatedNoun;
use Hilos\I18n\DTO\TranslatedString;
use Hilos\I18n\Exception\TranslationValuesException;
use Hilos\I18n\Exception\UndeclaredTranslationException;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Words and strings read by key, from the declaration to the record on the wire and to the shown text.
 *
 * The examples are shared with the browser, which starts from the record: "sent" with "shown" and
 * "refused" read without the declarations above them.
 */
final class TranslatedTextTest extends TestCase
{
    private const string EXAMPLES = __DIR__ . '/../../Fixtures/I18n/translated-texts.json';

    public function testExamplesAreSentAndShown(): void
    {
        $examples = self::loadExamples();
        foreach ($examples['nouns'] as $example) {
            $noun = self::reader($example)->noun($example['address']['noun']);
            self::assertSame($example['sent'], $noun->toArray(), $example['case']);

            $received = TranslatedNoun::fromArray($noun->toArray());
            self::assertEquals($noun, $received, $example['case']);
            self::assertSame($example['shown']['heading'], $received->heading(), $example['case']);
            self::assertSame($example['shown']['single'], $received->single(), $example['case']);
            foreach ($example['shown']['counts'] as [$count, $text]) {
                self::assertSame($text, $received->forCount($count), "{$example['case']}, count {$count}");
            }
        }
        foreach ($examples['strings'] as $example) {
            $string = self::readString($example);
            self::assertSame($example['sent'], $string->toArray(), $example['case']);

            $received = TranslatedString::fromArray($string->toArray());
            self::assertEquals($string, $received, $example['case']);
            foreach ($example['shown'] as ['values' => $values, 'count' => $count, 'text' => $text]) {
                self::assertSame($text, $received->render($values, $count), $example['case']);
            }
        }
    }

    public function testExamplesOfMistakenValuesAreRefused(): void
    {
        foreach (self::loadExamples()['strings'] as $example) {
            $string = self::readString($example);
            foreach ($example['refused'] as ['values' => $values, 'count' => $count, 'words' => $words]) {
                self::assertSame($words, self::refusal($string, $values, $count)->getMessage(), $example['case']);
            }
        }

        $string = new TranslatedString('page_of', null, ['1', '2'], 'count', null);
        $names = self::refusal($string, ['1' => '3', '3' => '10', 'total' => '12'], null);
        self::assertSame(['2'], $names->missing);
        self::assertSame(['3', 'total'], $names->undeclared);

        $count = self::refusal($string, ['1' => '3', '2' => '10'], null);
        self::assertSame([], $count->missing);
        self::assertSame([], $count->undeclared);
    }

    /** @return iterable<string, array{string, list<string>, string}> Reader method, its arguments and the refusal */
    public static function undeclaredAddresses(): iterable
    {
        yield 'page' => ['pageString', ['members', 'hint'], 'No catalog declares the string "hint" of the page "members".'];
        yield 'string of a page' => ['pageString', ['hilos_users', 'title'], 'No catalog declares the string "title" of the page "hilos_users".'];
        yield 'group' => ['groupString', ['hilos_users', 'hint'], 'No catalog declares the string "hint" of the group "hilos_users".'];
        yield 'string of a group' => ['groupString', ['layout', 'hint'], 'No catalog declares the string "hint" of the group "layout".'];
        yield 'word' => ['noun', ['Session'], 'No catalog declares the word "Session".'];
    }

    /** @param list<string> $address Arguments of the reader method */
    #[DataProvider('undeclaredAddresses')]
    public function testUndeclaredAddressIsRefusedInsteadOfShownAsAKey(string $method, array $address, string $words): void
    {
        $reader = new TranslationReader(TranslationCatalog::fromDeclarations([
            'pages' => ['hilos_users' => ['strings' => ['hint' => []]]],
            'entities' => ['session' => []],
            'groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['title' => []]]],
        ], []), new TranslationTags('en', null, 'en'));
        self::assertSame('hint', $reader->pageString('hilos_users', 'hint')->render());
        self::assertSame('title', $reader->groupString('layout', 'title')->render());
        self::assertSame('session', $reader->noun('session')->heading());

        $this->expectExceptionObject(new UndeclaredTranslationException($words));
        $reader->{$method}(...$address);
    }

    public function testReadersOfDifferentLanguagesStandSideBySide(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            'entities' => ['session' => [
                'en' => ['title' => 'Sessions', 'one' => 'session', 'other' => 'sessions'],
                'ru' => ['title' => 'Сессии', 'one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
            ]],
            'groups' => ['layout' => [
                'purpose' => 'Shell.',
                'strings' => ['menu_logout' => ['text' => ['en' => 'Sign out', 'ru' => 'Выйти']]],
            ]],
        ], []);
        $english = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));
        $russian = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));

        self::assertSame('Sign out', $english->groupString('layout', 'menu_logout')->render());
        self::assertSame('Выйти', $russian->groupString('layout', 'menu_logout')->render());
        self::assertSame('sessions', $english->noun('session')->forCount(21));
        self::assertSame('сессия', $russian->noun('session')->forCount(21));
        self::assertSame('Sign out', $english->groupString('layout', 'menu_logout')->render());
    }

    /** @return iterable<string, array{class-string<TranslatedNoun|TranslatedString>, array<string, mixed>}> Broken records */
    public static function brokenRecords(): iterable
    {
        $records = [
            TranslatedNoun::class => ['key' => 'session', 'tag' => null, 'title' => null, 'forms' => null],
            TranslatedString::class => ['key' => 'unread', 'tag' => null, 'params' => ['count'], 'number' => 'count', 'text' => null],
        ];
        foreach ($records as $class => $record) {
            foreach (array_keys($record) as $field) {
                yield "{$record['key']} without {$field}" => [$class, array_diff_key($record, [$field => true])];
            }
        }
        yield 'forms of a word are not texts' => [TranslatedNoun::class, ['forms' => ['one' => 1]] + $records[TranslatedNoun::class]];
        yield 'names are a map' => [TranslatedString::class, ['params' => ['count' => 'count']] + $records[TranslatedString::class]];
        yield 'phrase with one text' => [TranslatedString::class, ['text' => '5 unread'] + $records[TranslatedString::class]];
        yield 'phrase with a form that is not a text' => [
            TranslatedString::class,
            ['text' => ['one' => null]] + $records[TranslatedString::class],
        ];
        yield 'simple string with forms' => [
            TranslatedString::class,
            ['number' => null, 'text' => ['one' => '1 unread']] + $records[TranslatedString::class],
        ];
    }

    /**
     * @param class-string<TranslatedNoun|TranslatedString> $class Record to restore
     * @param array<string, mixed> $record Wire values
     */
    #[DataProvider('brokenRecords')]
    public function testBrokenRecordIsRefused(string $class, array $record): void
    {
        $this->expectException(InvalidFormatException::class);

        $class::fromArray($record);
    }

    /** @param array<string, mixed> $example One example of the shared file */
    private static function reader(array $example): TranslationReader
    {
        return new TranslationReader(
            TranslationCatalog::fromDeclarations($example['framework'], $example['project']),
            new TranslationTags(...$example['tags']),
        );
    }

    /** @param array<string, mixed> $example String example of the shared file */
    private static function readString(array $example): TranslatedString
    {
        $address = $example['address'];

        return isset($address['page'])
            ? self::reader($example)->pageString($address['page'], $address['string'])
            : self::reader($example)->groupString($address['group'], $address['string']);
    }

    /** @param array<string, string> $values Values by name */
    private static function refusal(TranslatedString $string, array $values, ?int $count): TranslationValuesException
    {
        try {
            $string->render($values, $count);
        } catch (TranslationValuesException $exception) {
            return $exception;
        }
        self::fail("The values of {$string->key} were accepted.");
    }

    /** @return array{nouns: list<array<string, mixed>>, strings: list<array<string, mixed>>} Shared examples by kind of record */
    private static function loadExamples(): array
    {
        $raw = file_get_contents(self::EXAMPLES);
        self::assertIsString($raw);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
