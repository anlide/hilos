<?php

declare(strict_types=1);

namespace Hilos\Database\Settings\Library;

use Closure;
use Hilos\Auth\Impersonation\DTO\ImpersonationPolicySignalData;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\Method\PasskeyAddressPolicy;
use Hilos\Auth\SecondFactor\DTO\SecondFactorPolicySignalData;
use Hilos\Auth\SecondFactor\SecondFactorPolicy;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\Library\DTO\AuthImpersonationOffApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorDisableApplySignalData;
use Hilos\Auth\Library\DTO\AuthSecondFactorTrustDaysApplySignalData;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\Verification\DTO\CodeDeliverySignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentCommandConfigKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Settings\Library\DTO\SettingDeleteSignalData;
use Hilos\Database\Settings\Library\DTO\SettingPresetApplySignalData;
use Hilos\Database\Settings\Library\DTO\SettingResetSignalData;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Exception\SettingPresetUnknownException;
use Hilos\Database\Settings\Preset\SettingPresetGroupProviderInterface;
use Hilos\Database\Settings\Preset\SettingPresetResolver;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\Database\Settings\SettingValue;
use Hilos\Database\Settings\RawSettingSnapshot;
use Hilos\Database\Settings\Exception\SettingInvalidValueException;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Theme\DTO\ThemeSettingsSignalData;
use Hilos\Users\AskingAdministrator;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;

/**
 * SettingsLibraryAgent - the entity library of the settings collection (HIL-946).
 *
 * The single writer of `settings`, and the reason it exists: the collection used to be claimed
 * seven times over, by two agents that write the very same rows with the very same operations -
 * the index agent for the general settings screen and the logs agent for the log modes. Naming
 * them lawful co-owners would have legalized exactly the state HIL-899 is being written to
 * refuse, so instead the claim moved to one holder and everybody else asks it.
 *
 * WHAT IT HOLDS IS THE WRITE, AND ONLY THE WRITE. Settings stand in
 * {@see HilosDbContext::processWideReadCollections()}, so the whole copy is in every process
 * already and reading one is a local read wherever it happens - in a subscriber, in a table, in
 * a page. This library therefore preloads nothing and serves no list: a holder that also
 * answered reads would turn every setting lookup in the installation into a trip to another
 * worker, and settings are read everywhere. The case is written down in
 * docs/agents/architecture/entity-libraries.md, under "Writing Without The Owner".
 *
 * CONCRETE, WHERE THE OTHER LIBRARIES ARE ABSTRACT. The three that came before it are abstract
 * because each has a hook only a project can fill - minting a user reaches into a project's own
 * table. Settings have no such hook: the collection is declared unconditionally, the catalog
 * comes off {@see Hilos::$setting}, and {@see HilosSettingsTable} is the framework's own. So a
 * project registers this class directly, the way it registers the auth and log agents.
 *
 * WHO KEEPS THE DOOR. All eight writes that moved here are closed at ADMIN level on the pages
 * that own their names, and a name closed harder than AUTHENTICATED does not travel to the
 * owner of the row ("The Lock Does Not Travel With The Name"). So the screens stayed
 * gatekeepers and this is the scribe: the screen decides who may ask and says the sentence, this
 * writes and reports back. Nothing on the browser wire changed, and no frontend file was touched.
 * The console is the fourth door (HIL-1514): settings:set and settings:reset arrive straight
 * over the command channel, and the library answers them itself. So does the test-only batch
 * test:settings:write (HIL-1856), which writes the catalog's example keys pair by pair for a
 * stand that needs real settings writes at moments of its choosing.
 *
 * WHY THE ASK ALSO CARRIES THE ASKER. A write is announced with the accept key of the
 * connection behind it, and a viewport uses that to tell the author of a change from a
 * bystander: the author's removal collapses to a placeholder at once, everybody else's waits
 * behind the pending Apply. That name used to come for free, because the screen wrote in the
 * worker serving its own administrator. It does not any more, so every ask carries the accept
 * key and the request id, and the receipt of the ask stamps them on the write this library
 * performs ({@see HandoverAskInterface}) - nothing here calls for the stamp.
 *
 * BESIDES ITS ANSWERS IT SENDS five installation-wide frames. The sign-in method set
 * (HIL-427) is one. An administrator narrows the methods through one setting, and every open
 * sign-in surface has to rebuild itself when that setting moves - whichever door moved it:
 * the sign-in methods screen, the general settings table, a preset. This library is the only
 * writer all three pass through, so it is the one place a change of the set can be seen
 * whole: it reads the frame of the set before and after each write, and when the two differ
 * it sends the new frame to every connection
 * ({@see HilosSignalConstants::HILOS_AUTH_METHODS}). The frame carries the passkey policy as
 * well ({@see PasskeyAddressPolicy}, HIL-1105), so a write that moved only the policy is sent
 * the same way. A screen could not do it - the general table knows nothing of sign-in - and a
 * subscriber to the settings collection would fire once per worker instead of once per write.
 * The second-factor policy (HIL-494), code delivery availability (HIL-1102), the
 * impersonation policy (HIL-1170) and theme settings (HIL-1428) travel separately: they have
 * readers independent of the method set. Each is compared around the same write, whichever
 * door requested it.
 *
 * WHY THE REPLY NAME RIDES IN THE ASK. There are four gatekeepers to this one scribe (three
 * screens and the console, HIL-1514), and a fixed pair of names would make it know each screen by
 * name - the next screen that writes a setting would have to edit this body to be let in. Instead
 * every ask carries the name to answer under, and the command route names its own reply signal
 * too.
 */
