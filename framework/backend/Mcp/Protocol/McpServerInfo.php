<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Composer\InstalledVersions;
use Hilos\Core\Exception\LogicException;

/** How the server introduces itself to a client. */
final class McpServerInfo
{
    public const string NAME = 'hilos';

    /** Composer package that carries the framework. */
    private const string PACKAGE = 'anlide/hilos';

    /**
     * The version is the one Composer installed the framework at. The package is asked by name,
     * because the root package of an installation is the project and has a version of its own.
     *
     * @return array{name: string, version: string} Server name and framework version
     * @throws LogicException When Composer does not know the framework's version
     */
    public static function describe(): array
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getPrettyVersion(self::PACKAGE) : null;
        if ($version === null) {
            throw new LogicException('Composer reports no installed version of ' . self::PACKAGE . '.');
        }

        return ['name' => self::NAME, 'version' => $version];
    }
}
