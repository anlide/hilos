<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\MailTransportConfig;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Mail\Template\MailTemplateRegistry;
use Hilos\Mail\Template\ProtectedModeClearedMailTemplate;
use Hilos\Mail\Template\ProtectedModeStuckMailTemplate;
use Hilos\Notification\Delivery\DeliveryShard;
use Hilos\Backup\RestoreNotifier;
use Hilos\Users\AdminAudience;
use Hilos\Utils\Logger;
use Throwable;

/**
 * Reports protected-mode watchdog and slave synchronization warnings without database access.
 *
 * Shaped after {@see RestoreNotifier}, with the one difference that decides everything else about
 * it: **there is no database anywhere in this path.** The alarm fires precisely when the database
 * may be half-written or unreadable, and the master may not read it in any case, so the recipients
 * come from an environment address list rather than from {@see AdminAudience}, and the message
 * rides the raw-send intake ({@see HilosMailer::send()}) rather than a notification - a
 * NotificationDraft is persisted before it is delivered, i.e. it needs the very database the alert
 * is about. SMTP settings are env-only ({@see MailTransportConfig}), so the whole path holds with
 * no database at all.
 *
 * The watchdog supplies its rendered problem; a slave warning supplies a reason whose template
 * this notifier logs before queueing mail. An empty address list is legal and is the
 * ordinary case for a node that will never need a watchdog - it is said once in the log and
 * nothing is sent. Refusing to start over unconfigured mail was rejected for the same reason.
 *
 * Delivery failure never changes anything: the warning's log line is the report that
 * cannot fail, and the reminder is driven by the phase and the clock rather than by whether the
 * previous mail landed.
 */
final class ProtectedModeAlertNotifier
{
    /** @var string Agent id this notifier's own log lines are filed under */
    public const string LOG_AGENT_ID = 'protected-mode-watchdog';

    /** @var string What separates one recipient address from the next in the environment value */
    private const string ADDRESS_SEPARATOR = ',';

    private const int ADDRESS_SCAN_BYTE_PASSES = 4;
    private const int SHARD_HASH_BYTE_PASSES = 3;

    /** Characters removed by PHP's default trim. */
    private const string ADDRESS_WHITESPACE = " \t\n\r\0\x0B";

    /** @var ?list<string> Parsed process configuration; null until read, empty for no addresses or an unreadable value */
    private ?array $recipientAddresses = null;

    /** @var ?Generator<int, int> Shared, once-only configuration preparation */
    private ?Generator $recipientPreparation = null;

    /**
     * Mails the operators that this node is frozen with nothing happening behind it.
     *
     * @param array<string, mixed> $params Rendered template params, keyed by the template's PARAM_*
     */
    public function notifyStuck(array $params): void
    {
        $this->mailEveryone(MailTemplateCatalogConstants::PROTECTED_MODE_STUCK, $params, 'stuck-freeze alert');
    }

    /**
     * Mails the operators that the freeze they were alerted about has been lifted.
     *
     * @param array<string, mixed> $params Rendered template params, keyed by the template's PARAM_*
     */
    public function notifyCleared(array $params): void
    {
        $this->mailEveryone(MailTemplateCatalogConstants::PROTECTED_MODE_CLEARED, $params, 'freeze-lifted notice');
    }

    /**
     * Logs the slave warning before attempting the same raw, env-only mail path as the watchdog.
     *
     * @param array<string, mixed> $params Mail-template boundary params, keyed by the slave template's PARAM_* constants
     */
    public function notifySlaveAlert(array $params): void
    {
        foreach ($this->slaveAlertDelivery($params) ?? [] as $_) {
        }
    }

    /**
     * Logs the warning now and leaves recipient preparation and admission to the caller's ready work.
     *
     * @param array<string, mixed> $params Mail-template boundary params
     * @return ?Generator<int, void> One configured recipient segment per step, absent after a render refusal
     */
    public function slaveAlertDelivery(array $params): ?Generator
    {
        try {
            $content = new MailTemplateRegistry()->render(MailTemplateCatalogConstants::PROTECTED_MODE_SLAVE_ALERT, $params);
        } catch (Throwable $e) {
            Logger::logAgentError(self::LOG_AGENT_ID, 'The slave synchronization warning could not be rendered: ' . $e->getMessage());
            return null;
        }

        Logger::logAgentError(self::LOG_AGENT_ID, $content->subject . "\n" . $content->text);
        return $this->walkSlaveRecipients($this->configuredAddresses(), $params);
    }

