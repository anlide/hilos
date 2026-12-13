<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the closed framework ContactType enum: metadata, normalization, and server-side href assembly.
 */
final class ContactTypeTest extends TestCase
{
    public function testClosedSetMetadataAndFromKey(): void
    {
        $expected = [
            'email' => [ContactType::EMAIL, 'Email', 'bi-envelope'],
            'phone' => [ContactType::PHONE, 'Phone', 'bi-telephone'],
            'website' => [ContactType::WEBSITE, 'Website', 'bi-globe'],
            'telegram' => [ContactType::TELEGRAM, 'Telegram', 'bi-telegram'],
            'linkedin' => [ContactType::LINKEDIN, 'LinkedIn', 'bi-linkedin'],
            'github' => [ContactType::GITHUB, 'GitHub', 'bi-github'],
        ];

        $this->assertSame(array_keys($expected), array_column(ContactType::cases(), 'value'));

        foreach ($expected as $key => [$case, $label, $icon]) {
            $resolved = ContactType::fromKey($key);
            $this->assertSame($case, $resolved);
            $this->assertSame($label, $resolved->label());
            $this->assertSame($icon, $resolved->icon());
        }
    }

    public function testValueHintsAndOrderedCatalogMatchClosedSet(): void
    {
        $this->assertSame('key', ContactType::CATALOG_KEY);
        $this->assertSame('label', ContactType::CATALOG_LABEL);
        $this->assertSame('icon', ContactType::CATALOG_ICON);
        $this->assertSame('hint', ContactType::CATALOG_HINT);

        $expectedHints = [
            'email' => 'Email address, e.g. support@example.com',
            'phone' => 'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
            'website' => 'Full https:// URL, e.g. https://example.com',
            'telegram' => 'Username or t.me link, e.g. @username or https://t.me/username',
            'linkedin' => 'Path (in/, company/, school/) or linkedin.com link, e.g. in/your-name',
            'github' => 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
        ];

        foreach (ContactType::cases() as $case) {
            $this->assertSame($expectedHints[$case->value], $case->valueHint());
        }

        $this->assertSame([
            [
                'key' => 'email',
                'label' => 'Email',
                'icon' => 'bi-envelope',
                'hint' => 'Email address, e.g. support@example.com',
            ],
            [
                'key' => 'phone',
                'label' => 'Phone',
                'icon' => 'bi-telephone',
                'hint' => 'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
            ],
            [
                'key' => 'website',
                'label' => 'Website',
                'icon' => 'bi-globe',
                'hint' => 'Full https:// URL, e.g. https://example.com',
            ],
            [
                'key' => 'telegram',
                'label' => 'Telegram',
                'icon' => 'bi-telegram',
                'hint' => 'Username or t.me link, e.g. @username or https://t.me/username',
            ],
            [
                'key' => 'linkedin',
                'label' => 'LinkedIn',
                'icon' => 'bi-linkedin',
                'hint' => 'Path (in/, company/, school/) or linkedin.com link, e.g. in/your-name',
            ],
            [
                'key' => 'github',
                'label' => 'GitHub',
                'icon' => 'bi-github',
                'hint' => 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
            ],
        ], ContactType::catalog());
    }

    /** @return iterable<string, array{string}> */
    public static function unknownKeys(): iterable
    {
        yield 'unlisted type' => ['skype'];
        yield 'empty key' => [''];
        yield 'uppercase key' => ['EMAIL'];
        yield 'padded key' => [' email '];
    }

    #[DataProvider('unknownKeys')]
    public function testFromKeyRefusesUnknownKeys(string $key): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown contact type.');

