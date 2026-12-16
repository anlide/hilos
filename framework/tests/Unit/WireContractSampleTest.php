<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Status\DTO\StatusFilesChangedSignalData;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Fixtures\WireContractSide;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The PHP reader of wire contract samples, held to the same list of cases as its browser twin
 * `framework/frontend/core/test/wireContract/wireContract.test.ts`: every refusal of the format, the
 * closed set of proofs, the "sends exactly this" comparison with its `any` marks, the frame text a
 * receiving side is fed, and the server helper that takes that text from the daemon's own encoder.
 *
 * Bad samples are written to a temporary home: the samples of the framework are hand-written and the
 * reader never writes one, and the test container mounts the repository read-only.
 */
final class WireContractSampleTest extends TestCase
{
    /** A sample that passes the reader; the refusal cases depart from it in one place each. */
    private const string HOLD = '{"cases": {"hold": {"from": "browser", "frame": '
        . '{"type": "table_row_focus", "page": "hilos_settings", "tableKey": "settings", "rowKey": "site.title"}}}}';

    /** A text case that passes the reader: the keepalive text the browser sends. */
    private const string BEAT = '{"cases": {"keepalive": {"from": "browser", "text": "ping"}}}';

    /** A binary case holding an upload ID and two content bytes. */
    private const array CHUNK = ['from' => 'browser', 'hex' => '02753100ff'];

    /** A server case whose moment and token the sender mints anew on every run. */
    private const string MADE = '{"cases": {"made": {"from": "server", "frame": '
        . '{"type": "row_made", "data": {"createdAt": "2026-12-10T10:00:00Z", "token": "a1b2", "n": 1}}, '
        . '"any": {"/data/createdAt": "time", "/data/token": "id"}}}}';

    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/hilos-wire-contract-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach ([...glob("{$this->home}/*.json") ?: [], ...glob("{$this->home}/*/*.json") ?: []] as $file) {
            unlink($file);
        }
        foreach (glob("{$this->home}/*", GLOB_ONLYDIR) ?: [] as $directory) {
            rmdir($directory);
        }
        if (is_dir($this->home)) {
            rmdir($this->home);
        }
        Hilos::$sr = null;

