<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Library;

use Hilos\Auth\Library\ConnectingTabs;
use PHPUnit\Framework\TestCase;

final class ConnectingTabsTest extends TestCase
{
    private const float ACCEPTED_AT = 100.0;
    private const float DEADLINE = 160.0;

    public function testATokenNamesItsOwnTabsAndNoOthers(): void
    {
        $tabs = new ConnectingTabs();
        $this->accept($tabs, 'tab-a', 'token-1');
        $this->accept($tabs, 'tab-b', 'token-2');
        $this->accept($tabs, 'tab-c', 'token-1');

        self::assertSame(['tab-a', 'tab-c'], $tabs->acceptKeysOf('token-1', self::ACCEPTED_AT));
        self::assertSame(['tab-b'], $tabs->acceptKeysOf('token-2', self::ACCEPTED_AT));
        self::assertSame([], $tabs->acceptKeysOf('token-3', self::ACCEPTED_AT));

        $tabs->told('tab-a', 'token-3');
        $tabs->told('tab-unknown', 'token-3');
        self::assertSame(['tab-c'], $tabs->acceptKeysOf('token-1', self::ACCEPTED_AT));
        self::assertSame(['tab-a'], $tabs->acceptKeysOf('token-3', self::ACCEPTED_AT));
    }

    public function testARowOnAnEarlierTokenLeavesTheTabAndARowOnTheLastOneLetsItGo(): void
    {
        $tabs = new ConnectingTabs();
        $this->accept($tabs, 'tab-a', 'token-1');
        $this->accept($tabs, 'tab-b', 'token-1');
        $tabs->told('tab-a', 'token-2');

        $tabs->rowArrived('tab-a', 'token-1');
        self::assertSame('token-2', $tabs->find('tab-a', self::ACCEPTED_AT)?->sessionToken);

        $tabs->rowArrived('tab-a', 'token-2');
        self::assertNull($tabs->find('tab-a', self::ACCEPTED_AT));
        self::assertNotNull($tabs->find('tab-b', self::ACCEPTED_AT));
    }

    public function testADeletedRowLetsItsTabGoWhateverTheToken(): void
    {
        $tabs = new ConnectingTabs();
        $this->accept($tabs, 'tab-a', 'token-1');
        $this->accept($tabs, 'tab-b', 'token-1');
        $tabs->told('tab-a', 'token-2');

        $tabs->forget('tab-a');

        self::assertNull($tabs->find('tab-a', self::ACCEPTED_AT));
        self::assertSame(['tab-b'], $tabs->acceptKeysOf('token-1', self::ACCEPTED_AT));
    }

    public function testATabIsForgottenAtItsDeadlineAndANewTokenDoesNotMoveIt(): void
    {
        $tabs = new ConnectingTabs();
        $this->accept($tabs, 'tab-a', 'token-1');
        $this->accept($tabs, 'tab-b', 'token-1', self::ACCEPTED_AT + 1.0);
        $tabs->told('tab-a', 'token-2');

        self::assertNotNull($tabs->find('tab-a', self::DEADLINE - 0.001));
        self::assertNull($tabs->find('tab-a', self::DEADLINE));
        self::assertSame([], $tabs->acceptKeysOf('token-2', self::DEADLINE));
        self::assertSame(['tab-b'], $tabs->acceptKeysOf('token-1', self::DEADLINE));
        self::assertSame([], $tabs->acceptKeysOf('token-1', self::DEADLINE + 1.0));
    }

    public function testATabKeepsTheThreeValuesOfItsOwnHandshake(): void
    {
        $tabs = new ConnectingTabs();
        $tabs->accept('tab-a', 'token-1', 'uk-UA,uk;q=0.9', 'UA', 'https://uk.example.test', self::ACCEPTED_AT);
        $tabs->accept('tab-b', 'token-1', null, null, null, self::ACCEPTED_AT);
        $tabs->told('tab-a', 'token-2');

        $tab = $tabs->find('tab-a', self::ACCEPTED_AT);
        self::assertSame('uk-UA,uk;q=0.9', $tab?->acceptLanguage);
        self::assertSame('UA', $tab->connectionCountry);
        self::assertSame('https://uk.example.test', $tab->pageOrigin);

        $silent = $tabs->find('tab-b', self::ACCEPTED_AT);
        self::assertNotNull($silent);
        self::assertNull($silent->acceptLanguage);
        self::assertNull($silent->connectionCountry);
        self::assertNull($silent->pageOrigin);
    }

    /**
     * @param ConnectingTabs $tabs Memory under test
     * @param string $acceptKey Accept key of the tab
     * @param string $sessionToken Token the tab is told
     * @param float $now Moment its handshake is accepted
     */
    private function accept(ConnectingTabs $tabs, string $acceptKey, string $sessionToken, float $now = self::ACCEPTED_AT): void
    {
        $tabs->accept($acceptKey, $sessionToken, null, null, null, $now);
    }
}