        ContactType::fromKey($key);
    }

    /** @return iterable<string, array{ContactType, string, string, string}> */
    public static function validContactValues(): iterable
    {
        $maxEmail = str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 63) . '.com';
        $maxPhone = '+' . str_repeat(' ', 49) . '12345678901234';
        $maxWebsite = 'https://example.com/' . str_repeat('a', 2028);
        $maxTelegramUser = 'A' . str_repeat('b', 30) . '9';
        $maxSlug = str_repeat('a', 100);
        $maxGitHubOwner = 'a' . str_repeat('b', 38);

        yield 'email plain' => [ContactType::EMAIL, 'hello@example.com', 'hello@example.com', 'mailto:hello@example.com'];
        yield 'email trimmed' => [ContactType::EMAIL, '  Support.Team@Example.ORG  ', 'Support.Team@Example.ORG', 'mailto:Support.Team@Example.ORG'];
        yield 'email max 254 bytes' => [ContactType::EMAIL, $maxEmail, $maxEmail, 'mailto:' . $maxEmail];

        yield 'phone e164' => [ContactType::PHONE, '+15551234567', '+15551234567', 'tel:+15551234567'];
        yield 'phone readable separators' => [ContactType::PHONE, '  +1 (555) 123-4567  ', '+1 (555) 123-4567', 'tel:+15551234567'];
        yield 'phone international 00 prefix' => [ContactType::PHONE, '00 49 30 123456', '00 49 30 123456', 'tel:+4930123456'];
        yield 'phone 8 digits minimum' => [ContactType::PHONE, '12345678', '12345678', 'tel:+12345678'];
        yield 'phone 15 digits maximum' => [ContactType::PHONE, '+123456789012345', '+123456789012345', 'tel:+123456789012345'];
        yield 'phone max 64 chars' => [ContactType::PHONE, $maxPhone, $maxPhone, 'tel:+12345678901234'];

        yield 'website plain https' => [ContactType::WEBSITE, 'https://example.com', 'https://example.com', 'https://example.com'];
        yield 'website uppercase scheme' => [
            ContactType::WEBSITE,
            '  HTTPS://Example.com/docs?lang=en#top  ',
            'https://Example.com/docs?lang=en#top',
            'https://Example.com/docs?lang=en#top',
        ];
        yield 'website max 2048 chars' => [ContactType::WEBSITE, $maxWebsite, $maxWebsite, $maxWebsite];

        yield 'telegram with at' => [ContactType::TELEGRAM, '@alice_dev', '@alice_dev', 'https://t.me/alice_dev'];
        yield 'telegram bare username' => [ContactType::TELEGRAM, '  alice_dev  ', '@alice_dev', 'https://t.me/alice_dev'];
        yield 'telegram url' => [ContactType::TELEGRAM, 'https://t.me/Alice_99', '@Alice_99', 'https://t.me/Alice_99'];
        yield 'telegram url trailing slash uppercase scheme and host' => [
            ContactType::TELEGRAM,
            'HTTPS://T.ME/alice_dev/',
            '@alice_dev',
            'https://t.me/alice_dev',
        ];
        yield 'telegram min 5 chars' => [ContactType::TELEGRAM, 'a1234', '@a1234', 'https://t.me/a1234'];
        yield 'telegram max 32 chars' => [ContactType::TELEGRAM, '@' . $maxTelegramUser, '@' . $maxTelegramUser, 'https://t.me/' . $maxTelegramUser];

        yield 'linkedin in path' => [ContactType::LINKEDIN, 'in/jane-doe', 'in/jane-doe', 'https://www.linkedin.com/in/jane-doe'];
        yield 'linkedin leading and trailing slashes' => [
            ContactType::LINKEDIN,
            '/IN/Jane.Doe_1/',
            'in/Jane.Doe_1',
            'https://www.linkedin.com/in/Jane.Doe_1',
        ];
        yield 'linkedin company path' => [ContactType::LINKEDIN, 'company/acme-inc', 'company/acme-inc', 'https://www.linkedin.com/company/acme-inc'];
        yield 'linkedin school path' => [
            ContactType::LINKEDIN,
            'school/example-university',
            'school/example-university',
            'https://www.linkedin.com/school/example-university',
        ];
        yield 'linkedin bare host url' => [
            ContactType::LINKEDIN,
            'https://linkedin.com/in/jane-doe',
            'in/jane-doe',
            'https://www.linkedin.com/in/jane-doe',
        ];
        yield 'linkedin www url trailing slash' => [
            ContactType::LINKEDIN,
            'HTTPS://WWW.LINKEDIN.COM/Company/acme-inc/',
            'company/acme-inc',
            'https://www.linkedin.com/company/acme-inc',
        ];
        yield 'linkedin max 100 char slug' => [
            ContactType::LINKEDIN,
            'in/' . $maxSlug,
            'in/' . $maxSlug,
            'https://www.linkedin.com/in/' . $maxSlug,
        ];

        yield 'github owner' => [ContactType::GITHUB, 'octocat', 'octocat', 'https://github.com/octocat'];
        yield 'github single char owner' => [ContactType::GITHUB, 'a', 'a', 'https://github.com/a'];
        yield 'github owner and repo' => [ContactType::GITHUB, 'my-org-1/my.repo_2', 'my-org-1/my.repo_2', 'https://github.com/my-org-1/my.repo_2'];
        yield 'github url owner trailing slash' => [ContactType::GITHUB, 'https://github.com/octocat/', 'octocat', 'https://github.com/octocat'];
        yield 'github www url owner and repo' => [
            ContactType::GITHUB,
            'HTTPS://WWW.GITHUB.COM/octocat/hello-world/',
            'octocat/hello-world',
            'https://github.com/octocat/hello-world',
        ];
        yield 'github max 39 char owner and 100 char repo' => [
            ContactType::GITHUB,
            $maxGitHubOwner . '/' . $maxSlug,
            $maxGitHubOwner . '/' . $maxSlug,
            'https://github.com/' . $maxGitHubOwner . '/' . $maxSlug,
        ];
    }

    #[DataProvider('validContactValues')]
    public function testNormalizeValueAndBuildHrefAcceptValidInputs(
        ContactType $type,
        string $raw,
        string $expectedStored,
        string $expectedHref,
    ): void {
        $normalized = $type->normalizeValue($raw);
        $this->assertSame($expectedStored, $normalized);
        $this->assertSame($expectedHref, $type->buildHref($normalized));
        $this->assertSame($expectedHref, $type->buildHref($raw));
    }

    /** @return iterable<string, array{ContactType, string}> */
    public static function invalidContactValues(): iterable
    {
        $tooLongEmail = str_repeat('a', 64) . '@' . str_repeat('b', 61) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 63) . '.com';
        $tooLongPhone = '+' . str_repeat(' ', 50) . '12345678901234';
        $tooLongWebsite = 'https://example.com/' . str_repeat('a', 2029);

        yield 'email empty' => [ContactType::EMAIL, ''];
        yield 'email spaces only' => [ContactType::EMAIL, '   '];
        yield 'email mailto prefix' => [ContactType::EMAIL, 'mailto:user@example.com'];
        yield 'email missing domain' => [ContactType::EMAIL, 'user@'];
        yield 'email bare domain' => [ContactType::EMAIL, 'example.com'];
        yield 'email multiline' => [ContactType::EMAIL, "user@example.com\nsecond"];
        yield 'email trailing newline' => [ContactType::EMAIL, "user@example.com\n"];
        yield 'email control char' => [ContactType::EMAIL, "user\x1f@example.com"];
        yield 'email delete char' => [ContactType::EMAIL, "user@example.com\x7f"];
        yield 'email null byte' => [ContactType::EMAIL, "user@example.com\0"];
        yield 'email 255 bytes' => [ContactType::EMAIL, $tooLongEmail];

        yield 'phone empty' => [ContactType::PHONE, ''];
        yield 'phone spaces only' => [ContactType::PHONE, '   '];
        yield 'phone tel prefix' => [ContactType::PHONE, 'tel:+15551234567'];
        yield 'phone letters' => [ContactType::PHONE, '+1 555 call me'];
        yield 'phone too few digits' => [ContactType::PHONE, '+1234567'];
        yield 'phone too many digits' => [ContactType::PHONE, '+1234567890123456'];
        yield 'phone multiline' => [ContactType::PHONE, "+15551234567\next 42"];
        yield 'phone control char' => [ContactType::PHONE, "+15551234567\r"];
        yield 'phone 65 chars' => [ContactType::PHONE, $tooLongPhone];

        yield 'website empty' => [ContactType::WEBSITE, ''];
        yield 'website spaces only' => [ContactType::WEBSITE, '   '];
        yield 'website http scheme' => [ContactType::WEBSITE, 'http://example.com'];
        yield 'website ftp scheme' => [ContactType::WEBSITE, 'ftp://example.com'];
        yield 'website mailto scheme' => [ContactType::WEBSITE, 'mailto:user@example.com'];
        yield 'website tel scheme' => [ContactType::WEBSITE, 'tel:+15551234567'];
        yield 'website bare domain' => [ContactType::WEBSITE, 'example.com'];
        yield 'website missing host' => [ContactType::WEBSITE, 'https://'];
        yield 'website inner space' => [ContactType::WEBSITE, 'https://example.com/my page'];
        yield 'website multiline' => [ContactType::WEBSITE, "https://example.com\nhttps://example.org"];
        yield 'website control char' => [ContactType::WEBSITE, "https://example.com/\tpath"];
        yield 'website 2049 chars' => [ContactType::WEBSITE, $tooLongWebsite];

        yield 'telegram empty' => [ContactType::TELEGRAM, ''];
        yield 'telegram too short 4 chars' => [ContactType::TELEGRAM, 'abcd'];
        yield 'telegram too long 33 chars' => [ContactType::TELEGRAM, 'a' . str_repeat('b', 32)];
        yield 'telegram leading digit' => [ContactType::TELEGRAM, '1abcd'];
        yield 'telegram leading underscore' => [ContactType::TELEGRAM, '_abcd'];
        yield 'telegram trailing underscore' => [ContactType::TELEGRAM, 'abcd_'];
        yield 'telegram double at' => [ContactType::TELEGRAM, '@@alice_dev'];
        yield 'telegram http scheme' => [ContactType::TELEGRAM, 'http://t.me/alice_dev'];
        yield 'telegram ftp scheme' => [ContactType::TELEGRAM, 'ftp://t.me/alice_dev'];
        yield 'telegram other host' => [ContactType::TELEGRAM, 'https://example.com/user'];
        yield 'telegram url with query' => [ContactType::TELEGRAM, 'https://t.me/alice_dev?start=1'];
        yield 'telegram url with fragment' => [ContactType::TELEGRAM, 'https://t.me/alice_dev#bio'];
        yield 'telegram url extra segment' => [ContactType::TELEGRAM, 'https://t.me/alice_dev/extra'];
        yield 'telegram url double trailing slash' => [ContactType::TELEGRAM, 'https://t.me/alice_dev//'];
        yield 'telegram url empty path' => [ContactType::TELEGRAM, 'https://t.me/'];
        yield 'telegram url port' => [ContactType::TELEGRAM, 'https://t.me:443/alice_dev'];
        yield 'telegram mailto value' => [ContactType::TELEGRAM, 'mailto:user@example.com'];
        yield 'telegram multiline' => [ContactType::TELEGRAM, "@alice_dev\n@bob_dev"];

        yield 'linkedin empty' => [ContactType::LINKEDIN, ''];
        yield 'linkedin unknown kind' => [ContactType::LINKEDIN, 'feed/update'];
        yield 'linkedin missing slug' => [ContactType::LINKEDIN, 'in/'];
        yield 'linkedin extra segment' => [ContactType::LINKEDIN, 'in/jane-doe/details'];
        yield 'linkedin single dot slug' => [ContactType::LINKEDIN, 'in/.'];
        yield 'linkedin double dot slug' => [ContactType::LINKEDIN, 'in/..'];
        yield 'linkedin 101 char slug' => [ContactType::LINKEDIN, 'in/' . str_repeat('a', 101)];
        yield 'linkedin double leading slash' => [ContactType::LINKEDIN, '//in/jane-doe'];
        yield 'linkedin double trailing slash' => [ContactType::LINKEDIN, 'in/jane-doe//'];
        yield 'linkedin http scheme' => [ContactType::LINKEDIN, 'http://www.linkedin.com/in/jane-doe'];
        yield 'linkedin other host' => [ContactType::LINKEDIN, 'https://example.com/in/jane-doe'];
        yield 'linkedin url with query' => [ContactType::LINKEDIN, 'https://www.linkedin.com/in/jane-doe?trk=1'];
        yield 'linkedin url with fragment' => [ContactType::LINKEDIN, 'https://www.linkedin.com/in/jane-doe#about'];
        yield 'linkedin bare query' => [ContactType::LINKEDIN, 'in/jane-doe?trk=1'];
        yield 'linkedin tel value' => [ContactType::LINKEDIN, 'tel:+15551234567'];
        yield 'linkedin multiline' => [ContactType::LINKEDIN, "in/jane-doe\ncompany/acme"];

        yield 'github empty' => [ContactType::GITHUB, ''];
        yield 'github double hyphen owner' => [ContactType::GITHUB, 'my--org'];
        yield 'github leading hyphen owner' => [ContactType::GITHUB, '-myorg'];
        yield 'github trailing hyphen owner' => [ContactType::GITHUB, 'myorg-'];
        yield 'github 40 char owner' => [ContactType::GITHUB, str_repeat('a', 40)];
        yield 'github single dot repo' => [ContactType::GITHUB, 'octocat/.'];
        yield 'github double dot repo' => [ContactType::GITHUB, 'octocat/..'];
        yield 'github 101 char repo' => [ContactType::GITHUB, 'octocat/' . str_repeat('a', 101)];
        yield 'github extra path segment' => [ContactType::GITHUB, 'owner/repo/issues'];
        yield 'github bare trailing slash' => [ContactType::GITHUB, 'octocat/'];
        yield 'github bare leading slash' => [ContactType::GITHUB, '/octocat'];
        yield 'github http scheme' => [ContactType::GITHUB, 'http://github.com/octocat'];
        yield 'github other host gitlab' => [ContactType::GITHUB, 'https://gitlab.com/owner'];
        yield 'github other host example' => [ContactType::GITHUB, 'https://example.com/user'];
        yield 'github url with query' => [ContactType::GITHUB, 'https://github.com/octocat?tab=repositories'];
        yield 'github url with fragment' => [ContactType::GITHUB, 'https://github.com/octocat#readme'];
        yield 'github url extra segment' => [ContactType::GITHUB, 'https://github.com/owner/repo/issues'];
        yield 'github url empty path' => [ContactType::GITHUB, 'https://github.com/'];
        yield 'github multiline' => [ContactType::GITHUB, "octocat\noctocat/repo"];
    }

    #[DataProvider('invalidContactValues')]
    public function testNormalizeValueAndBuildHrefRefuseInvalidInputs(ContactType $type, string $raw): void
    {
        try {
            $type->normalizeValue($raw);
            $this->fail('Expected normalizeValue() to refuse invalid input.');
        } catch (ValidationException $exception) {
            $this->assertNotSame('', trim($exception->getMessage()));
        }

        try {
            $type->buildHref($raw);
            $this->fail('Expected buildHref() to refuse invalid input.');
        } catch (ValidationException $exception) {
            $this->assertNotSame('', trim($exception->getMessage()));
        }
    }
}
