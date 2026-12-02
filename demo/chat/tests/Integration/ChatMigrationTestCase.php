<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;

/** Runs destructive migration ranges on a fresh pair at the current project level. */
abstract class ChatMigrationTestCase extends IntegrationTestCase
{
    private ?ChatDatabasePair $pair = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open($this->rootPassword());
        $this->pair->migrateProject(seed: true);
    }

    protected function tearDown(): void
    {
        TriggerFixtureState::cleanUp(
            fn () => $this->pair?->close(),
            fn () => $this->pair?->close(),
            fn () => parent::tearDown(),
        );
    }
}
