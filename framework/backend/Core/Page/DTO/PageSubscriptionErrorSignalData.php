<?php

declare(strict_types=1);

namespace Hilos\Core\Page\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\PageErrorCode;
use Hilos\Core\Page\PageErrorMessages;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\I18n\Translation\TabTranslationDecision;

/**
 * PageSubscriptionErrorSignalData - Error signal data for page subscription failures.
 *
 * Sent when AbstractPage::onSubscribe throws PageSubscriptionException.
 * The subscription remains active, but the client receives structured error info.
 */
class PageSubscriptionErrorSignalData extends BaseDTO implements SignalDataInterface
{
    /** Wire key for the optional ready deletion line. Absent when the refusal has none. */
    public const string transitionMessage = 'transitionMessage';
    public const string translationRevision = 'translationRevision';

    /** @var int Fewest links a refusal trail carries: one ancestor and the requested page */
    private const int PAGE_BREADCRUMB_MIN_LINKS = 2;

    /**
     * Creates page subscription error signal data.
     *
     * @param string $page Page name that failed subscription
     * @param int $httpCode HTTP status code (404, 403, 500, etc.)
     * @param string $errorCode Machine-readable error code ('not_found', 'forbidden', etc.)
     * @param string $title Public refusal title
     * @param string $message Public refusal description
     * @param ?string $transitionMessage Ready deletion line, or null when the refusal has none
     * @param ?list<array{page: string, label: string}> $pageBreadcrumb Static refusal trail, or null when the refusal has none
     * @param ?int $translationRevision Decision accepted for this connection, absent on unnumbered answers
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public function __construct(
        public readonly string $page,
        public readonly int $httpCode,
        public readonly string $errorCode,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $transitionMessage = null,
        public readonly ?array $pageBreadcrumb = null,
        public readonly ?int $translationRevision = null,
    ) {
        if ($translationRevision !== null && !TabTranslationDecision::isSafeNumber($translationRevision)) {
            throw new InvalidArgumentException('Translation revision must be a positive safe integer');
        }
    }

    /**
     * Builds the public refusal without accepting an exception's diagnostic text.
     *
     * A 404 does not grow a deletion line on its own. The line is present only
     * when the caller passes one.
     *
     * A 404 carries the static catalog trail of its page, whichever process sends it, so
     * a live deletion and a reload answer with the same links. An unserved admin page - the
     * dashboard or anything under one of its sections - is the exception: its tree is not
     * named to a client the project does not serve it to. Every other status has no trail.
     * Only the in-memory catalog is read, which keeps the master's refusal path light.
     *
     * @param string $page Page name that failed subscription
     * @param int $httpCode HTTP status of the refusal
     * @param string $errorCode Machine-readable refusal code
     * @param ?string $transitionMessage Ready deletion line, or null when the refusal has none
     * @param ?int $translationRevision Decision accepted for this connection, absent on unnumbered answers
     * @return static Refusal with catalog wording
     * @throws InvalidArgumentException When the revision is outside the browser integer range
     */
    public static function forStatus(
        string $page,
        int $httpCode,
        string $errorCode,
        ?string $transitionMessage = null,
        ?int $translationRevision = null,
    ): static {
        $text = PageErrorMessages::forStatus($httpCode);
        $pageBreadcrumb = self::carriesBreadcrumb($page, $httpCode, $errorCode)
            ? PageCatalogResolver::refusalBreadcrumb($page)
            : null;

        return new static($page, $httpCode, $errorCode, $text->title, $text->message, $transitionMessage, $pageBreadcrumb, $translationRevision);
    }

    /**
     * Converts error data to array for transport.
     *
     * The deletion line and the trail are each omitted entirely when null, so an
     * ordinary refusal carries no key for them.
     *
     * @return array<string, mixed> Error data as array
     */
    public function toArray(): array
    {
        $payload = [
            'page' => $this->page,
            'httpCode' => $this->httpCode,
            'errorCode' => $this->errorCode,
            'title' => $this->title,
            'message' => $this->message,
        ];
        if ($this->transitionMessage !== null) {
            $payload[self::transitionMessage] = $this->transitionMessage;
        }
        if ($this->pageBreadcrumb !== null) {
            $payload[PageCatalogConstants::WIRE_PAGE_BREADCRUMB] = $this->pageBreadcrumb;
        }
        if ($this->translationRevision !== null) {
            $payload[self::translationRevision] = $this->translationRevision;
        }

        return $payload;
    }