        parent::tearDown();
    }

    /**
     * Every refusal of the format; each message names the file, the case where there is one, and why.
     *
     * @return array<string, array{string, string, ?string, string}> Address, file text, case, reason
     */
    public static function refusals(): array
    {
        $browser = static fn(string $frame): string => '{"cases": {"hold": {"from": "browser", "frame": ' . $frame . '}}}';
        $server = static fn(string $frame): string => '{"cases": {"done": {"from": "server", "frame": ' . $frame . '}}}';
        $focus = '{"type": "table_row_focus", "rowKey": "site.title", "data": {"at": "2026-12-10", "list": [1]}}';
        $withAny = static fn(string $any): string => '{"cases": {"hold": {"from": "browser", "frame": ' . $focus
            . ', "any": ' . $any . '}}}';
        $marked = static fn(string $sample, string $any): string => substr($sample, 0, -3) . ', "any": ' . $any . '}}}';
        $focusFile = 'frame/table_row_focus.json';
        $actionFile = 'action/settings_save.json';
        $pageFile = 'page/hilos_settings.json';
        $kebab = 'the case name is not kebab-case starting with a letter';
        $side = 'from is not "browser" or "server"';
        $type = 'frame has no non-empty string type';
        $request = 'a browser case of this file is not {"type": "action", "action": "settings_save"}';
        $answer = 'a server case of this file is not action_success or action_error with data.action "settings_save"';
        $page = 'the case is not a server page_response with data.page "hilos_settings"';
        $beat = static fn(string $case): string => '{"cases": {"keepalive": ' . $case . '}}';
        $pingFile = 'frame/ping.json';
        $notText = 'text is not a non-empty string';
        $json = 'text is JSON — write it as frame';

        return [
            'file is not JSON' => [$focusFile, '{"cases": ', null, 'the file is not JSON'],
            'file is a JSON array' => [$focusFile, '[]', null, 'the file is not a JSON object'],
            'file key other than cases' => [$focusFile, substr(self::HOLD, 0, -1) . ', "version": 1}', null, 'unknown file key "version"'],
            'cases absent' => [$focusFile, '{}', null, 'cases is not an object of named cases'],
            'cases is an array' => [$focusFile, '{"cases": []}', null, 'cases is not an object of named cases'],
            'cases empty' => [$focusFile, '{"cases": {}}', null, 'cases is empty'],
            'case name in capitals' => [$focusFile, str_replace('"hold"', '"Hold"', self::HOLD), 'Hold', $kebab],
            'case name starts with a digit' => [$focusFile, str_replace('"hold"', '"1-hold"', self::HOLD), '1-hold', $kebab],
            'case name with an underscore' => [$focusFile, str_replace('"hold"', '"hold_on"', self::HOLD), 'hold_on', $kebab],
            'case is not an object' => [$focusFile, '{"cases": {"hold": []}}', 'hold', 'the case is not an object'],
            'unknown case key' => [$focusFile, str_replace('"from"', '"note": "why", "from"', self::HOLD), 'hold',
                'unknown case key "note"'],
            'from is another side' => [$focusFile, str_replace('"browser"', '"client"', self::HOLD), 'hold', $side],
            'from is absent' => [$focusFile, str_replace('"from": "browser", ', '', self::HOLD), 'hold', $side],
            'frame is an array' => [$focusFile, $browser('[]'), 'hold', 'frame is not an object'],
            'case with both frame and text' => [$pingFile, $beat('{"from": "browser", "frame": {"type": "ping"}, "text": "ping"}'),
                'keepalive', 'the case has both frame and text'],
            'case with neither frame nor text' => [$pingFile, $beat('{"from": "browser"}'), 'keepalive',
                'the case has neither frame nor text'],
            'text is not a string' => [$pingFile, $beat('{"from": "browser", "text": 1}'), 'keepalive', $notText],
            'text is empty' => [$pingFile, $beat('{"from": "browser", "text": ""}'), 'keepalive', $notText],
            'text is a JSON object' => [$pingFile, $beat('{"from": "browser", "text": "{\\"type\\": \\"ping\\"}"}'), 'keepalive', $json],
            'text is a JSON scalar' => ['frame/true.json', $beat('{"from": "browser", "text": "true"}'), 'keepalive', $json],
            'text in a kind other than frame' => ['action/ping.json', self::BEAT, 'keepalive',
                'text in the kind "action": only a frame sample holds text'],
            'text is not the file name' => ['frame/pong.json', self::BEAT, 'keepalive', 'text "ping" is not the file name "pong"'],
            'any on a text case' => [$pingFile, $beat('{"from": "browser", "text": "ping", "any": {}}'), 'keepalive',
                'any on a text case: a text has no pointers'],
            'frame without type' => [$focusFile, $browser('{"rowKey": "site.title"}'), 'hold', $type],
            'frame type empty' => [$focusFile, $browser('{"type": ""}'), 'hold', $type],
            'frame type not a string' => [$focusFile, $browser('{"type": 1}'), 'hold', $type],
            'any is not an object' => [$focusFile, $withAny('[]'), 'hold', 'any is not an object'],
            'any path off the frame' => [$focusFile, $withAny('{"/data/when": "time"}'), 'hold',
                'any at "/data/when" does not resolve in frame'],
            'any path past an item' => [$focusFile, $withAny('{"/data/list/1": "id"}'), 'hold',
                'any at "/data/list/1" does not resolve in frame'],
            'any path without a leading slash' => [$focusFile, $withAny('{"rowKey": "id"}'), 'hold',
                'any at "rowKey" does not resolve in frame'],
            'any on an object' => [$focusFile, $withAny('{"/data": "time"}'), 'hold',
                'any at "/data" points at a value that is not a scalar'],
            'any on an array' => [$focusFile, $withAny('{"/data/list": "id"}'), 'hold',
                'any at "/data/list" points at a value that is not a scalar'],
            'any of another kind' => [$focusFile, $withAny('{"/data/at": "date"}'), 'hold', 'any at "/data/at" is not "time" or "id"'],
            'any is null' => [$focusFile, $withAny('null'), 'hold', 'any is not an object'],
            'any on the frame type' => [$focusFile, $withAny('{"/type": "id"}'), 'hold',
                'any at "/type" marks a field the contract is told apart by'],
            'any on the action of a request' => [$actionFile, $marked($browser('{"type": "action", "action": "settings_save"}'),
                '{"/action": "id"}'), 'hold', 'any at "/action" marks a field the contract is told apart by'],
            'any on the action of an answer' => [$actionFile, $marked($server('{"type": "action_success", "data": {"action": "settings_save"}}'),
                '{"/data/action": "id"}'), 'done', 'any at "/data/action" marks a field the contract is told apart by'],
            'any on the page of a page answer' => [$pageFile, $marked($server('{"type": "page_response", "data": {"page": "hilos_settings"}}'),
                '{"/data/page": "id"}'), 'done', 'any at "/data/page" marks a field the contract is told apart by'],
            'frame type is not the file name' => ['frame/table_row_blur.json', self::HOLD, 'hold',
                'frame type "table_row_focus" is not the file name "table_row_blur"'],
            'browser request of another type' => [$actionFile, $browser('{"type": "page_subscribe", "action": "settings_save"}'), 'hold',
                $request],
            'browser request of another action' => [$actionFile, $browser('{"type": "action", "action": "settings_reset"}'), 'hold',
                $request],
            'server answer of another type' => [$actionFile, $server('{"type": "page_response", "data": {"action": "settings_save"}}'),
                'done', $answer],
            'server answer of another action' => [$actionFile, $server('{"type": "action_error", "data": {"action": "settings_reset"}}'),
                'done', $answer],
            'page answer sent by the browser' => [$pageFile, $browser('{"type": "page_response", "data": {"page": "hilos_settings"}}'),
                'hold', $page],
            'page answer of another type' => [$pageFile, $server('{"type": "page_error", "data": {"page": "hilos_settings"}}'), 'done', $page],
            'page answer of another page' => [$pageFile, $server('{"type": "page_response", "data": {"page": "hilos_users"}}'), 'done', $page],
            'kind other than frame, action, page' => ['signal/table_row_focus.json', self::HOLD, null,
                'the kind "signal" is not frame, action or page'],
            'address without a kind' => ['table_row_focus.json', self::HOLD, null, 'the address is not <kind>/<name>.json'],
        ];
    }

    /**
     * @return array<string, array{string, string, string, string}> Address, file text, case and reason
     */
    public static function binaryRefusals(): array
    {
        $file = 'frame/frame_binary.json';
        $badHex = 'hex is not a non-empty string of lowercase hexadecimal byte pairs';
        $twoForms = 'the case has hex together with frame or text';
        $address = 'hex is only allowed in frame/frame_binary.json';
        $any = 'any on a binary case: bytes have no pointers';
        $cases = [
            'hex as a number' => [$file, ['hex' => 275100], $badHex],
            'empty hex' => [$file, ['hex' => ''], $badHex],
            'unpaired hex digit' => [$file, ['hex' => '02753100f'], $badHex],
            'uppercase hex' => [$file, ['hex' => '02753100FF'], $badHex],
            'separated hex bytes' => [$file, ['hex' => '02  75'], $badHex],
            'hex with a trailing line break' => [$file, ['hex' => "02753100ff\r\n"], $badHex],
            'prefixed hex' => [$file, ['hex' => '0x02753100ff'], $badHex],
            'hex with frame' => [$file, ['frame' => ['type' => SignalTypeConstants::FRAME_BINARY]], $twoForms],
            'hex with text' => [$file, ['text' => null], $twoForms],
            'hex under another frame name' => ['frame/file_chunk.json', [], $address],
            'hex under another kind' => ['action/frame_binary.json', [], $address],
            'hex from server' => [$file, ['from' => 'server'], 'hex is only allowed from browser'],
            'any on a binary case' => [$file, ['any' => (object)[]], $any],
            'null any on a binary case' => [$file, ['any' => null], $any],
        ];

        return array_map(
            static fn(array $case): array => [$case[0], self::chunkSample([...self::CHUNK, ...$case[1]]), 'file-chunk', $case[2]],
            $cases,
        );
    }

    /**
     * @param string $path Sample address
     * @param string $text Sample file text
     * @param ?string $case Case the refusal names, null for a refusal of the whole file
     * @param string $reason Why the reader refuses
     */
    #[DataProvider('refusals')]
    #[DataProvider('binaryRefusals')]
    public function testTheReaderRefusesASampleOffTheFormatNamingFileAndCase(string $path, string $text, ?string $case, string $reason): void
    {
        $this->sample($path, $text);

        $refusal = $this->refusal(fn() => WireContract::read($path, $this->home));

        self::assertStringContainsString("{$this->home}/{$path}", $refusal);
        self::assertStringContainsString($reason, $refusal);
        if ($case !== null) {
            self::assertStringContainsString("case \"{$case}\"", $refusal);
        }
    }

    public function testTheReaderRefusesAMissingFile(): void
    {
        $refusal = $this->refusal(fn() => WireContract::read('frame/table_row_focus.json', $this->home));

        self::assertStringContainsString("{$this->home}/frame/table_row_focus.json: the file cannot be read", $refusal);
    }

    public function testEveryKindReadsTheCasesItsNameAllows(): void
    {
        $this->sample('action/settings_save.json', '{"cases": {'
            . '"ask": {"from": "browser", "frame": {"type": "action", "action": "settings_save", "data": {}, "requestId": "r1"}}, '
            . '"saved": {"from": "server", "frame": {"type": "action_success", "data": {"action": "settings_save"}}}, '
            . '"refused": {"from": "server", "frame": {"type": "action_error", "data": {"action": "settings_save", "reason": "No."}}}}}');
        $this->sample('page/hilos_settings.json', '{"cases": {"answer": {"from": "server", "frame": '
            . '{"type": "page_response", "data": {"page": "hilos_settings"}}}}}');
        $this->sample('frame/table_row_focus.json', self::HOLD);
        $seen = [];
        $note = static function (WireContractCase $case) use (&$seen): void {
            $seen[] = "{$case->name}:{$case->from->value}";
        };

        WireContract::read('action/settings_save.json', $this->home)->prove(['ask' => $note, 'saved' => $note, 'refused' => $note]);
        WireContract::read('page/hilos_settings.json', $this->home)->prove(['answer' => $note]);
        WireContract::read('frame/table_row_focus.json', $this->home)->prove(['hold' => $note]);

        self::assertSame(['ask:browser', 'saved:server', 'refused:server', 'answer:server', 'hold:browser'], $seen);
    }

    public function testProveRefusesACaseWithoutAProof(): void
    {
        $this->sample('frame/table_row_focus.json', str_replace('}}}}', '}}, "release": ' . $this->focusCase('') . '}}', self::HOLD));
        $contract = WireContract::read('frame/table_row_focus.json', $this->home);
        $proved = [];

        $refusal = $this->refusal(fn() => $contract->prove([
            'hold' => static function () use (&$proved): void {
                $proved[] = 'hold';
            },
        ]));

        self::assertStringContainsString('without a proof: [release], without a case: []', $refusal);
        self::assertSame([], $proved);
    }

    public function testProveRefusesAProofWithoutACase(): void
    {
        $this->sample('frame/table_row_focus.json', self::HOLD);
        $contract = WireContract::read('frame/table_row_focus.json', $this->home);
        $proved = [];

        $refusal = $this->refusal(fn() => $contract->prove([
            'hold' => static function () use (&$proved): void {
                $proved[] = 'hold';
            },
            'release' => static function () use (&$proved): void {
                $proved[] = 'release';
            },
        ]));

        self::assertStringContainsString('without a proof: [], without a case: [release]', $refusal);
        self::assertSame([], $proved);
    }

    public function testTheFrameTextIsTheSampleFrameUnchanged(): void
    {
        $frame = '{"type":"table_row_focus","rowKey":"a/b","title":"Сайт","n":1.0,"empty":{},"list":[],"nested":{"x":[{}]}}';
        $this->sample('frame/table_row_focus.json', '{"cases": {"hold": {"from": "browser", "frame": ' . $frame . '}}}');

        $case = $this->onlyCase('frame/table_row_focus.json', 'hold');

        self::assertSame($frame, $case->json());
        self::assertSame($frame, $case->text());
        self::assertSame(WireContractSide::Browser, $case->from);
        self::assertSame('a/b', $case->frame['rowKey']);
        self::assertSame(['x' => [[]]], $case->frame['nested']);
    }

    public function testATextCaseFeedsItsTextUnchangedAndHasNoFrame(): void
    {
        $this->sample('frame/ping.json', self::BEAT);

        $case = $this->onlyCase('frame/ping.json', 'keepalive');

        self::assertSame('ping', $case->text());
        self::assertSame(WireContractSide::Browser, $case->from);
        self::assertStringContainsString('case "keepalive": a text case has no frame', $this->refusal(fn() => $case->frame));
        self::assertStringContainsString('case "keepalive": a text case has no frame', $this->refusal(fn() => $case->json()));
    }

    /**
     * @return array<string, array{string, ?string}> Sent text, and the difference expected, null when it is accepted
     */
    public static function sentTexts(): array
    {
        return [
            'the same text' => ['ping', null],
            'another text' => ['pong', 'the sent text differs from the sample: expected "ping", sent "pong"'],
            'the text as a JSON string' => ['"ping"', 'the sent text differs from the sample: expected "ping", sent "\\"ping\\""'],
        ];
    }

    /**
     * @param string $sent Text the sending side produced
     * @param ?string $difference Expected and sent, null when the text is the sample's
     */
    #[DataProvider('sentTexts')]
    public function testSentTextIsComparedAsTheVerySameString(string $sent, ?string $difference): void
    {
        $this->sample('frame/ping.json', self::BEAT);
        $case = $this->onlyCase('frame/ping.json', 'keepalive');

        if ($difference === null) {
            $case->assertSent($sent);
            self::assertSame($sent, $case->text());
        } else {
            $refusal = $this->refusal(fn() => $case->assertSent($sent));
            self::assertStringContainsString($difference, $refusal);
            self::assertStringContainsString('case "keepalive"', $refusal);
        }
    }

    public function testABinaryCaseFeedsItsBytesAndAcceptsTheSamePayload(): void
    {
        $this->sample('frame/frame_binary.json', self::chunkSample(self::CHUNK));
        $case = $this->onlyCase('frame/frame_binary.json', 'file-chunk');

        self::assertSame(WireContractSide::Browser, $case->from);
        self::assertSame("\x02u1\x00\xff", $case->bytes());
        $case->assertSent("\x02u1\x00\xff");
        self::assertStringContainsString('case "file-chunk": a binary case has no frame', $this->refusal(fn() => $case->frame));
        self::assertStringContainsString('case "file-chunk": a binary case has no frame', $this->refusal(fn() => $case->json()));
        self::assertStringContainsString('case "file-chunk": a binary case has no text', $this->refusal(fn() => $case->text()));
    }

    /**
     * @return array<string, array{string, string}> Sent payload and the first difference
     */
    public static function binaryDifferences(): array
    {
        return [
            'different bytes' => ["\x02u1\x01\xfe", 'offset 3: expected 00, sent 01'],
            'a missing last byte' => ["\x02u1\x00", 'offset 4: expected length 5, sent length 4'],
            'an extra last byte' => ["\x02u1\x00\xff\x00", 'offset 5: expected length 5, sent length 6'],
        ];
    }

    /**
     * @param string $sent Raw payload the sending side produced
     * @param string $difference Offset and expected and sent bytes or lengths
     */
    #[DataProvider('binaryDifferences')]
    public function testSentBytesAreComparedThroughTheFirstDifference(string $sent, string $difference): void
    {
        $this->sample('frame/frame_binary.json', self::chunkSample(self::CHUNK));
        $case = $this->onlyCase('frame/frame_binary.json', 'file-chunk');

        self::assertStringContainsString(
            'case "file-chunk": the sent bytes differ at ' . $difference,
            $this->refusal(fn() => $case->assertSent($sent)),
        );
    }

    /**
     * @return array<string, array{string, ?string}> Sent text, and the difference line expected, null when it is accepted
     */
    public static function sentFrames(): array
    {
        return [
            'the same frame' => ['{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.title"}', null],
            'key order does not count' => ['{"rowKey":"site.title","tableKey":"settings","page":"hilos_settings","type":"table_row_focus"}', null],
            'an extra key' => ['{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.title","x":1}',
                '/x: expected no key, got 1'],
            'a missing key' => ['{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings"}',
                '/rowKey: expected "site.title", got no key'],
            'another value' => ['{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.name"}',
                '/rowKey: expected "site.title", got "site.name"'],
            'another type' => ['{"type":"table_row_focus","page":"hilos_settings","tableKey":["settings"],"rowKey":"site.title"}',
                '/tableKey: expected "settings", got ["settings"]'],
            'not JSON' => ['{"type":', 'the sent text is not JSON'],
        ];
    }

    /**
     * @param string $sent Frame text the sending side produced
     * @param ?string $difference Line naming pointer, expected and sent, null when the frame is the sample's
     */
    #[DataProvider('sentFrames')]
    public function testSentFrameIsComparedWholeAfterDecoding(string $sent, ?string $difference): void
    {
        $this->sample('frame/table_row_focus.json', self::HOLD);
        $case = $this->onlyCase('frame/table_row_focus.json', 'hold');

        if ($difference === null) {
            $case->assertSent($sent);
            self::assertEquals($case->frame, json_decode($sent, true));
        } else {
            self::assertStringContainsString($difference, $this->refusal(fn() => $case->assertSent($sent)));
        }
    }

    public function testAnEmptyObjectIsNotAnEmptyArrayAndANumberComparesByValueNotByText(): void
    {
        $this->sample('frame/row_made.json', '{"cases": {"made": {"from": "server", "frame": {"type": "row_made", "data": {}, "n": 1}}}}');
        $case = $this->onlyCase('frame/row_made.json', 'made');

        $case->assertSent('{"type":"row_made","data":{},"n":1.0}');
        $refusal = $this->refusal(fn() => $case->assertSent('{"type":"row_made","data":[],"n":"1"}'));

        self::assertStringContainsString('/data: expected {}, got []', $refusal);
        self::assertStringContainsString('/n: expected 1, got "1"', $refusal);
        self::assertStringContainsString('case "made"', $refusal);
    }

    public function testAnyAcceptsAnotherValueOfTheSameType(): void
    {
        $this->sample('frame/row_made.json', self::MADE);
        $case = $this->onlyCase('frame/row_made.json', 'made');

        $case->assertSent('{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","token":"ffff","n":1}}');

        self::assertSame('2026-12-10T10:00:00Z', $case->frame['data']['createdAt']);
        self::assertStringContainsString('"token":"a1b2"', $case->json());
    }

    public function testAnyStillWantsTheKey(): void
    {
        $this->sample('frame/row_made.json', self::MADE);
        $case = $this->onlyCase('frame/row_made.json', 'made');

        $refusal = $this->refusal(fn() => $case->assertSent('{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","n":1}}'));

        self::assertStringContainsString('/data/token: expected "a1b2", got no key', $refusal);
    }

    public function testAnyStillWantsTheKeyOfAMoment(): void
    {
        $this->sample('frame/row_made.json', self::MADE);
        $case = $this->onlyCase('frame/row_made.json', 'made');

        $refusal = $this->refusal(fn() => $case->assertSent('{"type":"row_made","data":{"token":"ffff","n":1}}'));

        self::assertStringContainsString('/data/createdAt: expected "2026-12-10T10:00:00Z", got no key', $refusal);
    }

    public function testAnyStillWantsTheTypeOfTheExample(): void
    {
        $this->sample('frame/row_made.json', self::MADE);
        $case = $this->onlyCase('frame/row_made.json', 'made');

        $time = $this->refusal(fn() => $case->assertSent('{"type":"row_made","data":{"createdAt":1765360800,"token":"ffff","n":1}}'));
        $id = $this->refusal(fn() => $case->assertSent('{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","token":7,"n":1}}'));

        self::assertStringContainsString('/data/createdAt: expected any time as a string, got 1765360800', $time);
        self::assertStringContainsString('/data/token: expected any id as a string, got 7', $id);
    }

    public function testAnyReadsAKeyWithASlashOrATildeOnlyEscaped(): void
    {
        $frame = '{"type": "row_made", "data": {"a/b": "x", "c~d": "y"}}';
        $this->sample('frame/row_made.json', '{"cases": {"made": {"from": "server", "frame": ' . $frame
            . ', "any": {"/data/a~1b": "id", "/data/c~0d": "id"}}}}');
        $case = $this->onlyCase('frame/row_made.json', 'made');
        $this->sample('frame/row_made.json', '{"cases": {"made": {"from": "server", "frame": ' . $frame . ', "any": {"/data/a/b": "id"}}}}');

        $case->assertSent('{"type":"row_made","data":{"a/b":"z","c~d":"w"}}');
        $refusal = $this->refusal(fn() => WireContract::read('frame/row_made.json', $this->home));

        self::assertStringContainsString('any at "/data/a/b" does not resolve in frame', $refusal);
    }

    public function testTheServerFrameIsTheDaemonEncoderOutputAndLeavesTheSignalRouterInPlace(): void
    {
        $router = new SignalRouter();
        Hilos::$sr = $router;
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WORKER),
            new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            new SignalName(HilosSignalConstants::STATUS_FILES_CHANGED),
            new WebSocketSignalData(new StatusFilesChangedSignalData()),
        );
        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon'])
            ->disableOriginalConstructor()
            ->getMock();

        $frame = WireContractServer::frame($signal);

        self::assertSame($daemon->prepareSignalFrame($signal)?->json, $frame);
        self::assertSame($router, Hilos::$sr);
    }

    /**
     * @param array<string, mixed> $case Binary case to write
     * @return string Sample JSON with one case
     */
    private static function chunkSample(array $case): string
    {
        return json_encode(['cases' => ['file-chunk' => $case]], JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $path Sample address
     * @param string $text Sample file text
     */
    private function sample(string $path, string $text): void
    {
        $file = "{$this->home}/{$path}";
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $text);
    }

    /**
     * @param string $rowKey Row the browser focuses, empty to release it
     * @return string Browser case of the row focus frame
     */
    private function focusCase(string $rowKey): string
    {
        return '{"from": "browser", "frame": {"type": "table_row_focus", "page": "hilos_settings", "tableKey": "settings", "rowKey": "'
            . $rowKey . '"}}';
    }

    /**
     * @param string $path Address of a sample with one case
     * @param string $name Name of that case
     * @return WireContractCase That case, handed over by its proof
     */
    private function onlyCase(string $path, string $name): WireContractCase
    {
        $cases = [];
        WireContract::read($path, $this->home)->prove([
            $name => static function (WireContractCase $case) use (&$cases): void {
                $cases[] = $case;
            },
        ]);

        return $cases[0];
    }

    /**
     * @param callable(): mixed $act Read, proof or comparison expected to fail
     * @return string Message of the failure
     */
    private function refusal(callable $act): string
    {
        try {
            $act();
        } catch (AssertionFailedError $failure) {
            return $failure->getMessage();
        }
        self::fail('Expected the wire contract reader to refuse');
    }
}
