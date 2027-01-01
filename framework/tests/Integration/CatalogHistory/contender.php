<?php

declare(strict_types=1);

use Hilos\Tests\Integration\CatalogHistory\CatalogHistoryContenderProcess;
use Hilos\Tests\Integration\CatalogHistory\CatalogHistoryPhysicalCarrier;
use PHPUnit\Framework\Assert;

require_once dirname(__DIR__, 3) . '/backend/Bootstrap/phpunit.php';
require_once __DIR__ . '/CatalogHistoryCommitDriver.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$variant = CatalogHistoryPhysicalCarrier::requestedVariant();
Assert::assertNotNull($variant, 'The contender needs an explicit physical variant.');
CatalogHistoryContenderProcess::serve(CatalogHistoryPhysicalCarrier::selected($variant));
