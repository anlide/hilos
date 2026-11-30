<?php

declare(strict_types=1);

namespace Hilos\Database\Settings\Validation;

/**
 * Checks the submitted form before the settings write gate normalizes it.
 *
 * The accepted value still passes the declared type check before storage.
 */
interface RawSettingValueRuleInterface extends SettingValueRuleInterface
{
}
