<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\View\Item;

use Hilos\Database\Entity\Item\User as EntityUser;
use Hilos\Database\Object\Item\User as ObjectUser;
use Hilos\Database\View\Item\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testViewKeepsActivityMillisecondsAndPreservesObjectStorageAndSerializationFlags(): void
    {
        foreach ([[null, null], [0, 0], [1790762400123, 1790762400123], [-1234, -1234]] as [$stored, $moment]) {
            $object = ObjectUser::fromEntity(EntityUser::fromRow([
                'id' => 7,
                'name' => 'Ann',
                'admin' => true,
                'last_activity' => $stored,
                'theme_pick_initialized' => false,
            ]));
            $user = new User($object);
            $object->lastActivity = $stored;

            $this->assertSame($stored, $object->lastActivity);
            $this->assertSame($stored, $object->toArray()[ObjectUser::lastActivity]);
            $this->assertSame($moment, $user->lastActivity);
            $expected = $object->toArray();
            $expected[ObjectUser::lastActivity] = $moment;
            $this->assertSame($expected, $user->toArray());
            $this->assertSame($expected, $user->toArray(false, false, true, true, true));
            unset($expected[ObjectUser::id]);
            $this->assertSame($expected, $user->toArray(false, false));
        }
    }

    public function testViewExposesLanguageIdAndLocaleId(): void
    {
        $object = ObjectUser::fromEntity(EntityUser::fromRow([
            'id' => 7,
            'name' => 'Ann',
            'admin' => true,
            'theme_pick_initialized' => false,
            'language_id' => 3,
            'locale_id' => 42,
        ]));
        $user = new User($object);

        $this->assertSame(3, $user->languageId);
        $this->assertSame(42, $user->localeId);
        $this->assertSame(3, $object->languageId);
        $this->assertSame(42, $object->localeId);
    }
}