    /**
     * Creates error data from array.
     *
     * Status, code and public wording are required; malformed payloads are refused.
     * The deletion line may be absent. A present null, non-string or empty value is refused.
     * The trail may be absent too; a present one is a list of at least two links, each with
     * a non-empty page and label.
     *
     * @param array<string, mixed> $data Source data
     * @return static Error data instance
     * @throws InvalidFormatException When a field is missing, mistyped, or empty, or an optional field is present but malformed
     */
    public static function fromArray(array $data): static
    {
        $revision = array_key_exists(self::translationRevision, $data) ? self::requireInt($data, self::translationRevision) : null;
        if ($revision !== null && !TabTranslationDecision::isSafeNumber($revision)) {
            throw new InvalidFormatException('Translation revision must be a positive safe integer');
        }

        $title = self::requireString($data, 'title');
        $message = self::requireString($data, 'message');
        if ($title === '' || $message === '') {
            throw new InvalidFormatException('Page subscription error title and message must be non-empty');
        }

        $transitionMessage = null;
        if (array_key_exists(self::transitionMessage, $data)) {
            $transitionMessage = $data[self::transitionMessage];
            if (!is_string($transitionMessage) || $transitionMessage === '') {
                throw new InvalidFormatException(
                    'Page subscription error transition message must be a non-empty string',
                );
            }
        }

        return new static(
            page: self::requireString($data, 'page'),
            httpCode: self::requireInt($data, 'httpCode'),
            errorCode: self::requireString($data, 'errorCode'),
            title: $title,
            message: $message,
            transitionMessage: $transitionMessage,
            pageBreadcrumb: array_key_exists(PageCatalogConstants::WIRE_PAGE_BREADCRUMB, $data)
                ? self::readBreadcrumb($data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB])
                : null,
            translationRevision: $revision,
        );
    }

    /**
     * Tells whether a refusal may carry its page's catalog trail.
     *
     * @param string $page Refused page key
     * @param int $httpCode HTTP status of the refusal
     * @param string $errorCode Machine-readable refusal code
     * @return bool Whether the trail is looked up: a 404 other than an unserved admin page
     */
    private static function carriesBreadcrumb(string $page, int $httpCode, string $errorCode): bool
    {
        if ($httpCode !== HttpConstants::HTTP_NOT_FOUND) {
            return false;
        }

        return $errorCode !== PageErrorCode::NOT_SERVED
            || ($page !== HilosPageConstants::HILOS_DASHBOARD && PageCatalogResolver::topSection($page) === null);
    }

    /**
     * Reads a present refusal trail.
     *
     * @param mixed $value Value under the trail key
     * @return list<array{page: string, label: string}> Links root first
     * @throws InvalidFormatException When the trail is not a list of at least two links with a non-empty page and label
     */
    private static function readBreadcrumb(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < self::PAGE_BREADCRUMB_MIN_LINKS) {
            throw new InvalidFormatException('Page subscription error breadcrumb must be a list of at least two links');
        }

        $crumbs = [];
        foreach ($value as $link) {
            $page = is_array($link) ? $link[PageCatalogConstants::WIRE_CRUMB_PAGE] ?? null : null;
            $label = is_array($link) ? $link[PageCatalogConstants::WIRE_CRUMB_LABEL] ?? null : null;
            if (!is_string($page) || $page === '' || !is_string($label) || $label === '') {
                throw new InvalidFormatException('Page subscription error breadcrumb link must carry a non-empty page and label');
            }
            $crumbs[] = [PageCatalogConstants::WIRE_CRUMB_PAGE => $page, PageCatalogConstants::WIRE_CRUMB_LABEL => $label];
        }

        return $crumbs;
    }
}
