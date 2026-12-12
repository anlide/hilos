<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\CodeChannel\CodeChannelRegistry;
use Hilos\Auth\CodeChannel\SmsCodeChannel;
use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Impersonation\ImpersonationSettingsCatalog;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorSettingsCatalog;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\Hilos;
use Hilos\Mail\MailTransportFactory;
use Hilos\Notification\Delivery\ChannelSettingsCatalog;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Sms\Delivery\SmsDeliveryChannel;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Theme\ThemeSettingsCatalog;
use ReflectionProperty;

#[IntegrationTest]
final class HilosSessionPolicyWireContractTest extends SessionPolicyWireEnvironment
{
    public function testCodeDeliveryWireContract(): void
    {
        [$both, $emailOnly] = $this->deliveryFrames(MailTransportFactory::TRANSPORT_SMTP);
        [$phoneOnly, $neither] = $this->deliveryFrames(MailTransportFactory::TRANSPORT_FILE);

        WireContract::read('frame/hilos_code_delivery.json')->prove([
            'both' => static fn (WireContractCase $case) => $case->assertSent($both),
            'email-only' => static fn (WireContractCase $case) => $case->assertSent($emailOnly),
            'phone-only' => static fn (WireContractCase $case) => $case->assertSent($phoneOnly),
            'neither' => static fn (WireContractCase $case) => $case->assertSent($neither),
        ]);
    }

    public function testImpersonationPolicyWireContract(): void
    {
        $signal = HilosSignalConstants::HILOS_IMPERSONATION_POLICY;
        $view = $this->settingFrame($signal, ImpersonationSettings::SCOPE_KEY, ImpersonationSettings::SCOPE_VIEW);
        $act = $this->settingFrame($signal, ImpersonationSettings::SCOPE_KEY, ImpersonationSettings::SCOPE_ACT);
        $off = $this->settingFrame($signal, ImpersonationSettings::ALLOWED_KEY, 'false');

        WireContract::read('frame/hilos_impersonation_policy.json')->prove([
            'view-only' => static fn (WireContractCase $case) => $case->assertSent($view),
            'may-act' => static fn (WireContractCase $case) => $case->assertSent($act),
            'disabled' => static fn (WireContractCase $case) => $case->assertSent($off),
        ]);
    }

    public function testThemeSettingsWireContract(): void
    {
        $signal = HilosSignalConstants::HILOS_THEME_SETTINGS;
        $system = $this->settingFrame($signal, ThemeSettingsCatalog::SWITCHING_ENABLED_KEY, 'false');
        $dark = $this->settingFrame($signal, ThemeSettingsCatalog::DEFAULT_THEME_KEY, ThemeSettingsCatalog::DARK);
        $this->writeSetting(ThemeSettingsCatalog::SWITCHING_ENABLED_KEY, 'true');
        $light = $this->settingFrame($signal, ThemeSettingsCatalog::DEFAULT_THEME_KEY, ThemeSettingsCatalog::LIGHT);

        WireContract::read('frame/hilos_theme_settings.json')->prove([
            'fixed-system' => static fn (WireContractCase $case) => $case->assertSent($system),
            'fixed-dark' => static fn (WireContractCase $case) => $case->assertSent($dark),
            'switchable-light' => static fn (WireContractCase $case) => $case->assertSent($light),
        ]);
    }

    public function testSecondFactorPolicyWireContract(): void
    {
        $signal = HilosSignalConstants::HILOS_SECOND_FACTOR_POLICY;
        $key = SecondFactorSettings::REQUIRED_KEY;
        $admins = $this->settingFrame($signal, $key, SecondFactorSettings::REQUIRED_ADMINS);
        $everyone = $this->settingFrame($signal, $key, SecondFactorSettings::REQUIRED_EVERYONE);
        $optional = $this->settingFrame($signal, $key, SecondFactorSettings::REQUIRED_NONE);
        $this->writeSetting(SecondFactorSettings::FORGET_TRUSTS_ON_DISABLE_KEY, 'false');
        $off = $this->settingFrame($signal, SecondFactorSettings::ENABLED_KEY, 'false');

        WireContract::read('frame/hilos_second_factor_policy.json')->prove([
            'required-for-admins' => static fn (WireContractCase $case) => $case->assertSent($admins),
            'required-for-everyone' => static fn (WireContractCase $case) => $case->assertSent($everyone),
            'optional' => static fn (WireContractCase $case) => $case->assertSent($optional),
            'disabled' => static fn (WireContractCase $case) => $case->assertSent($off),
        ]);
    }

