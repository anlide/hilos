<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use ErrorException;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\LLM\ClientFactory;
use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\LLM\Contract\AsyncChatLLMWithCallContextInterface;
use Hilos\LLM\Contract\AsyncChatLLMWithDeadlineInterface;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Exception\LLMException;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmApiKeySource;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Log\AgentLogStream;
use Hilos\Log\DaemonLogAddress;
use Hilos\Utils\Logger;
use SensitiveParameter;

/**
 * LlmPingCommand - resolve an LLM profile and optionally probe its endpoint.
 *
 * An operator-facing command (not a {@see TestOnlyCommand}: it must work on a real
 * install) that answers two questions about a running install: what an LLM profile
 * resolves to, and whether that endpoint actually answers. Resolution goes through
 * {@see LlmRouter} so the answer is exactly what an agent would
 * get; the probe runs one minimal chat request inside the CLI process with its own
 * tick() loop, so it works even when the daemon is down — but it reports the CLI
 * process's environment, not the daemon container's.
 */
class LlmPingCommand implements CommandInterface
{
    /** @var list<string> Option names this command reads, without the leading dashes */
    public const array OPTIONS = [
        self::OPTION_PROBE,
    ];

    /** @var int Column width the resolution labels are padded to */
    private const int LABEL_WIDTH = 10;

    /** @var int Reply snippet length printed after a successful probe */
    private const int REPLY_SNIPPET_LEN = 80;

    /** @var int Token cap for the probe request (a ping needs almost none) */
    private const int PROBE_MAX_TOKENS = 8;

    /** @var string Option flag: also send one minimal chat request */
    private const string OPTION_PROBE = 'probe';

    /** Agent stream used for probes run in the CLI process. */
    private const string PROBE_LOG_AGENT_ID = 'llm-ping';

    /**
     * Returns command name for CLI routing.
     *
     * @return string Command name (llm:ping)
     */
    public function getName(): string
    {
        return CliCommands::LLM_PING;
    }

    /**
     * Declares the departure: this reading happens in the CLI process, for the reason it names.
     *
     * @return CommandExecution Where this command's work happens
     */
    public function execution(): CommandExecution
    {
        return CommandExecution::cliRead(
            'probes the provider of an installation whose daemon did not start, which is when the answer is wanted',
        );
    }

    /**
     * Returns short command description for help listing.
     *
     * @return string One-line description
     */
    public function getDescription(): string
    {
        return 'Resolve an LLM profile and optionally probe its endpoint';
    }

    /**
     * Returns full help text with usage and examples.
     *
     * @return string Multi-line help text
     */
    public function getHelp(): string
    {
        return <<<HELP
Command: llm:ping [profile] [--probe]

Description:
  Answer two questions about a running install: what an LLM profile resolves to,
  and whether that endpoint actually answers. With no argument, lists the catalog
  profile keys. With a profile, prints the env baseline and the effective
  resolution, including the API key fingerprint and its source.
  --probe also sends one minimal chat request and reports latency and the start of
  the reply. The api key itself is never printed. Runs inside the CLI process, so
  it works when the daemon is down, but it reports the CLI process's environment,
  not the daemon container's.

Arguments:
  profile    Catalog profile key to resolve (e.g. default)

Options:
  --probe    Also send one minimal chat request to the resolved endpoint

Usage:
  php cli.php llm:ping
  php cli.php llm:ping default
  php cli.php llm:ping default --probe
HELP;
    }

    /**
     * Execute llm:ping command.
     *
     * @param array<string, mixed> $options Parsed options (--probe flag)
     * @param list<string> $args Positional args; the first is the profile key
     * @return int Exit code (0 on success)
     */
    public function execute(array $options, array $args): int
    {
        $router = Hilos::$llm;
        if ($router === null) {
            echo "Error: LLM router is not available\n";
            return ExitCode::CONFIG_ERROR;
        }

        $catalog = $router->catalog();

        if ($args === []) {
            $this->printProfileKeys($catalog);
            return ExitCode::SUCCESS;
        }

        $profileKey = $args[0];
        if (!array_key_exists($profileKey, $catalog)) {
            echo "Unknown profile '{$profileKey}'.\n";
            $this->printProfileKeys($catalog);
            return ExitCode::INVALID_ARGUMENT;
        }

        echo "Base profile (env):\n";
        try {
            $this->printResolution($router->resolveBase($profileKey));
        } catch (LLMConfigurationException $e) {
            echo "  {$e->getMessage()}\n";
        } catch (EnvException | LogicException) {
            echo "  Could not resolve the environment configuration.\n";
        }

        echo "\nEffective profile:\n";
        try {
            $profile = $router->resolve($profileKey);
            $this->printResolution($profile);
            echo "\nNote: an in-flight request keeps the profile it started with. Whether a\n";
            echo "running agent re-resolves before its next request depends on that agent.\n";

            if (($options[self::OPTION_PROBE] ?? false) === true) {
                return $this->probe($profile);
            }
        } catch (LLMConfigurationException $e) {
            echo "Configuration error: {$e->getMessage()}\n";
            echo 'Responsible env vars: ' . $this->envVarNames($catalog[$profileKey]) . "\n";
            return ExitCode::CONFIG_ERROR;
        } catch (HilosException) {
            echo "Configuration error: could not resolve the effective LLM profile.\n";
            return ExitCode::CONFIG_ERROR;
        }

        return ExitCode::SUCCESS;
    }

