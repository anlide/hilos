<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Constants\CliCommands;

/**
 * Payload and reply keys of the i18n test commands.
 *
 * {@see CliCommands::I18N_TEST_CONNECTION_COUNTRY} is answered by the sessions library,
 * which looks up a connection's country. {@see CliCommands::I18N_TEST_CATALOG_DUE} is
 * answered by the catalog update agent. The other names are answered by the i18n library.
 * {@see self::FIELD_DEFAULT_LOCALE} is a key of {@see CliCommands::I18N_TEST_COUNTRY_SET}.
 */
final class I18nTestCommandConstants
{
    /** @var string Request and reply key: language code */
    public const string FIELD_CODE = 'code';

    /** @var string Request and reply key: whether the row is enabled */
    public const string FIELD_ENABLED = 'enabled';

    /** @var string Request and reply key: the substituted connection country, null when none is set */
    public const string FIELD_COUNTRY = 'country';

    /** @var string Reply key: the country the substitute replaced, null when none was set */
    public const string FIELD_PREVIOUS = 'previous';

    /** @var string Request and reply key of test:i18n:country:set: the default locale, null when none */
    public const string FIELD_DEFAULT_LOCALE = 'defaultLocale';

    /** @var string Reply key of test:i18n:catalog:due: the due moment before the command, epoch milliseconds, or null */
    public const string FIELD_PREVIOUS_DUE_AT = 'previousDueAt';

    /** @var string Reply key of test:i18n:catalog:due: the due moment after the command, epoch milliseconds */
    public const string FIELD_NEXT_DUE_AT = 'nextDueAt';

    public const string FIELD_ID = 'id';
    public const string FIELD_NATIVE_NAME = 'nativeName';
    public const string FIELD_RTL = 'rtl';
    public const string FIELD_CURRENCY_SYMBOL = 'currencySymbol';
    public const string FIELD_CURRENCY_CODE = 'currencyCode';
    public const string FIELD_LANGUAGE_ID = 'languageId';
    public const string FIELD_COUNTRY_ID = 'countryId';
    public const string FIELD_LANGUAGES = 'languages';
    public const string FIELD_COUNTRIES = 'countries';
    public const string FIELD_LOCALES = 'locales';
    public const string FIELD_OWN = 'own';
    public const string FIELD_MANUAL = 'manual';
    public const string FIELD_RESERVED = 'reserved';
}