    /**
     * @param string $mailTransport The selected mail driver
     * @return array{string, string} Policy frames after connecting and disconnecting the SMS gateway
     */
    private function deliveryFrames(string $mailTransport): array
    {
        $overrides = [
            EnvConstants::MAIL_TRANSPORT->name => $mailTransport,
            EnvConstants::MAIL_FILE_DIR->name => '',
            EnvConstants::SMS_PROVIDER->name => '',
        ];
        $previous = [];
        try {
            foreach ($overrides as $key => $value) {
                $previous[$key] = getenv($key, true);
                putenv($key . '=' . $value);
            }

            $key = DeliveryChannelSettings::fieldKey(SmsDeliveryChannel::NAME, SmsDeliveryChannel::FIELD_ENDPOINT_URL);
            $this->writeSetting($key, '');
            $signal = HilosSignalConstants::HILOS_CODE_DELIVERY;

            return [
                $this->settingFrame($signal, $key, 'https://sms.example.invalid/send'),
                $this->settingFrame($signal, $key, ''),
            ];
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /**
     * @param string $signalName Browser signal expected from the write
     * @param string $key Setting to change
     * @param string $value Console input for the setting
     * @return string The daemon's text for the one policy broadcast
     */
    private function settingFrame(string $signalName, string $key, string $value): string
    {
        $frames = $this->writeSetting($key, $value);
        self::assertArrayHasKey($signalName, $frames, "Writing {$key} must publish {$signalName}");
        self::assertCount(1, $frames[$signalName]);

        return $frames[$signalName][0];
    }

    /**
     * @param string $key Setting to change
     * @param string $value Console input for the setting
     * @return array<string, list<string>> Serialized broadcasts grouped by signal name
     */
    private function writeSetting(string $key, string $value): array
    {
        new SettingsLibraryAgent()->onSignalCommand(
            new CommandRequestDTO('session-policy-write', CliCommands::SETTINGS_SET, [
                SettingsCommandConstants::FIELD_KEY => $key,
                SettingsCommandConstants::FIELD_VALUE => $value,
            ]),
            'cli',
            CliCommands::SETTINGS_SET,
        );

        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === SignalTypeConstants::WS_ALL_CONNECTED) {
                $frames[$signal->signalName->getName()][] = WireContractServer::frame($signal);
            }
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof HandoverAnswerSignalData) {
                self::assertNull($signal->data->data->error, $key);
            }
        }

        return $frames;
    }
}

/** Mounts the catalogs and the settings table before the framework starts the rollback scope. */
abstract class SessionPolicyWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private ?SettingsAccessor $previousSetting = null;

    private ?TableContext $previousTable = null;

    private string $previousApp;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousSetting = Hilos::$setting;
        $this->previousTable = Hilos::$table;
        $this->previousApp = Hilos::appClass();
        parent::prepareIntegrationEnvironment();

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SessionPolicyWireApp::class);
        Hilos::$setting = new SettingsAccessor(SessionPolicyWireSettingsCatalog::class);
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            parent::releaseIntegrationEnvironment();
        } finally {
            Hilos::$setting = $this->previousSetting;
            Hilos::$table = $this->previousTable;
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        }
    }
}

abstract class SessionPolicyWireApp extends Hilos
{
    protected const string CODE_CHANNEL_REGISTRY = SessionPolicyWireCodeChannels::class;
}

final class SessionPolicyWireCodeChannels extends CodeChannelRegistry
{
    /** @return array<string, SmsCodeChannel> The installed SMS code channel */
    protected static function channels(): array
    {
        return [SmsCodeChannel::NAME => new SmsCodeChannel()];
    }
}

final class SessionPolicyWireSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Framework setting entries used by this installation */
    public static function getCatalog(): array
    {
        return [
            ...ChannelSettingsCatalog::entriesFor([SmsDeliveryChannel::NAME => new SmsDeliveryChannel()]),
            ...ImpersonationSettingsCatalog::getCatalog(),
            ...SecondFactorSettingsCatalog::getCatalog(),
            ...ThemeSettingsCatalog::getCatalog(),
        ];
    }
}
