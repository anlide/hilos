<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos;

use Demo\OnlineTesting\Agents\Hilos\UserAgent;
use Demo\OnlineTesting\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileDataPage;

/**
 * Online Testing binding of the framework current-user personal-data page.
 *
 * Served by the person's own agent, which takes the common profile sections from its memory and
 * reads the person's export state; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileDataPage extends AbstractHilosProfileDataPage
{
}