    /**
     * @param LlmProfile $profile Effective profile to probe
     * @return AsyncChatLLMInterface Configured probe client
     * @throws LLMConfigurationException When a remote profile has no API key or the Claude base URL is invalid
     */
    protected function createProbeClient(LlmProfile $profile): AsyncChatLLMInterface
    {
        return ClientFactory::createChatClientForProfile($profile);
    }

    /**
     * Prints the catalog profile keys plus usage.
     *
     * @param array<string, array<string, mixed>> $catalog Profile catalog
     */
    private function printProfileKeys(array $catalog): void
    {
        echo "Available LLM profiles:\n";
        foreach (array_keys($catalog) as $key) {
            echo "  {$key}\n";
        }
        echo "\nUsage: php cli.php llm:ping <profile> [--probe]\n";
    }

    /**
     * @param LlmProfile $profile Profile to display under its resolution heading
     */
    private function printResolution(LlmProfile $profile): void
    {
        $this->line('profile', $profile->key);
        $this->line('provider', $profile->provider->value);
        $this->line('protocol', $profile->provider->protocol()->value);
        $this->line('url', $profile->url);
        $this->line('model', $profile->model);
        $this->line('timeout', "{$profile->timeoutSec}s");
        $this->line('placement', $profile->placement ?? '-');
        $this->line('api key', $this->apiKeyValue($profile));
    }

    /**
     * Renders the api key line without exposing the secret.
     *
     * @param LlmProfile $profile Profile carrying the API key and its provenance
     * @return string Presence, with fingerprint and source when available
     */
    private function apiKeyValue(LlmProfile $profile): string
    {
        $key = $profile->apiKey;
        if ($key === null || $key === '') {
            return 'absent';
        }

        $fingerprint = substr(hash('sha256', $key), 0, 8);
        $source = match ($profile->apiKeySource) {
            LlmApiKeySource::DATABASE => 'database override',
            LlmApiKeySource::ENV => 'env ' . $profile->provider->apiKeyEnv()?->name,
            null => 'source unavailable',
        };

        return "present (fp {$fingerprint}, {$source})";
    }

    /**
     * Prints one aligned `label: value` resolution line.
     *
     * @param string $label Field label
     * @param string $value Field value
     */
    private function line(string $label, string $value): void
    {
        printf('%-' . self::LABEL_WIDTH . "s %s\n", $label . ':', $value);
    }

