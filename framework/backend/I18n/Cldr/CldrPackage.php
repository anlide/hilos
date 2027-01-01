<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

/**
 * npm packages that together form one Unicode CLDR JSON release.
 */
enum CldrPackage: string
{
    case Core = 'cldr-core';
    case LocaleNames = 'cldr-localenames-full';
    case Numbers = 'cldr-numbers-full';

    /**
     * Returns all CLDR packages in the fixed fetch and validation order.
     *
     * @return list<self> Packages in fixed order
     */
    public static function ordered(): array
    {
        return [
            self::Core,
            self::LocaleNames,
            self::Numbers,
        ];
    }

    /**
     * Whether this package must declare a matching peerDependencies entry for cldr-core.
     *
     * @return bool False for cldr-core, true for dependent packages
     */
    public function requiresCorePeer(): bool
    {
        return $this !== self::Core;
    }
}
