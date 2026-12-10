<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\CustomTriggerDeliveryKey;
use Hilos\Database\PhpType;
use PHPUnit\Framework\TestCase;

/** Admits a physical key once per table and once per key, with no database. */
final class CustomTriggerDeliveryKeyTest extends TestCase
{
    /** Matching physical and Entity types need no boolean-domain confirmation. */
    public function testMatchingColumnTypesAreAdmitted(): void
    {
        $key = new CustomTriggerDeliveryKey([
            'id' => PhpType::INTEGER,
            'code' => PhpType::STRING,
            'day' => PhpType::DATE,
        ]);

        self::assertNull($key->typesRefusal([
            'id' => PhpType::INTEGER->value,
            'code' => PhpType::STRING->value,
            'day' => PhpType::DATE->value,
        ], false));
    }

    /** An integer column mapped as boolean is admitted once the loader confirmed 0 and 1. */
    public function testConfirmedBooleanDomainAdmitsAnIntegerColumn(): void
    {
        $key = new CustomTriggerDeliveryKey(['flag' => PhpType::INTEGER]);

        self::assertNull($key->typesRefusal(['flag' => PhpType::BOOLEAN->value], true));
    }

    /** The same boolean mapping without that confirmation names the column. */
    public function testUnconfirmedBooleanDomainNamesTheColumn(): void
    {
        $key = new CustomTriggerDeliveryKey(['flag' => PhpType::INTEGER]);

        self::assertSame(
            'boolean key column flag has no confirmed 0 and 1 domain',
            $key->typesRefusal(['flag' => PhpType::BOOLEAN->value], false),
        );
    }

    /** A different Entity type, a missing column, and a later mismatch each name the first unsuitable column. */
    public function testDifferentEntityTypeNamesTheFirstUnsuitableColumn(): void
    {
        $textId = new CustomTriggerDeliveryKey(['id' => PhpType::STRING]);
        self::assertSame(
            'key column id is mapped to an Entity type other than its physical type',
            $textId->typesRefusal(['id' => PhpType::INTEGER->value], true),
        );
        self::assertSame(
            'key column id is mapped to an Entity type other than its physical type',
            $textId->typesRefusal([], true),
        );

        $composite = new CustomTriggerDeliveryKey([
            'bucket' => PhpType::STRING,
            'code' => PhpType::INTEGER,
        ]);
        self::assertSame(
            'key column bucket is mapped to an Entity type other than its physical type',
            $composite->typesRefusal([
                'bucket' => PhpType::INTEGER->value,
                'code' => PhpType::STRING->value,
            ], true),
        );
        self::assertSame(
            'key column code is mapped to an Entity type other than its physical type',
            $composite->typesRefusal([
                'bucket' => PhpType::STRING->value,
                'code' => PhpType::STRING->value,
            ], true),
        );
    }

    /** An exact composite of an integer and a string is admitted. */
    public function testExactCompositeKeyIsAdmitted(): void
    {
        $key = new CustomTriggerDeliveryKey([
            'id' => PhpType::INTEGER,
            'code' => PhpType::STRING,
        ]);

        self::assertNull($key->valuesRefusal([
            'id' => PhpType::INTEGER->value,
            'code' => PhpType::STRING->value,
        ], [7, 'a']));
    }

    /** A shorter list, a longer list, and a map are not the physical key width. */
    public function testKeyShorterLongerOrNotAListIsRefusedForWidth(): void
    {
        $key = new CustomTriggerDeliveryKey([
            'id' => PhpType::INTEGER,
            'code' => PhpType::STRING,
        ]);
        $types = ['id' => PhpType::INTEGER->value, 'code' => PhpType::STRING->value];
        $width = 'key is not a list of the physical primary key width';

        self::assertSame($width, $key->valuesRefusal($types, [7]));
        self::assertSame($width, $key->valuesRefusal($types, [7, 'a', 1]));
        self::assertSame($width, $key->valuesRefusal($types, ['id' => 7, 'code' => 'a']));
    }

    /** A component that is not the PHP value of its Entity type is refused, without the value itself. */
    public function testComponentOfTheWrongPhpTypeIsRefused(): void
    {
        $value = 'key component is not an exact value of its mapped type';
        $integer = new CustomTriggerDeliveryKey(['id' => PhpType::INTEGER]);
        $integerTypes = ['id' => PhpType::INTEGER->value];
        self::assertSame($value, $integer->valuesRefusal($integerTypes, ['7']));
        self::assertSame($value, $integer->valuesRefusal($integerTypes, [7.0]));
        self::assertSame($value, $integer->valuesRefusal($integerTypes, [true]));

        $text = new CustomTriggerDeliveryKey(['code' => PhpType::STRING]);
        self::assertSame($value, $text->valuesRefusal(['code' => PhpType::STRING->value], [7]));

        $flag = new CustomTriggerDeliveryKey(['flag' => PhpType::INTEGER]);
        self::assertSame($value, $flag->valuesRefusal(['flag' => PhpType::BOOLEAN->value], [2]));
    }

    /** Boolean zero and one are the exact domain of a boolean key column. */
    public function testBooleanZeroAndOneAreAdmitted(): void
    {
        $key = new CustomTriggerDeliveryKey(['flag' => PhpType::INTEGER]);
        $types = ['flag' => PhpType::BOOLEAN->value];

        self::assertNull($key->valuesRefusal($types, [0]));
        self::assertNull($key->valuesRefusal($types, [1]));
    }

    /** A CHAR value shorter than its width, or ending in a space, depends on padding. */
    public function testShortOrTrailingSpaceCharIsRefusedForPadding(): void
    {
        $key = new CustomTriggerDeliveryKey(['code' => PhpType::STRING], ['code' => 4]);
        $types = ['code' => PhpType::STRING->value];
        $padding = 'CHAR key component depends on its padding mode';

        self::assertSame($padding, $key->valuesRefusal($types, ['ab']));
        self::assertSame($padding, $key->valuesRefusal($types, ['abc ']));
    }

    /** A non-string in a CHAR column fails the type check, which runs before padding. */
    public function testNonStringCharComponentIsRefusedAsAValue(): void
    {
        $key = new CustomTriggerDeliveryKey(['code' => PhpType::STRING], ['code' => 4]);

        self::assertSame(
            'key component is not an exact value of its mapped type',
            $key->valuesRefusal(['code' => PhpType::STRING->value], [7]),
        );
    }
}
