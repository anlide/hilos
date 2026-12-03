<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Hilos;

/**
 * Integration coverage for normalized event DbItem bridge properties.
 */
final class EventBridgePropertiesTest extends IntegrationTestCase
{
    public function testMessageEventExposesDetailAndAuthorBridges(): void
    {
        $this->installProjectTriggers();
        Hilos::$db->events->actions->deleteAll();
        $bot = null;

        try {
            $user = Hilos::$db->users->actions->createWithName('User');
            $bot = Hilos::$db->bots->actions->create('Bridge Bot', active: false);
            $this->assertNotNull($user->id);
            $this->assertNotNull($bot->id);

            $userEvent = Hilos::$db->events->actions->addMessage('user bridge', userId: $user->id);
            $botEvent = Hilos::$db->events->actions->addMessage('bot bridge', botId: $bot->id);

            $userMessage = $userEvent->eventMessage;
            $this->assertNotNull($userMessage);
            $this->assertSame($userEvent->id, $userMessage->event?->id);
            $this->assertSame($user->id, $userMessage->authorUser?->id);
            $this->assertNull($userMessage->authorBot);
            $this->assertSame(0, count($userMessage->attachments));

            $botMessage = $botEvent->eventMessage;
            $this->assertNotNull($botMessage);
            $this->assertSame($botEvent->id, $botMessage->event?->id);
            $this->assertSame($bot->id, $botMessage->authorBot?->id);
            $this->assertNull($botMessage->authorUser);
        } finally {
            Hilos::$db->events->actions->deleteAll();

            if ($bot?->id !== null && isset(Hilos::$db->bots[$bot->id])) {
                Hilos::$db->bots[$bot->id]->actions->delete();
            }
        }
    }

    public function testRegistrationEventExposesDetailAndUserBridges(): void
    {
        Hilos::$db->events->actions->deleteAll();

        try {
            $user = Hilos::$db->users->actions->createWithName('User');
            $this->assertNotNull($user->id);
            $event = Hilos::$db->events->actions->addUserRegistered($user->id);

            $registration = $event->eventUserRegistration;
            $this->assertNotNull($registration);
            $this->assertSame($event->id, $registration->event?->id);
            $this->assertSame($user->id, $registration->targetUser?->id);
            $this->assertNull($event->eventMessage);
            $this->assertNull($event->userRename);
        } finally {
            Hilos::$db->events->actions->deleteAll();
        }
    }

    public function testRenameEventExposesTheJournalRowItShows(): void
    {
        Hilos::$db->events->actions->deleteAll();

        try {
            $targetUser = Hilos::$db->users->actions->createWithName('User');
            $actorUser = Hilos::$db->users->actions->createWithName('User');
            $this->assertNotNull($targetUser->id);
            $this->assertNotNull($actorUser->id);
            $row = Hilos::$db->userRenames->actions->add($targetUser->id, $actorUser->id, 'Old Name', 'New Name');
            $event = $this->feedLineFor($row);

            $this->assertSame(ChatEventType::USER_RENAMED_BY_ADMIN->value, $event->type);
            $rename = $event->userRename;
            $this->assertNotNull($rename);
            $this->assertSame($row->id, $rename->id);
            $this->assertSame($event->id, $rename->eventId);
            $this->assertSame($event->id, $rename->event?->id);
            $this->assertSame($targetUser->id, $rename->userId);
            $this->assertSame($actorUser->id, $rename->renamedByUserId);
            $this->assertNull($event->eventMessage);
            $this->assertNull($event->eventUserRegistration);
        } finally {
            Hilos::$db->events->actions->deleteAll();
        }
    }
}
