<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Hilos;
use Throwable;

/** Stands in for the administrator lookup and records whose rights were asked for. */
final class McpRightsBrowser extends BrowserContext
{
    /** @var list<int> User ids the rights were asked for, in call order */
    public array $askedUserIds = [];

    /** @var Throwable|null Failure of the lookup, or null while it answers */
    public ?Throwable $failure = null;

    /** @param list<int> $administratorIds Users who are administrators now */
    public function __construct(public array $administratorIds)
    {
        parent::__construct();
    }

    /**
     * Mounts the lookup under the project facade already bound, so the binding outlives the test unchanged.
     *
     * @param int ...$administratorIds Users who are administrators
     * @return self Mounted lookup, cleared by Hilos::resetBrowser()
     */
    public static function mount(int ...$administratorIds): self
    {
        $browser = new self(array_values($administratorIds));
        Hilos::appClass()::initBrowser($browser);

        return $browser;
    }

    /**
     * @param int $userId Asked user
     * @return bool Whether the user is an administrator now
     */
    public function isAdmin(int $userId): bool
    {
        $this->askedUserIds[] = $userId;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return in_array($userId, $this->administratorIds, true);
    }
}
