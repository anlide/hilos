<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use JsonException;
use PHPUnit\Framework\Assert;
use stdClass;

/**
 * A wire contract sample: one hand-written file in git saying how a frame between the browser and the
 * server looks, read by a PHP test through this class and by a browser test through its twin
 * `framework/frontend/core/test/wireContract/wireContract.ts`. Both readers keep one format and one
 * list of refusals; until the rule document of the wire contract category exists, this docblock and
 * the twin's are that format.
 *
 * Address. A sample lives at `<home>/<kind>/<name>.json`, and the test names it by the one string
 * literal `'<kind>/<name>.json'` in its read call — the guards that look for coverage search the test
 * text for that literal. The home of the framework is `framework/tests/wire-contracts/`, counted from
 * this file and not from the working directory, because a demo receives this class from the installed
 * package; a demo passes its own `demo/<name>/tests/wire-contracts/`. The name is the value off the
 * wire, written literally, and there are three kinds:
 * - `frame/<type>.json` — anything told apart by its `type`, in either direction; every case carries
 *   `frame.type` = `<type>`, or is a text case whose `text` is `<type>` itself: a frame that is text and
 *   not JSON is told apart by the text alone;
 * - `action/<action>.json` — an action request and its answers, as cases of one file: a browser case is
 *   `{"type": "action", "action": "<action>", ...}`, a server case is `action_success` or `action_error`
 *   whose `data.action` is `<action>`;
 * - `page/<page>.json` — a page answer: every case is sent by the server, has `type` `page_response`
 *   and `data.page` = `<page>`.
 *
 * File. One key, `cases`: an object of at least one named case. A case name is kebab-case starting with
 * a letter (`^[a-z][a-z0-9-]*$`). A case has `from` (`"browser"` or `"server"` — the side that sends
 * it), exactly one of `frame` (an object with a non-empty string `type`: the frame exactly as it crosses
 * the wire), `text` and `hex`, and an optional `any` for `frame`. The path says what the contract is.
 *
 * A text case, `{"from": "browser", "text": "ping"}`, holds a frame that is text and not JSON, exactly as
 * it crosses the wire. Only a frame sample holds one, and its file name is the text itself. Text that
 * parses as JSON — any JSON value, not only an object — is refused: a JSON frame is written as `frame`,
 * so the comparison reads it key by key. A text has no pointers, so a text case has no `any`.
 *
 * A binary case holds `hex`, a non-empty string of lowercase hexadecimal byte pairs. Only a
 * browser case of `frame/frame_binary.json` can hold it. The bytes are the payload after WebSocket
 * framing is removed, with no `any` pointers. A receiving proof reads {@see WireContractCase::bytes()},
 * and a sending proof passes raw bytes to {@see WireContractCase::assertSent()}.
 *
 * `any` maps a JSON Pointer (RFC 6901) inside `frame` to a kind, `"time"` or `"id"` — the only values
 * a sample may leave open, because the sending side mints them anew every run. The value at the
 * pointer stays a real example: the receiving side is fed it. Sending side checks only that the key is
 * there and holds the same JSON type as the example. The pointer must resolve inside `frame` and land
 * on a string, number or boolean; an object, an array or null is refused. `"any": null` is refused as
 * not an object, not read as a case without `any`. Nor may a pointer mark a field the contract is told
 * apart by — the fields Address names for the kind and the sending side: `type` of a frame file, `type`
 * and `action` of a request, `type` and `data.action` of an answer, `type` and `data.page` of a page
 * answer. There the sample holds the exact value, or the file name would prove nothing about the frame;
 * the reader keeps these fields in one table, and matches the file name against the same table.
 *
 * Refusals, each naming the file and, where there is one, the case: the address is not
 * `<kind>/<name>.json` or its kind is not frame, action or page; the file cannot be read, is not JSON
 * or is not a JSON object; a file key other than `cases`; `cases` absent, not an object or empty; a case
 * name off the pattern; a case that is not an object; an unknown case key; `from` other than the
 * two sides; a case without exactly one of `frame`, `text` and `hex`; `frame`
 * not an object or without a non-empty string `type`; `text` not a non-empty string, text that is JSON,
 * `text` in a kind other than frame, `text` that is not the file name, `any` on a text case; `any` not
 * an object (null too); malformed `hex` or `hex` with the wrong address, side or with `any`;
 * a pointer at a field the contract is told apart by, a pointer that does not
 * resolve in `frame`, a pointed value that is not a scalar, a kind other than the two; the file name not
 * matching the wire as described under Address.
 *
 * Proof. {@see prove()} takes one proof per case name and refuses a set of names that differs from the
 * file's, naming the cases without a proof and the proofs without a case. A proof of the sending side
 * feeds the side's real code its input as literals, takes the text where it leaves for the socket —
 * the server's through {@see WireContractServer::frame()} — and hands it to
 * {@see WireContractCase::assertSent()}. A proof of the receiving side feeds {@see WireContractCase::text()}
 * to the side's own entry, and compares what it read with {@see WireContractCase::$frame}, not with
 * literals of its own; a text case has no frame, so its receiving proof checks what the side did with it.
 *
 * Nothing here writes a sample: a difference is printed as pointer, expected and sent, and a person
 * edits the file.
 */
