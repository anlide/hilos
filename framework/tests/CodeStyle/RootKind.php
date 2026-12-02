<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle;

use Hilos\Tests\CodeStyle\Rule\AgentSignalPayloadRule;
use Hilos\Tests\CodeStyle\Rule\CollectionItemNarrowingRule;
use Hilos\Tests\CodeStyle\Rule\CollectionObjectListRule;
use Hilos\Tests\CodeStyle\Rule\CollectionSqlReadRule;
use Hilos\Tests\CodeStyle\Rule\CronNamespaceRule;
use Hilos\Tests\CodeStyle\Rule\ErrorSuppressionRule;
use Hilos\Tests\CodeStyle\Rule\FsSeamRule;
use Hilos\Tests\CodeStyle\Rule\MagicRepeatRule;
use Hilos\Tests\CodeStyle\Rule\Page404FactoryRule;
use Hilos\Tests\CodeStyle\Rule\RandomSourceRule;
use Hilos\Tests\CodeStyle\Rule\TruthSourceClaimRule;
use Hilos\Tests\CodeStyle\Rule\WiringRefusalSwallowedRule;

/**
 * What the code under a scanned root is, and therefore which rules judge it.
 *
 * The kind states a property of the code, never the name of the directory holding
 * it: the rules withheld below judge code that runs for real, and a suite is
 * allowed what production is not — suppressing a warning while it arranges the
 * failure it is about to assert, opening by hand the file whose refusal it stages
 * rather than taking the seam that would raise on it, repeating one number across
 * a dozen assertions where a constant would hide from the reader the very value
 * under test, drawing throwaway tokens and names from the tolerant axis of the
 * random helper, which it also has to call in order to check it, and laying a
 * claim of ownership down by hand, because an agent a test starts outside
 * `WorkerManager` gets nothing from the declaration on its class. A suite also
 * declares a cron rule of either origin, to pin the reserved-name refusal and
 * the framework form.
 *
 * A rule cannot tell the two apart on its own: it is handed the path relative to
 * the scanned root, so `framework/tests/Unit/X.php` reaches it as `Unit/X.php` and
 * reads exactly like a backend file. The kind is declared next to the root, in
 * {@see ScannedRoots}, and is the whole answer to how a root earns its rule set.
 */
enum RootKind
{
    /** Code that runs in production, or that decides a run of it, judged by every rule. */
    case Production;

    /** A test suite, judged by every rule except those declared production-only below. */
    case Suite;

    /**
     * Production code that runs as a PHP process of its own, outside every Hilos
     * manager: it loads no framework class and installs no warning handler, so the
     * false result of a failing path primitive reaches the code that checks it, and
     * `Hilos\Fs` is not there to call. FS-SEAM withholds its third sign for this kind.
     * A standalone script also has no page subscriptions to serve.
     */
    case Standalone;

    /**
     * Rules that judge production code only. They are named here, beside the kinds,
     * rather than in the guard test: the kind is the property they are withheld by,
     * and a list kept anywhere else would be a second place to remember.
     *
     * @var array<int, string>
     */
    private const array PRODUCTION_ONLY_RULES = [
        AgentSignalPayloadRule::ID,
        Page404FactoryRule::ID,
        CollectionObjectListRule::ID,
        CollectionSqlReadRule::ID,
        CollectionItemNarrowingRule::ID,
        ErrorSuppressionRule::ID,
        FsSeamRule::ID,
        RandomSourceRule::ID,
        MagicRepeatRule::ID,
        WiringRefusalSwallowedRule::ID,
        TruthSourceClaimRule::ID,
        CronNamespaceRule::ID,
    ];

    /**
     * @param string $ruleId Id of the rule about to be applied
     * @return bool True when a root of this kind is judged by that rule
     */
    public function allows(string $ruleId): bool
    {
        return match ($this) {
            self::Production => true,
            self::Standalone => $ruleId !== Page404FactoryRule::ID,
            self::Suite => !in_array($ruleId, self::PRODUCTION_ONLY_RULES, true),
        };
    }
}
