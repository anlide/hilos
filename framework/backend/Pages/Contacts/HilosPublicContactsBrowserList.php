<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\Contact;
use Hilos\Database\Object\Item\ContactBlock;

/**
 * Live guest list of visible contacts with their owning contact blocks joined by anchor field.
 *
 * The project registers this framework list in BROWSER_LISTS and binds BINDING in PAGE_LISTS
 * for the public contacts page ({@see AbstractHilosPublicContactsPage}, which declares it in
 * REQUIRED_LISTS).
 *
 * One item per visible contact row: hidden contacts never satisfy the anchor WHERE filter, and
 * contact blocks without any visible contact never appear in snapshots or deltas because blocks
 * are joined strictly through each visible contact's blockId ({@see BrowserSourceConfig::anchorFieldJoin()}).
 * The computed `icon` and `href` fields are assembled on the server from each contact's closed type
 * and normalized value, and both are marked not personal alongside the non-personal DB columns.
 */
final class HilosPublicContactsBrowserList
{
    public const string LIST = 'hilosPublicContacts';

    /** The PAGE_LISTS binding of the list: the public list takes no route or runtime params. */
    public const array BINDING = [];

    /** Computed Bootstrap Icons class name derived from the contact's closed type. */
    public const string FIELD_ICON = 'icon';

    /** Computed normalized URI assembled on the server from the contact's type and value. */
    public const string FIELD_HREF = 'href';

    public const array DB_CONTACTS = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::contacts,
    ];

    public const array DB_CONTACT_BLOCKS = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::contactBlocks,
    ];

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [
            self::DB_CONTACTS,
            self::DB_CONTACT_BLOCKS,
        ],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::DB_CONTACTS,
                BrowserListFieldKey::ITEM_KEY => Contact::id,
                BrowserListFieldKey::WHERE => [
                    Contact::visible => true,
                ],
                BrowserListFieldKey::FIELDS => [
                    Contact::id,
                    Contact::blockId,
                    Contact::type,
                    Contact::label,
                    Contact::value,
                    Contact::position,
                ],
                BrowserListFieldKey::COMPUTED => [
                    self::FIELD_ICON,
                    self::FIELD_HREF,
                ],
                BrowserListFieldKey::NOT_PERSONAL => [
                    self::FIELD_ICON,
                    self::FIELD_HREF,
                ],
            ],
            [
                BrowserListFieldKey::SOURCE => self::DB_CONTACT_BLOCKS,
                BrowserListFieldKey::VIA => [
                    ContactBlock::id => Contact::blockId,
                ],
                BrowserListFieldKey::FIELDS => [
                    ContactBlock::id,
                    ContactBlock::title,
                    ContactBlock::description,
                    ContactBlock::position,
                ],
                BrowserListFieldKey::TRIGGERS => [
                    ContactBlock::title,
                    ContactBlock::description,
                    ContactBlock::position,
                ],
            ],
        ],
    ];
}