final class WireContract
{
    /** Kind of a sample told apart by the frame type. */
    public const string KIND_FRAME = 'frame';

    /** Kind of a sample holding an action request and its answers. */
    public const string KIND_ACTION = 'action';

    /** Kind of a sample holding a page answer. */
    public const string KIND_PAGE = 'page';

    /** `any` kind of a moment the sender takes from its clock. */
    public const string ANY_TIME = 'time';

    /** `any` kind of an identifier the sender draws at random. */
    public const string ANY_ID = 'id';

    /** The one key of a sample file. */
    private const string CASES = 'cases';

    /** Case key naming the sending side. */
    private const string FROM = 'from';

    /** Case key holding the frame as it crosses the wire. */
    private const string FRAME = 'frame';

    /** Case key holding a frame that is text and not JSON, as it crosses the wire. */
    private const string TEXT = 'text';

    /** Case key holding the binary payload as lowercase hexadecimal byte pairs. */
    private const string HEX = 'hex';

    /** Case key mapping pointers inside the frame to the values they leave open. */
    private const string ANY = 'any';

    /** Kebab-case starting with a letter. */
    private const string CASE_NAME = '/^[a-z][a-z0-9-]*$/';

    /** `<kind>/<name>.json`, both parts without a slash. */
    private const string ADDRESS = '#^([^/]+)/([^/]+)\.json$#';

    /** A JSON Pointer token reading an array item. */
    private const string ITEM_INDEX = '/^(0|[1-9][0-9]*)$/';

    /** Key of a {@see self::TOLD_APART_BY} row: the JSON Pointers inside the frame, with the values allowed at each. */
    private const string POINTERS = 'pointers';

    /** Key of a {@see self::TOLD_APART_BY} row: the refusal of a case that holds another value or none. */
    private const string REFUSAL = 'refusal';

    /** Stands in a {@see self::TOLD_APART_BY} value or refusal for the name from the address. */
    private const string FILE_NAME = '<name>';

    /** Stands in a {@see self::TOLD_APART_BY} refusal for the frame type of the case. */
    private const string FRAME_TYPE = '<type>';

    /**
     * What a contract is told apart by, one row per kind and sending side: the JSON Pointers inside the
     * frame with the values allowed at each, and the refusal of a case that holds another value or none.
     * A side without pointers never sends that kind. The file name is matched against this table, and
     * `any` may not mark a pointer of its row — a new kind adds its row here and nowhere else.
     */
    private const array TOLD_APART_BY = [
        self::KIND_FRAME => [
            WireContractSide::Browser->value => [
                self::POINTERS => ['/' . SignalPayloadConstants::FIELD_TYPE => [self::FILE_NAME]],
                self::REFUSAL => 'frame type "<type>" is not the file name "<name>"',
            ],
            WireContractSide::Server->value => [
                self::POINTERS => ['/' . SignalPayloadConstants::FIELD_TYPE => [self::FILE_NAME]],
                self::REFUSAL => 'frame type "<type>" is not the file name "<name>"',
            ],
        ],
        self::KIND_ACTION => [
            WireContractSide::Browser->value => [
                self::POINTERS => [
                    '/' . SignalPayloadConstants::FIELD_TYPE => [SignalTypeConstants::ACTION],
                    '/' . SignalPayloadConstants::FIELD_ACTION => [self::FILE_NAME],
                ],
                self::REFUSAL => 'a browser case of this file is not {"type": "action", "action": "<name>"}',
            ],
            WireContractSide::Server->value => [
                self::POINTERS => [
                    '/' . SignalPayloadConstants::FIELD_TYPE => [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR],
                    '/' . SignalPayloadConstants::FIELD_DATA . '/' . SignalPayloadConstants::FIELD_ACTION => [self::FILE_NAME],
                ],
                self::REFUSAL => 'a server case of this file is not action_success or action_error with data.action "<name>"',
            ],
        ],
        self::KIND_PAGE => [
            WireContractSide::Browser->value => [
                self::POINTERS => [],
                self::REFUSAL => 'the case is not a server page_response with data.page "<name>"',
            ],
            WireContractSide::Server->value => [
                self::POINTERS => [
                    '/' . SignalPayloadConstants::FIELD_TYPE => [SignalTypeConstants::PAGE_RESPONSE],
                    '/' . SignalPayloadConstants::FIELD_DATA . '/' . SignalPayloadConstants::FIELD_PAGE => [self::FILE_NAME],
                ],
                self::REFUSAL => 'the case is not a server page_response with data.page "<name>"',
            ],
        ],
    ];

