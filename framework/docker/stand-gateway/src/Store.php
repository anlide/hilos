<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Closure;

/**
 * Store - the stand gateway's state, which has to survive between requests.
 *
 * Which numbers are declared absent from Telegram, how a provider route answers the calls
 * a spec declared a behavior for, the releases a spec sent for held answers, the world of the
 * OAuth emulator - which accounts exist at a provider, which codes and tokens it has handed
 * out, and the orders for expired codes - what the local and the external model answer next,
 * prepared flag-icons files and published CLDR release declarations share one JSON file.
 * Writes take an exclusive lock. A resident keeps no store of its own.
 *
 * The file was forced by PHP's built-in server, which re-entered the script for every
 * request and kept nothing in memory. The gateway has been one long-lived process since
 * it moved onto the framework's server (HIL-921), so that reason is gone; the file stays
 * because it still works, not because memory would not.
 *
 * What arrived is deliberately NOT here (HIL-653). A caught message leaves as a letter
 * to Mailpit, so the readable side of every channel is the inbox a person already
 * opens. The two models alone keep scoped observations here - arrival ordinals and image hashes, and
 * for the external one the destination, the model asked for and a fingerprint of the credential -
 * without prompts, bytes or the value of a key.
 *
 * The file is deliberately not a volume. State that outlives the container would
 * make a spec's outcome depend on what an earlier run left behind, which is exactly
 * the class of flake a stand exists to remove.
 */
final class Store
{
    /** Path of the state file inside the container. */
    private const string PATH = '/tmp/stand-gateway-state.json';

    /** State before any spec arranged anything, and after a reset. */
    private const array EMPTY_STATE = [
        'reachable' => [],
        'behaviors' => [],
        'releases' => [],
        'oauthAccounts' => [],
        'oauthCodes' => [],
        'oauthTokens' => [],
        'oauthExpiredCodes' => [],
        'answers' => [],
        'modelRequests' => [],
        'externalAnswers' => [],
        'externalRequests' => [],
        'flagIcons' => [],
        'cldr' => [],
    ];

    /** @var array<string, array<string, array<int, Closure(): void>>> Process-local wait handles, never stored rows */
    private static array $releaseSubscribers = [];

    private static int $nextReleaseSubscriber = 0;

    /**
     * Declares whether a number can be reached on Telegram.
     *
     * @param string $phoneNumber Number to declare
     * @param bool $reachable Whether checkSendAbility should accept it
     */
    public static function setReachable(string $phoneNumber, bool $reachable): void
    {
        self::mutate(static function (array $state) use ($phoneNumber, $reachable): array {
            $state['reachable'][$phoneNumber] = $reachable;

            return $state;
        });
    }

    /**
     * Whether a number is reachable.
     *
     * Unknown numbers are reachable, which is the default a spec should not have to
     * arrange: the interesting case is the one a test declares absent on purpose.
     *
     * @param string $phoneNumber Number to check
     * @return bool True unless a spec declared this number absent
     */
    public static function isReachable(string $phoneNumber): bool
    {
        return self::read()['reachable'][$phoneNumber] ?? true;
    }

    /**
     * Puts a declared behavior at the end of the queue of one provider route and key.
     *
     * A queue rather than one slot, because one declaration answers one call: a spec that
     * declares three refusals gets a provider that fails three retries, and a sequence of
     * different behaviors plays out in the order it was declared.
     *
     * @param string $path Provider route the behavior applies to
     * @param string $key Value of the call the behavior is keyed by
     * @param Behavior $behavior Declared behavior
     */
    public static function pushBehavior(string $path, string $key, Behavior $behavior): void
    {
        self::mutate(static function (array $state) use ($path, $key, $behavior): array {
            $state['behaviors'][$path][$key][] = $behavior->toArray();

            return $state;
        });
    }