    /**
     * @param ?string $configured Original configured address list, absent after a read failure
     * @param array<string, mixed> $params Mail-template boundary params
     * @return Generator<int, void> One segment prepared and, if nonempty, queued per step
     */
    private function walkSlaveRecipients(?string $configured, array $params): Generator
    {
        $what = 'slave synchronization warning';
        $any = false;
        $start = 0;
        $length = $configured === null ? 0 : strlen($configured);
        yield;
        while ($start < $length) {
            $end = strpos($configured, self::ADDRESS_SEPARATOR, $start);
            $address = trim(substr($configured, $start, ($end === false ? $length : $end) - $start));
            if ($address !== '') {
                $any = true;
                $this->queueMail($address, MailTemplateCatalogConstants::PROTECTED_MODE_SLAVE_ALERT, $params, $what);
            }
            $start = $end === false ? $length : $end + strlen(self::ADDRESS_SEPARATOR);
            yield;
        }
        if (!$any) {
            $this->logNoRecipients($what);
        }
    }

    /** @return ?string Original receiver configuration when readable */
    private function configuredAddresses(): ?string
    {
        try {
            return Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS]->string();
        } catch (EnvException $e) {
            Logger::logAgentError(
                self::LOG_AGENT_ID,
                'The alert recipient list is unreadable, so nothing can be sent: ' . $e->getMessage(),
            );
            return null;
        }
    }

    /**
     * The addresses the alert goes to, as the environment names them.
     *
     * Blank entries are dropped rather than refused: an operator editing a list by hand leaves a
     * trailing comma, and an alert about an unreachable node is not the place to be strict about
     * punctuation. An unreadable value reads as no recipients at all, which the caller reports.
     * The process configuration is parsed once, including an empty or unreadable list.
     *
     * @return list<string> Recipient addresses, empty when none are configured
     */
    public function recipients(): array
    {
        $work = $this->prepareRecipients();
        while ($work->valid()) {
            $work->next();
        }
        return $this->recipientAddresses;
    }

    /** @return Generator<int, int> Retained configuration parse, already complete after the first read */
    public function prepareRecipients(): Generator
    {
        return $this->recipientPreparation ??= $this->parseRecipients();
    }

    /** @return Generator<int, int> Paid scanning, trimming and ordered insertion of address segments */
    private function parseRecipients(): Generator
    {
        yield 0;
        $configured = $this->configuredAddresses();
        $addresses = [];
        if ($configured !== null) {
            $length = strlen($configured);
            $limit = intdiv(FreezePayloadRetirement::BYTES_PER_STEP, self::ADDRESS_SCAN_BYTE_PASSES);
            $address = '';
            $whitespace = '';
            for ($offset = 0; $offset < $length; $offset += $bytes) {
                $bytes = min($limit, $length - $offset);
                yield self::ADDRESS_SCAN_BYTE_PASSES * $bytes;
                $chunk = substr($configured, $offset, $bytes);
                for ($start = 0; $start < $bytes; $start = $end + 1) {
                    yield 0;
                    $end = strpos($chunk, self::ADDRESS_SEPARATOR, $start);
                    $piece = substr($chunk, $start, ($end === false ? $bytes : $end) - $start);
                    $piece = $address === '' ? ltrim($piece, self::ADDRESS_WHITESPACE) : $piece;
                    $trimmed = rtrim($piece, self::ADDRESS_WHITESPACE);
                    if ($trimmed === '') {
                        $whitespace .= $piece;
                    } else {
                        // Only copy whitespace into the address when it proves to be interior.
                        for ($at = 0, $space = strlen($whitespace); $at < $space; $at += $count) {
                            $count = min($limit, $space - $at);
                            yield 2 * $count;
                            $address .= substr($whitespace, $at, $count);
                        }
                        $address .= $trimmed;
                        $whitespace = substr($piece, strlen($trimmed));
                    }
                    if ($end === false) {
                        break;
                    }
                    if ($address !== '') {
                        $addresses[] = $address;
                    }
                    $address = '';
                    $whitespace = '';
                }
            }
            if ($address !== '') {
                yield 0;
                $addresses[] = $address;
            }
        }
        $this->recipientAddresses = $addresses;
    }

    /**
     * @param array<string, mixed> $params Prepared params for the existing raw mail template
     * @param bool $cleared Whether this is the all-clear
     * @return Generator<int, ?int> Paid preparation, with null immediately before each handoff or an empty delivery
     */
    public function preparedDelivery(array $params, bool $cleared): Generator
    {
        $work = $this->prepareRecipients();
        while ($work->valid()) {
            yield $work->current();
            $work->next();
        }
        $what = $cleared ? 'freeze-lifted notice' : 'stuck-freeze alert';
        $template = $cleared ? MailTemplateCatalogConstants::PROTECTED_MODE_CLEARED : MailTemplateCatalogConstants::PROTECTED_MODE_STUCK;
        if ($this->recipientAddresses === []) {
            yield null;
            $this->logNoRecipients($what);
            return;
        }
        if (Hilos::$mail === null) {
            yield null;
            return;
        }

        $handedOff = false;
        $limit = intdiv(FreezePayloadRetirement::BYTES_PER_STEP, self::SHARD_HASH_BYTE_PASSES);
        foreach ($this->recipientAddresses as $address) {
            yield 0;
            try {
                $context = hash_init('crc32b');
                for ($offset = 0, $length = strlen($address); $offset < $length; $offset += $bytes) {
                    $bytes = min($limit, $length - $offset);
                    yield self::SHARD_HASH_BYTE_PASSES * $bytes;
                    hash_update($context, strtolower(substr($address, $offset, $bytes)));
                }
                $shard = DeliveryShard::indexFor(
                    (int) hexdec(hash_final($context)),
                    Hilos::$env === null ? 1 : Hilos::$env[EnvConstants::MAIL_WORKER_COUNT]->int(),
                );
                yield null;
                $handedOff = true;
                $this->queueMail($address, $template, $params, $what, $shard);
            } catch (Throwable $e) {
                $this->logQueueFailure($what, $address, $e);
            }
        }
        if (!$handedOff) {
            yield null;
        }
    }

    /**
     * Queues one message per configured recipient, and says so when there are none.
     *
     * One message per address rather than one with several recipients, because the mail pool shards
     * by address ({@see HilosMailer::shardKeyForAddress()}): each lands on the agent that owns that
     * address, and one unreachable mailbox cannot hold up the others.
     *
     * Every failure is swallowed after being logged. This runs on the master, inside the daemon
     * loop, over a node that is already in trouble - an exception escaping here would end the run
     * loop and kill the one process able to report the freeze at all.
     *
     * @param string $templateKey Mail template to render
     * @param array<string, mixed> $params Rendered template params
     * @param string $what What is being sent, for the log line
     */
    private function mailEveryone(string $templateKey, array $params, string $what): void
    {
        $recipients = $this->recipients();
        if ($recipients === []) {
            $this->logNoRecipients($what);
            return;
        }

        foreach ($recipients as $address) {
            $this->queueMail($address, $templateKey, $params, $what);
        }
    }

    /** @param string $what What would have been sent */
    private function logNoRecipients(string $what): void
    {
        Logger::logAgentError(
            self::LOG_AGENT_ID,
            "A {$what} is up and there is nobody to write to: "
            . EnvConstants::HILOS_PROTECTED_MODE_ALERT_EMAILS->name . ' names no address',
        );
    }

    /**
     * @param string $address Configured receiver of one raw mail
     * @param string $templateKey Mail template to render
     * @param array<string, mixed> $params Rendered template params
     * @param string $what What is being sent, for the log line
     * @param ?int $shard Existing pool shard, when computed in portions
     */
    private function queueMail(string $address, string $templateKey, array $params, string $what, ?int $shard = null): void
    {
        try {
            Hilos::$mail?->send(new MailSendSignalData(
                to: $address,
                shardKey: $shard ?? HilosMailer::shardKeyForAddress($address),
                templateKey: $templateKey,
                params: $params,
            ));
        } catch (Throwable $e) {
            $this->logQueueFailure($what, $address, $e);
        }
    }

    /**
     * @param string $what Current notice
     * @param string $address Configured receiver
     * @param Throwable $e Refusal from the raw-send intake
     */
    private function logQueueFailure(string $what, string $address, Throwable $e): void
    {
        Logger::logAgentError(self::LOG_AGENT_ID, "The {$what} could not be queued for {$address}: {$e->getMessage()}");
    }
}
