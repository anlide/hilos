<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Pages\Hilos;

use Demo\FileGalleryManager\Agents\Hilos\UserAgent;
use Demo\FileGalleryManager\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileDataPage;

/**
 * File Gallery Manager binding of the framework current-user personal-data page.
 *
 * Served by the person's own agent, which takes the common profile sections from its memory and
 * reads the person's export state; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileDataPage extends AbstractHilosProfileDataPage
{
}