    /**
     * Takes the behavior declared next for one call of a provider route.
     *
     * A call nothing was declared for is answered off the shared lock and does not rewrite
     * the file - that is nearly every call the product makes. A taken behavior is gone: an
     * emptied queue and an emptied route are removed with it.
     *
     * @param string $path Provider route that was called
     * @param string $key Value of the call the behavior is keyed by
     * @return ?Behavior Behavior to play out on this call, null when none is declared
     */
    public static function takeBehavior(string $path, string $key): ?Behavior
    {
        if (!isset(self::read()['behaviors'][$path][$key])) {
            return null;
        }

        $taken = null;
        self::mutate(static function (array $state) use ($path, $key, &$taken): array {
            if (!isset($state['behaviors'][$path][$key])) {
                return $state;
            }

            $taken = array_shift($state['behaviors'][$path][$key]);
            if ($state['behaviors'][$path][$key] === []) {
                unset($state['behaviors'][$path][$key]);
            }
            if ($state['behaviors'][$path] === []) {
                unset($state['behaviors'][$path]);
            }

            return $state;
        });

        return $taken === null ? null : Behavior::fromArray($taken);
    }

    /**
     * Adds one release to the releases waiting for an answer held on one provider route and key.
     *
     * A count rather than one flag, because one release lets out one held answer: a spec that
     * releases twice lets out two calls of the pair. A release that comes before the call waits
     * here, so the call it is meant for leaves the moment it arrives and a spec does not have to
     * catch that moment.
     *
     * @param string $path Provider route whose held answer is released
     * @param string $key Value of the call the held answer is keyed by
     */
    public static function pushRelease(string $path, string $key): void
    {
        self::mutate(static function (array $state) use ($path, $key): array {
            $state['releases'][$path][$key] = ($state['releases'][$path][$key] ?? 0) + 1;

            return $state;
        }, static function () use ($path, $key): void {
            foreach (self::$releaseSubscribers[$path][$key] ?? [] as $wake) {
                $wake();
            }
        });
    }

    /**
     * Subscribes to successful mutations of one pair, without consuming its persisted tokens.
     * The callback only records readiness; clients unsubscribe before detach or after release.
     *
     * @param string $path Provider route of the waiting answer
     * @param string $key Key of the waiting answer
     * @param Closure(): void $wake Enqueue the existing client portion, without Store access
     * @return Closure(): void Idempotent cancellation of this subscription
     */
    public static function subscribeRelease(string $path, string $key, Closure $wake): Closure
    {
        $id = ++self::$nextReleaseSubscriber;
        self::$releaseSubscribers[$path][$key][$id] = $wake;

        return static function () use ($path, $key, $id): void {
            unset(self::$releaseSubscribers[$path][$key][$id]);
            if ((self::$releaseSubscribers[$path][$key] ?? null) === []) {
                unset(self::$releaseSubscribers[$path][$key]);
            }
            if ((self::$releaseSubscribers[$path] ?? null) === []) {
                unset(self::$releaseSubscribers[$path]);
            }
        };
    }

    /**
     * Spends one release of a provider route and key, if there is one.
     *
     * A pair nothing was released for is answered off the shared lock and does not rewrite the
     * file. A bound answer checks at arrival and after its pair's release mutation. A spent last release is
     * gone, and an emptied route is removed with it.
     *
     * @param string $path Provider route of the held answer
     * @param string $key Value of the call the held answer is keyed by
     * @return bool Whether a release was spent, that is whether the held answer may leave
     */
    public static function takeRelease(string $path, string $key): bool
    {
        if (!isset(self::read()['releases'][$path][$key])) {
            return false;
        }

        $taken = false;
        self::mutate(static function (array $state) use ($path, $key, &$taken): array {
            if (!isset($state['releases'][$path][$key])) {
                return $state;
            }

            $taken = true;
            $state['releases'][$path][$key]--;
            if ($state['releases'][$path][$key] <= 0) {
                unset($state['releases'][$path][$key]);
            }
            if ($state['releases'][$path] === []) {
                unset($state['releases'][$path]);
            }

            return $state;
        });

        return $taken;
    }