    /**
     * @param string $file Sample file the cases were read from
     * @param array<string, WireContractCase> $cases Cases by name, in file order
     */
    private function __construct(
        private readonly string $file,
        private readonly array $cases,
    ) {
    }

    /**
     * Read a sample strictly, refusing the first departure from the format with the file and case named.
     *
     * @param string $path Address `'<kind>/<name>.json'`, written as one literal at the call
     * @param ?string $home Home of the samples; the framework's when null, a demo passes its own
     * @return self Sample whose every case awaits a proof
     */
    public static function read(string $path, ?string $home = null): self
    {
        $file = rtrim($home ?? dirname(__DIR__) . '/wire-contracts', '/') . '/' . $path;
        $place = "Wire contract {$file}";
        if (preg_match(self::ADDRESS, $path, $address) !== 1) {
            self::refuse($place, 'the address is not <kind>/<name>.json');
        }
        [, $kind, $name] = $address;
        if (!in_array($kind, [self::KIND_FRAME, self::KIND_ACTION, self::KIND_PAGE], true)) {
            self::refuse($place, "the kind \"{$kind}\" is not frame, action or page");
        }
        $text = is_file($file) ? file_get_contents($file) : false;
        if ($text === false) {
            self::refuse($place, 'the file cannot be read');
        }
        try {
            $root = json_decode($text, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            self::refuse($place, "the file is not JSON: {$error->getMessage()}");
        }
        if (!$root instanceof stdClass) {
            self::refuse($place, 'the file is not a JSON object');
        }
        foreach (array_keys(get_object_vars($root)) as $key) {
            if ($key !== self::CASES) {
                self::refuse($place, "unknown file key \"{$key}\"");
            }
        }
        $named = $root->{self::CASES} ?? null;
        if (!$named instanceof stdClass) {
            self::refuse($place, 'cases is not an object of named cases');
        }
        $cases = [];
        foreach (get_object_vars($named) as $caseName => $case) {
            $cases[$caseName] = self::readCase($file, (string)$caseName, $case, $kind, $name);
        }
        if ($cases === []) {
            self::refuse($place, 'cases is empty');
        }

        return new self($file, $cases);
    }

    /**
     * Run one proof per case, after refusing a set of proof names that differs from the file's cases.
     *
     * @param array<string, callable(WireContractCase): void> $proofs Proof of every case, by case name
     */
    public function prove(array $proofs): void
    {
        $unproved = array_keys(array_diff_key($this->cases, $proofs));
        $strays = array_keys(array_diff_key($proofs, $this->cases));
        if ($unproved !== [] || $strays !== []) {
            self::refuse("Wire contract {$this->file}", 'the proofs do not match the cases; without a proof: ['
                . implode(', ', $unproved) . '], without a case: [' . implode(', ', $strays) . ']');
        }
        foreach ($this->cases as $name => $case) {
            $proofs[$name]($case);
        }
    }

    /**
     * @param string $file Sample file
     * @param string $caseName Case name as written in the file
     * @param mixed $case Decoded case
     * @param string $kind Kind from the address
     * @param string $name Wire value from the address
     * @return WireContractCase Case whose shape and address match the format
     */
    private static function readCase(string $file, string $caseName, mixed $case, string $kind, string $name): WireContractCase
    {
        $place = "Wire contract {$file}, case \"{$caseName}\"";
        if (preg_match(self::CASE_NAME, $caseName) !== 1) {
            self::refuse($place, 'the case name is not kebab-case starting with a letter');
        }
        if (!$case instanceof stdClass) {
            self::refuse($place, 'the case is not an object');
        }
        foreach (array_keys(get_object_vars($case)) as $key) {
            if (!in_array($key, [self::FROM, self::FRAME, self::TEXT, self::HEX, self::ANY], true)) {
                self::refuse($place, "unknown case key \"{$key}\"");
            }
        }
        $from = $case->{self::FROM} ?? null;
        $side = is_string($from) ? WireContractSide::tryFrom($from) : null;
        if ($side === null) {
            self::refuse($place, 'from is not "browser" or "server"');
        }
        if (property_exists($case, self::HEX)) {
            if (property_exists($case, self::FRAME) || property_exists($case, self::TEXT)) {
                self::refuse($place, 'the case has hex together with frame or text');
            }

            return new WireContractCase($file, $caseName, $side, self::readHex($place, $case, $file, $side), [], binary: true);
        }
        if (property_exists($case, self::FRAME) && property_exists($case, self::TEXT)) {
            self::refuse($place, 'the case has both frame and text');
        }
        if (!property_exists($case, self::FRAME) && !property_exists($case, self::TEXT)) {
            self::refuse($place, 'the case has neither frame nor text');
        }
        if (property_exists($case, self::TEXT)) {
            return new WireContractCase($file, $caseName, $side, self::readText($place, $case, $kind, $name), []);
        }
        $frame = $case->{self::FRAME};
        if (!$frame instanceof stdClass) {
            self::refuse($place, 'frame is not an object');
        }
        $type = $frame->{SignalPayloadConstants::FIELD_TYPE} ?? null;
        if (!is_string($type) || $type === '') {
            self::refuse($place, 'frame has no non-empty string type');
        }
        $toldApartBy = self::TOLD_APART_BY[$kind][$side->value];
        $any = self::readAny(
            $place,
            $frame,
            property_exists($case, self::ANY) ? $case->{self::ANY} : new stdClass(),
            $toldApartBy[self::POINTERS],
        );
        self::matchAddress($place, $frame, $type, $name, $toldApartBy);

        return new WireContractCase($file, $caseName, $side, $frame, $any);
    }

    /**
     * Read the text of a text case, refusing one that is no text frame of the file it stands in.
     *
     * @param string $place Sample file and case, for a refusal
     * @param stdClass $case Decoded case holding `text`
     * @param string $kind Kind from the address
     * @param string $name Wire value from the address
     * @return string Text of the case, as it crosses the wire
     */
    private static function readText(string $place, stdClass $case, string $kind, string $name): string
    {
        $text = $case->{self::TEXT};
        if (!is_string($text) || $text === '') {
            self::refuse($place, 'text is not a non-empty string');
        }
        if (json_validate($text)) {
            self::refuse($place, 'text is JSON — write it as frame');
        }
        if ($kind !== self::KIND_FRAME) {
            self::refuse($place, "text in the kind \"{$kind}\": only a frame sample holds text");
        }
        if ($text !== $name) {
            self::refuse($place, "text \"{$text}\" is not the file name \"{$name}\"");
        }
        if (property_exists($case, self::ANY)) {
            self::refuse($place, 'any on a text case: a text has no pointers');
        }

        return $text;
    }

    /**
     * @param string $place Sample file and case, for a refusal
     * @param stdClass $case Decoded case holding `hex`
     * @param string $file Sample file
     * @param WireContractSide $side Sending side
     * @return string Decoded binary payload
     */
    private static function readHex(string $place, stdClass $case, string $file, WireContractSide $side): string
    {
        $hex = $case->{self::HEX};
        if (!is_string($hex) || strlen($hex) % 2 !== 0 || preg_match('/\A[0-9a-f]++\z/', $hex) !== 1) {
            self::refuse($place, 'hex is not a non-empty string of lowercase hexadecimal byte pairs');
        }
        if (!str_ends_with($file, '/' . self::KIND_FRAME . '/' . SignalTypeConstants::FRAME_BINARY . '.json')) {
            self::refuse($place, 'hex is only allowed in frame/frame_binary.json');
        }
        if ($side !== WireContractSide::Browser) {
            self::refuse($place, 'hex is only allowed from browser');
        }
        if (property_exists($case, self::ANY)) {
            self::refuse($place, 'any on a binary case: bytes have no pointers');
        }

        return hex2bin($hex);
    }

    /**
     * @param string $place Sample file and case, for a refusal
     * @param stdClass $frame Frame of the case
     * @param mixed $any Decoded `any`, an empty object when the case has none
     * @param array<string, list<string>> $toldApartBy Pointers the contract is told apart by, for the kind and side of the case
     * @return array<string, string> Kind by pointer
     */
    private static function readAny(string $place, stdClass $frame, mixed $any, array $toldApartBy): array
    {
        if (!$any instanceof stdClass) {
            self::refuse($place, 'any is not an object');
        }
        $kinds = [];
        foreach (get_object_vars($any) as $pointer => $kind) {
            $pointer = (string)$pointer;
            if (array_key_exists($pointer, $toldApartBy)) {
                self::refuse($place, "any at \"{$pointer}\" marks a field the contract is told apart by");
            }
            if (!in_array($kind, [self::ANY_TIME, self::ANY_ID], true)) {
                self::refuse($place, "any at \"{$pointer}\" is not \"time\" or \"id\"");
            }
            if (!is_scalar(self::pointed($place, $frame, $pointer))) {
                self::refuse($place, "any at \"{$pointer}\" points at a value that is not a scalar");
            }
            $kinds[$pointer] = $kind;
        }

        return $kinds;
    }

    /**
     * @param string $place Sample file and case, for a refusal
     * @param stdClass $frame Frame of the case
     * @param string $pointer JSON Pointer inside the frame
     * @return mixed Value the pointer resolves to
     */
    private static function pointed(string $place, stdClass $frame, string $pointer): mixed
    {
        if ($pointer === '') {
            return $frame;
        }
        if (!str_starts_with($pointer, '/')) {
            self::refuse($place, "any at \"{$pointer}\" does not resolve in frame");
        }
        $value = $frame;
        foreach (self::tokens($pointer) as $token) {
            $members = $value instanceof stdClass ? get_object_vars($value) : null;
            if ($members !== null && array_key_exists($token, $members)) {
                $value = $members[$token];
            } elseif (is_array($value) && preg_match(self::ITEM_INDEX, $token) === 1 && array_key_exists((int)$token, $value)) {
                $value = $value[(int)$token];
            } else {
                self::refuse($place, "any at \"{$pointer}\" does not resolve in frame");
            }
        }

        return $value;
    }

    /**
     * Refuse a case whose frame is not the wire value its file is named after.
     *
     * @param string $place Sample file and case, for a refusal
     * @param stdClass $frame Frame of the case
     * @param string $type Frame type
     * @param string $name Wire value from the address
     * @param array{pointers: array<string, list<string>>, refusal: string} $toldApartBy Row of {@see self::TOLD_APART_BY} for the
     *     kind and side of the case
     */
    private static function matchAddress(string $place, stdClass $frame, string $type, string $name, array $toldApartBy): void
    {
        $matches = $toldApartBy[self::POINTERS] !== [];
        foreach ($toldApartBy[self::POINTERS] as $pointer => $values) {
            $matches = $matches && in_array(self::field($frame, $pointer), str_replace(self::FILE_NAME, $name, $values), true);
        }
        if (!$matches) {
            self::refuse($place, strtr($toldApartBy[self::REFUSAL], [self::FILE_NAME => $name, self::FRAME_TYPE => $type]));
        }
    }

    /**
     * @param stdClass $frame Frame of the case
     * @param string $pointer JSON Pointer of a field through objects only, as {@see self::TOLD_APART_BY} writes it
     * @return mixed Value of the field, null when the frame has no such key
     */
    private static function field(stdClass $frame, string $pointer): mixed
    {
        $value = $frame;
        foreach (self::tokens($pointer) as $token) {
            $value = $value instanceof stdClass ? ($value->{$token} ?? null) : null;
        }

        return $value;
    }

    /**
     * @param string $pointer JSON Pointer starting with `/`
     * @return list<string> Its reference tokens, `~1` and `~0` read back as `/` and `~`
     */
    private static function tokens(string $pointer): array
    {
        return array_map(static fn(string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token), explode('/', substr($pointer, 1)));
    }

    /**
     * @param string $place Sample file, and case where there is one
     * @param string $reason What departs from the format
     */
    private static function refuse(string $place, string $reason): never
    {
        Assert::fail("{$place}: {$reason}");
    }
}
