<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Analytics commands on the non-production command channel. */
final class AnalyticsCommandConstants
{
    public const string TEST_BROWSER_SESSION = 'test:analytics:browser-session';
    public const string TEST_VISIT = 'test:analytics:visit';
    public const string FIELD_USER_ID = 'userId';
    public const string FIELD_BROWSER_SESSION_ID = 'browserSessionId';
    public const string FIELD_ACTION_NAMES = 'actionNames';
    public const string FIELD_ROTATED = 'rotated';
    public const string FIELD_ENTRY_KEYS = 'entryKeys';
    public const string FIELD_COUNT = 'count';
    public const string FIELD_PROBE_ID = 'probeId';
    public const string FIELD_EXPECTED_IP_SHA256 = 'expectedIpSha256';
    public const string FIELD_RESULT = 'result';
    public const string FIELD_AFTER_GENERATION = 'afterGeneration';
    public const string FIELD_ACTIONS = 'actions';
    public const string FIELD_ACTION_NAME = 'actionName';
    public const string FIELD_OCCURRENCE = 'occurrence';
    public const string FIELD_STATE = 'state';
    public const string FIELD_VISIT_NO = 'visitNo';
    public const string FIELD_PUBLISHED_GENERATION = 'publishedGeneration';
    public const string FIELD_MATCHED_ACTION_COUNT = 'matchedActionCount';
}