    /**
     * Puts a dictated model answer at the end of the queue of one key.
     *
     * A queue for the same reason a behavior has one: one dictation answers one call, and three
     * dictations on one key answer three calls in the order they were made - which is how a spec
     * writes "first a refusal, then a permission". The route is not part of the key, because the
     * model has one.
     *
     * @param string $key String the answer is keyed by, looked for in the prompt of a call
     * @param string $response Text the model answers with
     */
    public static function pushAnswer(string $key, string $response): void
    {
        self::mutate(static function (array $state) use ($key, $response): array {
            $state['answers'][$key][] = $response;

            return $state;
        });
    }

    /**
     * Takes the model answer dictated next for one key.
     *
     * A key nothing is dictated for is answered off the shared lock and does not rewrite the file.
     * A taken answer is gone, and an emptied queue is removed with it.
     *
     * @param string $key String the answer is keyed by
     * @return ?string Text to answer the call with, null when none is dictated
     */
    public static function takeAnswer(string $key): ?string
    {
        if (!isset(self::read()['answers'][$key])) {
            return null;
        }

        $taken = null;
        self::mutate(static function (array $state) use ($key, &$taken): array {
            if (!isset($state['answers'][$key])) {
                return $state;
            }

            $taken = array_shift($state['answers'][$key]);
            if ($state['answers'][$key] === []) {
                unset($state['answers'][$key]);
            }

            return $state;
        });

        return $taken;
    }

    /**
     * Records a real model request before its answer can be delayed.
     *
     * @param string $key Announced correlation key matched by the provider route
     * @param list<string> $imageHashes Hashes of the decoded image bytes, empty for text
     */
    public static function observeModelRequest(string $key, array $imageHashes): void
    {
        self::mutate(static function (array $state) use ($key, $imageHashes): array {
            $state['modelRequests'][$key][] = [
                'ordinal' => count($state['modelRequests'][$key] ?? []) + 1,
                'key' => $key,
                'imageHashes' => $imageHashes,
            ];

            return $state;
        });
    }

    /**
     * @param string $key Test whose observations are requested
     * @return list<array{ordinal: int, key: string, imageHashes: list<string>}> Requests in arrival order
     */
    public static function modelRequests(string $key): array
    {
        return self::read()['modelRequests'][$key] ?? [];
    }

    /**
     * Forgets only one test's observations and unspent model arrangements, its unspent releases
     * among them. A delayed connection already holds its own answer and behavior; it never writes
     * an old Store snapshot back.
     *
     * @param string $path Model provider route whose behaviors and releases are removed
     * @param string $key Test whose arrangements and observations are removed
     */
    public static function forgetModel(string $path, string $key): void
    {
        self::mutate(static function (array $state) use ($path, $key): array {
            unset(
                $state['modelRequests'][$key],
                $state['answers'][$key],
                $state['behaviors'][$path][$key],
                $state['releases'][$path][$key],
            );
            if (($state['behaviors'][$path] ?? null) === []) {
                unset($state['behaviors'][$path]);
            }
            if (($state['releases'][$path] ?? null) === []) {
                unset($state['releases'][$path]);
            }

            return $state;
        });
    }