    /**
     * Collects the env-variable names responsible for a profile, for a config-error hint.
     *
     * The entry's own non-null fields, then the address and API key variables of the provider the
     * entry's provider variable names in env. A provider name outside the list adds nothing: the
     * entry's fields are all the hint can name.
     *
     * @param array<string, mixed> $entry Catalog entry
     * @return string Comma-separated env-variable names
     */
    private function envVarNames(array $entry): string
    {
        $fieldKeys = [
            LlmProfileCatalogConstants::PROVIDER_ENV,
            LlmProfileCatalogConstants::LOCAL_URL_ENV,
            LlmProfileCatalogConstants::LOCAL_URL_FALLBACK_ENV,
            LlmProfileCatalogConstants::LOCAL_MODEL_ENV,
            LlmProfileCatalogConstants::EXTERNAL_MODEL_ENV,
            LlmProfileCatalogConstants::TIMEOUT_ENV,
        ];

        $names = [];
        foreach ($fieldKeys as $fieldKey) {
            $name = $entry[$fieldKey] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        $providerEnv = $entry[LlmProfileCatalogConstants::PROVIDER_ENV] ?? null;
        $provider = is_string($providerEnv) && $providerEnv !== ''
            ? $this->providerFromEnvForHint($providerEnv)
            : null;
        if ($provider !== null) {
            array_push($names, ...$this->providerEnvNames($provider));
        }

        return $names === [] ? '(none)' : implode(', ', $names);
    }

    /**
     * @param string $providerEnv Env variable that names a provider
     * @return ?LlmProvider Provider whose variables can be named in the hint
     */
    private function providerFromEnvForHint(string $providerEnv): ?LlmProvider
    {
        try {
            return LlmProvider::tryFrom(Hilos::$env[$providerEnv]->string());
        } catch (EnvException) {
            return null;
        }
    }

    /**
     * Names the env variables a provider brings beside the catalog entry: its address and its API key.
     *
     * @param LlmProvider $provider Provider the entry resolves to
     * @return list<string> Address and API key variable names; none for local, whose fields are the entry's own
     */
    private function providerEnvNames(LlmProvider $provider): array
    {
        $urlEnv = match ($provider) {
            LlmProvider::LOCAL => null,
            LlmProvider::EXTERNAL => EnvConstants::LLM_EXTERNAL_URL,
            LlmProvider::OPENAI, LlmProvider::CLAUDE => EnvConstants::LLM_PROVIDER_ENDPOINT_URL,
        };

        $names = [];
        foreach ([$urlEnv, $provider->apiKeyEnv()] as $env) {
            if ($env !== null) {
                $names[] = $env->name;
            }
        }

        return $names;
    }

    /**
     * Sends one minimal chat request and reports outcome, latency and reply.
     *
     * Drives the async client with its own tick() loop bounded by the profile's
     * timeout — the same DTO pair {@see AsyncOllamaChatProvider}
     * receives from an agent, minus the daemon event loop.
     *
     * @param LlmProfile $profile Effective profile to probe
     * @return int Exit code (SUCCESS, TIMEOUT, or ERROR)
     * @throws LLMConfigurationException When a remote profile has no API key or the Claude base URL is invalid
     */
    private function probe(LlmProfile $profile): int
    {
        $client = $this->createProbeClient($profile);
        $generateOptions = new ChatGenerateOptions(
            model: $profile->model,
            timeoutSec: $profile->timeoutSec,
            maxTokens: self::PROBE_MAX_TOKENS,
        );

        echo "\n";

        try {
            $messages = [new Message(Message::ROLE_USER, 'ping')];
            if ($client instanceof AsyncChatLLMWithCallContextInterface) {
                $client->startGenerate($messages, $generateOptions, ChatCallContext::forCliPing(self::writeProbeCallLine(...)));
            } else {
                $client->startGenerate($messages, $generateOptions);
            }

            return $this->pollProbe($client, microtime(true), $profile);
        } catch (LLMException $e) {
            echo "probe: error, {$e->getMessage()}\n";
            return ExitCode::ERROR;
        } finally {
            $client->reset();
        }
    }

    /**
     * @param AsyncChatLLMInterface $client Client that started the probe generation
     * @param float $startedAt Start of the CLI polling budget in seconds
     * @param LlmProfile $profile Profile bound to this probe's client
     * @return int Exit code for a successful or timed out probe
     * @throws LLMException When polling or consuming the response fails
     */
    private function pollProbe(AsyncChatLLMInterface $client, float $startedAt, LlmProfile $profile): int
    {
        while (!$client->hasResult()) {
            if ((microtime(true) - $startedAt) > $profile->timeoutSec) {
                if ($client instanceof AsyncChatLLMWithDeadlineInterface) {
                    $client->timeout();
                }
                echo "probe: timeout after {$profile->timeoutSec}s\n";
                return ExitCode::TIMEOUT;
            }

            $client->tick(microtime(true) * TimeConstants::MS_PER_SECOND);
            usleep(CommandConstants::POLL_INTERVAL_US);
        }

        $reply = $client->consumeResult();
        $elapsedMs = (int) round((microtime(true) - $startedAt) * TimeConstants::MS_PER_SECOND);

        echo "probe: ok, {$elapsedMs} ms\n";
        echo 'reply: ' . $this->snippet($reply, $profile->apiKey) . "\n";

        return ExitCode::SUCCESS;
    }

    /**
     * Appends to the node's ordinary probe stream, falling back to CLI output on a write failure.
     *
     * @param string $line Stamped and sanitized LLM attempt record
     */
    private static function writeProbeCallLine(string $line): void
    {
        $logFile = DaemonLogAddress::configured(EnvConstants::DAEMON_LOG_FILE);
        if ($logFile !== null) {
            // Handle an append warning here before the CLI can print its diagnostic.
            set_error_handler(static function (): never {
                throw new ErrorException('Cannot write the probe log');
            }, E_WARNING);
            try {
                AgentLogStream::append(dirname($logFile), self::PROBE_LOG_AGENT_ID, Logger::LEVEL_INFO, $line, false);

                return;
            } catch (ErrorException) {
                // The probe result still goes to the CLI.
            } finally {
                restore_error_handler();
            }
        }

        echo $line . "\n";
    }

    /**
     * Removes the probe's credential before folding or truncating the reply.
     *
     * @param string $reply Raw generated reply
     * @param ?string $apiKey Credential used for this probe
     * @return string First REPLY_SNIPPET_LEN chars, newlines collapsed to spaces
     */
    private function snippet(#[SensitiveParameter] string $reply, #[SensitiveParameter] ?string $apiKey): string
    {
        if ($apiKey !== null && $apiKey !== '') {
            $reply = str_replace($apiKey, '[redacted]', $reply);
        }
        $oneLine = trim((string) preg_replace('/\s+/', ' ', $reply));

        return mb_substr($oneLine, 0, self::REPLY_SNIPPET_LEN);
    }
}
