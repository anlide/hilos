<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\Contact;

/**
 * Live admin list of every contact, including hidden contacts (`visible = false`).
 *
 * Projects register this framework list in BROWSER_LISTS and bind BINDING in PAGE_LISTS
 * for the admin contacts page ({@see AbstractHilosContactsPage}, which declares it in
 * REQUIRED_LISTS). The computed `icon`, `href`, and `typeLabel` fields are assembled on
 * the server from each contact's closed type and normalized value, and all three are marked
 * not personal alongside the non-personal DB columns so admin-view-mode viewers receive them
 * without masking.
 */
final class HilosAdminContactsBrowserList
{
    public const string LIST = 'hilosAdminContacts';

    /** The PAGE_LISTS binding of the list: the admin contacts list takes no route or runtime params. */
    public const array BINDING = [];

    /** Computed Bootstrap Icons class name derived from the contact's closed type. */
    public const string FIELD_ICON = 'icon';

    /** Computed normalized URI assembled on the server from the contact's type and value. */
    public const string FIELD_HREF = 'href';

    /** Computed human-readable label derived from the contact's closed type. */
    public const string FIELD_TYPE_LABEL = 'typeLabel';

    public const array DB_CONTACTS = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::contacts,
    ];

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [
            self::DB_CONTACTS,
        ],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::DB_CONTACTS,
                BrowserListFieldKey::ITEM_KEY => Contact::id,
                BrowserListFieldKey::FIELDS => [
                    Contact::id,
                    Contact::blockId,
                    Contact::type,
                    Contact::label,
                    Contact::value,
                    Contact::position,
                    Contact::visible,
                ],
                BrowserListFieldKey::COMPUTED => [
                    self::FIELD_ICON,
                    self::FIELD_HREF,
                    self::FIELD_TYPE_LABEL,
                ],
                BrowserListFieldKey::NOT_PERSONAL => [
                    self::FIELD_ICON,
                    self::FIELD_HREF,
                    self::FIELD_TYPE_LABEL,
                ],
            ],
        ],
    ];
}