    /**
     * The first announced key a prompt contains.
     *
     * Looked for among the keys of dictated answers first and then among the keys of behaviors
     * declared for the route, each in the order its queue was opened; the first key the
     * prompt contains as a substring wins. The answers go first because a dictated answer is the
     * case this search exists for; the behaviors are searched at all so a spec that wants the route
     * to fail - a 500, a delay, a cut - does not also have to dictate a text it never expects.
     *
     * @param string $path Provider route whose behaviors are searched too
     * @param string $prompt Prompt of the call
     * @return ?string First announced key the prompt contains, null when it contains none
     */
    public static function keyAnnouncedIn(string $path, string $prompt): ?string
    {
        $state = self::read();
        $keys = [...array_keys($state['answers']), ...array_keys($state['behaviors'][$path] ?? [])];

        foreach ($keys as $key) {
            if (str_contains($prompt, (string)$key)) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * Puts a dictation for the external model at the end of the queue of one key.
     *
     * One queue holds both kinds - an answer and a provider error - because a spec writes "first a
     * 429, then the answer" as two dictations on one key, and they must play out in that order.
     * The entrance is not part of the key: a dictation answers whichever entrance the product's
     * call with the key arrives at, and the observation says which one it was.
     *
     * @param string $key String the dictation is keyed by, looked for in the text of a call
     * @param array{kind: string, response?: string, inputTokens?: int, outputTokens?: int, stopReason?: string, status?: int} $answer
     *     Dictation as {@see ExternalModelRoutes} shaped it, a key it did not dictate absent
     */
    public static function pushExternalAnswer(string $key, array $answer): void
    {
        self::mutate(static function (array $state) use ($key, $answer): array {
            $state['externalAnswers'][$key][] = $answer;

            return $state;
        });
    }

    /**
     * Takes the external model dictation made next for one key.
     *
     * A key nothing is dictated for is answered off the shared lock and does not rewrite the file.
     * A taken dictation is gone, and an emptied queue is removed with it.
     *
     * @param string $key String the dictation is keyed by
     * @return ?array{kind: string, response?: string, inputTokens?: int, outputTokens?: int, stopReason?: string, status?: int}
     *     Dictation to answer the call with, null when none is dictated
     */
    public static function takeExternalAnswer(string $key): ?array
    {
        if (!isset(self::read()['externalAnswers'][$key])) {
            return null;
        }

        $taken = null;
        self::mutate(static function (array $state) use ($key, &$taken): array {
            if (!isset($state['externalAnswers'][$key])) {
                return $state;
            }

            $taken = array_shift($state['externalAnswers'][$key]);
            if ($state['externalAnswers'][$key] === []) {
                unset($state['externalAnswers'][$key]);
            }

            return $state;
        });

        return $taken;
    }

    /**
     * Records a real external model request before its answer can be delayed or refused.
     *
     * Neither the text of the call nor the value of its credential is kept: the spec reads what it
     * coined itself, and a fingerprint is enough to tell which credential the product sent.
     *
     * @param string $key Announced correlation key matched by the entrance
     * @param string $destination Entrance the call arrived at: openai, compatible or claude
     * @param string $protocol Protocol of that entrance: chat-completions or messages
     * @param ?string $model Model the call asked for, null when the call named none as a string
     * @param ?string $credential Fingerprint of the credential the call carried, null when it carried none
     * @param list<string> $imageHashes Hashes of the decoded image bytes, empty for text
     */
    public static function observeExternalRequest(
        string $key,
        string $destination,
        string $protocol,
        ?string $model,
        ?string $credential,
        array $imageHashes,
    ): void {
        self::mutate(static function (array $state) use ($key, $destination, $protocol, $model, $credential, $imageHashes): array {
            $state['externalRequests'][$key][] = [
                'ordinal' => count($state['externalRequests'][$key] ?? []) + 1,
                'key' => $key,
                'destination' => $destination,
                'protocol' => $protocol,
                'model' => $model,
                'credential' => $credential,
                'imageHashes' => $imageHashes,
            ];

            return $state;
        });
    }

    /**
     * @param string $key Test whose observations are requested
     * @return list<array{ordinal: int, key: string, destination: string, protocol: string, model: ?string, credential: ?string,
     *     imageHashes: list<string>}> Requests in arrival order
     */
    public static function externalRequests(string $key): array
    {
        return self::read()['externalRequests'][$key] ?? [];
    }

    /**
     * Forgets only one test's external model observations and unspent arrangements, its unspent
     * behaviors and releases on every entrance among them. The local model's answers and
     * observations stay: they are another resident's, even under the same key.
     *
     * @param list<string> $paths Entrances whose behaviors and releases are removed
     * @param string $key Test whose arrangements and observations are removed
     */
    public static function forgetExternal(array $paths, string $key): void
    {
        self::mutate(static function (array $state) use ($paths, $key): array {
            unset($state['externalRequests'][$key], $state['externalAnswers'][$key]);
            foreach ($paths as $path) {
                unset($state['behaviors'][$path][$key], $state['releases'][$path][$key]);
                if (($state['behaviors'][$path] ?? null) === []) {
                    unset($state['behaviors'][$path]);
                }
                if (($state['releases'][$path] ?? null) === []) {
                    unset($state['releases'][$path]);
                }
            }

            return $state;
        });
    }

    /**
     * The first announced key the text of an external model call contains.
     *
     * Searched the way {@see keyAnnouncedIn()} searches a prompt: the keys of external dictations
     * first, then the keys of behaviors declared for the entrance, the first key the text contains
     * as a substring winning. The local model's answers are not searched - a key dictated to one
     * model does not answer a call to the other.
     *
     * @param string $path Entrance whose behaviors are searched too
     * @param string $text Text of the call, its parts joined
     * @return ?string First announced key the text contains, null when it contains none
     */
    public static function externalKeyAnnouncedIn(string $path, string $text): ?string
    {
        $state = self::read();
        $keys = [...array_keys($state['externalAnswers']), ...array_keys($state['behaviors'][$path] ?? [])];

        foreach ($keys as $key) {
            if (str_contains($text, (string)$key)) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * Prepares one flag-icons file, replacing whatever was prepared at that address.
     *
     * What is kept is which picture the address holds, never the picture itself: the pictures are
     * the resident's.
     *
     * @param string $key Test the file belongs to
     * @param string $version Release the file belongs to
     * @param string $code Country code the file is named by
     * @param string $mode Which picture the address holds: valid or invalid
     */
    public static function putFlagIcon(string $key, string $version, string $code, string $mode): void
    {
        self::mutate(static function (array $state) use ($key, $version, $code, $mode): array {
            $state['flagIcons'][$key][$version][$code] = $mode;

            return $state;
        });
    }

    /**
     * Takes one flag-icons file away, if there is one; an emptied release and an emptied test are
     * removed with it.
     *
     * @param string $key Test the file belongs to
     * @param string $version Release the file belongs to
     * @param string $code Country code the file is named by
     */
    public static function dropFlagIcon(string $key, string $version, string $code): void
    {
        self::mutate(static function (array $state) use ($key, $version, $code): array {
            unset($state['flagIcons'][$key][$version][$code]);
            if (($state['flagIcons'][$key][$version] ?? null) === []) {
                unset($state['flagIcons'][$key][$version]);
            }
            if (($state['flagIcons'][$key] ?? null) === []) {
                unset($state['flagIcons'][$key]);
            }

            return $state;
        });
    }

    /**
     * Which picture one flag-icons address holds; a read leaves it as it is.
     *
     * @param string $key Test the file belongs to
     * @param string $version Release the file belongs to
     * @param string $code Country code the file is named by
     * @return ?string Mode the file was prepared with, null when the address holds nothing
     */
    public static function flagIcon(string $key, string $version, string $code): ?string
    {
        return self::read()['flagIcons'][$key][$version][$code] ?? null;
    }

    /**
     * Forgets only one test's flag-icons files and the unspent behaviors and releases declared for
     * them, those of a file nobody prepared included. A connection already holds its own answer and
     * behavior, so an answer on its way is not changed.
     *
     * Behaviors and releases are keyed by the whole address of a file, so they are found by the part
     * of it that names the test; the part ends with its separator, or a test whose key merely starts
     * the same way would lose its own.
     *
     * @param string $path Provider route whose behaviors and releases are removed
     * @param string $key Test whose files are removed
     * @param string $behaviorKeyPrefix Start of every behavior key of that test, its separator included
     */
    public static function forgetFlagIcons(string $path, string $key, string $behaviorKeyPrefix): void
    {
        self::mutate(static function (array $state) use ($path, $key, $behaviorKeyPrefix): array {
            unset($state['flagIcons'][$key]);

            return self::forgetBehaviorPrefix($state, $path, $behaviorKeyPrefix);
        });
    }

    /**
     * Replaces the complete arrangement of one CLDR release.
     *
     * @param string $key Test publishing the release
     * @param string $version Published version
     * @param array<string, string> $parts Explicit package modes
     * @param list<array{list: string, locale: string, code: string}> $omit Names absent from the release
     */
    public static function putCldrRelease(string $key, string $version, array $parts, array $omit): void
    {
        self::mutate(static function (array $state) use ($key, $version, $parts, $omit): array {
            $state['cldr'][$key][$version] = ['parts' => $parts, 'omit' => $omit];

            return $state;
        });
    }

    /**
     * @param string $key Test whose CLDR releases are read
     * @return array<string, array{parts: array<string, string>, omit: list<array{list: string, locale: string, code: string}>}> Releases by version
     */
    public static function cldrReleases(string $key): array
    {
        return self::read()['cldr'][$key] ?? [];
    }

    /**
     * Removes one test's releases and its unspent levers for both CLDR provider routes in one mutation.
     *
     * @param string $key Test whose releases are removed
     * @param list<string> $paths Provider routes to clean up
     * @param string $behaviorKeyPrefix Start of the test's behavior keys, including the separator
     */
    public static function forgetCldr(string $key, array $paths, string $behaviorKeyPrefix): void
    {
        self::mutate(static function (array $state) use ($key, $paths, $behaviorKeyPrefix): array {
            unset($state['cldr'][$key]);
            foreach ($paths as $path) {
                $state = self::forgetBehaviorPrefix($state, $path, $behaviorKeyPrefix);
            }

            return $state;
        });
    }

    /**
     * Removes unspent behaviors and releases for one path and the exact prefix of a test's keys.
     *
     * @param array<string, mixed> $state State held by the current mutation
     * @param string $path Provider route
     * @param string $behaviorKeyPrefix Start of the test's behavior keys, including the separator
     * @return array<string, mixed> State with the matching keys and any emptied route buckets removed
     */
    private static function forgetBehaviorPrefix(array $state, string $path, string $behaviorKeyPrefix): array
    {
        foreach (['behaviors', 'releases'] as $section) {
            foreach (array_keys($state[$section][$path] ?? []) as $behaviorKey) {
                // Cast because an all-digits key comes back from an array as an integer.
                if (str_starts_with((string)$behaviorKey, $behaviorKeyPrefix)) {
                    unset($state[$section][$path][$behaviorKey]);
                }
            }
            if (($state[$section][$path] ?? null) === []) {
                unset($state[$section][$path]);
            }
        }

        return $state;
    }

    /**
     * Declares one account of a provider's world, replacing whatever was declared for that id.
     *
     * @param string $profile Value of the {@see OAuthProfile} case the account lives at
     * @param OAuthAccount $account Account as the spec declared it
     */
    public static function putOAuthAccount(string $profile, OAuthAccount $account): void
    {
        self::mutate(static function (array $state) use ($profile, $account): array {
            $state['oauthAccounts'][$profile][$account->subject] = $account->toArray();

            return $state;
        });
    }

    /**
     * One account of a provider's world.
     *
     * The worlds of two profiles are separate, as they are in life: the same id declared at
     * `github` and at `google` is two different accounts.
     *
     * @param string $profile Value of the {@see OAuthProfile} case to look in
     * @param string $subject Id of the account at that provider
     * @return ?OAuthAccount Declared account, null when no spec declared it
     */
    public static function oauthAccount(string $profile, string $subject): ?OAuthAccount
    {
        $stored = self::read()['oauthAccounts'][$profile][$subject] ?? null;

        return $stored === null ? null : OAuthAccount::fromArray($stored);
    }

    /**
     * Every account of a provider's world, in the order they were declared.
     *
     * @param string $profile Value of the {@see OAuthProfile} case to look in
     * @return list<OAuthAccount> Declared accounts, which the consent screen offers to choose from
     */
    public static function oauthAccounts(string $profile): array
    {
        return array_map(
            static fn(array $stored): OAuthAccount => OAuthAccount::fromArray($stored),
            array_values(self::read()['oauthAccounts'][$profile] ?? []),
        );
    }

    /**
     * Writes down the grant one authorization code stands for.
     *
     * @param string $code Code the consent screen handed to the browser
     * @param OAuthGrant $grant Grant the person gave
     */
    public static function issueOAuthCode(string $code, OAuthGrant $grant): void
    {
        self::mutate(static function (array $state) use ($code, $grant): array {
            $state['oauthCodes'][$code] = $grant->toArray();

            return $state;
        });
    }

    /**
     * Reads the grant behind a code WITHOUT spending it.
     *
     * For the one caller that must not spend anything: the key a behavior declaration is
     * matched by, which the routes work out before the handler runs and on every call.
     *
     * @param string $code Code to look up
     * @return ?OAuthGrant Grant behind the code, null when it is unknown or already spent
     */
    public static function peekOAuthCode(string $code): ?OAuthGrant
    {
        $stored = self::read()['oauthCodes'][$code] ?? null;

        return $stored === null ? null : OAuthGrant::fromArray($stored);
    }

    /**
     * Takes the grant behind a code, spending the code.
     *
     * A code is good once, which is the real thing and not an approximation of it: the second
     * exchange of the same code gets the provider's refusal, because the code is gone from here.
     *
     * @param string $code Code to spend
     * @return ?OAuthGrant Grant behind the code, null when it is unknown or already spent
     */
    public static function takeOAuthCode(string $code): ?OAuthGrant
    {
        if (!isset(self::read()['oauthCodes'][$code])) {
            return null;
        }

        $taken = null;
        self::mutate(static function (array $state) use ($code, &$taken): array {
            if (!isset($state['oauthCodes'][$code])) {
                return $state;
            }

            $taken = $state['oauthCodes'][$code];
            unset($state['oauthCodes'][$code]);

            return $state;
        });

        return $taken === null ? null : OAuthGrant::fromArray($taken);
    }

    /**
     * Writes down the grant one access token stands for.
     *
     * @param string $token Token the exchange handed out
     * @param OAuthGrant $grant Grant the spent code carried
     */
    public static function issueOAuthToken(string $token, OAuthGrant $grant): void
    {
        self::mutate(static function (array $state) use ($token, $grant): array {
            $state['oauthTokens'][$token] = $grant->toArray();

            return $state;
        });
    }

    /**
     * Reads the grant behind an access token; unlike a code, a token is not spent by being used.
     *
     * @param string $token Token to look up
     * @return ?OAuthGrant Grant behind the token, null when it is unknown
     */
    public static function oauthToken(string $token): ?OAuthGrant
    {
        $stored = self::read()['oauthTokens'][$token] ?? null;

        return $stored === null ? null : OAuthGrant::fromArray($stored);
    }

    /**
     * Orders one expired code for an account: the next code a confirmation hands it is born past its lifetime.
     *
     * Orders pile up, one order being one code, the way declared behaviors do: a spec that orders
     * two gets two expired codes in a row. Nothing checks that the account exists - it may be
     * declared later, before the button is pressed.
     *
     * @param string $profile Value of the {@see OAuthProfile} case the account lives at
     * @param string $subject Id of the account at that provider
     */
    public static function orderExpiredOAuthCode(string $profile, string $subject): void
    {
        self::mutate(static function (array $state) use ($profile, $subject): array {
            $state['oauthExpiredCodes'][$profile][$subject] = ($state['oauthExpiredCodes'][$profile][$subject] ?? 0) + 1;

            return $state;
        });
    }

    /**
     * Spends one order for an expired code of an account, if there is one.
     *
     * An account nothing was ordered for is answered off the shared lock and does not rewrite the
     * file - that is nearly every code the consent screen hands out. A spent last order is gone, and
     * an emptied profile is removed with it.
     *
     * @param string $profile Value of the {@see OAuthProfile} case the account lives at
     * @param string $subject Id of the account at that provider
     * @return bool Whether an order was spent, that is whether the code being issued is born expired
     */
    public static function takeExpiredOAuthCodeOrder(string $profile, string $subject): bool
    {
        if (!isset(self::read()['oauthExpiredCodes'][$profile][$subject])) {
            return false;
        }

        $taken = false;
        self::mutate(static function (array $state) use ($profile, $subject, &$taken): array {
            if (!isset($state['oauthExpiredCodes'][$profile][$subject])) {
                return $state;
            }

            $taken = true;
            $state['oauthExpiredCodes'][$profile][$subject]--;
            if ($state['oauthExpiredCodes'][$profile][$subject] <= 0) {
                unset($state['oauthExpiredCodes'][$profile][$subject]);
            }
            if ($state['oauthExpiredCodes'][$profile] === []) {
                unset($state['oauthExpiredCodes'][$profile]);
            }

            return $state;
        });

        return $taken;
    }

    /**
     * Forgets every declared number, every declared behavior and every unspent release, the whole world of the OAuth
     * emulator and its orders for expired codes, every dictated model answer and every model observation, every
     * dictation and observation of the external model, every prepared flag-icons file and every published CLDR release.
     */
    public static function reset(): void
    {
        self::mutate(static fn(): array => self::EMPTY_STATE);
    }

    /**
     * @return array{
     *     reachable: array<string, bool>,
     *     behaviors: array<string, array<string, list<array{status: ?int, delayMs: int, cut: bool, holdMs: int, awaitRelease: bool}>>>,
     *     releases: array<string, array<string, int>>,
     *     oauthAccounts: array<string, array<string, array{subject: string, login: string, name: ?string, email: ?string}>>,
     *     oauthCodes: array<string, array{profile: string, subject: string, clientId: string, redirectUri: string, scope: string, issuedAt: int}>,
     *     oauthTokens: array<string, array{profile: string, subject: string, clientId: string, redirectUri: string, scope: string, issuedAt: int}>,
     *     oauthExpiredCodes: array<string, array<string, int>>,
     *     answers: array<string, list<string>>,
     *     modelRequests: array<string, list<array{ordinal: int, key: string, imageHashes: list<string>}>>,
     *     externalAnswers: array<string, list<array{kind: string, response?: string, inputTokens?: int, outputTokens?: int,
     *         stopReason?: string, status?: int}>>,
     *     externalRequests: array<string, list<array{ordinal: int, key: string, destination: string, protocol: string,
     *         model: ?string, credential: ?string, imageHashes: list<string>}>>,
     *     flagIcons: array<string, array<string, array<string, 'valid'|'invalid'>>>,
     *     cldr: array<string, array<string, array{parts: array<string, string>, omit: list<array{list: string, locale: string, code: string}>}>>
     * } Current state
     */
    private static function read(): array
    {
        $handle = @fopen(self::PATH, 'r');
        if ($handle === false) {
            return self::EMPTY_STATE;
        }

        // Shared lock, because mutate() truncates before it writes: an unlocked read
        // landing in that window sees an empty file and answers "reachable" for a
        // number a spec declared absent, which reads as a flaky test rather than as
        // a race.
        flock($handle, LOCK_SH);
        $raw = stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        $decoded = json_decode((string)$raw, true);

        return is_array($decoded) ? $decoded + self::EMPTY_STATE : self::EMPTY_STATE;
    }

    /**
     * Applies one change to the state under an exclusive lock.
     *
     * @param callable(array): array $change Change to apply to the decoded state
     * @param ?Closure(): void $afterMutation Readiness notification after the file is unlocked and closed
     */
    private static function mutate(callable $change, ?Closure $afterMutation = null): void
    {
        $handle = fopen(self::PATH, 'c+');
        if ($handle === false) {
            return;
        }

        flock($handle, LOCK_EX);
        $raw = stream_get_contents($handle);
        $decoded = json_decode((string)$raw, true);
        $state = is_array($decoded) ? $decoded + self::EMPTY_STATE : self::EMPTY_STATE;

        $state = $change($state);

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string)json_encode($state));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        $afterMutation?->__invoke();
    }
}
