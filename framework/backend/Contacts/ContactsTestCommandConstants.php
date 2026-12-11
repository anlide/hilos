<?php

declare(strict_types=1);

namespace Hilos\Contacts;

use Hilos\Constants\CliCommands;

/**
 * Payload and reply keys shared by the contacts test CLI commands and the contacts library.
 *
 * Covers {@see CliCommands::CONTACTS_TEST_BLOCK_CREATE},
 * {@see CliCommands::CONTACTS_TEST_BLOCK_CLEAR},
 * {@see CliCommands::CONTACTS_TEST_CONTACT_CREATE}, and
 * {@see CliCommands::CONTACTS_TEST_CONTACT_CLEAR}.
 */
final class ContactsTestCommandConstants
{
    public const string FIELD_ID = 'id';
    public const string FIELD_BLOCK_ID = 'blockId';
    public const string FIELD_TITLE = 'title';
    public const string FIELD_DESCRIPTION = 'description';
    public const string FIELD_POSITION = 'position';
    public const string FIELD_TYPE = 'type';
    public const string FIELD_LABEL = 'label';
    public const string FIELD_VALUE = 'value';
    public const string FIELD_VISIBLE = 'visible';
    public const string FIELD_DELETED = 'deleted';
    public const string FIELD_DELETED_IDS = 'deletedIds';
}