final class SettingsLibraryAgent extends AbstractAgent
{
    /**
     * The settings collection, whole and unconditionally, and the restrictions of browser trust
     * that saving the trust term or switching the second factor off gives birth to (HIL-1900).
     *
     * Every operation on the settings, because every one of them arrives here: a value put under
     * a key, a key put back to its default, an orphan row dropped, a preset written across a group.
     * Claimed outright rather than by rows, because settings have no instance rows with owners - a
     * settings row belongs to the installation, which is the definition of a set the library
     * owns. The restrictions are claimed whole too, and for adding alone: a row is never changed
     * or removed once it is written, by anybody.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::settings => TruthSourceOperation::ALL,
        HilosDbContext::secondFactorTrustRestrictions => [TruthSourceOperation::Add],
    ];

    /**
     * What the step-up gate reads where the library runs (HIL-1303).
     *
     * Turning the second factor off from a browser asks the administrator's fresh confirmation
     * here, at the write ({@see AskingAdministrator::confirmed()}): the confirmation itself, and
     * - when it is missing - the second factors and device keys that name the proof the refusal
     * asks for. Sessions and identities are read in every process already.
     *
     * @var list<string>
     */
    public const array READS_DB = [
        HilosDbContext::stepUps,
        HilosDbContext::secondFactors,
        HilosDbContext::passkeyCredentials,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_SETTINGS_LIBRARY;

    /**
     * CLI commands owned directly by this library (HIL-1514).
     *
     * The settings library is the single writer of settings, so CLI setting commands route here.
     * Captures the setting key in the change-log receipt address. The test-only batch
     * ({@see CliCommands::SETTINGS_TEST_WRITE}, HIL-1856) is a plain route: it carries a list of
     * keys rather than one, so there is no single key for the receipt to name.
     *
     * @var array<int|string, string|array<string, list<string>>>
     */
    public const array AGENT_COMMANDS = [
        CliCommands::SETTINGS_SET => [
            AgentCommandConfigKey::ADDRESS => [SettingsCommandConstants::FIELD_KEY],
        ],
        CliCommands::SETTINGS_RESET => [
            AgentCommandConfigKey::ADDRESS => [SettingsCommandConstants::FIELD_KEY],
        ],
        CliCommands::SETTINGS_TEST_WRITE,
        CliCommands::SETTINGS_TEST_SNAPSHOT => [
            AgentCommandConfigKey::ADDRESS => [SettingsCommandConstants::FIELD_KEY],
        ],
        CliCommands::SETTINGS_TEST_RESTORE,
    ];

    /**
     * The four asks this library is addressed by, cut by kind of write, and one answer (HIL-1514).
     *
     * Four asks and one answer: the eight calls the screens used to make come down to four things
     * that can be done to a settings row, and two buttons on two pages that end in the same
     * idempotent write are one ask with two callers. Cut by name rather than by a field inside
     * one payload because routing reads the name, and a kind hidden in a field would arrive
     * here already routed by nothing.
     *
     * The one answer is {@see HilosSignalConstants::HILOS_SETTING_COMMAND_DONE}, which the library
     * addresses to itself when completing a CLI command request.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SETTING_WRITE => SettingWriteSignalData::class,
        HilosSignalConstants::HILOS_SETTING_RESET => SettingResetSignalData::class,
        HilosSignalConstants::HILOS_SETTING_DELETE => SettingDeleteSignalData::class,
        HilosSignalConstants::HILOS_SETTING_PRESET_APPLY => SettingPresetApplySignalData::class,
        HilosSignalConstants::HILOS_SETTING_COMMAND_DONE => HandoverAnswerSignalData::class,
    ];

    /** Writes and their replies arrive in frames; this library has no periodic work. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;

    /** Texts a yes-or-no setting reads as no, after trimming and lowering ({@see SettingValue::bool()}). */
    private const array OFF_TEXTS = ['0', 'false'];

    /**
     * Keys a test settings write may carry: the catalog's examples, which no policy reads (HIL-1856).
     *
     * @var list<string>
     */
    private const array TEST_WRITE_KEYS = [
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING,
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER,
        SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN,
    ];

    /** Most key and value pairs one test settings write carries (HIL-1856). */
    private const int TEST_WRITE_PAIRS_MAX = 32;

    /** Refusal of a write that moved the trust term or the switch when the settings could not be read after it. */
    private const string TRUST_POLICY_UNREAD = 'Second-factor trust policy could not be read after saving';

    /**
     * Nothing is released on stop: this library holds a claim, not a resource.
     */
    public function onStop(): void
    {
    }

    /**
     * Routes one settings write to its handler and answers whoever asked for it.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one this library declares
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When the answer or the new method set cannot be named or queued
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        if ($name === HilosSignalConstants::HILOS_SETTING_COMMAND_DONE) {
            $answer = $data->data;
            if (!$answer instanceof HandoverAnswerSignalData) {
                throw new InvalidAgentSignalPayloadException($name, HandoverAnswerSignalData::class, $answer);
            }

            $requestId = $answer->requestId;
            if ($requestId === null) {
                Logger::logAgentError($this->getId(), 'Setting command done reply has no requestId');

                return;
            }
            if ($answer->error === null) {
                $payload = $answer->action === CliCommands::SETTINGS_TEST_RESTORE
                    ? [SettingsCommandConstants::FIELD_RESTORED => true]
                    : [];
                $this->replyToCommand(CommandReplyDTO::ok($requestId, $payload)->forAttempt($data->commandAttemptId));
            } else {
                $reply = CommandReplyDTO::error($requestId, $answer->errorDetail ?? $answer->error);
                $this->replyToCommand($reply->forAttempt($data->commandAttemptId));
            }

            return;
        }

        $methodsBefore = $this->offeredMethods();
        $policyBefore = $this->secondFactorPolicy();
        $deliveryBefore = CodeDeliverySignalData::current();
        $impersonationBefore = $this->impersonationPolicy();
        $themeBefore = $this->themeSettings();

        switch ($name) {
            case HilosSignalConstants::HILOS_SETTING_WRITE:
                $write = $data->data;
                if (!$write instanceof SettingWriteSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SettingWriteSignalData::class, $write);
                }
                $this->settle(
                    $write,
                    $this->storeValue($write, $policyBefore),
                    $methodsBefore,
                    $policyBefore,
                    $deliveryBefore,
                    $impersonationBefore,
                    $themeBefore,
                );

                return;

            case HilosSignalConstants::HILOS_SETTING_RESET:
                $reset = $data->data;
                if (!$reset instanceof SettingResetSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SettingResetSignalData::class, $reset);
                }
                $this->settle(
                    $reset,
                    $this->resetToDefault($reset, $policyBefore),
                    $methodsBefore,
                    $policyBefore,
                    $deliveryBefore,
                    $impersonationBefore,
                    $themeBefore,
                );

                return;

            case HilosSignalConstants::HILOS_SETTING_DELETE:
                $delete = $data->data;
                if (!$delete instanceof SettingDeleteSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SettingDeleteSignalData::class, $delete);
                }
                $this->settle(
                    $delete,
                    $this->dropOrphan($delete, $policyBefore),
                    $methodsBefore,
                    $policyBefore,
                    $deliveryBefore,
                    $impersonationBefore,
                    $themeBefore,
                );

                return;

            case HilosSignalConstants::HILOS_SETTING_PRESET_APPLY:
                $preset = $data->data;
                if (!$preset instanceof SettingPresetApplySignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SettingPresetApplySignalData::class, $preset);
                }
                $this->settle(
                    $preset,
                    $this->applyPreset($preset, $policyBefore),
                    $methodsBefore,
                    $policyBefore,
                    $deliveryBefore,
                    $impersonationBefore,
                    $themeBefore,
                );

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Routes settings CLI commands directly to this library (HIL-1514, HIL-1856).
     *
     * @param CommandRequestDTO $data Command request carrying a key and optional value, or the pairs of a test write
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command === CliCommands::SETTINGS_SET) {
            $this->handleSettingsSetCommand($data);

            return;
        }

        if ($data->command === CliCommands::SETTINGS_RESET) {
            $this->handleSettingsResetCommand($data);

            return;
        }

        if ($data->command === CliCommands::SETTINGS_TEST_WRITE) {
            $this->handleSettingsTestWriteCommand($data);

            return;
        }

        if ($data->command === CliCommands::SETTINGS_TEST_SNAPSHOT) {
            $this->handleSettingsTestSnapshotCommand($data);

            return;
        }
        if ($data->command === CliCommands::SETTINGS_TEST_RESTORE) {
            $this->handleSettingsTestRestoreCommand($data);

            return;
        }

        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
    }

    /**
     * Captures raw state without writing, including the absence of an override.
     *
     * @param CommandRequestDTO $data Request carrying a nonempty settings key
     * @throws InvalidArgumentException When the reply cannot be queued
     */
    private function handleSettingsTestSnapshotCommand(CommandRequestDTO $data): void
    {
        if (!NonProductionGate::admitted()) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Settings snapshots are test-only.'));
            return;
        }
        $key = $data->payload[SettingsCommandConstants::FIELD_KEY] ?? null;
        if (!is_string($key) || $key === '') {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'A settings snapshot requires a nonempty key.'));
            return;
        }
        try {
            $snapshot = $this->rawSnapshot($key);
        } catch (WiringRefusal) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'The settings snapshot cannot read its required collections.'));
            return;
        } catch (HilosException) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'The settings snapshot could not be read.'));
            return;
        }
        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [SettingsCommandConstants::FIELD_SNAPSHOT => $snapshot->toArray()]));
    }

    /**
     * Restores raw fields in the owner's transaction and reports the ordinary policy changes.
     *
     * @param CommandRequestDTO $data Request carrying the complete original snapshot
     * @throws InvalidArgumentException When the reply or policy announcement cannot be queued
     */
    private function handleSettingsTestRestoreCommand(CommandRequestDTO $data): void
    {
        if (!NonProductionGate::admitted()) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Settings restoration is test-only.'));
            return;
        }
        try {
            $raw = $data->payload[SettingsCommandConstants::FIELD_SNAPSHOT] ?? null;
            if (!is_array($raw)) {
                throw new SettingInvalidValueException('The settings snapshot has an invalid shape.');
            }
            $snapshot = RawSettingSnapshot::fromArray($raw);
            // An orphan may have been removed by the scenario. It is recreated by its original key.
            $catalog = Hilos::$setting?->catalog() ?? [];
            if (!$snapshot->exists && !array_key_exists($snapshot->key, $catalog)) {
                throw new SettingInvalidValueException('The settings catalog changed during the scenario.');
            }
            if ((isset(Hilos::$db->settings[$snapshot->key]) || array_key_exists($snapshot->key, $catalog))
                && $this->rawSnapshot($snapshot->key)->toArray() === $snapshot->toArray()) {
                $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [SettingsCommandConstants::FIELD_RESTORED => true]));
                return;
            }
            $methodsBefore = $this->offeredMethods();
            $policyBefore = $this->secondFactorPolicy();
            $deliveryBefore = CodeDeliverySignalData::current();
            $impersonationBefore = $this->impersonationPolicy();
            $themeBefore = $this->themeSettings();
            $ask = new SettingResetSignalData(
                replySignal: HilosSignalConstants::HILOS_SETTING_COMMAND_DONE,
                acceptKey: '',
                requestId: $data->correlationId,
                action: $data->command,
                successMessage: null,
                key: $snapshot->key,
            );
            $saved = $this->saveWithRestriction($ask, $policyBefore, function () use ($snapshot): void {
                if (!$snapshot->exists) {
                    if (isset(Hilos::$db->settings[$snapshot->key])) {
                        Hilos::$db->settings[$snapshot->key]->actions->delete();
                    }
                } elseif (isset(Hilos::$db->settings[$snapshot->key])) {
                    Hilos::$db->settings[$snapshot->key]->actions->restoreRawForTest($snapshot->type, $snapshot->rawValue);
                } else {
                    Hilos::$db->settings->actions->addRawForTest($snapshot->key, $snapshot->type, $snapshot->rawValue);
                }
                if ($this->rawSnapshot($snapshot->key)->toArray() !== $snapshot->toArray()) {
                    throw new SettingInvalidValueException('Settings cleanup did not restore the original snapshot.');
                }
            });
        } catch (WiringRefusal) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Settings cleanup cannot read its required collections.'));
            return;
        } catch (HilosException) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Settings cleanup could not restore the original snapshot.'));
            return;
        }
        $this->settle($ask, $saved, $methodsBefore, $policyBefore, $deliveryBefore, $impersonationBefore, $themeBefore, $data->commandAttemptId);
    }

    /**
     * Reads the existing raw item and the table's source verdict, without normalizing the value.
     *
     * @param string $key Stable settings identity
     * @return RawSettingSnapshot Current state
     * @throws HilosException When the key is unknown or its state cannot be read
     */
    private function rawSnapshot(string $key): RawSettingSnapshot
    {
        $row = $this->settingsTable()->rowForKey($key);
        if ($row === null) {
            throw new SettingInvalidValueException('The settings snapshot key is unknown.');
        }
        $exists = isset(Hilos::$db->settings[$key]);

        return new RawSettingSnapshot(
            key: $key,
            exists: $exists,
            type: $exists ? Hilos::$db->settings[$key]->type : $row->type,
            rawValue: $exists ? Hilos::$db->settings[$key]->value : null,
            valueSource: $row->valueSource,
        );
    }

    /**
     * Runs {@see CliCommands::SETTINGS_SET} and answers the parked socket (HIL-1514).
     *
     * @param CommandRequestDTO $data Command request carrying setting key and value
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleSettingsSetCommand(CommandRequestDTO $data): void
    {
        $rawKey = $data->payload[SettingsCommandConstants::FIELD_KEY] ?? null;
        $catalog = Hilos::$setting?->catalog() ?? [];
        if (!is_string($rawKey) || $rawKey === '' || !array_key_exists($rawKey, $catalog)) {
            $errorMessage = is_string($rawKey) && $rawKey !== ''
                ? "Setting key '{$rawKey}' is not in catalog"
                : "Setting key '' is not in catalog";
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $errorMessage));

            return;
        }
        $key = $rawKey;

        $rawValue = $data->payload[SettingsCommandConstants::FIELD_VALUE] ?? null;
        if (!is_string($rawValue)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Setting value for '{$key}' must be a string"));

            return;
        }
        $value = $rawValue;

        $methodsBefore = $this->offeredMethods();
        $policyBefore = $this->secondFactorPolicy();
        $deliveryBefore = CodeDeliverySignalData::current();
        $impersonationBefore = $this->impersonationPolicy();
        $themeBefore = $this->themeSettings();

        $ask = new SettingWriteSignalData(
            replySignal: HilosSignalConstants::HILOS_SETTING_COMMAND_DONE,
            acceptKey: '',
            requestId: $data->correlationId,
            action: $data->command,
            successMessage: null,
            key: $key,
            value: $value,
        );

        $this->settle(
            $ask,
            $this->storeValue($ask, $policyBefore),
            $methodsBefore,
            $policyBefore,
            $deliveryBefore,
            $impersonationBefore,
            $themeBefore,
            $data->commandAttemptId,
        );
    }

    /**
     * Runs {@see CliCommands::SETTINGS_RESET} and answers the parked socket (HIL-1514).
     *
     * @param CommandRequestDTO $data Command request carrying setting key
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleSettingsResetCommand(CommandRequestDTO $data): void
    {
        $rawKey = $data->payload[SettingsCommandConstants::FIELD_KEY] ?? null;
        $catalog = Hilos::$setting?->catalog() ?? [];
        if (!is_string($rawKey) || $rawKey === '' || !array_key_exists($rawKey, $catalog)) {
            $errorMessage = is_string($rawKey) && $rawKey !== ''
                ? "Setting key '{$rawKey}' is not in catalog"
                : "Setting key '' is not in catalog";
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $errorMessage));

            return;
        }
        $key = $rawKey;

        $methodsBefore = $this->offeredMethods();
        $policyBefore = $this->secondFactorPolicy();
        $deliveryBefore = CodeDeliverySignalData::current();
        $impersonationBefore = $this->impersonationPolicy();
        $themeBefore = $this->themeSettings();

        $ask = new SettingResetSignalData(
            replySignal: HilosSignalConstants::HILOS_SETTING_COMMAND_DONE,
            acceptKey: '',
            requestId: $data->correlationId,
            action: $data->command,
            successMessage: null,
            key: $key,
        );

        $this->settle(
            $ask,
            $this->resetToDefault($ask, $policyBefore),
            $methodsBefore,
            $policyBefore,
            $deliveryBefore,
            $impersonationBefore,
            $themeBefore,
            $data->commandAttemptId,
        );
    }

    /**
     * Runs {@see CliCommands::SETTINGS_TEST_WRITE}: writes example keys pair by pair, then answers once (HIL-1856).
     *
     * Every pair goes through {@see storeValue()}, the path the settings screen's add takes, so each
     * pair is a write of its own and a table change of its own, made in the order the pairs came.
     * The batch is judged whole before the first write - its size, its shape, its keys - and after
     * that the first refused write ends it: the answer names the pair and why, and the pairs before
     * it stay written. Each accepted pair is answered with the moment it was accepted, in epoch
     * milliseconds, so a stand can line up what it sees with when each write happened.
     *
     * Only the example keys of the catalog are let in. The policy keys - the second factor, its
     * trust term, impersonation - are answered through {@see settle()}, with a deferred answer and
     * installation-wide frames, and this batch does not repeat that path; the example keys have no
     * policy behind them, so settle() is not called.
     *
     * @param CommandRequestDTO $data Command request carrying the key and value pairs
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    private function handleSettingsTestWriteCommand(CommandRequestDTO $data): void
    {
        $asks = $this->testWriteAsks($data);
        if ($asks === null) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'A test settings write carries 1 to ' . self::TEST_WRITE_PAIRS_MAX . ' key and value pairs.',
            ));

            return;
        }
        foreach ($asks as $ask) {
            if (!in_array($ask->key, self::TEST_WRITE_KEYS, true)) {
                $this->replyToCommand(CommandReplyDTO::error(
                    $data->correlationId,
                    'Only the example settings keys can be written by this test command.',
                ));

                return;
            }
        }

        $accepted = [];
        foreach ($asks as $index => $ask) {
            // The example keys move no second-factor setting, so there is no policy to hold the write against.
            $saved = $this->storeValue($ask, null);
            if ($saved instanceof ActionRefusal) {
                // A placeholder is replaced by the detail it holds back, as settings:set does: the console is read by
                // whoever runs the stand, and nobody behind it is to be spared the engine's words.
                $this->replyToCommand(CommandReplyDTO::error(
                    $data->correlationId,
                    'Write ' . ($index + 1) . ' was refused: ' . ($saved->errorDetail ?? $saved->reason),
                ));

                return;
            }
            $accepted[] = [
                SettingsCommandConstants::FIELD_KEY => $ask->key,
                SettingsCommandConstants::FIELD_VALUE => $ask->value,
                SettingsCommandConstants::FIELD_ACCEPTED_AT => TimeHelper::nowMs(),
            ];
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            SettingsCommandConstants::FIELD_WRITES => $accepted,
            SettingsCommandConstants::FIELD_RECEIPT_ID => JournalReceiptScope::currentId(),
        ]));
    }

    /**
     * Reads the pairs of a test settings write into the asks {@see storeValue()} takes (HIL-1856).
     *
     * Built the way {@see handleSettingsSetCommand()} builds its one ask: no connection to answer,
     * the command's correlation id as the request id, and the command's name as the action.
     *
     * @param CommandRequestDTO $data Command request carrying the key and value pairs
     * @return ?list<SettingWriteSignalData> Asks in the order of the pairs, or null when the batch is empty,
     *     too long, or holds something other than a key and a value, both text
     */
    private function testWriteAsks(CommandRequestDTO $data): ?array
    {
        $writes = $data->payload[SettingsCommandConstants::FIELD_WRITES] ?? null;
        if (!is_array($writes) || $writes === [] || !array_is_list($writes) || count($writes) > self::TEST_WRITE_PAIRS_MAX) {
            return null;
        }

        $asks = [];
        foreach ($writes as $write) {
            if (
                !is_array($write)
                || !is_string($write[SettingsCommandConstants::FIELD_KEY] ?? null)
                || !is_string($write[SettingsCommandConstants::FIELD_VALUE] ?? null)
            ) {
                return null;
            }
            $asks[] = new SettingWriteSignalData(
                replySignal: HilosSignalConstants::HILOS_SETTING_COMMAND_DONE,
                acceptKey: '',
                requestId: $data->correlationId,
                action: $data->command,
                successMessage: null,
                key: $write[SettingsCommandConstants::FIELD_KEY],
                value: $write[SettingsCommandConstants::FIELD_VALUE],
            );
        }

        return $asks;
    }

    /**
     * Puts a value under a cataloged key, or says why it could not be put there.
     *
     * The body of the add and of the edit, whole, from the two screens that used to run it. What
     * changed is only WHERE the row is judged - here, in the same breath as the write, instead
     * of in whichever worker served the administrator's socket. Whether the catalog knows the
     * key, and whether a row already stands under it, are questions the table answers as it
     * writes; its idempotence is what lets two administrators press the same button.
     *
     * An expected string is checked against the effective value inside the write transaction.
     * This includes a catalog default when there is no override.
     *
     * Turning the second factor off asks the administrator's fresh confirmation first
     * ({@see confirmSecondFactorOff()}), whichever screen forwarded it.
     *
     * @param SettingWriteSignalData $ask Key and value the administrator asked for
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the write, or null when unread
     * @return ActionRefusal|SettingSaved Why the value was refused, or the restriction the write recorded
     */
    private function storeValue(SettingWriteSignalData $ask, ?SecondFactorPolicy $policyBefore): ActionRefusal|SettingSaved
    {
        try {
            return $this->saveWithRestriction($ask, $policyBefore, function () use ($ask): void {
                $this->confirmSecondFactorOff($ask);
                if ($ask->expectedString !== null && Hilos::$setting[$ask->key]->string() !== $ask->expectedString) {
                    throw new ValidationException('This setting changed. Review the current value and try again.');
                }
                $this->settingsTable()->actions->add($ask->key, $ask->value);
            });
        } catch (HilosException $e) {
            return $this->refusal($e, "Setting write failed for '{$ask->key}'");
        }
    }

    /**
     * Requires the administrator's live confirmation before the second factor is turned off (HIL-1303).
     *
     * The check stands here, in the library that owns the write, and not in the page that forwards
     * it, so the general settings table cannot turn the factor off without a fresh confirmation of
     * that browser either. A write from the console carries no connection and stays outside the
     * check, as account:merge and admin:grant do; turning the factor on, or writing "off" over an
     * "off", is not the operation and passes. The value is read as off the way
     * {@see SettingValue::bool()} reads it.
     *
     * @param SettingWriteSignalData $ask Key and value the administrator asked for
     * @throws ValidationException When the administrator is not an active one, or the confirmation is absent or expired
     * @throws HilosException When the second-factor settings, the session or the confirmation cannot be read
     */
    private function confirmSecondFactorOff(SettingWriteSignalData $ask): void
    {
        if ($ask->key !== SecondFactorSettings::ENABLED_KEY || $ask->acceptKey === '' || !$this->readsAsOff($ask->value)) {
            return;
        }
        if (!SecondFactorPolicy::current()->enabled) {
            return;
        }

        AskingAdministrator::confirmed($ask->acceptKey, StepUpOperationKey::DISABLE_SECOND_FACTOR);
    }

    /**
     * Whether a value about to be written to a yes-or-no setting reads as no.
     *
     * @param mixed $value Value as the write carries it
     * @return bool True for false, 0, and the texts "0" and "false" in any case and spacing
     */
    private function readsAsOff(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), self::OFF_TEXTS, true);
        }

        return $value === false || $value === 0;
    }

    /**
     * Returns a cataloged key to its catalog default, or says why it could not be returned.
     *
     * @param SettingResetSignalData $ask Key the administrator asked to undo
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the reset, or null when unread
     * @return ActionRefusal|SettingSaved Why the reset was refused, or the restriction the reset recorded
     */
    private function resetToDefault(SettingResetSignalData $ask, ?SecondFactorPolicy $policyBefore): ActionRefusal|SettingSaved
    {
        try {
            return $this->saveWithRestriction($ask, $policyBefore, function () use ($ask): void {
                $this->settingsTable()->actions->reset($ask->key);
            });
        } catch (HilosException $e) {
            return $this->refusal($e, "Setting reset failed for '{$ask->key}'");
        }
    }

    /**
     * Removes an orphan row, or says why it is not one to remove.
     *
     * @param SettingDeleteSignalData $ask Key the administrator asked to drop
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the drop, or null when unread
     * @return ActionRefusal|SettingSaved Why the row was kept, or the restriction the drop recorded
     */
    private function dropOrphan(SettingDeleteSignalData $ask, ?SecondFactorPolicy $policyBefore): ActionRefusal|SettingSaved
    {
        try {
            return $this->saveWithRestriction($ask, $policyBefore, function () use ($ask): void {
                $this->settingsTable()[$ask->key]->actions->delete();
            });
        } catch (HilosException $e) {
            return $this->refusal($e, "Setting delete failed for '{$ask->key}'");
        }
    }

    /**
     * Applies every value of one preset of one group, or says why none of them was applied.
     *
     * The whole operation crossed, its checking included, because the resolver holds both in
     * one method and splitting it would rewrite the mechanism this leaf set out not to touch.
     * The group arrives as the class name of its provider and is proved here exactly as the
     * section proves it, so a frame naming something else is refused in words rather than
     * trusted into a fatal.
     *
     * @param SettingPresetApplySignalData $ask Group provider and preset the administrator picked
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the preset, or null when unread
     * @return ActionRefusal|SettingSaved Why the preset was refused, or the restriction the preset recorded
     */
    private function applyPreset(SettingPresetApplySignalData $ask, ?SecondFactorPolicy $policyBefore): ActionRefusal|SettingSaved
    {
        if (!is_subclass_of($ask->groupProvider, SettingPresetGroupProviderInterface::class)) {
            return ActionRefusal::said('Setting preset group provider is not one: ' . $ask->groupProvider);
        }

        try {
            return $this->saveWithRestriction($ask, $policyBefore, static function () use ($ask): void {
                new SettingPresetResolver($ask->groupProvider::presetGroup())->apply($ask->preset);
            });
        } catch (SettingPresetUnknownException $e) {
            // The one refusal whose family does not carry it: the page used to re-raise this as a
            // table action for exactly that reason, and the sentence is what the administrator
            // reads. The value-refused one needs no such help - it is a validation refusal
            // already, and the gate below lets it through on its own.
            return ActionRefusal::said($e->getMessage());
        } catch (HilosException $e) {
            return $this->refusal($e, "Setting preset apply failed for '{$ask->preset}'");
        }
    }

    /**
     * Writes what one door asked for in one transaction with the trust restriction it gives birth to (HIL-1900).
     *
     * A browser trust is cut short by two saves, and the cut is recorded as a row beside the setting,
     * at the same moment and in the same commit, so neither outlives the other: a trust term saved
     * shorter than it stood - or written over a term nobody could read, taken as shorter - records
     * the new term; the second factor turned off while forgetting the trusted browsers is on records
     * a term of none. A longer term, the same term again, the factor turned on, or turned off with
     * its trusts kept records nothing. One write moves one key and no preset group holds the switch,
     * so a write meets at most one of the two, as in {@see settle()}.
     *
     * The settings are read again inside the transaction, where this process already sees the
     * write. A write that moved the trust term or the switch while the settings cannot be read is
     * taken back whole and refused: a setting is not saved without the restriction it owes. The
     * door's own write opens no transaction, so nothing here nests.
     *
     * @param HandoverAskInterface $ask The ask being written
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the write, or null when unread
     * @param Closure(): void $write The door's own write
     * @return ActionRefusal|SettingSaved Why the write was taken back, or the restriction it recorded
     * @throws HilosException Whatever the write, the restriction, the transaction or the commit raised; nothing of the write stays
     */
    private function saveWithRestriction(
        HandoverAskInterface $ask,
        ?SecondFactorPolicy $policyBefore,
        Closure $write,
    ): ActionRefusal|SettingSaved {
        $touchesTrustDays = $this->touchesKey($ask, SecondFactorSettings::TRUST_DAYS_KEY);
        $touchesSwitch = $this->touchesKey($ask, SecondFactorSettings::ENABLED_KEY);

        Database::transactionStart();
        try {
            $write();
            $savedAt = TimeHelper::nowMs();
            $restrictionId = null;
            if ($touchesTrustDays || $touchesSwitch) {
                $policyAfter = $this->secondFactorPolicy();
                if ($policyAfter === null) {
                    Database::transactionRollback();

                    return ActionRefusal::said(self::TRUST_POLICY_UNREAD);
                }
                if ($touchesTrustDays && ($policyBefore === null || $policyAfter->trustDays < $policyBefore->trustDays)) {
                    $restrictionId = Hilos::$db->secondFactorTrustRestrictions->actions->record($savedAt, $policyAfter->trustDays);
                } elseif ($policyBefore?->enabled === true && !$policyAfter->enabled && $policyAfter->forgetTrustsOnDisable) {
                    $restrictionId = Hilos::$db->secondFactorTrustRestrictions->actions->record($savedAt, 0);
                }
            }
            Database::transactionCommit();
        } catch (HilosException $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }

        return new SettingSaved($restrictionId);
    }

    /**
     * Reduces a failed write to the refusal its asker may be told.
     *
     * The same door a page action passes through ({@see ActionRefusal::fromThrowable()}), because
     * the move must not widen what a person is told: a refusal written for a person travels whole,
     * and a driver fault carrying SQL text becomes the placeholder, with its class and text beside
     * it for the gatekeeper to hand an administrator. Refusals are not re-thrown at all - the ask
     * arrived as a frame, and a throw here would answer the waiting submit with silence until the
     * client's own timeout.
     *
     * @param HilosException $e Failure raised by the write this library performed
     * @param string $context What was being written, for the log line an internal fault leaves
     * @return ActionRefusal Refusal to put in the answer
     */
    private function refusal(HilosException $e, string $context): ActionRefusal
    {
        $refusal = ActionRefusal::fromThrowable($e);
        if ($refusal->isInternal()) {
            $this->logAgentError("{$context}: {$e->getMessage()}");
        }

        return $refusal;
    }

    /**
     * Announces installation-wide changes and answers once a trust reduction, the second factor or impersonation turned off has landed.
     *
     * A refused write changed nothing and sends nothing. Neither does a write the method set
     * could not be read around: the set is then unknown on both sides of it, and the next write
     * that can be read will carry whatever this one changed.
     *
     * The second-factor settings travel the same way (HIL-494): a write that moved them is told to
     * every connection, so the profile section and the code step redraw without a reload.
     *
     * A write that turned the second factor off (HIL-1303) - by whichever door: a screen, the console
     * - is applied by the session holder before it is answered: every sign-in waiting on a code or on
     * enrolment let go and, when the setting asks it, the trusted browsers forgotten by their owners
     * under the restriction the write recorded (HIL-1909). Turning it
     * back on applies nothing; the frame alone carries it. A key reset to its default, or a row
     * dropped, turns it on.
     *
     * Delivery is compared independently of both policies: an unreadable policy cannot hide
     * a change of delivery availability, whose reader itself fails open (HIL-1102).
     *
     * So is the impersonation policy (HIL-1170): a write that moved "only look" or the carried
     * admin rights is told to every connection, so a tab open inside a takeover redraws its strip,
     * its switched-off buttons and its gear at once. A write that switched impersonation itself off
     * (HIL-1308) - by whichever door - is also held unanswered until the session holder has
     * returned every takeover under way to its administrator. Switching it back on, a key reset to
     * its default or a row dropped returns nobody: the default allows it.
     *
     * The theme settings (HIL-1428) travel as a complete pair after either value changes.
     * An unreadable pair is logged and cannot be compared to a fabricated default.
     *
     * The trust term handed to the session holder carries the restriction the save recorded
     * ({@see saveWithRestriction()}, HIL-1900), or for the same term again the last one saved; with
     * none saved the write is answered at once (HIL-1908).
     *
     * @param HandoverAskInterface $ask The ask, carrying whom to answer and under which name
     * @param ActionRefusal|SettingSaved $saved Why the write was refused, or the restriction it recorded
     * @param ?AuthMethodsSignalData $methodsBefore Method-set frame before the write, or null when unread
     * @param ?SecondFactorPolicy $policyBefore Second-factor settings before the write, or null when unread
     * @param CodeDeliverySignalData $deliveryBefore Delivery availability before the write
     * @param ?ImpersonationPolicySignalData $impersonationBefore Impersonation policy before the write, or null when unread
     * @param ?ThemeSettingsSignalData $themeBefore Theme settings before the write, or null when unread
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the answer or an installation-wide frame cannot be named or queued
     */
    private function settle(
        HandoverAskInterface $ask,
        ActionRefusal|SettingSaved $saved,
        ?AuthMethodsSignalData $methodsBefore,
        ?SecondFactorPolicy $policyBefore,
        CodeDeliverySignalData $deliveryBefore,
        ?ImpersonationPolicySignalData $impersonationBefore,
        ?ThemeSettingsSignalData $themeBefore,
        ?string $attemptId = null,
    ): void {
        if ($saved instanceof ActionRefusal) {
            $this->answer($ask, $saved, $attemptId);
            return;
        }

        $policyAfter = $this->secondFactorPolicy();
        $touchesTrustDays = $this->touchesKey($ask, SecondFactorSettings::TRUST_DAYS_KEY);
        $shortened = $touchesTrustDays && $saved->restrictionId !== null;
        $retry = $touchesTrustDays && $ask instanceof SettingWriteSignalData && $policyAfter !== null
            && $policyAfter->trustDays === $policyBefore?->trustDays;
        $disabled = $policyBefore?->enabled === true && $policyAfter?->enabled === false;
        $deferAnswer = $shortened || $retry || $disabled;
        $impersonationAfter = $impersonationBefore === null ? null : $this->impersonationPolicy();
        $impersonationClosed = $impersonationBefore?->allowed === true && $impersonationAfter?->allowed === false;
        if (!$deferAnswer && !$impersonationClosed && (!$touchesTrustDays || $policyAfter !== null)) {
            $this->answer($ask, null, $attemptId);
        }

        if ($methodsBefore !== null) {
            AuthMethodsSignalData::changedSince($methodsBefore, $this->offeredMethods())?->broadcast($this->getAgentSignalSource());
        }

        $deliveryAfter = CodeDeliverySignalData::current();
        if ($deliveryAfter->toArray() !== $deliveryBefore->toArray()) {
            $this->sendToAllConnected(HilosSignalConstants::HILOS_CODE_DELIVERY, $deliveryAfter);
        }

        if ($impersonationAfter !== null && $impersonationAfter->toArray() !== $impersonationBefore->toArray()) {
            $this->sendToAllConnected(HilosSignalConstants::HILOS_IMPERSONATION_POLICY, $impersonationAfter);
        }

        $themeAfter = $themeBefore === null ? null : $this->themeSettings();
        if ($themeAfter !== null && $themeAfter->toArray() !== $themeBefore->toArray()) {
            $this->sendToAllConnected(HilosSignalConstants::HILOS_THEME_SETTINGS, $themeAfter);
        }

        if ($policyBefore !== null && $policyAfter !== null) {
            $announced = SecondFactorPolicySignalData::of($policyAfter);
            if ($announced->toArray() !== SecondFactorPolicySignalData::of($policyBefore)->toArray()) {
                $this->sendToAllConnected(HilosSignalConstants::HILOS_SECOND_FACTOR_POLICY, $announced);
            }
        }

        // One write moves one key, and no preset group holds the switch, so a write that switched
        // impersonation off touched neither the second factor nor its trust term.
        if ($impersonationClosed) {
            try {
                $this->sendToAgent(
                    HilosSignalConstants::HILOS_AUTH_IMPERSONATION_OFF_APPLY,
                    new AuthImpersonationOffApplySignalData(
                        replySignal: $ask->replySignal,
                        acceptKey: $ask->acceptKey,
                        requestId: $ask->requestId,
                        action: $ask->action,
                        successMessage: $ask->successMessage,
                    ),
                    $attemptId,
                );
            } catch (HilosException $e) {
                $this->answer($ask, $this->refusal($e, 'Impersonation switch-off could not be sent to the session holder'), $attemptId);
            }

            return;
        }

        if ($touchesTrustDays && $policyAfter === null) {
            $this->answer($ask, ActionRefusal::said(self::TRUST_POLICY_UNREAD), $attemptId);
            return;
        }
        if (!$deferAnswer) {
            return;
        }

        // One write moves one key, and no preset group holds the switch, so a write that turned the
        // factor off did not touch the trust term: the two applies never meet on one answer.
        if ($disabled) {
            try {
                $this->sendToAgent(
                    HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_DISABLE_APPLY,
                    new AuthSecondFactorDisableApplySignalData(
                        restrictionId: $saved->restrictionId,
                        replySignal: $ask->replySignal,
                        acceptKey: $ask->acceptKey,
                        requestId: $ask->requestId,
                        action: $ask->action,
                        successMessage: $ask->successMessage,
                    ),
                    $attemptId,
                );
            } catch (HilosException $e) {
                $this->answer($ask, $this->refusal($e, 'Second factor turned off could not be sent to the session holder'), $attemptId);
            }

            return;
        }

        try {
            $restrictionId = $shortened
                ? $saved->restrictionId
                : Hilos::$db->secondFactorTrustRestrictions->getObjectCollection()->latestId();
            if ($restrictionId === null) {
                $this->answer($ask, null, $attemptId);
                return;
            }
            $this->sendToAgent(
                HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_TRUST_DAYS_APPLY,
                new AuthSecondFactorTrustDaysApplySignalData(
                    restrictionId: $restrictionId,
                    replySignal: $ask->replySignal,
                    acceptKey: $ask->acceptKey,
                    requestId: $ask->requestId,
                    action: $ask->action,
                    successMessage: $ask->successMessage,
                ),
                $attemptId,
            );
        } catch (WiringRefusal $refusal) {
            // The last restriction is read for the same term again; a refusal of that read is wiring, not the write.
            $this->logAgentError("Trust restriction is not wired: {$refusal->getMessage()}");
            $this->answer($ask, ActionRefusal::fromThrowable($refusal), $attemptId);
        } catch (HilosException $e) {
            $this->answer($ask, $this->refusal($e, 'Trust term could not be sent to the session holder'), $attemptId);
        }
    }

    /**
     * @param HandoverAskInterface $ask Settings write
     * @param string $key Setting key
     * @return bool Whether its target includes the key
     */
    private function touchesKey(HandoverAskInterface $ask, string $key): bool
    {
        if ($ask instanceof SettingWriteSignalData || $ask instanceof SettingResetSignalData) {
            return $ask->key === $key;
        }
        if ($ask instanceof SettingPresetApplySignalData) {
            $provider = $ask->groupProvider;

            return in_array($key, $provider::presetGroup()->memberKeys(), true);
        }

        return false;
    }

    /**
     * Reads the impersonation policy as it stands, or null when it cannot be read (HIL-1170).
     *
     * Logged and answered with null rather than thrown, for the reason {@see offeredMethods()}
     * gives: the write being served is answered either way.
     *
     * @return ?ImpersonationPolicySignalData The policy in force, or null when unread
     */
    private function impersonationPolicy(): ?ImpersonationPolicySignalData
    {
        try {
            return ImpersonationPolicySignalData::current();
        } catch (HilosException $e) {
            $this->logAgentError("Impersonation settings could not be read: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * @return ?ThemeSettingsSignalData Settings in force, or null when unread
     */
    private function themeSettings(): ?ThemeSettingsSignalData
    {
        if (Hilos::$setting === null) {
            $this->logAgentError('Theme settings could not be read: settings accessor is unavailable');

            return null;
        }

        try {
            return ThemeSettingsSignalData::current();
        } catch (HilosException $e) {
            $this->logAgentError("Theme settings could not be read: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Reads the second-factor settings as they stand, or null when they cannot be read (HIL-494).
     *
     * Logged and answered with null rather than thrown, for the reason {@see offeredMethods()}
     * gives: the write being served is answered either way.
     *
     * @return ?SecondFactorPolicy The settings in force, or null when unread
     */
    private function secondFactorPolicy(): ?SecondFactorPolicy
    {
        try {
            return SecondFactorPolicy::current();
        } catch (HilosException $e) {
            $this->logAgentError("Second-factor settings could not be read: {$e->getMessage()}");

            return null;
        }
    }

    /** @return ?AuthMethodsSignalData The whole sign-in frame, or null after logging a read failure */
    private function offeredMethods(): ?AuthMethodsSignalData
    {
        return AuthMethodsSignalData::currentOrNull($this->logAgentError(...));
    }

    /**
     * Hands the outcome back to the gatekeeper that forwarded the ask.
     *
     * Under the name the ask carried, which is the whole of how one scribe serves three
     * gatekeepers: the answer goes where it was told to go, and this class holds no map of
     * screens to keep in step with them.
     *
     * @param HandoverAskInterface $ask The ask, carrying whom to answer and under which name
     * @param ?ActionRefusal $refusal Why the write was refused, or null when it went through
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @throws InvalidArgumentException When the answer cannot be named or queued
     */
    private function answer(HandoverAskInterface $ask, ?ActionRefusal $refusal, ?string $attemptId = null): void
    {
        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal), $attemptId);
    }

    /**
     * Resolves the framework settings table this library writes through.
     *
     * Available here for the reason it is available on a page: the table context is built in the
     * common initialization of {@see Hilos}, in every process, and not only where a page is
     * mounted. Which is what let the bodies of the handlers move across whole, instead of being
     * rewritten against the collection underneath them.
     *
     * @return HilosSettingsTable Registered settings table definition
     * @throws TableActionException When the settings table is not registered in the table context
     */
    private function settingsTable(): HilosSettingsTable
    {
        $table = Hilos::$table?->get(HilosSettingsTable::TABLE);
        if (!$table instanceof HilosSettingsTable) {
            throw new TableActionException('Settings table is not registered in the table context');
        }

        return $table;
    }
}
