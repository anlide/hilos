<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use PHPUnit\Event\Facade;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\TestRunner\IssueFilter;
use PHPUnit\TestRunner\TestResult\Collector;
use PHPUnit\TestRunner\TestResult\TestResult;
use PHPUnit\TextUI\Configuration\Registry;
use ReflectionProperty;

/** Runs a fixture case inside a running test through the installed PHPUnit runner and collects its events apart. */
final class IsolatedCaseRun
{
    /**
     * PHPUnit 11 replaced the old mutable TestResult argument with an event collector.
     * Isolate those events so deliberate red fixture cases cannot fail the enclosing suite.
     *
     * @param TestCase $case Actual test case to run
     * @return TestResult Result collected from its ordinary run() lifecycle
     */
    public static function run(TestCase $case): TestResult
    {
        $facadeProperty = new ReflectionProperty(Facade::class, 'instance');
        $previousFacade = $facadeProperty->getValue();
        $previousAssertions = Assert::getCount();
        $handler = ErrorHandler::instance();
        $handlerWasEnabled = new ReflectionProperty($handler, 'enabled')->getValue($handler);
        $handler->disable();
        $facade = new Facade();
        $facadeProperty->setValue(null, $facade);
        $collector = new Collector($facade, new IssueFilter(Registry::get()->source()));
        $facade->seal();
        try {
            $case->run();
        } finally {
            $facadeProperty->setValue(null, $previousFacade);
            new ReflectionProperty(Assert::class, 'count')->setValue(null, $previousAssertions);
            if ($handlerWasEnabled) {
                $handler->enable();
            }
        }

        return $collector->result();
    }

    /**
     * @param TestResult $result Collected fixture result
     * @return string Every error/failure message, including simultaneous primary and cleanup failures
     */
    public static function messages(TestResult $result): string
    {
        $messages = [];
        foreach ([...$result->testFailedEvents(), ...$result->testErroredEvents()] as $event) {
            $messages[] = $event->throwable()->asString();
        }

        return implode("\n", $messages);
    }
}
