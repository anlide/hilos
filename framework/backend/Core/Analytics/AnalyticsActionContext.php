<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Connection identity confirmed by the master when it accepted a browser action. */
final readonly class AnalyticsActionContext
{
    public const string META_TS = 'userActionContextTs';

    public const string META_USER_ID = 'userActionContextUserId';

    public const string META_SESSION_ID = 'userActionContextSessionId';

    /**
     * @param ?int $userId Confirmed person, or null for a guest
     * @param ?int $sessionId Confirmed session, when the registry carries sessions
     * @param int $ts Confirmation time in Unix milliseconds
     */
    public function __construct(public ?int $userId, public ?int $sessionId, public int $ts)
    {
    }

    /**
     * @param array<string, mixed> $meta Internal signal metadata
     * @return ?self Confirmed identity, or null when the context is missing or malformed
     */
    public static function fromMeta(array $meta): ?self
    {
        $ts = $meta[self::META_TS] ?? null;
        if (!is_int($ts) || $ts <= 0) {
            return null;
        }

        $userId = $meta[self::META_USER_ID] ?? null;
        if (array_key_exists(self::META_USER_ID, $meta) && (!is_int($userId) || $userId <= 0)) {
            return null;
        }

        $sessionId = $meta[self::META_SESSION_ID] ?? null;
        if (array_key_exists(self::META_SESSION_ID, $meta) && (!is_int($sessionId) || $sessionId <= 0)) {
            return null;
        }

        return new self($userId, $sessionId, $ts);
    }

    /** @return array<string, int> Confirmation metadata carried beside the action key */
    public function toMeta(): array
    {
        $meta = [self::META_TS => $this->ts];
        if ($this->userId !== null) {
            $meta[self::META_USER_ID] = $this->userId;
        }
        if ($this->sessionId !== null) {
            $meta[self::META_SESSION_ID] = $this->sessionId;
        }

        return $meta;
    }
}
