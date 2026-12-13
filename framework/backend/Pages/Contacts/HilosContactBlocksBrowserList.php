<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\ContactBlock;

/**
 * Live admin list of every contact block, including blocks with zero or only hidden contacts.
 *
 * Projects register this framework list in BROWSER_LISTS and bind BINDING in PAGE_LISTS
 * for the admin contacts page ({@see AbstractHilosContactsPage}, which declares it in
 * REQUIRED_LISTS). All projected columns are non-personal on {@see ContactBlock}, so
 * admin-view-mode viewers receive every block without masking.
 */
final class HilosContactBlocksBrowserList
{
    public const string LIST = 'hilosContactBlocks';

    /** The PAGE_LISTS binding of the list: the admin blocks list takes no route or runtime params. */
    public const array BINDING = [];

    public const array DB_CONTACT_BLOCKS = [
        BrowserSourceKey::TYPE => BrowserSourceType::DB,
        BrowserSourceKey::KEY => HilosDbContext::contactBlocks,
    ];

    public const array BROWSER = [
        BrowserListConfigKey::SOURCES => [
            self::DB_CONTACT_BLOCKS,
        ],
        BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => self::DB_CONTACT_BLOCKS,
                BrowserListFieldKey::ITEM_KEY => ContactBlock::id,
                BrowserListFieldKey::FIELDS => [
                    ContactBlock::id,
                    ContactBlock::title,
                    ContactBlock::description,
                    ContactBlock::position,
                ],
            ],
        ],
    ];
}
