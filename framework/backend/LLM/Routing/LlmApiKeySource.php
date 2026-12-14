<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

/** Source of the API key attached to a resolved profile. */
enum LlmApiKeySource
{
    case ENV;
    case DATABASE;
}
