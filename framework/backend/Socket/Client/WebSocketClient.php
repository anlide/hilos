<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Closure;
use Generator;
use Hilos\Auth\Session\SessionCookieDomain;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionRotationTicket;
use Hilos\Auth\Session\SessionToken;
use Hilos\Auth\Throttle\ThrottleIdentity;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Constants\WebSocketConstants;
use Hilos\Core\Analytics\AnalyticsActionContext;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Daemon\ActionPageDelivery;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\BrowserDeliveryAdmission;
use Hilos\Core\Daemon\ConnectionDropper;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageConnectionIdentity;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageReturnAdmission;
use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Core\Daemon\ProtectedModeAdmissionRecorder;
use Hilos\Core\Daemon\ProtectedModeWelcomeWorkProvider;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Files\Upload\UploadFrame;
use Hilos\Files\Upload\UploadMemoryInput;
use Hilos\Files\Upload\UploadMemoryPoolSink;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeStubCopy;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Exception\RtBaseException;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\View\Item\HilosSessionRotation;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Http\RequestHeadScanner;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Socket\WebSocket\Delivery\DeliveryPacket;
use Hilos\Socket\WebSocket\Delivery\IndependentRefusalOffer;
use Hilos\Socket\WebSocket\Delivery\IndependentRefusalWrite;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecovery;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecoveryBasis;
use Hilos\Socket\WebSocket\Delivery\PolicyPageRecoverySource;
use Hilos\Socket\WebSocket\Delivery\RelayedPageRecovery;
use Hilos\Socket\WebSocket\Delivery\ScopedSocketWrite;
use Hilos\Socket\WebSocket\Delivery\SocketTranslations;
use Hilos\Socket\WebSocket\Delivery\DeliveryQueue;
use Hilos\Socket\WebSocket\Delivery\DeliveryRequestLifetime;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsMirror;
use Hilos\Socket\WebSocket\DTO\HandshakeWelcomeSignalData;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketLivenessSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableFacetsSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRowFocusSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Socket\WebSocket\Exception\HandshakeAddressRefusedException;
use Hilos\Socket\WebSocket\Exception\HandshakeFailedException;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;
use Hilos\Socket\WebSocket\Exception\InvalidFrameSequenceException;
use Hilos\Socket\WebSocket\Exception\ReservedOpcodeException;
use Hilos\Socket\WebSocket\Exception\UnknownOpcodeException;
use Hilos\Socket\WebSocket\Exception\UnsupportedProtocolVersionException;
use Hilos\Socket\WebSocket\Liveness\WebSocketLiveness;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessConfig;
use Hilos\Socket\WebSocket\Liveness\WebSocketLivenessMoment;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\WebSocket\WebSocketFrameDTO;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Hilos\Utils\Helpers\JsonHelper;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Core\Exception\UnsupportedOperationException;
use Hilos\Environment\Exception\EnvException;
use JsonException;
use LogicException as NativeLogicException;
use Random\RandomException;
use SplQueue;
use WeakMap;
use WeakReference;
use Hilos\Runtime\View\Collection\HilosSessionRotations;

/**
 * WebSocketClient - Represents a single WebSocket connection.
 *
 * Handles WebSocket protocol frame parsing and writing.
 * Created by WebSocketServer when accepting new connections.
 */
abstract class WebSocketClient extends AbstractClient implements WebSocketClientInterface
{
    /** Default byte limit for inbound text messages and the byte limit for ordinary binary messages. */
    protected const int MAX_INBOUND_MESSAGE_BYTES = 1_572_864;

    /** @var array<string, int> Action name to byte limit for the complete inbound text message */
    protected const array INBOUND_ACTION_MESSAGE_BYTES = [];

    /** Maximum payload of one WebSocket control frame. */
    private const int MAX_CONTROL_FRAME_PAYLOAD = 125;

    /** A signal DTO and one physical worker or peer envelope wrap the forwarded message. */
    private const int FORWARD_ENVELOPE_DEPTH = 2;

    /** Inclusive object and array nesting limit for a browser message, counting the root. */
    private const int MAX_INBOUND_JSON_DEPTH = SocketConstants::MAX_JSON_DEPTH - self::FORWARD_ENVELOPE_DEPTH;

    /** Set-Cookie Domain attribute prefix appended when a shared session cookie domain applies. */
    private const string COOKIE_DOMAIN_ATTRIBUTE = '; Domain=';

    /** @var string Daemon-minted connection identifier, assigned at handshake (not the RFC Sec-WebSocket-Accept value) */
    public string $acceptKey {
        get {
            return $this->acceptKeyValue;
        }
        set {
            if ($this->acceptKeyValue === $value) {
                return;
            }
            $previous = $this->acceptKeyValue;
            $this->acceptKeyValue = $value;
            ($this->acceptKeyChanged)?->__invoke($this, $previous);
        }
    }

    /** @var string Backing storage for accept key */
    private string $acceptKeyValue = '';

    /** @var ?Closure(WebSocketClient, string): void Process-local transport index, absent after removal */
    private ?Closure $acceptKeyChanged = null;

    /** @var ?Closure(): void Releases the indexed group address with the transport */
    private ?Closure $releaseGroupAddress = null;

    /**
     * @var ?string Hash of this connection's session token, computed on the 101; null before the
     * handshake and for a connection that carries no session at all.
     *
     * The accept key above names this socket and dies with it; this names the browser behind it and
     * outlives a reload. It is what lets the master recognize the operator who started a destructive
     * operation in a tab that is not the tab they started it from, and what a session-addressed
     * frame is matched against on the way out (HIL-655). The hash is held rather than the token:
     * this object lives for the length of the connection in the master process, and the token is
     * the key to the account.
     *
     * Readable from outside because the fan-out asks each client whether the frame is for it; the
     * write stays private, because only the 101 knows which browser this socket came from.
     */
    public ?string $sessionTokenHash {
        get {
            return $this->sessionTokenHashValue;
        }
    }

    /** @var ?string Backing storage for the session token hash */
    private ?string $sessionTokenHashValue = null;

    /** WebSocket frame opcodes */
    private const int OPCODE_CONTINUATION = 0x0;     // Continuation frame
    private const int OPCODE_TEXT = 0x1;             // Text frame
    private const int OPCODE_BINARY = 0x2;           // Binary frame
    private const int OPCODE_CLOSE = 0x8;            // Close frame
    private const int OPCODE_PING = 0x9;             // Ping frame
    private const int OPCODE_PONG = 0xA;             // Pong frame

    /** Payload length constants for WebSocket frames */
    private const int PAYLOAD_LEN_16BIT = 126;       // Use 16-bit length field
    private const int PAYLOAD_LEN_64BIT = 127;       // Use 64-bit length field
    private const int PAYLOAD_LEN_16BIT_MAX = 65535; // Maximum value for 16-bit length
    private const int PAYLOAD_LEN_MASK = 0x7F;       // Mask to extract payload length (7 bits)

    /** Frame header parsing bit masks */
    private const int FIN_MASK = 0x80;               // FIN bit mask (bit 7)
    private const int OPCODE_MASK = 0x0F;            // Opcode mask (bits 0-3)
    private const int MASKED_MASK = 0x80;            // Masked bit mask (bit 7 of second byte)
    private const int MASK_KEY_LENGTH = 4;           // Masking key length in bytes
    private const int HIGH_BIT_SHIFT = 7;            // Shift that turns bit 7 (FIN, MASK) into a 0/1 flag

    /** Frame header length constants */
    private const int HEADER_LEN_BASE = 2;           // Base header length (2 bytes)
    private const int HEADER_LEN_16BIT = 4;          // Header length with 16-bit payload length
    private const int HEADER_LEN_64BIT = 10;         // Header length with 64-bit payload length

    /** Pack/unpack format strings for binary encoding */
    private const string PACK_FORMAT_16BIT = 'n';    // Unsigned short (16-bit, big-endian)
    private const string PACK_FORMAT_64BIT = 'J';    // Unsigned long long (64-bit, machine byte order)

    /** @var int Byte length of the minted connection identifier (128-bit) */
    private const int ACCEPT_KEY_RANDOM_BYTES = 16;

    /** One length byte followed by the upload id. */
    private const int UPLOAD_ID_LENGTH_BYTES = 1;
    private const int UPLOAD_SIGNATURE_PREFIX_BYTES = self::UPLOAD_ID_LENGTH_BYTES + UploadFrame::MAX_ID_LENGTH;

    /**
     * Replacement for the rotation ticket in the burn refusal log line. The ticket is still live
     * at the sessions agent and on peer nodes during this moment, while the log is visible to
     * readers beyond the single browser the ticket was issued to (HIL-1047).
     */
    private const string LOGGED_TICKET_MASK = '[ticket]';

    /** Convert the process monotonic clock to the delivery queue's milliseconds. */
    private const int NANOSECONDS_PER_MILLISECOND = 1_000_000;

    /** Survivor visits and complete-package emissions per guarded socket write. */
    private const int DELIVERY_PACKING_STEPS_PER_PORTION = 64;

    /** Already serialized binary/control frames transferred after the older admitted application packet. */
    private const int TRANSPORT_FRAMES_PER_PORTION = 64;

    /** @var bool Whether WebSocket handshake is completed */
    protected bool $handshakeCompleted = false;

    /** Scan progress for the HTTP upgrade until its head is consumed. */
    private ?RequestHeadScanner $requestHead = null;

    /**
     * @var ?ConnectionDropper Master seam closing OTHER connections, wired in by the server
     * when this client is accepted; null in a socketless probe and in any host that never
     * registered one, where a rotation simply drops nobody.
     */
    private ?ConnectionDropper $connectionDropper = null;

    /**
     * @var ?ProtectedModeAdmissionRecorder Master seam recording an admitted verifier, wired in by the server
     *
     * Null leaves the whole admission inert, exactly like the dropper above: no seam, no
     * verifier let in, and the connection simply stays on the maintenance stub.
     */
    private ?ProtectedModeAdmissionRecorder $protectedModeAdmissionRecorder = null;

    /** Whether the parsed upgrade is waiting for its local verdict or first frame. */
    private bool $waitingForWelcome = false;

    /** @var ?Closure(): void Next step authorized for this socket's parsed upgrade */
    private ?Closure $pendingWelcome = null;

    /** @var ?Closure(): void Cancellation wake for a welcome waiting on local RT room */
    private ?Closure $cancelPendingWelcome = null;

    /**
     * @var list<string> Accept keys a spent rotation left to drop, held until this
     * connection's own outbound buffer empties ({@see spendRotation()}); empty at every
     * other moment of a connection's life.
     */
    private array $pendingRotationDrops = [];

    /** Private to this TCP connection; no worker or peer reads its buffered application text. */
    private ?DeliveryQueue $deliveryQueue = null;

    /** Exact application queue at graceful-close admission; later producers use a separate queue. */
    private ?DeliveryQueue $closingDeliveryQueue = null;

    /** Graceful close keeps advancing an already admitted packet before closing its transport. */
    private bool $forceDeliveryDrain = false;

    /** Terminal frame to append after previously queued deliveries have been framed. */
    private ?string $terminalCloseFrame = null;

    /** Size of the terminal frame once appended as the final bytes in the transport buffer. */
    private int $queuedTerminalCloseBytes = 0;

    /** @var ?SplQueue<string> Binary/control frames written after the current packet was admitted */
    private ?SplQueue $afterPacking = null;

    private int $afterPackingBytes = 0;

    /** Process-local cleanup; it cannot carry application facts to another worker or node. */
    private ?DeliveryCleanup $deliveryCleanup = null;

    /** The accepting master's live setting, read without DB or I/O on the socket path. */
    private ?DeliverySettingsMirror $deliverySettingsMirror = null;

    /** Monotonic within this accepted connection; browser input never supplies this counter. */
    private int $deliverySequence = 0;

    /** Browser subscribe ordinal bound to subscriptionDeliveryId. A handoff changes only the token. */
    private int $translationOpening = 0;

    private ?SocketTranslations $translations = null;

    /** Latest page token parsed on this socket. */
    private ?string $latestPageDeliveryId = null;

    /** Latest locally accepted request of the current opening, including after completion. */
    private ?string $acceptedPageDeliveryId = null;

    /** @var array<string, PageReturnAdmission> Pending requests and the last accepted request, keyed by peer admission */
    private array $pageReturnAdmissions = [];

    /** @var array<string, string> Pending request token to its current peer page admission */
    private array $pageReturnIds = [];

    /** Exact peer return authority of a synthetic subscribe for the same socket opening. */
    private ?PageReturnAdmission $syntheticPageReturnAdmission = null;

    /** The first Maintenance subscribe from this opening that can still be unnumbered. */
    private ?PageReturnAdmission $windowSubscribeReturn = null;

    /** The accepted control may outlive its retired page token until a new request or leave. */
    private ?string $recoveryPage = null;

    private ?PageOpeningRecovery $openingRecovery = null;

    private ?PageConnectionIdentity $pageOpeningIdentity = null;

    private ?string $pageOpeningSessionHash = null;

    /** @var ?SplQueue<ScopedSocketWrite> Complete scoped frames whose first byte has not started */
    private ?SplQueue $scopedWrites = null;

    /** @var ?WeakReference<Closure> Guard of the admitted NODE control while its frame can still change */
    private ?WeakReference $unstartedNodeRecovery = null;

    /** @var ?WeakReference<Closure> Guard of a standalone control for the accepted NODE update */
    private ?WeakReference $unstartedNodeUpdateRecovery = null;

    /** @var ?WeakReference<Closure|PageOpeningRecovery> Equivalent earlier control that can pay a NODE retry at its first byte */
    private ?WeakReference $nodeRecoveryPredecessor = null;

    /** Exact accepted NODE update whose browser control started. */
    private ?string $writtenNodeUpdateDeliveryId = null;

    /** Binding covered by that control, including when its NODE retry was still parked. */
    private ?PageSubscription $writtenNodeUpdateRegistration = null;

    /** Exact NODE update selected in the current transport offer. */
    private ?string $offeredNodeUpdateDeliveryId = null;

    /** @var ?SplQueue<IndependentRefusalWrite> Refusal frames stored at positions between ordinary buffer bytes */
    private ?SplQueue $independentRefusalWrites = null;

    /** Unacknowledged bytes of the refusal already selected for the next transport offer. */
    private ?string $offeredIndependentRefusal = null;

    /** A normal-order offer kept until the transport reports which prefix started. */
    private ?IndependentRefusalOffer $independentRefusalOffer = null;

    /** Queued and offered refusal bytes still owed to the transport. */
    private int $independentRefusalBytes = 0;

    /** Logical prefix of the main buffer already acknowledged or discarded, excluding separate refusals. */
    private int $writePosition = 0;

    private ?string $subscribedPage = null;

    /** The current subscription's authority survives its first answer. */
    private ?string $subscriptionDeliveryId = null;

    /** RT identity bound to the current subscription token when the master addresses it. */
    private ?PageHandoffIdentity $pageDeliveryIdentity = null;

    /** This socket lost a scoped answer and needs a new one when its RT row is confirmed. */
    private bool $pageDeliveryIdentityLost = false;

    private ?PageConnectionIdentity $pageConnectionIdentity = null;

    /** Only the terminal refusal may publish once the current attempt has expired. */
    private ?string $expiredPageDeliveryScope = null;

    /** Original deadline for the current remote attempt, in monotonic milliseconds. */
    private ?int $remotePageHandoffAt = null;

    /** @var ?Closure(WebSocketClient): void Socket master's exact terminal effect */
    private ?Closure $remotePageHandoffExpiry = null;

    /** @var array<string, WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO> Accepted pending requests */
    private array $deliveryRequests = [];

    /** @var array<string, true> Updates of this opening awaiting the local registry verdict */
    private array $unpreparedPageUpdates = [];

    /** @var ?WeakMap<WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO, ActionPageDelivery> Local attempt decisions */
    private ?WeakMap $actionPageDeliveries = null;

    /** @var array<string, array<string, true>> Page to original request tokens, without payload copies */
    private array $deliveryRequestPages = [];

    /** @var array<string, DeliveryRequestLifetime> Exact page lifetime of each request token */
    private array $deliveryRequestLifetimes = [];

    /** @var array<string, DeliveryRequestLifetime> Current page lifetimes */
    private array $deliveryPageLifetimes = [];

    private int $deliveryGeneration = 0;

    private ?WebSocketPageSubscribeSignalDTO $pendingSubscribe = null;

    /**
     * Deadlines private to this TCP connection; no worker or peer reads them, and they end with it.
     * Null until the handshake completes, and the check does not run before that.
     */
    private ?WebSocketLiveness $liveness = null;

    /** Absolute monotonic milliseconds while receiving the upgrade head. */
    private ?float $requestHeadDeadlineMs = null;

    /** One native wait for this connection's upgrade, delivery and liveness. */
    private ?EventLoopTimer $socketWorkTimer = null;

    /** Invalidates escaped callbacks when this exact object leaves or changes its loop binding. */
    private int $socketWorkGeneration = 0;

    /**
     * @var ?string Peer address this connection was accepted from, read once on the 101
     *
     * Held rather than asked for per frame: the peer of an established connection cannot
     * change, and `socket_getpeername()` is a syscall the master would otherwise pay on
     * every action frame it forwards.
     *
     * Nothing re-reads it, and no address change is ever recorded against a connection:
     * a visitor who changes network gets a disconnect and a new connection, which
     * analytics opens a new row for (HIL-706).
     */
    private ?string $handshakeClientIp = null;

    /**
     * @var ?string Digest of this connection's session token, computed once on the 101
     *
     * The token itself deliberately never leaves the master: an action payload is written
     * to the analytics store verbatim, and a session token recorded there would be a
     * credential anyone reading analytics could replay. The digest identifies the browser
     * for throttling exactly as well and cannot be presented as a session (HIL-420).
     */
    private ?string $sessionIdentity = null;

    /** Canonical host of this socket's Upgrade Origin. */
    private ?string $analyticsOriginHost = null;

    /** @var bool Whether we are currently receiving a fragmented message */
    private bool $isReceivingFragmented = false;

    /** @var int Original opcode for fragmented message (TEXT or BINARY) */
    private int $fragmentedOpcode = 0;

    /** @var string Accumulated payload for fragmented message */
    private string $fragmentedPayload = '';

    /** @var ?UploadMemoryPoolSink Null keeps unbound probes and hosts without UPLOADS on the legacy path */
    private ?UploadMemoryPoolSink $uploadMemoryPoolSink = null;

    private ?UploadMemoryInput $uploadMemoryInput = null;

    /**
     * Start the upgrade head's budget at acceptance and apply the configured socket buffer limits.
     *
     * @param resource|object $socket Client socket resource or Socket object
     * @param ?SocketTransportInterface $transport Transport over that socket, the bare one when null
     * @throws EnvException When socket buffer limits or the upgrade head timeout are missing or invalid
     */
    public function __construct($socket, ?SocketTransportInterface $transport = null)
    {
        $acceptedAtMs = $this->deliveryNowMs();
        parent::__construct($socket, $transport);
        $this->maxWriteBufferBytes = Hilos::$env->nodeMemoryCeilings()?->webSocketWriteBufferMaxBytes
            ?? Hilos::$env[EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES]->int();
        $this->requestHeadDeadlineMs = $acceptedAtMs + Hilos::$env[EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS]->int();
    }

    /**
     * Binds the ordinary guarded client portion and one combined protocol deadline.
     * Rebinding keeps the original handshake, frame and delivery moments.
     *
     * @param EventLoop $loop Owning master's loop
     * @param Closure(): void $wake One bounded, guarded client portion
     * @throws SocketTlsHandshakeException When a live TLS session is rebound to another native base
     * @throws EventLoopException When the protocol deadline cannot bind to the native loop
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        parent::attachEventLoop($loop, $wake);
        if ($this->socket === null || $this->shouldClose) {
            return;
        }

        $generation = $this->socketWorkGeneration;
        $weakClient = WeakReference::create($this);
        $this->socketWorkTimer = $loop->createTimer(static function () use ($weakClient, $generation): void {
            $client = $weakClient->get();
            if ($client === null || $client->socketWorkGeneration !== $generation
                || $client->socketWorkTimer === null || $client->socket === null || $client->shouldClose) {
                return;
            }
            $client->markReady();
        });
        $this->rearmSocketWork();
    }

    /** Invalidates protocol callbacks before releasing the parent transport and ready binding. */
    public function detachEventLoop(): void
    {
        ++$this->socketWorkGeneration;
        $this->waitingForWelcome = false;
        $this->pendingWelcome = null;
        $this->cancelPendingWelcome?->__invoke();
        $this->cancelPendingWelcome = null;
        $this->socketWorkTimer?->close();
        $this->socketWorkTimer = null;
        parent::detachEventLoop();
    }

    /** Cancels protocol waiting before cueing the ordinary terminal client portion. */
    public function markShouldClose(): void
    {
        $this->requestHeadDeadlineMs = null;
        ++$this->socketWorkGeneration;
        $this->waitingForWelcome = false;
        $this->pendingWelcome = null;
        $this->cancelPendingWelcome?->__invoke();
        $this->cancelPendingWelcome = null;
        $this->socketWorkTimer?->close();
        $this->socketWorkTimer = null;
        parent::markShouldClose();
        ($this->releaseGroupAddress)?->__invoke();
    }

    /** @param ?Closure(WebSocketClient, string): void $changed Owning server's index hook, removed on departure */
    public function setAcceptKeyChanged(?Closure $changed): void
    {
        $this->acceptKeyChanged = $changed;
    }

    /** @param ?Closure(): void $release Exact group-address release owned by the server */
    public function setReleaseGroupAddress(?Closure $release): void
    {
        $this->releaseGroupAddress = $release;
    }

    /**
     * The server injects this before the handshake, without changing project constructors.
     *
     * @param UploadMemoryPoolSink $sink Master owner of the single raw-byte ledger
     * @throws LogicException When a live socket is rebound to another ledger owner
     */
    public function setUploadMemoryPoolSink(UploadMemoryPoolSink $sink): void
    {
        if ($this->uploadMemoryPoolSink !== null && $this->uploadMemoryPoolSink !== $sink) {
            throw new LogicException('Cannot replace a WebSocket upload ledger owner');
        }
        $this->uploadMemoryPoolSink = $sink;
    }

    /**
     * Inspect incoming upgrade head bytes before appending. The handshake handles any refusal.
     *
     * @param string $bytes Application bytes received in this portion
     */
    protected function appendReadBytes(string $bytes): void
    {
        if (!$this->handshakeCompleted) {
            if ($this->isRequestHeadExpired($this->deliveryNowMs())) {
                $this->markShouldClose();
                return;
            }

            $head = $this->requestHead ??= new RequestHeadScanner();
            $head->scan($this->readBuffer, $bytes);
            if ($head->tooLarge) {
                return;
            }
        }

        parent::appendReadBytes($bytes);
    }

    /**
     * Process read buffer - parse WebSocket frames
     *
     * @throws HandshakeAddressRefusedException If the upgrade names an address outside HILOS_ORIGINS
     * @throws HandshakeFailedException If WebSocket handshake fails
     * @throws InvalidFrameSequenceException If frame sequence is invalid
     * @throws ReservedOpcodeException If reserved opcode is received
     * @throws SocketException If socket read fails
     * @throws UnknownOpcodeException If unknown opcode is received
     * @throws UnsupportedProtocolVersionException If WebSocket version is unsupported
     * @throws InvalidFrameException If frame payload is invalid
     * @throws AgentUnknownActionException When action name is not allowed
     * @throws UnsupportedOperationException When an internal signal branch is unreachable
     * @throws EnvException When handshake or cluster env values cannot be read, HILOS_ORIGINS is invalid,
     *                      or the liveness spans are out of order
     * @throws ClusterConfigurationException When the enabled cluster's node configuration is invalid
     * @throws ClusterDisabledException When the cluster reports itself enabled and then refuses its identity
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws InvalidFormatException When the upgrade request's query string carries a non-string value
     * @throws InvalidArgumentException When a signal the frame turns into cannot be named
     * @throws LogicException When upload admission metadata or ledger ownership is inconsistent
     * @throws EventLoopException When the next protocol deadline cannot be armed
     * @throws HilosException Whatever preparing the RT write's immutable operation raises
     */
    protected function processReadBuffer(): void
    {
        if (!$this->handshakeCompleted) {
            try {
                if (!$this->waitingForWelcome) {
                    $this->handleHandshake();
                } elseif ($this->pendingWelcome !== null) {
                    $resume = $this->pendingWelcome;
                    $this->waitingForWelcome = false;
                    $this->pendingWelcome = null;
                    $this->cancelPendingWelcome = null;
                    $resume();
                } elseif (strlen($this->readBuffer) > $this->readBufferSize) {
                    $this->markShouldClose();
                }
            } catch (NativeLogicException $failure) {
                throw new LogicException($failure->getMessage(), previous: $failure);
            }
            if (!$this->handshakeCompleted || $this->shouldClose) {
                return;
            }
        }

        try {
            for (
                $processed = 0;
                !$this->shouldClose && !$this->readingStopped && strlen($this->readBuffer) >= self::HEADER_LEN_BASE;
                ++$processed
            ) {
                $frame = $this->parseFrame($processed >= self::MAX_MESSAGES_PER_READ);
                if ($frame === null) {
                    break;
                }

                $this->handleFrame($frame);
                // Taken whole by the parser and its handler, so the browser is there. A malformed
                // frame threw above and a partial one is still waiting in the buffer: neither counts.
                $this->liveness?->recordReceived($this->deliveryNowMs());
                $this->rearmSocketWork();
            }
        } catch (InvalidFrameException $failure) {
            // Delete raw input before releasing its pending receipts; cancel may have removed
            // all unused windows while this incomplete/fragmented input was still retained.
            unset($frame);
            if ($this->uploadMemoryPoolSink !== null) {
                $this->discardUploadInput();
            }
            throw $failure;
        }
    }

    /**
     * Handle WebSocket frame based on opcode.
     *
     * @param WebSocketFrameDTO $frame Parsed frame data
     * @throws InvalidFrameException When text/binary payload is invalid
     * @throws AgentUnknownActionException When action name is not allowed
     * @throws UnsupportedOperationException When an internal signal branch is unreachable
     * @throws LogicException When admitted binary message parts were prematurely settled or assigned
     */
    private function handleFrame(WebSocketFrameDTO $frame): void
    {
        $opcode = $frame->opcode;

        switch ($opcode) {
            case self::OPCODE_CONTINUATION:
                // Continuation frame - part of fragmented message
                $this->fragmentedPayload .= $frame->payload;

                if ($frame->fin) {
                    // Last frame of fragmented message
                    $this->isReceivingFragmented = false;
                    $opcode = $this->fragmentedOpcode;
                    $this->fragmentedOpcode = 0;
                    $payload = $this->fragmentedPayload;
                    $this->fragmentedPayload = '';

                    // Process complete fragmented message
                    if ($opcode === self::OPCODE_TEXT) {
                        $this->onFrame($payload);
                    } elseif ($opcode === self::OPCODE_BINARY) {
                        $this->onFrameBinary($payload);
                    }
                }
                break;

            case self::OPCODE_TEXT:
                // Text frame
                if (!$frame->fin) {
                    // Start of fragmented message
                    $this->isReceivingFragmented = true;
                    $this->fragmentedOpcode = self::OPCODE_TEXT;
                    $this->fragmentedPayload = $frame->payload;
                } else {
                    if ($frame->payload === WebSocketConstants::KEEPALIVE_TEXT_PING) {
                        $this->sendPong('');
                    } else {
                        // Complete text frame
                        $this->onFrame($frame->payload);
                    }
                }
                break;

            case self::OPCODE_BINARY:
                // Binary frame
                if (!$frame->fin) {
                    // Start of fragmented message
                    $this->isReceivingFragmented = true;
                    $this->fragmentedOpcode = self::OPCODE_BINARY;
                    $this->fragmentedPayload = $frame->payload;
                } else {
                    // Regular binary frame
                    $this->onFrameBinary($frame->payload);
                }
                break;

            case self::OPCODE_CLOSE:
                // Close frame
                $this->markShouldClose();
                break;

            case self::OPCODE_PING:
                // Ping frame - respond with Pong
                $this->sendPong($frame->payload);
                break;

            case self::OPCODE_PONG:
                // Pong frame - acknowledgment of ping; its arrival is the whole proof of life,
                // recorded with every other whole frame in processReadBuffer()
                break;
        }
    }

    /**
     * Handle WebSocket handshake (validate upgrade, send 101 response).
     *
     * Mints the random connection identifier (acceptKey) and appends the
     * framework welcome frame right behind the 101 response bytes. A request whose
     * Host or Origin is outside HILOS_ORIGINS gets a plain HTTP refusal instead.
     *
     * @throws HandshakeAddressRefusedException When Host or Origin names an address outside HILOS_ORIGINS
     * @throws HandshakeFailedException When handshake validation fails
     * @throws SocketException When socket error occurs
     * @throws UnsupportedProtocolVersionException When protocol version is not 13
     * @throws EnvException When the build timestamp, cookie, environment or liveness env values cannot be read,
     *                      the liveness spans are out of order, HILOS_ORIGINS is invalid, or cluster env
     *                      values cannot be read
     * @throws ClusterConfigurationException When the enabled cluster's node configuration is invalid
     * @throws ClusterDisabledException When the cluster reports itself enabled and then refuses its identity
     * @throws RandomException When the secure random source refuses this connection's secrets
     * @throws EventLoopException When the next protocol deadline cannot be armed
     * @throws NativeLogicException When an installed code list cannot be read
     * @throws HilosException When the refusal cannot be written out
     */
    private function handleHandshake(): void
    {
        if ($this->shouldClose) {
            return;
        }

        $head = $this->requestHead ??= new RequestHeadScanner();
        $head->scan($this->readBuffer);
        if ($this->isRequestHeadExpired($this->deliveryNowMs())) {
            $this->markShouldClose();
            return;
        }
        if ($head->tooLarge) {
            $this->readBuffer = '';
            throw new HandshakeFailedException(HttpConstants::HTTP_STATUS_TEXTS[HttpConstants::HTTP_REQUEST_HEADER_FIELDS_TOO_LARGE]);
        }
        $end = $head->endOffset;
        if ($end === null) {
            return;
        }

        $this->requestHeadDeadlineMs = null;
        $this->socketWorkTimer?->armAt(null);
        $request = substr($this->readBuffer, 0, $end);
        $this->readBuffer = substr($this->readBuffer, $end);
        $this->requestHead = null;

        // Read before anything of this handshake is minted, announced or written: spans that
        // cannot hold refuse the connection here, rather than leave it unchecked or fail each tick.
        $livenessConfig = WebSocketLivenessConfig::fromEnv();

        // Parse request line to extract path and query parameters
        $requestLine = $this->parseRequestLine($request);
        $queryParams = $this->parseQueryParams($requestLine[HttpConstants::REQUEST_KEY_PATH]);

        $lines = explode(HttpConstants::HTTP_LINE_SEPARATOR, $request);
        $headers = $this->parseHeaders($lines);

        // Before any cookie is read, ticket traded or secret minted: a request that came to an address
        // this installation did not declare, or from a page on one, opens nothing here.
        $host = HttpHeaderHelper::get($headers, HttpConstants::HEADER_HOST);
        $origin = HttpHeaderHelper::get($headers, HttpConstants::HEADER_ORIGIN);
        $origins = InstallationOrigins::fromEnv();
        $refusalStatus = $origins->webSocketRefusalStatus($host, $origin);
        if ($refusalStatus !== null) {
            $this->refuseUpgrade($refusalStatus, match (true) {
                $host === null => HandshakeAddressRefusedException::missingHost(),
                !$origins->isAllowedHost($host) => HandshakeAddressRefusedException::unlistedHost($host),
                default => HandshakeAddressRefusedException::unlistedOrigin($origin),
            });
        }

        // Check if it's a WebSocket upgrade request
        $upgrade = HttpHeaderHelper::get($headers, HttpConstants::HEADER_UPGRADE);
        if ($upgrade === null || strtolower($upgrade) !== HttpConstants::WEBSOCKET_PROTOCOL) {
            throw new HandshakeFailedException("Missing or invalid Upgrade header");
        }

        // Check WebSocket protocol version (RFC 6455 requires version 13)
        $version = HttpHeaderHelper::get($headers, HttpConstants::HEADER_SEC_WEBSOCKET_VERSION);
        if ($version !== WebSocketConstants::PROTOCOL_VERSION) {
            throw new UnsupportedProtocolVersionException($version ?? 'not specified');
        }

        // Generate WebSocket-Accept header value
        // RFC 6455 Section 4.2.2: The server must concatenate the client's Sec-WebSocket-Key
        // with the magic string "258EAFA5-E914-47DA-95CA-C5AB0DC85B11", compute SHA1 hash,
        // and encode it as base64 to get the Sec-WebSocket-Accept value. The value is
        // derivable from the client-chosen key, so it serves the 101 header ONLY and is
        // never the connection identity.
        // A blank header is refused alongside an absent one: RFC 6455 requires a
        // base64 nonce, and hashing "" would still mint a well-formed accept value.
        // Spelled out rather than left to empty(), which also calls '0' empty.
        $key = HttpHeaderHelper::get($headers, HttpConstants::HEADER_SEC_WEBSOCKET_KEY);
        if ($key === null || $key === '') {
            throw new HandshakeFailedException("Missing Sec-WebSocket-Key header");
        }

        // Concatenate key + magic string, compute SHA1 (binary output), encode as base64
        $secWebSocketAccept = base64_encode(sha1($key . WebSocketConstants::RFC6455_ACCEPT_MAGIC, true));

        $cookies = $this->parseCookies($headers);
        $sessionCookieName = SessionCookieName::resolve();
        $cookieDomain = SessionCookieDomain::forHost($host);

        // A browser that just logged in comes back carrying the ticket its rotation was
        // announced with; anyone else carries nothing here and is served exactly as before.
        $rotateCookieName = SessionRotationTicket::cookieName($sessionCookieName);
        $presentedTicket = $cookies[$rotateCookieName] ?? null;
        $rotation = $presentedTicket === null ? null : self::claimRotation($presentedTicket);

        // Mint this connection's two secrets: the identifier, random and server-owned
        // so no client can choose or predict another connection's identity, and the
        // session token - the one the claimed rotation names, else the client's cookie
        // when it has the minted form, else a fresh mint. Both are in-memory (no I/O), so
        // the master stays light; the worker handshake reads them from the DTO, which is
        // why the rotated token has to be settled here and not after the response.
        // A secure source that refuses cannot be answered with a guessable secret, so
        // this connection is doomed and the refusal travels on: the manager stops the
        // node over it, and neither the 101 nor the welcome frame is assembled below.
        try {
            $acceptKey = self::mintAcceptKey();
            $sessionToken = $rotation?->sessionToken ?? self::resolveSessionToken($cookies, $sessionCookieName);
        } catch (RandomException $exception) {
            $this->markShouldClose();
            throw $exception;
        }

        // Hashed here, where the token has just been settled, and never re-derived later: this runs
        // on the accept loop, so the one hash a connection costs the master is this one.
        $this->sessionTokenHashValue = $sessionToken === ''
            ? null
            : ProtectedModeRuntime::hashSessionToken($sessionToken);

        $response = HttpConstants::HTTP_VERSION
            . ' ' . HttpConstants::HTTP_STATUS_SWITCHING_PROTOCOLS
            . ' ' . HttpConstants::HTTP_REASON_SWITCHING_PROTOCOLS
            . HttpConstants::HTTP_LINE_SEPARATOR;
        $response .= HttpConstants::HEADER_UPGRADE . ": " . HttpConstants::WEBSOCKET_PROTOCOL . HttpConstants::HTTP_LINE_SEPARATOR;
        $response .= HttpConstants::HEADER_CONNECTION . ": " . HttpConstants::HEADER_UPGRADE . HttpConstants::HTTP_LINE_SEPARATOR;
        $response .= HttpConstants::HEADER_SEC_WEBSOCKET_ACCEPT . ": " . $secWebSocketAccept . HttpConstants::HTTP_LINE_SEPARATOR;
        $response .= $this->buildSessionCookieHeader($sessionCookieName, $sessionToken, $cookieDomain);
        if ($presentedTicket !== null) {
            // Presented, therefore spent: whether it bought a rotation or was stale, garbage
            // or already burned, the browser must not carry it into the next handshake.
            $response .= $this->buildRotationCookieClearedHeader($rotateCookieName, $cookieDomain);
        }
        $response .= HttpConstants::HTTP_LINE_SEPARATOR;

        $pass = $this->protectedModePhaseIsVerifying() ? $queryParams->getString(ProtectedModeAdmissionConstants::HILOS_PASS_QUERY_PARAM) : null;
        $passHash = $pass === null || $pass === '' ? null : hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $pass);
        $spendRotation = function () use (&$rotation): void {
            if ($rotation !== null) {
                $this->spendRotation($rotation);
                $rotation = null;
            }
        };
        $finish = function (?bool $locksOut, bool $admitImmediately, ?string $prepared = null) use (
            $headers, $acceptKey, $cookies, $queryParams, $sessionToken, $response, $livenessConfig, $sessionCookieName, $cookieDomain,
            $spendRotation, $passHash,
        ): void {
            if ($prepared !== null) {
                $this->enforceOutboundCap(strlen($prepared));
                if ($this->shouldClose) {
                    return;
                }
            }
            $this->handleHandshakeInternal($headers, $acceptKey, $cookies, $this->resolveClientIp($headers), $queryParams, $sessionToken);
            $this->queueWrite($prepared ?? $response, replace: $prepared !== null);
            $this->handshakeCompleted = true;
            $this->liveness = new WebSocketLiveness($livenessConfig, $this->deliveryNowMs());
            $this->rearmSocketWork();
            if ($admitImmediately) {
                $this->admitProtectedModePass($passHash);
            }
            if ($prepared === null) {
                $this->sendHandshakeWelcome($acceptKey, $sessionCookieName, $locksOut, $cookieDomain);
            }
            $spendRotation();
        };
        $complete = fn (?Closure $verdict) => $this->completeProtectedModeUpgrade(
            $acceptKey, $sessionCookieName, $response, $finish, $verdict, cookieDomain: $cookieDomain,
        );
        if (!$this->holdProtectedModeWelcome($acceptKey, $passHash, $complete)) {
            $this->completeProtectedModeUpgrade(
                $acceptKey, $sessionCookieName, $response, $finish, null, admitImmediately: true, cookieDomain: $cookieDomain,
            );
        }
        if ($this->waitingForWelcome) {
            $spendRotation();
        }
    }

    /**
     * Answers the upgrade with a plain HTTP refusal at once, then hands the reason to the reader of this client.
     *
     * Written here and not left to the next write: the reader closes the connection on the exception.
     *
     * @param int $status HTTP status of the refusal
     * @param HandshakeAddressRefusedException $reason Refusal the journal names
     * @throws HandshakeAddressRefusedException Always, once the answer is written
     * @throws SocketException When the outbound write fails
     * @throws EventLoopException When the next protocol deadline cannot be armed
     * @throws HilosException When the client fails to write the refusal
     */
    private function refuseUpgrade(int $status, HandshakeAddressRefusedException $reason): never
    {
        $this->queueWrite($this->buildHttpResponse([
            HttpConstants::RESPONSE_KEY_STATUS => $status,
            HttpConstants::RESPONSE_KEY_HEADERS => [
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
                HttpConstants::HEADER_CONNECTION => HttpConstants::CONNECTION_VALUE_CLOSE,
            ],
            HttpConstants::RESPONSE_KEY_BODY => json_encode(['error' => HttpConstants::HTTP_STATUS_TEXTS[$status]]),
        ]));
        $this->write();

        throw $reason;
    }

    /**
     * @param string $acceptKey Minted connection key for this upgrade
     * @param ?string $passHash Code presented on the upgrade
     * @param Closure(?Closure): void $complete Continues the original upgrade with a live verdict
     * @return bool Whether the coordinator will release this upgrade on the socket's next turn
     */
    private function holdProtectedModeWelcome(string $acceptKey, ?string $passHash, Closure $complete): bool
    {
        $session = $this->sessionTokenHash;
        $recorder = $this->protectedModeAdmissionRecorder;
        if ($session === null || $recorder === null || !$this->protectedModePhaseIsVerifying()) {
            return false;
        }
        $this->waitingForWelcome = true;
        $isLive = $this->welcomeSocketGuard();
        $ready = $this->welcomeSocketReady($isLive);
        $cancel = $recorder->prepareProtectedModeWelcome($acceptKey, $session, $passHash, $isLive,
            static fn (Closure $verdict) => $ready(static fn () => $complete($verdict)),
        );
        $this->cancelPendingWelcome = $cancel;

        return $this->waitingForWelcome = $cancel !== null;
    }

    /** @return Closure(): bool Whether the same socket still holds its parsed upgrade */
    private function welcomeSocketGuard(): Closure
    {
        $socket = WeakReference::create($this);
        $generation = $this->socketWorkGeneration;

        return static function () use ($socket, $generation): bool {
            $client = $socket->get();
            return $client !== null && $client->socketWorkGeneration === $generation && !$client->shouldClose && $client->waitingForWelcome;
        };
    }

    /**
     * @param Closure(): bool $isLive Exact upgrade still waiting
     * @return Closure(Closure(): void): void Cues the original socket's read continuation
     */
    private function welcomeSocketReady(Closure $isLive): Closure
    {
        $socket = WeakReference::create($this);

        return static function (Closure $resume) use ($socket, $isLive): void {
            if ($isLive()) {
                $client = $socket->get();
                $client->pendingWelcome = $resume;
                $client->continueReadBuffer(pendingFrame: true);
            }
        };
    }

    /**
     * @param string $acceptKey This socket's original accept key
     * @param string $sessionCookieName Configured cookie name
     * @param string $response Original HTTP upgrade response
     * @param Closure(?bool, bool, ?string=): void $finish Queues the 101 and completes the worker handshake
     * @param ?Closure(): ?bool $verdict Current decision of the local verification window
     * @param bool $admitImmediately Whether the synchronous path can still present its original pass
     * @param ?string $cookieDomain Lowercase Domain attribute applied to the session cookie, or null for host-only
     * @throws EnvException When the build timestamp or project time zone cannot be read
     * @throws NativeLogicException When an installed code list cannot be read
     */
    private function completeProtectedModeUpgrade(
        string $acceptKey,
        string $sessionCookieName,
        string $response,
        Closure $finish,
        ?Closure $verdict,
        bool $admitImmediately = false,
        ?string $cookieDomain = null,
    ): void {
        $locksOut = $verdict?->__invoke();
        if ($verdict !== null && $locksOut === null) {
            if ($this->holdProtectedModeWelcome($acceptKey, null, fn (Closure $next) =>
                $this->completeProtectedModeUpgrade($acceptKey, $sessionCookieName, $response, $finish, $next, cookieDomain: $cookieDomain))) {
                return;
            }
            $verdict = null;
        }

        $recorder = $this->protectedModeAdmissionRecorder;
        $work = $recorder instanceof ProtectedModeWelcomeWorkProvider ? $recorder->protectedModeWelcomeWork() : null;
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($work?->transportLoop() === null || $view === null || $view->phase === ProtectedModeRuntime::PHASE_INACTIVE
            || ($verdict === null && $admitImmediately && $view->phase === ProtectedModeRuntime::PHASE_VERIFYING)) {
            $finish($locksOut, $admitImmediately);
            return;
        }

        $phase = $view->phase;
        $generation = $view->generationValue()?->rootIdentity()->get();
        $operation = $view->operationValue();
        $operationRoot = $operation?->rootIdentity()->get();
        $locksOut ??= $this->protectedModeLocksOut($acceptKey);
        $passIssued = $this->protectedModePassIssued();
        $isCurrent = static function () use ($view, $phase, $generation, $operationRoot, $locksOut, $passIssued, $verdict): bool {
            $current = Hilos::$rt?->hilosProtectedModeRuntime;
            return $current?->getState() === $view->getState() && $current->phase === $phase
                && $current->generationValue()?->rootIdentity()->get() === $generation
                && $current->operationValue()?->rootIdentity()->get() === $operationRoot
                && ($phase !== ProtectedModeRuntime::PHASE_VERIFYING || $current->hasPasses() === $passIssued)
                && ($verdict === null || $verdict() === $locksOut);
        };

        $this->waitingForWelcome = true;
        $isLive = $this->welcomeSocketGuard();
        $ready = $this->welcomeSocketReady($isLive);
        $prepared = $this->prepareProtectedModeUpgrade($response, $sessionCookieName, $locksOut, $phase, $passIssued, $operation, $cookieDomain);
        $work->enqueue((function () use (
            $prepared, $isLive, $isCurrent, $ready, $finish, $locksOut, $acceptKey, $sessionCookieName, $response, $admitImmediately,
            $cookieDomain,
        ): Generator {
            try {
                foreach ($prepared as $bytes) {
                    yield $bytes;
                    if (!$isLive()) {
                        return;
                    }
                    if (!$isCurrent()) {
                        break;
                    }
                }
            } catch (EnvException|InvalidFormatException|NativeLogicException $failure) {
                $ready(static function () use ($failure): void {
                    throw $failure;
                });
                return;
            }
            $ready(function () use (
                $prepared, $isCurrent, $finish, $locksOut, $acceptKey, $sessionCookieName, $response, $admitImmediately, $cookieDomain,
            ): void {
                if ($prepared->valid() || !$isCurrent()) {
                    $this->completeProtectedModeUpgrade($acceptKey, $sessionCookieName, $response, $finish, static fn (): ?bool => null,
                        $admitImmediately, $cookieDomain);
                    return;
                }
                $finish($locksOut, $admitImmediately, $prepared->getReturn());
            });
        })());
    }

    /**
     * @param string $response Original HTTP 101 bytes
     * @param string $cookieName Configured session cookie
     * @param bool $locksOut Current local admission verdict for this browser
     * @param string $phase Installed protected-mode phase
     * @param bool $passIssued Whether the current window has a pass
     * @param ?RtRowValues $operation Installed immutable operation text
     * @param ?string $cookieDomain Lowercase Domain attribute applied to the session cookie, or null for host-only
     * @return Generator<int, int, mixed, string> Complete HTTP response and first WebSocket frame
     * @throws EnvException When the build timestamp or project time zone cannot be read
     * @throws InvalidFormatException When the installed operation is not text
     * @throws NativeLogicException When the installed operation lease has closed
     */
    private function prepareProtectedModeUpgrade(
        string $response,
        string $cookieName,
        bool $locksOut,
        string $phase,
        bool $passIssued,
        ?RtRowValues $operation,
        ?string $cookieDomain = null,
    ): Generator {
        [$name, $copy] = yield from ProtectedModeStubCopy::prepare($operation);
        $welcome = $this->handshakeWelcome(
            $cookieName, $locksOut, $name, $copy, $phase === ProtectedModeRuntime::PHASE_VERIFYING, $passIssued, $cookieDomain,
        );
        $json = '';
        try {
            $writer = new FreezeJsonWriter($welcome, FreezePayloadRetirement::BYTES_PER_STEP,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, collectDocument: true);
            yield from $writer->collect(static function (string $part) use (&$json): void {
                $json .= $part;
            });
        } catch (JsonException|InvalidArgumentException $failure) {
            Logger::error('Failed to encode the handshake welcome frame');
            return $response;
        }

        yield 0;
        $response .= $this->buildFrameHeader(strlen($json), self::OPCODE_TEXT);
        for ($offset = 0, $length = strlen($json); $offset < $length; $offset += $bytes) {
            $bytes = min($length - $offset, FreezePayloadRetirement::BYTES_PER_STEP);
            yield $bytes;
            $part = substr($json, $offset, $bytes);
            yield $bytes;
            $response .= $part;
        }

        return $response;
    }

    /**
     * Returns the rotation a presented ticket may still be traded for, or null.
     *
     * The one read the master makes on behalf of a login: a light in-memory lookup of the
     * framework collection an inbound RT sync filled ({@see HilosSessionRotations}), on the
     * same terms as the protected-mode row beside it. Null is the ordinary answer and means
     * "serve this handshake by the cookie rule" - the ticket is malformed, was never minted,
     * has already been spent, or its moment passed.
     *
     * A runtime failure is contained rather than propagated. This runs on the connection
     * accept path, where an exception would cost the visitor the handshake itself over
     * bookkeeping that only ever decides whether one login is completed early; the browser
     * that loses its rotation here comes back anonymous and logs in again, which is the same
     * safe failure a lost ticket already has.
     *
     * @param string $ticket Ticket value presented in the auxiliary cookie
     * @return ?HilosSessionRotation Live rotation, or null when the ticket buys nothing
     */
    private static function claimRotation(string $ticket): ?HilosSessionRotation
    {
        if (!SessionRotationTicket::isValid($ticket)) {
            return null;
        }

        try {
            return Hilos::$rt?->hilosSessionRotations->claimable($ticket);
        } catch (RtBaseException $exception) {
            Logger::error('Session rotation lookup failed', ['error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Burns a traded rotation now and holds its drops until the 101 has left.
     *
     * The two halves are deliberately not in the same moment. Burning is immediate, because
     * the ticket must buy a single handshake even inside its lifetime, and it is this read
     * that spent it. Dropping the session's other tabs waits for {@see onOutboundDrained()}:
     * queueing the 101 is not the same as sending it, and a tab dropped while the rotated
     * Set-Cookie still sits in this buffer could come back on the pre-rotation token, be
     * served a fresh anonymous session under it, and write that back over the jar - logging
     * the person out of the session they just signed into. The order the leaf rests on is
     * therefore program order here, not the few microseconds the read loop takes to reach
     * its write.
     *
     * Contained for the same reason as the lookup, and the failure is benign: the row that
     * was not burned is swept by the owning agent when its moment passes.
     *
     * Two species are contained, and no wider one: a runtime refusal, and a bus subscriber's
     * refusal to carry the burn on - the sync to the sessions agent and to the other nodes'
     * masters. The line is an error because the second one means that sync is broken. The
     * ticket is masked in it: while the burn has not traveled the ticket is still live there,
     * and a log has more readers than the one browser the ticket was issued to (HIL-1047).
     *
     * @param HilosSessionRotation $rotation Rotation this handshake traded its ticket for
     */
    private function spendRotation(HilosSessionRotation $rotation): void
    {
        /** @var list<string> $keysToDrop */
        $keysToDrop = $rotation->acceptKeysToDrop;
        $this->pendingRotationDrops = $keysToDrop;

        try {
            Hilos::$rt?->hilosSessionRotations->actions->forget($rotation->ticket);
        } catch (RtBaseException | SourceChangeSubscriberException $exception) {
            Logger::error('Session rotation could not be burned', [
                'error' => str_replace($rotation->ticket, self::LOGGED_TICKET_MASK, $exception->getMessage()),
            ]);
        }
    }

    /**
     * Drops the connections a spent rotation left behind, now that its 101 is on the wire.
     *
     * Called from {@see write()} the moment this connection's buffer empties, which for the
     * rotated handshake is the moment its Set-Cookie has been handed to the kernel — see
     * {@see spendRotation()} for why the two are ordered rather than done together. A socket
     * that dies before it drains simply never drops them, and that is the right end: its
     * browser never received the new cookie either, so the tabs are no worse off than the
     * initiator, and they are anonymous until their own socket dies.
     *
     * The failure is benign for the same reason: a connection that could not be closed shows
     * a stale identity until it goes on its own.
     * Sibling tabs on other masters are dropped through the peer mesh as of HIL-1306.
     */
    private function onOutboundDrained(): void
    {
        $keysToDrop = $this->pendingRotationDrops;
        $this->pendingRotationDrops = [];
        if ($keysToDrop === []) {
            return;
        }

        try {
            $this->connectionDropper?->dropSessionConnections($keysToDrop);
        } catch (HilosException $exception) {
            Logger::error('Session rotation could not drop a connection', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Writes the outbound buffer and releases anything that was waiting for it to empty.
     *
     * Application deliveries become transport frames only when due. A spent rotation's drops
     * wait for both that queue and any partial transport write ({@see onOutboundDrained()}).
     *
     * @throws SocketException If socket write fails
     * @throws HilosException When buffered wire input refuses to become a DTO
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function write(): void
    {
        try {
            if ($this->shouldClose()) {
                return;
            }
            if ($this->deliveryQueue !== null) {
                $this->effectiveDeliveryQueue();
            }
            // Before the drain: with the queue held or not yet due, the transport buffer may be empty
            // and parent::write() would return before its own check.
            $this->enforceOutboundCap();
            if ($this->shouldClose) {
                return;
            }
            $this->drainDelivery($this->forceDeliveryDrain);
            $this->finishDeliveryDrain();
            parent::write();

            if ($this->handshakeCompleted && $this->pendingRotationDrops !== [] && !$this->hasPendingWrite()) {
                $this->onOutboundDrained();
            }
        } finally {
            $this->rearmSocketWork();
        }
    }

    /** @return bool Whether application deliveries or transport bytes remain pending */
    public function hasPendingWrite(): bool
    {
        return parent::hasPendingWrite() || $this->afterPacking !== null
            || ($this->deliveryQueue?->hasFrames() ?? false) || ($this->closingDeliveryQueue?->hasFrames() ?? false);
    }

    /**
     * A drain moves bytes from the queue into the transport buffer, so they count once.
     * Only the terminal suffix is exempt. Partial writes can leave less than the original suffix.
     *
     * @return int Capped transport and delivery bytes, a held subscription included
     */
    protected function outboundBackpressureBytes(): int
    {
        return max(0, $this->pendingTransportBytes() - $this->queuedTerminalCloseBytes) + $this->afterPackingBytes
            + ($this->deliveryQueue?->getPendingBytes() ?? 0) + ($this->closingDeliveryQueue?->getPendingBytes() ?? 0);
    }

    /** @return int All serialized bytes owed to the transport, with separate refusal frames counted once */
    protected function pendingTransportBytes(): int
    {
        return parent::pendingTransportBytes() + $this->independentRefusalBytes;
    }

    /**
     * Release completed application work before the transport decides whether it is empty.
     * An incomplete subscription remains held even during this forced release.
     *
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function closeOnceWritten(): void
    {
        if ($this->terminalCloseFrame !== null && ($this->queuedTerminalCloseBytes > 0 || $this->shouldClose)) {
            return;
        }
        if (!$this->forceDeliveryDrain && $this->closingDeliveryQueue === null) {
            $this->closingDeliveryQueue = $this->deliveryQueue;
            $this->deliveryQueue = null;
        }
        $this->forceDeliveryDrain = true;
        $this->drainDelivery(force: true);
        $this->finishDeliveryDrain();
    }

    /**
     * Append a terminal control frame only after the last runnable application or transport frame.
     *
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function finishDeliveryDrain(): void
    {
        $closingQueue = $this->closingDeliveryQueue;
        if ($this->forceDeliveryDrain && $this->afterPacking === null && !($closingQueue?->hasPendingPacking() ?? false)
            && ($closingQueue === null || $closingQueue->isHeld() || !$closingQueue->hasFrames())) {
            $this->forceDeliveryDrain = false;
            if ($this->terminalCloseFrame !== null) {
                $this->queuedTerminalCloseBytes = strlen($this->terminalCloseFrame);
                $this->queueWrite($this->terminalCloseFrame);
            }
            parent::closeOnceWritten();
        }
    }

    /**
     * Releases the group address and socket-local deliveries even when a project replaces the notification hook.
     *
     * @throws HilosException When the subclass fails to announce the close
     */
    public function close(): void
    {
        ($this->releaseGroupAddress)?->__invoke();
        $this->acceptKeyChanged = null;
        $this->detachEventLoop();
        $this->requestHeadDeadlineMs = null;
        $this->forceDeliveryDrain = false;
        if ($this->terminalCloseFrame !== null) {
            $this->writeBuffer = '';
        }
        $this->cancelDeliveries();
        $this->translations = null;
        $this->deliveryQueue?->close();
        $this->closingDeliveryQueue?->close();
        $this->closingDeliveryQueue = null;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        if ($this->scopedWrites !== null) {
            $this->deliveryCleanup->schedule(self::retireTransportFrames($this->scopedWrites));
            $this->scopedWrites = null;
        }
        if ($this->independentRefusalWrites !== null) {
            $this->deliveryCleanup->schedule(self::retireTransportFrames($this->independentRefusalWrites));
            $this->independentRefusalWrites = null;
        }
        $this->offeredIndependentRefusal = null;
        $this->independentRefusalOffer = null;
        $this->independentRefusalBytes = 0;
        $this->writePosition = 0;
        if ($this->afterPacking !== null) {
            $this->deliveryCleanup->schedule(self::retireTransportFrames($this->afterPacking));
            $this->afterPacking = null;
            $this->afterPackingBytes = 0;
        }
        $this->deliveryCleanup->retire($this->pendingRotationDrops);
        parent::close();
    }

    /**
     * @param SplQueue<string>|SplQueue<ScopedSocketWrite>|SplQueue<IndependentRefusalWrite> $frames Frames detached from this socket
     * @return Generator<int, void> One retired frame per cleanup step
     */
    private static function retireTransportFrames(SplQueue $frames): Generator
    {
        yield;
        while (!$frames->isEmpty()) {
            $frames->dequeue();
            yield;
        }
    }

    /** @param DeliveryCleanup $cleanup Master's existing guarded effect owner */
    public function setDeliveryCleanup(DeliveryCleanup $cleanup): void
    {
        $this->deliveryCleanup = $cleanup;
        $this->deliveryQueue?->setCleanup($cleanup);
        $this->closingDeliveryQueue?->setCleanup($cleanup);
    }

    /**
     * @param DeliverySettingsMirror $mirror Live setting owned by the accepting master
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function setDeliverySettingsMirror(DeliverySettingsMirror $mirror): void
    {
        $this->deliverySettingsMirror = $mirror;
        $this->rearmSocketWork();
    }

    /** @return int Monotonic milliseconds, available at construction and overridable for deterministic transport tests */
    protected function deliveryNowMs(): int
    {
        return intdiv(hrtime(true), self::NANOSECONDS_PER_MILLISECOND);
    }

    /**
     * @param int $nowMs Current monotonic milliseconds
     * @return bool Whether input for the upgrade head is already out of time
     */
    private function isRequestHeadExpired(int $nowMs): bool
    {
        return $this->requestHeadDeadlineMs !== null && $nowMs >= $this->requestHeadDeadlineMs;
    }

    /**
     * @return DeliveryQueue Socket-local queue with the latest setting for its next decision
     * @throws InvalidFormatException When the effective delivery window is not positive
     */
    private function effectiveDeliveryQueue(): DeliveryQueue
    {
        $this->deliveryQueue ??= new DeliveryQueue(cleanup: $this->deliveryCleanup ??= new DeliveryCleanup());
        if ($this->deliverySettingsMirror !== null) {
            $this->deliveryQueue->setWindowMs($this->deliverySettingsMirror->getWindowMs());
        }

        return $this->deliveryQueue;
    }

    /**
     * Ready packing runs through the client portion; only future work needs a native timer.
     * Empty/held queues and blocked transport output do not supply runnable protocol work.
     *
     * @throws EventLoopException When the protocol deadline cannot be armed
     */
    private function rearmSocketWork(): void
    {
        if ($this->socketWorkTimer === null || $this->socket === null || $this->shouldClose) {
            return;
        }

        $nowMs = $this->deliveryNowMs();
        $queue = $this->closingDeliveryQueue ?? $this->deliveryQueue;
        $deliveryAt = $this->afterPacking !== null
            ? $nowMs
            : $queue?->nextWorkAt($nowMs, $this->forceDeliveryDrain);
        if ($deliveryAt !== null && $deliveryAt <= $nowMs) {
            $this->markReady();
            $deliveryAt = null;
        }
        $protocolAt = $this->terminalCloseFrame === null ? $this->liveness?->nextDueAt($nowMs) : $this->liveness?->closeDueAt();
        if (!$this->handshakeCompleted && $this->requestHeadDeadlineMs !== null) {
            $protocolAt = $this->requestHeadDeadlineMs;
        }
        $deadline = $deliveryAt === null ? $protocolAt
            : ($protocolAt === null ? $deliveryAt : min($deliveryAt, $protocolAt));
        if ($this->terminalCloseFrame === null && $this->remotePageHandoffAt !== null) {
            $deadline = $deadline === null ? $this->remotePageHandoffAt : min($deadline, $this->remotePageHandoffAt);
        }
        $this->socketWorkTimer->armAt($deadline === null ? null : $deadline / TimeConstants::MS_PER_SECOND);
    }

    /**
     * @param bool $force Whether shutdown is releasing all completed application work
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function drainDelivery(bool $force = false): void
    {
        try {
            $queue = $this->closingDeliveryQueue ?? $this->deliveryQueue;
            if ($this->afterPacking !== null && !($queue?->hasPendingPacking() ?? false)) {
                for ($step = 0; $step < self::TRANSPORT_FRAMES_PER_PORTION && !$this->afterPacking->isEmpty(); $step++) {
                    $frame = $this->afterPacking->dequeue();
                    $this->afterPackingBytes -= strlen($frame);
                    $this->queueWrite($frame);
                }
                if ($this->afterPacking->isEmpty()) {
                    $this->afterPacking = null;
                }
                return;
            }
            if ($queue === null) {
                return;
            }
            foreach ($queue->drainPackets(
                $this->deliveryNowMs(), self::DELIVERY_PACKING_STEPS_PER_PORTION, $force, $this->pagePublicationScope(),
            ) as $packet) {
                $this->queueDeliveryPacket($packet);
            }
        } finally {
            $this->rearmSocketWork();
        }
    }

    /** @param DeliveryPacket $packet Complete text and the socket scope that may still expire */
    private function queueDeliveryPacket(DeliveryPacket $packet): void
    {
        $bytes = $this->buildFrameHeader(strlen($packet->text), self::OPCODE_TEXT) . $packet->text;
        if ($packet->deliveryId !== null || $packet->groupAuthority !== null || $packet->translation !== null) {
            $fallback = $packet->unscopedText;
            $this->scopedWrites ??= new SplQueue();
            $this->scopedWrites->enqueue(new ScopedSocketWrite(
                $this->writePosition + strlen($this->writeBuffer),
                strlen($bytes),
                $packet->deliveryId,
                $packet->recovery,
                $fallback === null ? '' : $this->buildFrameHeader(strlen($fallback), self::OPCODE_TEXT) . $fallback,
                $packet->reroute,
                nodeRecovery: $packet->nodeRecovery,
                nodeUpdateRecovery: $packet->nodeUpdateRecovery,
                groupAuthority: $packet->groupAuthority,
                translation: $packet->translation,
            ));
        } elseif ($packet->subscriptionIndependentRefusal && $this->scopedWrites !== null) {
            $this->independentRefusalWrites ??= new SplQueue();
            $this->independentRefusalWrites->enqueue(new IndependentRefusalWrite(
                $this->writePosition + strlen($this->writeBuffer), $bytes,
            ));
            $this->independentRefusalBytes += strlen($bytes);
            $this->markReady();
            return;
        }
        $this->queueWrite($bytes);
    }

    /** @return string Runnable prefix, ending before the next frame that still needs a scope check */
    protected function bytesToWrite(): string
    {
        $this->independentRefusalOffer = null;
        $this->offeredNodeUpdateDeliveryId = null;
        if ($this->offeredIndependentRefusal !== null) {
            return $this->offeredIndependentRefusal;
        }

        $refusal = $this->independentRefusalWrites?->bottom();
        $limit = null;
        $discarded = 0;
        $fallback = '';
        for ($step = 0; $this->scopedWrites !== null && $step < self::TRANSPORT_FRAMES_PER_PORTION; $step++) {
            $frame = $this->scopedWrites->bottom();
            $before = $frame->offset - $this->writePosition;
            $discardedBeforeFrame = $discarded > 0;
            if ($refusal !== null && $refusal->offset <= $frame->offset) {
                // Refusals at or before this boundary already have their normal order.
                if ($discardedBeforeFrame) {
                    $this->writeBuffer = $fallback . substr($this->writeBuffer, $discarded);
                    $discarded = 0;
                }
                $offer = $this->prepareIndependentRefusalOffer($before, self::TRANSPORT_FRAMES_PER_PORTION - $step);
                if ($offer->refusalCount === 0) {
                    return $offer->bytes;
                }
                $this->commitIndependentRefusalOffer($offer);
                $step += 2 * $offer->refusalCount;
                $refusal = $this->independentRefusalWrites?->bottom();
                if ($refusal !== null && $refusal->offset <= $frame->offset) {
                    return $offer->bytes;
                }
                $before = $frame->offset - $this->writePosition;
            }
            $boundRecovery = $frame->nodeRecovery;
            $recovery = $boundRecovery === null && $frame->recovery && $this->openingRecovery?->openingId === $frame->deliveryId
                ? $this->openingRecovery : null;
            $current = $boundRecovery === null ? ($frame->recovery ? $this->recoveryDeliveryId() : $this->pagePublicationScope())
                : $this->subscriptionDeliveryId;
            $readmit = null;
            if ($boundRecovery !== null || $recovery !== null) {
                if ($discardedBeforeFrame) {
                    $limit = $before;
                    $this->markReady();
                    break;
                }
                $registration = null;
                if ($boundRecovery !== null) {
                    $waiting = false;
                    $registration = $frame->deliveryId === $current ? $boundRecovery() : null;
                    $params = $registration?->params;
                    if ($frame->nodeUpdateRecovery && $registration !== null) {
                        $this->offeredNodeUpdateDeliveryId = $this->acceptedPageDeliveryId;
                    }
                } else {
                    [$source, $waiting, $readmit] = $recovery->writerSource?->__invoke($recovery, $this) ?? [null, false, null];
                    $recovery->offeredByPolicy = $source instanceof PolicyPageRecoverySource;
                    $params = $source === null ? null : ($source->currentParams)();
                    $this->offeredNodeUpdateDeliveryId = $this->openingRecoveryNodeUpdateId($recovery, $source);
                }
                if ($waiting || ($params !== null && $this->unpreparedPageUpdates !== [])) {
                    if ($waiting && $before === 0 && $refusal !== null) {
                        return $this->offerIndependentRefusal();
                    }
                    $limit = $before;
                    break;
                }
                if ($registration !== null && $this->coversWrittenNodeUpdate($registration)) {
                    $registration = null;
                    $params = null;
                }
                if ($recovery !== null && $params !== null
                    && $this->nodeRecoveryMatchesOpeningSource($recovery, $this->offeredNodeUpdateDeliveryId, $params)
                    && ($this->nodeRecoveryPredecessor?->get() !== $recovery
                        || $recovery->queuedNodeUpdateDeliveryId !== $this->offeredNodeUpdateDeliveryId)) {
                    $params = null;
                }
                $json = $registration !== null
                    ? (new PageOpeningRecovery($registration->page, $frame->deliveryId))->encode($registration->params)
                    : ($params === null ? null : $recovery->encode($params));
                if ($json === null) {
                    $this->offeredNodeUpdateDeliveryId = null;
                    $current = null;
                } else {
                    $frame = $this->refreshOpeningRecoveryWrite($frame, $json, $before);
                    if ($this->shouldClose) {
                        return '';
                    }
                }
            }
            // A retained language handshake has a socket decision but no page or group scope.
            $canWrite = $frame->groupAuthority?->__invoke() ?? ($frame->deliveryId === null && $frame->translation !== null);
            $pageCurrent = $frame->deliveryId !== null && $frame->deliveryId === $current
                && ($frame->reroute === null || $frame->reroute->currentRegistration($this->acceptKey) !== null);
            if ($frame->translation !== null && ($pageCurrent || $canWrite)) {
                // A graceful drain can finish an admitted frame, but cannot wait for an absent source.
                $wait = !$this->closeWhenOutputDrained && !$this->forceDeliveryDrain && $this->terminalCloseFrame === null;
                $permission = ($frame->translation->check)($wait);
                if ($permission === ConnectionOrderResult::Deferred && $wait) {
                    if ($before === 0 && $refusal !== null && !$discardedBeforeFrame) {
                        return $this->offerIndependentRefusal();
                    }
                    $limit = $before;
                    break;
                }
                if ($permission !== ConnectionOrderResult::Applied) {
                    $canWrite = $pageCurrent = false;
                }
            }
            if ($pageCurrent) {
                $claimed = $frame->translation?->identity;
                $canWrite = $frame->recovery || $this->hasCurrentPageDeliveryIdentity($claimed);
                if (!$canWrite) {
                    $this->notePageDeliveryIdentityLost();
                } elseif ($claimed !== null) {
                    $this->bindPageDeliveryIdentity($frame->deliveryId, $claimed);
                }
            }
            if ($canWrite) {
                $limit = $this->scopedWrites->count() === 1 ? null : $this->scopedWrites[1]->offset - $this->writePosition;
                break;
            }
            if ($before > 0) {
                // This prefix may include a partial frame or bytes native TLS has already accepted.
                $limit = $before;
                break;
            }

            $fallback = $frame->unscopedBytes;
            $discarded += $frame->length;
            $this->writePosition += $frame->length - strlen($fallback);
            if ($recovery !== null) {
                if ($this->nodeRecoveryPredecessor?->get() === $recovery) {
                    $this->nodeRecoveryPredecessor = null;
                }
                $recovery->enqueued = false;
                $recovery->queuedNodeUpdateDeliveryId = null;
                $recovery->writerSource = null;
                if (!$recovery->hasLiveBasis() && $recovery->policy === null) {
                    $this->recoveryPage = null;
                    if ($recovery->currentAction() === null) {
                        $this->openingRecovery = null;
                    }
                }
            }
            $this->forgetScopedWrite();
            $readmit?->__invoke();
        }

        if ($discarded > 0) {
            // Rebuild the tail once even when a run of obsolete frames precedes it.
            $this->writeBuffer = $fallback . substr($this->writeBuffer, $discarded);
        }
        if ($step === self::TRANSPORT_FRAMES_PER_PORTION && ($this->scopedWrites !== null || $refusal !== null)) {
            $this->markReady();
            return '';
        }

        if ($refusal !== null && ($limit === null || $refusal->offset - $this->writePosition <= $limit)) {
            $offer = $this->prepareIndependentRefusalOffer(
                $limit ?? strlen($this->writeBuffer), self::TRANSPORT_FRAMES_PER_PORTION - $step,
            );
            if ($offer->refusalCount > 0) {
                $this->independentRefusalOffer = $offer;
            }
            return $offer->bytes;
        }

        return $limit === null ? $this->writeBuffer : substr($this->writeBuffer, 0, $limit);
    }

    /**
     * Builds a normal-order offer from main buffer runs and refused actions within the runnable prefix.
     * The queue stays intact while the transport can still leave a preceding scope unstarted.
     *
     * @param int $limit Maximal runnable prefix of the main buffer
     * @param int $steps Remaining positions in this writer portion
     * @return IndependentRefusalOffer Framed prefix through this portion's boundary
     */
    private function prepareIndependentRefusalOffer(int $limit, int $steps): IndependentRefusalOffer
    {
        // Reserve a position for the boundary and one dequeue per refusal if the offer starts.
        $budget = intdiv($steps - 1, 2);
        $prefix = '';
        $cursor = 0;
        $count = 0;
        foreach ($this->independentRefusalWrites as $refusal) {
            $before = $refusal->offset - $this->writePosition;
            if ($before > $limit) {
                break;
            }
            if ($count === $budget) {
                $limit = $before;
                break;
            }
            $prefix .= substr($this->writeBuffer, $cursor, $before - $cursor) . $refusal->bytes;
            $cursor = $before;
            ++$count;
        }
        $prefix .= substr($this->writeBuffer, $cursor, $limit - $cursor);
        if ($prefix === '') {
            $this->markReady();
        }
        return new IndependentRefusalOffer($prefix, $limit, $count);
    }

    /**
     * Takes a refusal ahead of an unstarted frozen control.
     * Its bytes stay the first offer until acknowledged, including while TLS retains them.
     *
     * @return string The next complete refusal, without moving any of the main buffer
     */
    private function offerIndependentRefusal(): string
    {
        $refusal = $this->independentRefusalWrites->dequeue();
        if ($this->independentRefusalWrites->isEmpty()) {
            $this->independentRefusalWrites = null;
        }

        $this->offeredIndependentRefusal = $refusal->bytes;
        return $this->offeredIndependentRefusal;
    }

    /** @param int $written Bytes acknowledged from the current offer */
    protected function consumeWrittenBytes(int $written): void
    {
        if ($this->offeredIndependentRefusal === null) {
            parent::consumeWrittenBytes($written);
            return;
        }

        $this->independentRefusalBytes -= $written;
        $this->offeredIndependentRefusal = $written === strlen($this->offeredIndependentRefusal)
            ? null : substr($this->offeredIndependentRefusal, $written);
    }

    /**
     * @param ScopedSocketWrite $frame First scoped frame in the unwritten buffer
     * @param string $json Control rebuilt from the accepted registration
     * @param int $before Unscoped bytes preceding the control in the same writer offer
     * @return ScopedSocketWrite Current framed bytes and scope, or the original span to discard
     */
    private function refreshOpeningRecoveryWrite(ScopedSocketWrite $frame, string $json, int $before): ScopedSocketWrite
    {
        $bytes = $this->buildFrameHeader(strlen($json), self::OPCODE_TEXT) . $json;
        if (substr($this->writeBuffer, $before, $frame->length) === $bytes) {
            return $frame;
        }
        $length = strlen($bytes);
        $this->enforceOutboundCap($length - $frame->length);
        if ($this->shouldClose) {
            return $frame;
        }
        // Keep the following frames' absolute offsets when replacing an unstarted prefix.
        $this->writePosition += $frame->length - $length;
        $this->writeBuffer = substr_replace($this->writeBuffer, $bytes, $before, $frame->length);
        $updated = new ScopedSocketWrite(
            $this->writePosition + $before, $length, $frame->deliveryId, true, '',
            nodeRecovery: $frame->nodeRecovery, nodeUpdateRecovery: $frame->nodeUpdateRecovery,
        );
        $this->scopedWrites[0] = $updated;
        return $updated;
    }

    /**
     * @param int $written Bytes acknowledged by the transport
     * @param int $retained Bytes natively accepted by TLS and still owed unchanged
     */
    protected function onTransportWrite(int $written, int $retained): void
    {
        if ($this->offeredIndependentRefusal !== null) {
            return;
        }
        if ($this->scopedWrites === null && $this->independentRefusalWrites === null) {
            $this->writePosition = 0;
            return;
        }
        $frame = $this->scopedWrites?->bottom();
        $accepted = max($written, $retained);
        $startedThrough = $this->writePosition + $accepted;
        $offer = $this->independentRefusalOffer;
        $this->independentRefusalOffer = null;
        if ($offer !== null && $accepted > 0 && ($frame === null || $frame->offset < $startedThrough)) {
            $this->commitIndependentRefusalOffer($offer);
        }
        $this->writePosition += $written;
        if ($frame !== null && $frame->offset < $startedThrough) {
            // The peer is owed the complete WebSocket frame, including upon a later scope change.
            if ($frame->translation?->group !== null) {
                $frame->translation->group->deliveredRevision = $frame->translation->revision;
            } elseif ($frame->deliveryId !== null) {
                $frame->translation?->admitProfile();
            }
            if ($this->offeredNodeUpdateDeliveryId !== null) {
                $this->writtenNodeUpdateDeliveryId = $this->offeredNodeUpdateDeliveryId;
                $this->writtenNodeUpdateRegistration = Hilos::$sr?->pageSubscription($this->acceptKey);
            }
            if ($frame->nodeRecovery === null && $frame->recovery && $this->openingRecovery?->openingId === $frame->deliveryId) {
                $this->openingRecovery->startWrite($this->offeredNodeUpdateDeliveryId);
                if ($this->openingRecovery->started && $this->openingRecovery->openingReturned && !$this->openingRecovery->offeredByPolicy) {
                    $this->openingRecovery->pendingActionDeliveryId = $this->acceptedPageDeliveryId;
                    $this->retirePagePublication();
                }
            }
            $this->forgetScopedWrite();
        }
    }

    /**
     * Moves the offered refusal positions into the main buffer once they can no longer be blocked.
     *
     * @param IndependentRefusalOffer $offer Normal-order prefix with no unstarted scope before the refusals
     */
    private function commitIndependentRefusalOffer(IndependentRefusalOffer $offer): void
    {
        for ($count = 0; $count < $offer->refusalCount; $count++) {
            $this->independentRefusalWrites->dequeue();
        }
        if ($this->independentRefusalWrites->isEmpty()) {
            $this->independentRefusalWrites = null;
        }

        $inserted = strlen($offer->bytes) - $offer->mainLength;
        $this->independentRefusalBytes -= $inserted;
        $this->writeBuffer = $offer->bytes . substr($this->writeBuffer, $offer->mainLength);
        $this->writePosition -= $inserted;
    }

    /** Ends scope checks for the first frame once it has started or its unstarted bytes are replaced. */
    private function forgetScopedWrite(): void
    {
        $frame = $this->scopedWrites->dequeue();
        if ($frame->nodeRecovery !== null && $this->unstartedNodeRecovery?->get() === $frame->nodeRecovery) {
            $this->unstartedNodeRecovery = null;
            $this->nodeRecoveryPredecessor = null;
        }
        if ($frame->nodeUpdateRecovery && $this->unstartedNodeUpdateRecovery?->get() === $frame->nodeRecovery) {
            $this->unstartedNodeUpdateRecovery = null;
        }
        if ($this->scopedWrites->isEmpty()) {
            $this->scopedWrites = null;
        }
    }

    /**
     * @throws InvalidFormatException When the effective delivery window is not positive
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function acceptDeliveryRequest(): void
    {
        $this->effectiveDeliveryQueue()->acceptRequest($this->deliveryNowMs());
        $this->rearmSocketWork();
    }

    /**
     * Hands this connection the seam that force-closes another one.
     *
     * Called by the server that accepted it, so the client can drop the connections a
     * rotation left behind without knowing the daemon that owns the socket table - the
     * mirror of how the command channel is handed the same seam for its drop command.
     *
     * @param ConnectionDropper $connectionDropper Master seam that force-closes a connection
     */
    public function setConnectionDropper(ConnectionDropper $connectionDropper): void
    {
        $this->connectionDropper = $connectionDropper;
    }

    /**
     * Hands this connection the seam that records it as an admitted verifier.
     *
     * Given at accept for the same reason as the dropper above, so the connection code never
     * reaches back into the daemon to find the runtime row it may not write itself.
     *
     * @param ProtectedModeAdmissionRecorder $recorder Master seam that records an admitted verifier
     */
    public function setProtectedModeAdmissionRecorder(ProtectedModeAdmissionRecorder $recorder): void
    {
        $this->protectedModeAdmissionRecorder = $recorder;
    }

    /**
     * Mint a connection identifier: 128-bit random, base64url without padding, prefixed by the cluster node id when enabled.
     *
     * The RFC 6455 Sec-WebSocket-Accept value is derivable by the client from
     * its own Sec-WebSocket-Key, so it cannot serve as a trusted identity.
     *
     * The key addresses this connection everywhere it is spoken about - the pending
     * OAuth login, the protected-mode initiator, the connection-drop command - so it
     * is a secret and is drawn from the secure axis of RandomHelper (HIL-568).
     *
     * @return string Minted accept key, with a node prefix in cluster mode
     * @throws RandomException When the platform's secure random source refuses
     * @throws EnvException When cluster env values cannot be read
     * @throws ClusterConfigurationException When the enabled cluster's node configuration is invalid
     * @throws ClusterDisabledException When the cluster reports itself enabled and then refuses its identity
     */
    private static function mintAcceptKey(): string
    {
        $random = rtrim(strtr(base64_encode(RandomHelper::secureBytes(self::ACCEPT_KEY_RANDOM_BYTES)), '+/', '-_'), '=');

        if (Hilos::$cluster?->isEnabled() === true) {
            return ClusterAcceptKey::compose(Hilos::$cluster->localNodeId(), $random);
        }

        return $random;
    }

    /**
     * Resolve the session token for this connection: the value the client sent
     * when it has the minted form, a fresh token otherwise. A value that does
     * not pass is replaced silently - the client owns it, so a log line here is
     * noise anyone outside can write - and the client leaves the handshake with
     * a token that works instead of one the worker refuses on every reconnect.
     * In-memory only (random bytes, like the accept key), so the master stays
     * light; the worker reads the token from the DTO.
     *
     * @param array<string, string> $cookies Parsed request cookies
     * @param string $name Session cookie name
     * @return string Session token (the client's cookie value, or freshly minted)
     * @throws RandomException When the platform's secure random source refuses a mint
     */
    private static function resolveSessionToken(array $cookies, string $name): string
    {
        $sent = $cookies[$name] ?? null;

        return $sent !== null && SessionToken::isValid($sent) ? $sent : SessionToken::mint();
    }

    /**
     * Build the Set-Cookie header line carrying the session token on the 101.
     * Issued on every handshake, not only when the token is minted: the session
     * row's expiry slides on each handshake, so the cookie has to slide with it
     * or an active visitor loses the session the row still considers alive.
     * HttpOnly and SameSite=Strict always; Secure wherever the deployment is
     * production-like (HIL-582); Domain whenever a declared session cookie domain
     * covers the request Host (HIL-2559).
     *
     * @param string $name Cookie name
     * @param string $token Session token value
     * @param ?string $cookieDomain Lowercase Domain attribute value, or null for host-only
     * @return string Set-Cookie header line including the trailing separator
     * @throws EnvException When the cookie max-age or the environment name cannot be read
     */
    private function buildSessionCookieHeader(string $name, string $token, ?string $cookieDomain = null): string
    {
        $cookie = $name . '=' . $token
            . '; Path=/; HttpOnly; SameSite=Strict'
            . '; Max-Age=' . Hilos::$env[EnvConstants::HILOS_SESSION_COOKIE_MAX_AGE]->int();
        if ($cookieDomain !== null) {
            $cookie .= self::COOKIE_DOMAIN_ATTRIBUTE . $cookieDomain;
        }
        if (self::cookiesAreSecured()) {
            $cookie .= '; Secure';
        }

        return HttpConstants::HEADER_SET_COOKIE . ': ' . $cookie . HttpConstants::HTTP_LINE_SEPARATOR;
    }

    /**
     * Build the Set-Cookie header line that clears the auxiliary rotation cookie.
     *
     * The cookie the frontend wrote for one reconnect, expired on that reconnect. Its
     * attributes mirror the ones the frontend wrote it with, minus Secure: a cookie is
     * identified by name, domain and path, so the erasure lands whether or not the original
     * carried the flag - while sending Secure over plain http would have the browser drop the
     * erasure and leave the spent ticket in place.
     *
     * @param string $name Auxiliary cookie name
     * @param ?string $cookieDomain Lowercase Domain attribute value, or null for host-only
     * @return string Set-Cookie header line including the trailing separator
     */
    private function buildRotationCookieClearedHeader(string $name, ?string $cookieDomain = null): string
    {
        $cookie = $name . '=; Path=/; SameSite=Strict; Max-Age=0';
        if ($cookieDomain !== null) {
            $cookie .= self::COOKIE_DOMAIN_ATTRIBUTE . $cookieDomain;
        }

        return HttpConstants::HEADER_SET_COOKIE . ': ' . $cookie . HttpConstants::HTTP_LINE_SEPARATOR;
    }

    /**
     * Whether cookies this master sets carry the Secure attribute, read from APP_ENV.
     *
     * One behavior instead of a switch (HIL-582). It used to be its own env key
     * defaulting to false, which meant every installation that never heard of the key
     * shipped its session cookie over plain http - including production ones. The
     * environment already says whether the deployment is production-like, and the
     * framework judges database seeds and test-only CLI commands by exactly that, so the
     * flag is derived rather than configured: prod and staging are secured, dev, local
     * and test are not.
     *
     * An APP_ENV nobody recognises is treated as not production-like, matching how the
     * enum answers everywhere else. The cost is named: an installation running prod
     * behind a non-TLS frontend loses the cookie and is cured by naming its environment
     * honestly. What is gained is that Secure can no longer be off in production without
     * anyone saying so.
     *
     * Since HIL-566 the read cannot answer "nothing": APP_ENV is a required catalog entry and
     * a node without it refuses to start, so the missing case never reaches a live handshake.
     *
     * @return bool True when the deployment is production-like (prod or staging)
     * @throws EnvException When APP_ENV cannot be read
     */
    private static function cookiesAreSecured(): bool
    {
        return AppEnv::fromString(Hilos::$env[EnvConstants::APP_ENV]->string())?->isProductionLike() === true;
    }

    /**
     * Append the framework welcome frame right behind the 101 response bytes.
     *
     * First frame of every connection:
     * {type: 'handshake', data: {build, sessionCookieName, sessionCookieDomain, projectTimeZone, protectedMode}}.
     * `build` carries the HILOS_BUILD_TIMESTAMP env value the frontend compares on every
     * (re)connect to force a page refresh on mismatch; `protectedMode.active` tells a
     * connection caught by a cluster freeze that it is locked out, and the copy beside it
     * gives that connection the words to say so without asking anything further. A connection
     * the mode does NOT lock out while it still holds the node - the operator and the admitted
     * verifier, inside the verification window - gets the other half of that copy instead: the
     * sentence of the banner it carries over the running application. The freeze
     * flag is a light in-memory read of the daemon-owned runtime row on this same master
     * process — inert (false) when no project mounted the item — so the light master stays
     * light; the copy comes from a facade constant, not the database, which a restore is
     * rewriting underneath us. `sessionCookieName` is the name of the cookie this same 101
     * just set, told to the frontend so a token rotation can write the auxiliary cookie
     * beside it (HIL-582); `sessionCookieDomain` carries the Domain attribute applied to
     * those cookies for this handshake's Host, or null for host-only cookies (HIL-2559).
     * `projectTimeZone` is the installation's zone, read from the
     * environment on this same path and from nowhere else: no database, no runtime row,
     * no file.
     * Written directly to the write buffer so the 101 response and the welcome leave in
     * one flush.
     *
     * @param string $acceptKey This connection's accept key, compared against the initiator's inside the verification window
     * @param string $sessionCookieName Name of this deployment's session cookie
     * @param ?bool $locksOut Prepared live verdict when the cluster owned the decision
     * @param ?string $cookieDomain Lowercase Domain attribute applied to the session cookie, or null for host-only
     * @throws EnvException When the build timestamp or the project time zone cannot be read
     * @throws NativeLogicException When an installed code list cannot be read
     */
    private function sendHandshakeWelcome(
        string $acceptKey, string $sessionCookieName, ?bool $locksOut, ?string $cookieDomain = null,
    ): void {
        $locksOut ??= $this->protectedModeLocksOut($acceptKey);
        // Resolved whenever the mode holds this node AT ALL, rather than only when it holds this
        // connection out: the verification window is the phase where somebody is inside a system
        // the mode still owns, and they are owed words too - the banner's (HIL-736).
        $modeHolds = $locksOut || $this->protectedModePhaseIsVerifying();
        $operation = $modeHolds ? Hilos::$rt?->hilosProtectedModeRuntime?->operation : null;
        $copy = $modeHolds ? ProtectedModeStubCopy::forOperation($operation) : null;
        $message = $this->handshakeWelcome($sessionCookieName, $locksOut, $operation, $copy, $this->protectedModePhaseIsVerifying(),
            $this->protectedModePassIssued(), $cookieDomain);
        $messageJson = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($messageJson === false) {
            Logger::error('Failed to encode the handshake welcome frame');
            return;
        }

        $this->queueWrite($this->buildFrameHeader(strlen($messageJson), self::OPCODE_TEXT) . $messageJson);
    }

    /**
     * @param string $sessionCookieName Configured session cookie
     * @param bool $locksOut Current lockout verdict
     * @param ?string $operation Operation holding the node
     * @param ?ProtectedModeStubCopy $copy Configured copy for that operation
     * @param bool $verifying Whether the window is open
     * @param bool $passIssued Whether the window already has a code
     * @param ?string $cookieDomain Lowercase Domain attribute applied to the session cookie, or null for host-only
     * @return array<string, mixed> Standard handshake envelope
     * @throws EnvException When the build timestamp or project time zone cannot be read
     */
    private function handshakeWelcome(
        string $sessionCookieName,
        bool $locksOut,
        ?string $operation,
        ?ProtectedModeStubCopy $copy,
        bool $verifying,
        bool $passIssued,
        ?string $cookieDomain = null,
    ): array {
        $welcome = new HandshakeWelcomeSignalData(
            build: Hilos::$env[EnvConstants::HILOS_BUILD_TIMESTAMP]->string(),
            sessionCookieName: $sessionCookieName,
            sessionCookieDomain: $cookieDomain,
            projectTimeZone: Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string(),
            protectedModeActive: $locksOut,
            protectedModeOperation: $operation,
            // The two audiences are exclusive, and so are their sentences: the surface copy goes
            // only to a connection this freeze locks out, the banner copy only to one it does not.
            // No welcome carries both, because no browser renders both.
            protectedModeTitle: $locksOut ? $copy?->title : null,
            protectedModeMessage: $locksOut ? $copy?->message : null,
            // The row's own bit, not this connection's - exactly what the pushed frame carries.
            // A locked-out connection reads it as "the surface may offer a code field"; an
            // admitted verifier reads it as "the window I am inside is still open", and needs
            // to: its welcome says active:false in the very words a lift does, and without this
            // bit the two are one frame. That client would then either reload itself out of the
            // window or, taking the silence for admission, keep a dead key past the lift.
            protectedModeAcceptsPass: $verifying,
            // The second bit of the same row: whether anything has been minted yet. Without it a
            // verifier arriving mid-window would be handed a field before any code exists, which
            // is the lie this pair was added to end.
            protectedModePassIssued: $passIssued,
            protectedModeBannerMessage: $locksOut ? null : $copy?->bannerMessage,
            analyticsEnabled: Hilos::$ac !== null,
        );
        return [
            SignalPayloadConstants::FIELD_TYPE => SignalTypeConstants::HANDSHAKE,
            SignalPayloadConstants::FIELD_DATA => $welcome->toArray(),
        ];
    }

    /**
     * Reads the protected-mode runtime row and reports whether this connection is locked out.
     *
     * A light in-memory lookup of the daemon-owned singleton on this master process (the same
     * Hilos::$rt the daemon writes the freeze into): false whenever this process holds no runtime
     * state. There is no project that does not use protected mode - the framework mounts the row
     * for every project that has an RT context.
     *
     * The connection is offered under both of its names: the accept key of this socket and the hash
     * of the session behind it. The second is the one a reload and a second tab arrive with, and
     * without it the operator would come back from an F5 as a stranger once the verification
     * window opened. Neither name buys a way in before that window: while the node is frozen the
     * row holds every browser, the operator's included, and the welcome sends them all to the
     * maintenance surface where the restore panel is (HIL-718).
     *
     * @param string $acceptKey This connection's accept key, compared against the initiator's inside the verification window
     * @return bool Whether an active freeze locks this connection out
     */
    private function protectedModeLocksOut(string $acceptKey): bool
    {
        return Hilos::$rt?->hilosProtectedModeRuntime?->locksOut($acceptKey, $this->sessionTokenHash) ?? false;
    }

    /**
     * Whether the freeze is in the one phase that takes a code from the maintenance surface.
     *
     * @return bool Whether the mode currently accepts a pass
     */
    private function protectedModePhaseIsVerifying(): bool
    {
        return Hilos::$rt?->hilosProtectedModeRuntime?->phase === ProtectedModeRuntime::PHASE_VERIFYING;
    }

    /**
     * Whether the verification window has at least one pass standing on its row.
     *
     * @return bool Whether a pass has been issued for the window in flight
     * @throws NativeLogicException When the installed code list cannot be read
     */
    private function protectedModePassIssued(): bool
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;

        return $freeze?->phase === ProtectedModeRuntime::PHASE_VERIFYING && $freeze->hasPasses();
    }

    /**
     * Lets this connection through the freeze when its upgrade request carried a valid pass.
     *
     * The whole weight of the admission, and it is deliberately small: one in-memory row read,
     * one hash and one constant-time compare. Nothing is read from the database - a restore is
     * rewriting exactly the tables a credential would come from, which is the reason the pass
     * exists at all - and nothing blocks, because this runs on the master's accept path.
     *
     * A wrong key changes nothing: the connection stays on the stub and the field can be tried
     * again. The comparison is {@see hash_equals()} rather than `===` because the two sides are
     * a secret and an attacker-supplied value, which is the one place a timing difference is
     * worth removing even though the search space is a 256-bit hash.
     *
     * What the match admits is the browser session rather than this socket: the verifier reads
     * the code once and then opens tabs, and each of those arrives with the same cookie and a
     * brand new accept key. A connection carrying no session is refused for the reason the
     * initiator's null hash is refused - letting two nulls meet would open the node to every
     * cookieless visitor - and it is barely reachable anyway, since a token is minted on every
     * handshake.
     *
     * @param ?string $passHash Hash of the pass on the upgrade, if any
     */
    private function admitProtectedModePass(?string $passHash): void
    {
        if ($passHash === null || $this->sessionTokenHash === null) {
            return;
        }

        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze === null || $freeze->phase !== ProtectedModeRuntime::PHASE_VERIFYING) {
            return;
        }

        foreach ($freeze->passHashes as $minted) {
            if (hash_equals($minted, $passHash)) {
                $this->protectedModeAdmissionRecorder?->admitProtectedModeSession($minted, $this->sessionTokenHash, $freeze->freezeId);
                return;
            }
        }
    }

    /**
     * Parse request line (first line of HTTP request).
     *
     * @param string $request Raw HTTP request string
     * @return array<string, string> Parsed request line with keys: method, path, version
     */
    private function parseRequestLine(string $request): array
    {
        $lines = explode(HttpConstants::HTTP_LINE_SEPARATOR, $request);
        $firstLine = $lines[0];

        // Parse: GET /path?query=params HTTP/1.1
        $parts = explode(' ', $firstLine);

        return [
            HttpConstants::REQUEST_KEY_METHOD => $parts[0] ?? HttpConstants::METHOD_GET,
            HttpConstants::REQUEST_KEY_PATH => $parts[1] ?? HttpConstants::PATH_ROOT,
            HttpConstants::REQUEST_KEY_VERSION => $parts[2] ?? HttpConstants::HTTP_VERSION,
        ];
    }

    /**
     * Parse query parameters from path.
     *
     * @param string $path Path with optional query string (e.g. /path?key=value)
     * @return RequestQueryParams Query parameters from request URL
     */
    private function parseQueryParams(string $path): RequestQueryParams
    {
        return RequestQueryParams::fromPath($path);
    }

    /**
     * Parse one whole frame, retaining the original bytes when this portion is exhausted.
     *
     * @param bool $defer Whether a complete frame belongs to the next owner portion
     * @return ?WebSocketFrameDTO Frame data, or null when incomplete, deferred or closing with 1009
     * @throws InvalidFrameException When control length or signed upload permission is invalid
     * @throws InvalidFrameSequenceException When data frames break fragmentation order
     * @throws ReservedOpcodeException When a reserved opcode is received
     * @throws UnknownOpcodeException When an unknown opcode is received
     * @throws LogicException When the pool identity sequence is exhausted
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function parseFrame(bool $defer = false): ?WebSocketFrameDTO
    {
        if (strlen($this->readBuffer) < self::HEADER_LEN_BASE) {
            return null;
        }

        $byte1 = ord($this->readBuffer[0]);
        $byte2 = ord($this->readBuffer[1]);

        $fin = ($byte1 & self::FIN_MASK) >> self::HIGH_BIT_SHIFT;
        $opcode = $byte1 & self::OPCODE_MASK;
        $masked = ($byte2 & self::MASKED_MASK) >> self::HIGH_BIT_SHIFT;
        $payloadLen = $byte2 & self::PAYLOAD_LEN_MASK;

        // Extended payload length
        $headerLen = self::HEADER_LEN_BASE;
        if ($payloadLen === self::PAYLOAD_LEN_16BIT) {
            if (strlen($this->readBuffer) < self::HEADER_LEN_16BIT) {
                return null;
            }
            $payloadLen = unpack(self::PACK_FORMAT_16BIT, substr($this->readBuffer, self::HEADER_LEN_BASE, 2))[1];
            $headerLen = self::HEADER_LEN_16BIT;
        } elseif ($payloadLen === self::PAYLOAD_LEN_64BIT) {
            if (strlen($this->readBuffer) < self::HEADER_LEN_64BIT) {
                return null;
            }
            $payloadLen = unpack(self::PACK_FORMAT_64BIT, substr($this->readBuffer, self::HEADER_LEN_BASE, 8))[1];
            $headerLen = self::HEADER_LEN_64BIT;
        }

        if ($payloadLen < 0) {
            $this->rejectInboundMessage();
            return null;
        }
        $this->validateFrameMetadata($opcode, $payloadLen);
        $previousBytes = $opcode === self::OPCODE_CONTINUATION ? strlen($this->fragmentedPayload) : 0;
        $messageOpcode = $opcode === self::OPCODE_CONTINUATION ? $this->fragmentedOpcode : $opcode;
        $uploadSink = $messageOpcode === self::OPCODE_BINARY ? $this->uploadMemoryPoolSink : null;
        $messageByteLimit = $messageOpcode === self::OPCODE_TEXT && static::INBOUND_ACTION_MESSAGE_BYTES !== []
            ? max(static::MAX_INBOUND_MESSAGE_BYTES, max(static::INBOUND_ACTION_MESSAGE_BYTES))
            : static::MAX_INBOUND_MESSAGE_BYTES;
        if ($payloadLen > PHP_INT_MAX - $previousBytes
            || ($uploadSink === null && ($messageOpcode === self::OPCODE_TEXT || $messageOpcode === self::OPCODE_BINARY)
                && $payloadLen > $messageByteLimit - $previousBytes)
        ) {
            $this->rejectInboundMessage();
            return null;
        }

        // Masking key (4 bytes)
        $maskLen = $masked ? self::MASK_KEY_LENGTH : 0;
        if ($masked && strlen($this->readBuffer) < $headerLen + $maskLen) {
            return null;
        }

        // external-boundary: an unmasked frame has no masking key, and only the masked branch reads it
        $maskKey = $masked ? substr($this->readBuffer, $headerLen, self::MASK_KEY_LENGTH) : '';

        // Payload
        $payloadStart = $headerLen + $maskLen;
        if ($uploadSink !== null) {
            $this->admitUploadInput($uploadSink, $fin !== 0, $previousBytes, $payloadStart, $payloadLen, $maskKey);
            if ($this->terminalCloseFrame !== null) {
                return null;
            }
        }
        if ($payloadLen > strlen($this->readBuffer) - $payloadStart) {
            return null; // Incomplete frame
        }

        if ($defer) {
            $this->continueReadBuffer();
            return null;
        }

        $payload = substr($this->readBuffer, $payloadStart, $payloadLen);

        // Remove frame from buffer
        $this->readBuffer = substr($this->readBuffer, $payloadStart + $payloadLen);

        // Unmask payload if needed
        if ($masked) {
            // String XOR keeps the payload's length when the repeated key has a partial tail.
            $payload ^= str_repeat($maskKey, intdiv($payloadLen + self::MASK_KEY_LENGTH - 1, self::MASK_KEY_LENGTH));
        }

        return new WebSocketFrameDTO(
            fin: $fin,
            opcode: $opcode,
            masked: $masked,
            payload: $payload,
        );
    }

    /**
     * Reject invalid frame metadata before retaining or decoding payload bytes.
     *
     * @param int $opcode Wire opcode
     * @param int $payloadLen Declared payload bytes
     * @throws InvalidFrameException When a control payload exceeds its limit
     * @throws InvalidFrameSequenceException When data frames break fragmentation order
     * @throws ReservedOpcodeException When a reserved opcode is received
     * @throws UnknownOpcodeException When an unknown opcode is received
     */
    private function validateFrameMetadata(int $opcode, int $payloadLen): void
    {
        switch ($opcode) {
            case self::OPCODE_CONTINUATION:
                if (!$this->isReceivingFragmented) {
                    throw new InvalidFrameSequenceException('Continuation frame received without initial fragmented frame');
                }
                return;

            case self::OPCODE_TEXT:
            case self::OPCODE_BINARY:
                if ($this->isReceivingFragmented) {
                    throw new InvalidFrameSequenceException('Data frame received before the fragmented message ended');
                }
                return;

            case self::OPCODE_CLOSE:
            case self::OPCODE_PING:
            case self::OPCODE_PONG:
                if ($payloadLen > self::MAX_CONTROL_FRAME_PAYLOAD) {
                    throw new InvalidFrameException('Control frame payload exceeds the byte limit');
                }
                return;

            case 0x3:
            case 0x4:
            case 0x5:
            case 0x6:
            case 0x7:
            case 0xB:
            case 0xC:
            case 0xD:
            case 0xE:
            case 0xF:
                throw new ReservedOpcodeException($opcode);

            default:
                throw new UnknownOpcodeException($opcode);
        }
    }

    /**
     * Classify a binary message from its bounded prefix. A complete signature goes through the
     * existing receipt ledger, and an impossible signature is subject to the ordinary byte cap.
     *
     * @param UploadMemoryPoolSink $sink Owner of published upload permission
     * @param bool $fin Whether this frame ends the logical message
     * @param int $previousBytes Payload bytes in earlier fragments
     * @param int $payloadStart Offset of the payload after header and mask
     * @param int $payloadLen Declared physical payload length
     * @param string $maskKey Optional physical-frame mask
     * @throws InvalidFrameException When the signed input exceeds current permission
     * @throws LogicException When the pool identity sequence is exhausted
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function admitUploadInput(
        UploadMemoryPoolSink $sink,
        bool $fin,
        int $previousBytes,
        int $payloadStart,
        int $payloadLen,
        string $maskKey,
    ): void {
        $previousPrefix = substr($this->fragmentedPayload, 0, min($previousBytes, self::UPLOAD_SIGNATURE_PREFIX_BYTES));
        $prefixBytes = min(
            self::UPLOAD_SIGNATURE_PREFIX_BYTES - strlen($previousPrefix),
            $payloadLen,
            strlen($this->readBuffer) - $payloadStart,
        );
        $prefix = substr($this->readBuffer, $payloadStart, $prefixBytes);
        if ($maskKey !== '' && $prefixBytes > 0) {
            $prefix ^= str_repeat($maskKey, intdiv($prefixBytes + self::MASK_KEY_LENGTH - 1, self::MASK_KEY_LENGTH));
        }
        $prefix = $previousPrefix . $prefix;
        $messageBytes = $previousBytes + $payloadLen;

        if ($prefix === '') {
            if (!$fin || $messageBytes > self::UPLOAD_ID_LENGTH_BYTES) {
                return; // The first signature byte has not arrived yet.
            }
        } else {
            $idLength = ord($prefix[0]);
            if ($idLength > 0 && $idLength <= UploadFrame::MAX_ID_LENGTH) {
                $id = substr($prefix, self::UPLOAD_ID_LENGTH_BYTES, $idLength);
                if ($id === '' || UploadFrame::isValidId($id)) {
                    if (strlen($id) === $idLength) {
                        $this->uploadMemoryInput ??= $sink->getUploadInput($this->acceptKey);
                        $this->uploadMemoryInput->observe($prefix, $messageBytes);
                        return;
                    }
                    if (!$fin || $messageBytes >= self::UPLOAD_ID_LENGTH_BYTES + $idLength) {
                        return; // Only the remaining signature bytes can decide the admission.
                    }
                }
            }
        }

        if ($messageBytes > static::MAX_INBOUND_MESSAGE_BYTES) {
            $this->rejectInboundMessage();
        }
    }

    /**
     * Refuse oversized input without unwinding the read and losing the queued close frame.
     *
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function rejectInboundMessage(): void
    {
        $this->discardUploadInput();
        $this->writeTransportFrame(self::OPCODE_CLOSE, pack(self::PACK_FORMAT_16BIT, WebSocketConstants::CLOSE_MESSAGE_TOO_BIG));
        $this->stopReading();
        $this->closeOnceWritten();
        ClientReadFailureLog::write(
            'WebSocket Server',
            'WebSocket frame parser',
            new InvalidFrameException('Inbound message exceeds its byte limit'),
            hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
        );
    }

    /** Delete raw input before its metadata obligation, including after a rejected continuation. */
    private function discardUploadInput(): void
    {
        $this->readBuffer = '';
        $this->isReceivingFragmented = false;
        $this->fragmentedOpcode = 0;
        $this->fragmentedPayload = '';
        $this->uploadMemoryInput?->discardMessage();
    }

    /**
     * Queue application text; arbitrary non-envelope text remains an ordered boundary.
     *
     * @param string $data Text data to send (UTF-8)
     * @throws InvalidStateException When handshake not completed
     * @throws InvalidFormatException When the effective window or a merged envelope is invalid
     * @throws EventLoopException When a client protocol deadline cannot be armed
     */
    public function sendFrame(string $data): void
    {
        $this->sendDeliveryFrame(DeliveryFrame::fromJson($data));
    }

    /** @return SocketTranslations Delivery state shared by the handshakes and group answers of this socket */
    public function translations(): SocketTranslations
    {
        return $this->translations ??= new SocketTranslations();
    }

    /** Recheck a packed translation whose copy or membership changed while the writer was stopped. */
    public function wakeTranslationWriter(): void
    {
        if ($this->scopedWrites?->bottom()->translation !== null) {
            $this->markReady();
        }
    }

    /** @return ?string The scope still permitted to publish bytes for the current subscription */
    private function pagePublicationScope(): ?string
    {
        return $this->hasReturnedPageOpening() ? null : ($this->expiredPageDeliveryScope ?? $this->subscriptionDeliveryId);
    }

    /**
     * @param string $page Address of the expired handoff
     * @param string $deliveryId Exact expired attempt, still usable for owner reassessment
     * @param ?DeliveryFrame $refusal Prepared terminal response, absent when identity already changed
     * @throws InvalidStateException When the WebSocket has no completed handshake
     * @throws InvalidFormatException When the effective window or a merged envelope is invalid
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function expirePageDelivery(string $page, string $deliveryId, ?DeliveryFrame $refusal): void
    {
        if (!$this->isCurrentPageSubscription($page, $deliveryId) || !$this->isDeliveryPending($page, $deliveryId)) {
            return;
        }
        // Keep the request token for reassessment. Earlier scoped answers lose publication rights
        // even if already packed, and unrelated frames keep their ordinary order.
        $this->expiredPageDeliveryScope = $deliveryId . ':expired';
        $this->finishDelivery($page, $deliveryId);
        if ($refusal !== null) {
            $this->sendDeliveryFrame($refusal->withPageScope($this->expiredPageDeliveryScope));
        }
    }

    /**
     * @param string $deliveryId Current socket token for the addressed subscription
     * @param PageHandoffIdentity $identity RT identity certified when the attempt was addressed
     */
    public function bindPageDeliveryIdentity(string $deliveryId, PageHandoffIdentity $identity): void
    {
        if ($deliveryId !== $this->subscriptionDeliveryId || $this->pageDeliveryIdentity !== null) {
            return;
        }
        $this->pageDeliveryIdentity = $identity;
        if ($this->pageOpeningIdentity?->handoff === null && $this->pageOpeningSessionHash === $this->sessionTokenHash) {
            // The first identity verdict can arrive after parsing a subscribe on a new socket.
            $current = $this->readPageOpeningIdentity();
            $browser = $this->pageOpeningIdentity?->browser;
            if ($current->handoff == $identity && ($browser === null || $browser->pending || $browser == $current->browser)) {
                $this->pageOpeningIdentity = $current;
            }
        }
    }

    /**
     * @param ?PageHandoffIdentity $claimed Identity carried by a scoped reply, if any
     * @return bool Whether a reply for the already matched token may publish against the current RT row
     */
    public function hasCurrentPageDeliveryIdentity(?PageHandoffIdentity $claimed = null): bool
    {
        $identity = $this->pageDeliveryIdentity ?? $claimed;
        return !$this->pageDeliveryIdentityLost && ($identity === null
            || (($claimed === null || $claimed == $identity) && $identity == PageHandoffIdentity::current($this->acceptKey)));
    }

    /** Keep the need for a new whole when a scoped answer loses its own RT authority. */
    public function notePageDeliveryIdentityLost(): void
    {
        if ($this->pageDeliveryIdentity !== null && !$this->hasCurrentPageDeliveryIdentity()) {
            $this->pageDeliveryIdentityLost = true;
            $this->clearPageReturnAdmissions();
        }
    }

    /**
     * @param string $page Page whose RT row was confirmed
     * @param string $deliveryId Exact current subscription
     * @param PageHandoffIdentity $identity Fresh connection identity after the RT fact
     * @return bool Whether this live subscription needs a new whole
     */
    public function needsPageHandoffRecovery(string $page, string $deliveryId, PageHandoffIdentity $identity): bool
    {
        return !$this->shouldClose && $this->isCurrentPageSubscription($page, $deliveryId)
            && $this->pageDeliveryIdentity !== null
            && ($this->pageDeliveryIdentityLost || $this->pageDeliveryIdentity != $identity);
    }

    /**
     * Uses the socket's existing protocol timer. The relay/start and the worker each have
     * one start-deadline interval. Readdressing the same delivery keeps the original deadline.
     *
     * @param string $page Page held by the remote attempt
     * @param string $deliveryId Its original socket token
     * @param Closure(WebSocketClient): void $expire Socket master's terminal effect
     * @throws EventLoopException When the socket deadline cannot be armed
     */
    public function watchRemotePageHandoff(string $page, string $deliveryId, Closure $expire): void
    {
        if ($this->remotePageHandoffAt !== null || !$this->isCurrentPageSubscription($page, $deliveryId)
            || !$this->isDeliveryPending($page, $deliveryId)) {
            return;
        }

        $this->remotePageHandoffAt = $this->deliveryNowMs() + (int) (2 * AgentConstants::START_DEADLINE_SECONDS * TimeConstants::MS_PER_SECOND);
        $this->remotePageHandoffExpiry = $expire;
        $this->rearmSocketWork();
    }

    /**
     * An ingress effect can reach the deadline before its ready timer portion.
     *
     * @param ?string $deliveryId Exact candidate, or null when the socket checks its own timer
     * @return bool Whether the candidate reached its original deadline
     */
    public function isPageHandoffDue(?string $deliveryId = null): bool
    {
        return $this->remotePageHandoffAt !== null
            && ($deliveryId === null || $deliveryId === $this->subscriptionDeliveryId)
            && $this->deliveryNowMs() >= $this->remotePageHandoffAt;
    }

    /** Run the socket master's terminal effect once, for the current due handoff. */
    public function expireDuePageHandoff(): void
    {
        if (!$this->isPageHandoffDue()) {
            return;
        }
        $expire = $this->remotePageHandoffExpiry;
        $this->remotePageHandoffAt = null;
        $this->remotePageHandoffExpiry = null;
        $expire?->__invoke($this);
    }

    /**
     * Queue one immutable frame prepared once for all recipients by the master.
     *
     * A socket already to close takes nothing more; one the frame takes past the outbound cap is
     * marked to close, and the server's ordinary drop releases what it held.
     *
     * @param DeliveryFrame $frame Shared prepared application text
     * @throws InvalidStateException When handshake not completed
     * @throws InvalidFormatException When the effective window or a merged envelope is invalid
     */
    public function sendDeliveryFrame(DeliveryFrame $frame): void
    {
        $this->admitDeliveryFrame($frame);
    }

    /**
     * @param DeliveryFrame $frame Exact addressed application outcome
     * @return BrowserDeliveryAdmission Whether this socket took ownership and armed its next portion
     * @throws InvalidStateException When the socket handshake has not completed
     * @throws InvalidFormatException When the delivery window or merged envelope refuses admission
     */
    public function admitDeliveryFrame(DeliveryFrame $frame): BrowserDeliveryAdmission
    {
        // Check if handshake is completed
        if (!$this->handshakeCompleted) {
            throw new InvalidStateException("Cannot send frame: WebSocket handshake not completed");
        }
        if ($this->shouldClose || $this->terminalCloseFrame !== null) {
            return BrowserDeliveryAdmission::Ended;
        }
        $boundRecovery = $frame->nodeRecovery;
        $authority = $boundRecovery === null ? ($frame->recovery ? $this->recoveryDeliveryId() : $this->pagePublicationScope())
            : $this->subscriptionDeliveryId;
        if ($frame->pageDeliveryId !== null && $frame->pageDeliveryId !== $authority) {
            return BrowserDeliveryAdmission::Ended;
        }
        $page = $frame->numberedPage();
        if ($page !== null) {
            if ($frame->pageDeliveryId === null || !$this->isCurrentPageSubscription($page, $frame->pageDeliveryId)) {
                return BrowserDeliveryAdmission::Ended;
            }
            $frame = $frame->withTranslationOpening($this->translationOpening);
        }
        $translation = $frame->translation;
        if ($translation !== null) {
            $permission = ($translation->check)(false);
            if ($permission === ConnectionOrderResult::Stale) {
                if ($page !== null && $frame->getType() === SignalTypeConstants::PAGE_RESPONSE) {
                    $this->deliveryQueue?->refuseOpeningPage($frame->pageDeliveryId);
                }
                return BrowserDeliveryAdmission::Ended;
            }
            if ($page !== null && $permission === ConnectionOrderResult::Applied) {
                if (!$this->hasCurrentPageDeliveryIdentity($translation->identity)) {
                    if ($frame->getType() === SignalTypeConstants::PAGE_RESPONSE) {
                        $this->deliveryQueue?->refuseOpeningPage($frame->pageDeliveryId);
                    }
                    $this->notePageDeliveryIdentityLost();
                    return BrowserDeliveryAdmission::Ended;
                }
                if ($translation->identity !== null) {
                    $this->bindPageDeliveryIdentity($frame->pageDeliveryId, $translation->identity);
                }
            }
        }

        $this->effectiveDeliveryQueue()->enqueue($frame, $this->deliveryNowMs(), Hilos::hasFeature(HilosFeature::I18N));
        if ($translation?->group !== null) {
            $translation->group->queuedRevision = $translation->revision;
            $this->wakeTranslationWriter();
        }
        $admission = $this->finishFrameAdmission();
        if ($admission !== BrowserDeliveryAdmission::Ended && $page !== null && $translation !== null
            && $permission === ConnectionOrderResult::Applied) {
            $translation->admitProfile();
        }
        if ($admission !== BrowserDeliveryAdmission::Ended && ($registration = $boundRecovery?->__invoke()) !== null) {
            if (!$frame->nodeUpdateRecovery) {
                $predecessor = $this->nodeRecoveryPredecessor($registration);
                $this->unstartedNodeRecovery = WeakReference::create($frame->nodeRecovery);
                $this->nodeRecoveryPredecessor = $predecessor === null ? null : WeakReference::create($predecessor);
            } else {
                $this->unstartedNodeUpdateRecovery = WeakReference::create($boundRecovery);
            }
        }
        return $admission;
    }

    /** @return BrowserDeliveryAdmission Socket ownership after the admitted frame is counted against the cap */
    private function finishFrameAdmission(): BrowserDeliveryAdmission
    {
        $this->enforceOutboundCap();
        return $this->shouldClose ? BrowserDeliveryAdmission::Ended : $this->wakeAcceptedSocketWork();
    }

    /** @return BrowserDeliveryAdmission Wake state of an operation already owned by this socket */
    private function wakeAcceptedSocketWork(): BrowserDeliveryAdmission
    {
        try {
            $this->rearmSocketWork();
            return BrowserDeliveryAdmission::Accepted;
        } catch (EventLoopException) {
            // The guarded client portion retries the deadline and owns failure if it still cannot arm.
            $this->markReady();
            return BrowserDeliveryAdmission::AcceptedNeedsWake;
        }
    }

    /**
     * Settle the matching page attempt before the next transport drain.
     *
     * @param string $page Page address from the internal completion
     * @param string $deliveryId Internal delivery token from the addressed completion
     * @throws InvalidFormatException When the effective delivery window is not positive
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function completeDelivery(string $page, string $deliveryId): void
    {
        if (!$this->isDeliveryPending($page, $deliveryId)) {
            return;
        }
        if ($this->isPageHandoffDue($deliveryId)) {
            $this->expireDuePageHandoff();
            return;
        }
        $this->finishDelivery($page, $deliveryId);
    }

    /**
     * @param string $page Page holding the matching request
     * @param string $deliveryId Token whose terminal outcome was already decided
     * @throws InvalidFormatException When the effective delivery window is not positive
     */
    private function finishDelivery(string $page, string $deliveryId): void
    {
        $queue = $this->effectiveDeliveryQueue();
        $request = $this->deliveryRequests[$deliveryId] ?? null;
        if ($request !== null) {
            ($this->actionPageDeliveries[$request] ?? null)?->markCompleted();
        }
        $this->forgetDeliveryRequest($page, $deliveryId);
        $queue->completeDelivery($deliveryId, $this->deliveryNowMs());
        $this->wakeAcceptedSocketWork();
    }

    /**
     * Makes a terminal refusal deliverable while retaining its exact request for recovery.
     *
     * @param string $page Page waiting for the terminal answer
     * @param string $deliveryId Original subscription token
     */
    public function releasePageDeliveryHold(string $page, string $deliveryId): void
    {
        if ($this->isDeliveryPending($page, $deliveryId)) {
            if ($this->subscriptionDeliveryId === $deliveryId) {
                $this->remotePageHandoffAt = null;
                $this->remotePageHandoffExpiry = null;
            }
            $this->deliveryQueue?->completeDelivery($deliveryId, $this->deliveryNowMs());
            $this->wakeAcceptedSocketWork();
        }
    }

    /**
     * @param string $page Page named by the request
     * @param string $deliveryId Master-minted token
     * @return bool Whether this exact attempt still awaits completion
     */
    public function isDeliveryPending(string $page, string $deliveryId): bool
    {
        $lifetime = $this->deliveryRequestLifetimes[$deliveryId] ?? null;
        return $lifetime !== null && $lifetime->active && $lifetime->generation === $this->deliveryGeneration
            && ($this->deliveryRequests[$deliveryId] ?? null)?->page === $page;
    }

    /**
     * @param string $page Page named by the request
     * @param string $deliveryId Master-minted token
     * @return WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO|null Live request admitted on this socket
     */
    public function pendingPageDeliveryRequest(
        string $page, string $deliveryId,
    ): WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO|null {
        return $this->isDeliveryPending($page, $deliveryId) ? $this->deliveryRequests[$deliveryId] : null;
    }

    /**
     * @param string $deliveryId Original server-minted token
     * @return bool Whether the socket parsed this page token last
     */
    public function isLatestPageDelivery(string $deliveryId): bool
    {
        return $this->latestPageDeliveryId === $deliveryId;
    }

    /**
     * @param string $deliveryId Token of the returned page request
     * @return bool Whether this token still represents the locally accepted request of this opening
     */
    public function isAcceptedPageDelivery(string $deliveryId): bool
    {
        return $this->acceptedPageDeliveryId === $deliveryId;
    }

    /** @return ?string Latest parsed page token, including after its completion */
    public function latestPageDeliveryId(): ?string
    {
        return $this->latestPageDeliveryId;
    }

    /**
     * @internal Save the ordinary remote address for actions parsed before the browser changes the opening.
     * @param PageReturnAdmission $admission Exact attempt admitted by its original peer
     */
    public function markActionPageSent(PageReturnAdmission $admission): void
    {
        if ($admission->deliveryId !== null) {
            $this->actionPageDelivery($admission->page, $admission->deliveryId)?->markSent($admission->peer->session, $admission->agentId);
        }
    }

    /**
     * @internal Keep an exact FIFO return eligible after POLICY cancels its UPDATE.
     * @param PageReturnAdmission $admission Page return admitted on the original peer
     * @param int $sourceId Original address for the writer's freeze check
     * @param Closure(): ?array<string, mixed> $currentParams Full accepted params while the opening belongs to this socket
     */
    public function retainPolicyPageReturn(PageReturnAdmission $admission, int $sourceId, Closure $currentParams): void
    {
        $action = $this->actionPageDelivery($admission->page, $admission->deliveryId);
        $session = $admission->peer->session;
        if ($action?->wasSentTo($session, $admission->agentId)) {
            $admission->policySettlement = new PageOpeningRecoveryBasis(
                $action->deliveryId, $session->nodeId, $session, $sourceId, $currentParams, $action,
            );
        }
    }

    /**
     * @internal Retain the exact decision for parsed commands.
     * @param string $page Owner page of the returned request
     * @param string $deliveryId Exact socket attempt still pending
     * @param string $agentId Address that the attempt was sent to
     * @param ?ActionPageDelivery $retained Action decision retained when POLICY ended the request
     * @return ?ActionPageDelivery Exact decision shared with commands already bound to this token
     */
    public function markActionPageReturned(
        string $page, string $deliveryId, string $agentId, ?ActionPageDelivery $retained = null,
    ): ?ActionPageDelivery {
        $delivery = $retained ?? $this->actionPageDelivery($page, $deliveryId);
        $delivery?->markReturned($agentId);

        return $delivery;
    }

    /**
     * @param string $page Page of the locally admitted relay
     * @param string $deliveryId Exact request returned by the relay
     * @param string $nodeId Node of the original selected address
     * @param ?int $sourceId Original address retained across the completion wait
     * @param Closure(): ?array<string, mixed> $currentParams Same opening, registration and identity
     * @param ?ActionPageDelivery $action Exact decision made by this relay, when it proves a return
     * @param bool $ready Whether the returned attempt was eligible for a browser control
     * @return ?PageOpeningRecovery Shared obligation while the opening belongs to this socket
     */
    public function rememberRelayedPageRecovery(
        string $page, string $deliveryId, string $nodeId, ?int $sourceId, Closure $currentParams, ?ActionPageDelivery $action,
        bool $ready,
    ): ?PageOpeningRecovery {
        $openingId = $this->pageOpeningId($page);
        $recovery = $this->pageOpeningRecovery($page);
        if ($openingId === null && (!$ready || $recovery?->publicationRetired !== true || $recovery->started)) {
            return null;
        }
        $recovery ??= $this->openingRecovery = new PageOpeningRecovery($page, $openingId);
        $recovery->rememberRelay($this, new RelayedPageRecovery($deliveryId, $nodeId, $sourceId, $currentParams, $action), $ready);
        $this->markReady();

        return $recovery;
    }

    /**
     * @internal Retain the browser's exact return under the lifetime of its opening.
     * @param string $page Page being recovered
     * @param PageOpeningRecoveryBasis $basis Authority of the returned request
     * @param bool $ready Whether the return passed placement and freeze
     * @return ?PageOpeningRecovery Shared obligation while the opening belongs to this socket
     */
    public function rememberPageOpeningRecovery(string $page, PageOpeningRecoveryBasis $basis, bool $ready): ?PageOpeningRecovery
    {
        $recovery = $this->pageOpeningRecovery($page);
        if ($recovery === null) {
            $openingId = $this->pageOpeningId($page);
            if ($openingId === null) {
                return null;
            }
            $recovery = $this->openingRecovery = new PageOpeningRecovery($page, $openingId);
        }
        $recovery->remember($this, $basis, $ready);
        if ($ready) {
            $this->forgetPageReturnAdmission($basis->deliveryId);
        }
        $this->markReady();

        return $recovery;
    }

    /**
     * @param string $page Page of the current registration
     * @param string $openingId Token of the original FULL
     * @param PolicyPageRecoverySource $source Published replacement still owed a full mirror
     */
    public function rememberPolicyPageRecovery(string $page, string $openingId, PolicyPageRecoverySource $source): void
    {
        if (!$this->ownsPolicyPageOpening($page, $openingId)) {
            return;
        }
        $recovery = $this->pageOpeningRecovery($page) ?? ($this->openingRecovery = new PageOpeningRecovery($page, $openingId));
        if (!$recovery->started) {
            $recovery->policy = $source;
            if ($recovery->enqueued) {
                $this->markReady();
            }
        }
    }

    /**
     * @param string $page Page of the returning request
     * @return ?PageOpeningRecovery Existing recovery obligation for this opening
     */
    public function pageOpeningRecovery(string $page): ?PageOpeningRecovery
    {
        return $this->openingRecovery?->page === $page ? $this->openingRecovery : null;
    }

    /** @param PageOpeningRecovery $recovery Packed control whose original address boundary was released */
    public function wakePageRecoveryWriter(PageOpeningRecovery $recovery): void
    {
        if ($this->openingRecovery === $recovery && $recovery->enqueued) {
            $this->markReady();
        }
    }

    /** @return bool Whether a live return has ended the original subscribe */
    public function hasReturnedPageOpening(): bool
    {
        $recovery = $this->openingRecovery;
        $relayAction = $recovery?->currentRelayAction();

        return ($recovery?->openingReturned && $recovery->hasLiveBasis())
            || ($relayAction !== null && $relayAction->deliveryId === $this->subscriptionDeliveryId);
    }

    /**
     * @param string $page Owner page of an action
     * @param ?string $deliveryId Exact original request token, when one was selected
     * @param bool $newAction Whether this capture is for a newly parsed action
     * @return ?ActionPageDelivery Compact local decision with the same lifetime as the request and its actions
     */
    private function actionPageDelivery(string $page, ?string $deliveryId, bool $newAction = false): ?ActionPageDelivery
    {
        $request = $deliveryId === null ? null : $this->pendingPageDeliveryRequest($page, $deliveryId);
        if ($request === null) {
            return null;
        }
        $this->actionPageDeliveries ??= new WeakMap();
        $delivery = $this->actionPageDeliveries[$request] ?? null;
        if ($delivery !== null && (!$newAction || $delivery->returningAgent() === null)) {
            return $delivery;
        }
        $openingId = $this->pageOpeningId($page);
        $opening = $openingId === null || $openingId === $deliveryId ? null : $this->actionPageDelivery($page, $openingId, $newAction);

        return $this->actionPageDeliveries[$request] = $delivery?->forNewAction($opening) ?? new ActionPageDelivery($page, $deliveryId, $opening);
    }

    /**
     * @param string $page Page named by an addressed frame
     * @param string $deliveryId Authority of the exact subscription or owner handoff
     * @return bool Whether the socket still admits frames for that subscription
     */
    public function isCurrentPageSubscription(string $page, string $deliveryId): bool
    {
        return $this->subscribedPage === $page && $this->subscriptionDeliveryId === $deliveryId;
    }

    /**
     * @param string $page Addressed page
     * @return ?string Exact live opening, including after the first request completed
     */
    public function pageOpeningId(string $page): ?string
    {
        return $this->subscribedPage === $page ? $this->subscriptionDeliveryId : null;
    }

    /**
     * @param string $page Page of the original request
     * @param string $openingId Token of the original FULL
     * @return bool Whether the original opening still belongs to the identity that opened it
     */
    public function ownsPolicyPageOpening(string $page, string $openingId): bool
    {
        return $this->ownsPageRecoveryOpening($page, $openingId)
            && $this->pageOpeningSessionHash === $this->sessionTokenHash
            && $this->hasCurrentPageDeliveryIdentity()
            && $this->pageOpeningIdentity == $this->pageConnectionIdentity();
    }

    /**
     * @param string $page Page of the original request
     * @param string $openingId Subscribe token shared by the exact returns
     * @return bool Whether this opening still owns its recovery and its action decisions
     */
    public function ownsPageRecoveryOpening(string $page, string $openingId): bool
    {
        $recovery = $this->pageOpeningRecovery($page);

        return $this->isCurrentPageSubscription($page, $openingId)
            || ($recovery?->openingId === $openingId && ($recovery->started || $recovery->publicationRetired));
    }

    /**
     * @param PageReturnAdmission $admission Return authority of the selected remote dispatch
     */
    public function rememberPageReturnAdmission(PageReturnAdmission $admission): void
    {
        $this->notePageReturnIdentityChanged();
        if ($admission->deliveryId !== null && $admission->deliveryId === $this->subscriptionDeliveryId
            && $this->pageOpeningIdentity?->browser?->pending === true
            && $this->pageOpeningSessionHash === $this->sessionTokenHash && $admission->matchesIdentity($this->acceptKey)) {
            // The first settled verdict can follow parsing on the same socket session.
            $this->pageOpeningIdentity = $this->pageConnectionIdentity();
        }
        if ($admission->deliveryId === null) {
            $this->syntheticPageReturnAdmission = $admission;
        } else {
            $this->forgetPageReturnAdmission($admission->deliveryId);
            $this->pageReturnIds[$admission->deliveryId] = $admission->peer->id;
            $this->pageReturnAdmissions[$admission->peer->id] = $admission;
        }
    }

    /** @param PageReturnAdmission $admission Return address of the exact first Maintenance subscribe */
    public function watchWindowSubscribe(PageReturnAdmission $admission): void
    {
        if ($this->windowSubscribeReturn !== $admission) {
            $this->windowSubscribeReturn?->withdrawWindowSubscribe();
            $this->windowSubscribeReturn = $admission;
        }
    }

    /**
     * @param ?string $deliveryId Exact pending request, or null for a return beyond the token boundary
     * @param ?string $admissionId Optional specified admission identifying a synthetic return
     * @return ?PageReturnAdmission Original admission retained on this opening
     */
    public function pageReturnAdmission(?string $deliveryId, ?string $admissionId = null): ?PageReturnAdmission
    {
        $this->notePageReturnIdentityChanged();
        if ($deliveryId === null && $admissionId !== null) {
            $admission = $this->syntheticPageReturnAdmission?->peer->id === $admissionId
                ? $this->syntheticPageReturnAdmission : ($this->pageReturnAdmissions[$admissionId] ?? null);
        } else {
            $deliveryId ??= $this->latestPageDeliveryId;
            $id = $deliveryId === null ? null : ($this->pageReturnIds[$deliveryId] ?? null);
            $admission = $id === null ? null : $this->pageReturnAdmissions[$id];
        }
        return $admission?->matchesIdentity($this->acceptKey) === true ? $admission : null;
    }

    /**
     * @return PageConnectionIdentity Stable evidence for as long as both identity sources stay the same
     */
    public function pageConnectionIdentity(): PageConnectionIdentity
    {
        $handoff = PageHandoffIdentity::current($this->acceptKey);
        $browser = Hilos::$browser?->connectionIdentity($this->acceptKey);
        $current = $this->pageConnectionIdentity;
        if ($current === null || $current->handoff != $handoff || $current->browser != $browser) {
            $this->pageConnectionIdentity = new PageConnectionIdentity($handoff, $browser);
        }
        return $this->pageConnectionIdentity;
    }

    /** @return PageConnectionIdentity Identity accepted with the opening without starting return tracking */
    private function readPageOpeningIdentity(): PageConnectionIdentity
    {
        return new PageConnectionIdentity(PageHandoffIdentity::current($this->acceptKey), Hilos::$browser?->connectionIdentity($this->acceptKey));
    }

    /** @return ?AnalyticsActionContext Identity confirmed from the master's in-memory connection registry */
    private function readActionAnalyticsContext(): ?AnalyticsActionContext
    {
        $identity = Hilos::$browser?->connectionIdentity($this->acceptKey);
        if ($identity === null || $identity->pending || ($identity->userId !== null && $identity->userId <= 0)) {
            return null;
        }

        $sessionId = null;
        $source = Hilos::$rt?->connectionsSource();
        if ($source === null) {
            if ($identity->userId !== null) {
                return null;
            }
        } else {
            $row = $source->get($this->acceptKey);
            $collectionKey = Hilos::$rt?->connectionsRegistry()?->getCollectionName();
            if ($collectionKey === null || $row === null || RtStaleness::staleSince($collectionKey, $this->acceptKey) !== null) {
                return null;
            }
            if ($row instanceof HilosSessionConnection) {
                $sessionId = $row->sessionId;
                if ($sessionId === null || $sessionId <= 0) {
                    return null;
                }
            }
        }

        return new AnalyticsActionContext($identity->userId, $sessionId, (int)floor(microtime(true) * TimeConstants::MS_PER_SECOND));
    }

    /** Retire the opening's admissions when its connection source ceases to confirm the same identity. */
    public function notePageReturnIdentityChanged(): void
    {
        if ($this->pageConnectionIdentity !== null) {
            $this->pageConnectionIdentity();
        }
        $lastId = array_key_last($this->pageReturnAdmissions);
        $admission = $this->syntheticPageReturnAdmission ?? ($lastId === null ? null : $this->pageReturnAdmissions[$lastId]);
        if ($admission !== null && !$admission->matchesIdentity($this->acceptKey)) {
            $this->clearPageReturnAdmissions();
        }
    }

    /**
     * The queued NODE control keeps its original position and reads the accepted update at the first write.
     *
     * @param string $page Page of the canceled request
     * @param string $deliveryId Token of that request, distinct from the opening for an update
     * @return bool Whether a live NODE control for this opening can still carry the update
     */
    public function hasUnstartedNodeRecoveryForUpdate(string $page, string $deliveryId): bool
    {
        $registration = $this->unstartedNodeRecoveryRegistration();
        return $registration?->page === $page && $registration->socketDeliveryId === $this->pageOpeningId($page)
            && $this->isAcceptedNodePageUpdate($page, $deliveryId);
    }

    /**
     * @param string $page Page of the update
     * @param string $deliveryId Socket token of the request
     * @return bool Whether the registry accepted this request as the current refinement of a NODE opening
     */
    public function isAcceptedNodePageUpdate(string $page, string $deliveryId): bool
    {
        $opening = $this->pageOpeningId($page);
        return $opening !== null && $opening !== $deliveryId && $this->isAcceptedPageDelivery($deliveryId)
            && Hilos::$sr?->pageAgentIndexRoute($page)?->source === PageAgentIndexSource::NODE_PARAM;
    }

    /**
     * @param PageOpeningRecovery $recovery Opening of the candidate return
     * @param PageOpeningRecoveryBasis|RelayedPageRecovery $source Return whose opening and binding are also checked by currentParams
     * @return bool Whether the candidate still has browser authority before considering its freeze
     */
    public function admitsOpeningRecoveryBasis(PageOpeningRecovery $recovery, PageOpeningRecoveryBasis|RelayedPageRecovery $source): bool
    {
        return $source->deliveryId === $recovery->openingId
            || Hilos::$sr?->pageAgentIndexRoute($recovery->page)?->source !== PageAgentIndexSource::NODE_PARAM
            || ($source->deliveryId !== $this->writtenNodeUpdateDeliveryId
                && $this->getSocket() !== null && !$this->shouldClose && $this->terminalCloseFrame === null
                && $this->isCurrentPageSubscription($recovery->page, $recovery->openingId)
                && $this->pageOpeningSessionHash === $this->sessionTokenHash && $this->isAcceptedPageDelivery($source->deliveryId));
    }

    /**
     * @param ?PageSubscription $registration Guarded binding, or null to check the current registration
     * @return bool Whether a started exact UPDATE already carried this bound address
     */
    public function coversWrittenNodeUpdate(?PageSubscription $registration = null): bool
    {
        if ($this->acceptedPageDeliveryId === null || $this->writtenNodeUpdateDeliveryId !== $this->acceptedPageDeliveryId) {
            return false;
        }
        $registration ??= Hilos::$sr?->pageSubscription($this->acceptKey);
        return $registration !== null && $registration->socketDeliveryId === $this->subscriptionDeliveryId
            && $this->writtenNodeUpdateRegistration?->isSamePageReturnRegistration($registration) === true
            && $this->writtenNodeUpdateRegistration->params === $registration->params;
    }

    /**
     * @param PageOpeningRecovery $recovery Opening arbitrating the shared browser control
     * @param ?string $nodeUpdateDeliveryId Exact UPDATE selected for this offer, if any
     * @param array<string, mixed> $params Full address of the selected basis
     * @return bool Whether the live NODE control covers this selected update
     */
    public function nodeRecoveryMatchesOpeningSource(
        PageOpeningRecovery $recovery, ?string $nodeUpdateDeliveryId, array $params,
    ): bool {
        if ($nodeUpdateDeliveryId === null || !$this->isAcceptedPageDelivery($nodeUpdateDeliveryId)) {
            return false;
        }
        $registration = $this->unstartedNodeRecoveryRegistration();
        return $registration?->page === $recovery->page && $registration->socketDeliveryId === $recovery->openingId
            && $registration->params === $params;
    }

    /** @return ?PageSubscription Exact NODE binding still waiting for its own first byte */
    private function unstartedNodeRecoveryRegistration(): ?PageSubscription
    {
        $registration = $this->shouldClose || $this->terminalCloseFrame !== null ? null : $this->unstartedNodeRecovery?->get()?->__invoke();
        return $registration !== null && !$this->coversWrittenNodeUpdate($registration) ? $registration : null;
    }

    /**
     * A selected FULL or POLICY mirror recovers the whole opening.
     *
     * @param PageOpeningRecovery $recovery Opening of the selected source
     * @param PageOpeningRecoveryBasis|RelayedPageRecovery|PolicyPageRecoverySource|null $source Selected source
     * @return ?string Exact accepted NODE update when this control pays a single browser obligation
     */
    public function openingRecoveryNodeUpdateId(
        PageOpeningRecovery $recovery, PageOpeningRecoveryBasis|RelayedPageRecovery|PolicyPageRecoverySource|null $source,
    ): ?string {
        return ($source instanceof PageOpeningRecoveryBasis || $source instanceof RelayedPageRecovery)
            && $this->isAcceptedNodePageUpdate($recovery->page, $source->deliveryId) ? $source->deliveryId : null;
    }

    /**
     * @param PageSubscription $registration Binding a newly admitted NODE control would cover
     * @return Closure|PageOpeningRecovery|null Earlier control that can pay this duty if it starts first
     */
    private function nodeRecoveryPredecessor(PageSubscription $registration): Closure|PageOpeningRecovery|null
    {
        $guard = $this->unstartedNodeUpdateRecovery?->get();
        if ($guard?->__invoke() === $registration) {
            return $guard;
        }
        $recovery = $this->pageOpeningRecovery($registration->page);
        // The queued position survives a source freeze. The writer confirms the selected basis before covering the later control.
        return $recovery?->enqueued && $recovery->openingId === $registration->socketDeliveryId
            && $recovery->queuedNodeUpdateDeliveryId !== null
            && $this->isAcceptedNodePageUpdate($registration->page, $recovery->queuedNodeUpdateDeliveryId) ? $recovery : null;
    }

    /**
     * @param string $page Page of the canceled update
     * @param string $deliveryId Accepted update token even if a later request was vetoed
     * @param DeliveryFrame $frame Prepared browser recovery for the current address
     * @throws InvalidStateException When the socket handshake is incomplete
     * @throws InvalidFormatException When the effective window or a merged envelope refuses admission
     */
    public function sendNodePageUpdateRecovery(string $page, string $deliveryId, DeliveryFrame $frame): void
    {
        if (!$this->isAcceptedNodePageUpdate($page, $deliveryId) || $this->hasUnstartedNodeRecoveryForUpdate($page, $deliveryId)) {
            return;
        }
        $router = Hilos::$sr;
        $registration = $router->pageSubscription($this->acceptKey);
        $opening = $this->pageOpeningId($page);
        if ($registration?->page !== $page || $registration->socketDeliveryId !== $opening
            || $this->unstartedNodeUpdateRecovery?->get()?->__invoke() === $registration) {
            return;
        }
        $target = new PageSubscriptionContext($router, $this->acceptKey, $registration);
        $socket = WeakReference::create($this);
        $identity = $this->pageConnectionIdentity();
        $session = $this->sessionTokenHash;
        $guard = static function () use ($socket, $identity, $session, $target, $page, $opening, $deliveryId): ?PageSubscription {
            $client = $socket->get();
            return $client?->getSocket() !== null && !$client->shouldClose() && $client->sessionTokenHash === $session
                && $client->isCurrentPageSubscription($page, $opening) && $client->isAcceptedPageDelivery($deliveryId)
                && $client->pageConnectionIdentity() === $identity ? $target->currentRecoveryRegistration() : null;
        };
        if ($this->admitDeliveryFrame($frame->withRecoveryScope($opening, $guard, nodeUpdateRecovery: true)) !== BrowserDeliveryAdmission::Ended) {
            $this->forgetPageReturnAdmission($deliveryId);
        }
    }

    /**
     * Retire the page authority while admitting the one recovery control that replaces it.
     *
     * @param string $page Page leaving its current authority
     * @param string $deliveryId Latest request token scoping the browser control
     * @param DeliveryFrame $frame Prepared page_resubscribe control with the ordinary browser payload
     * @param ?PageOpeningRecovery $recovery Exact opening when it owns the control
     * @param ?RelayedPageRecovery $relay Local relay selected to admit the control
     * @throws InvalidStateException When the socket handshake is incomplete
     * @throws InvalidFormatException When the effective window or a merged envelope is invalid
     */
    public function sendPageRecovery(
        string $page, string $deliveryId, DeliveryFrame $frame, ?PageOpeningRecovery $recovery = null, ?RelayedPageRecovery $relay = null,
    ): void {
        if (!$this->isLatestPageDelivery($deliveryId) || $this->shouldClose || $this->terminalCloseFrame !== null
            || ($relay !== null && $relay !== $recovery?->currentRelay())
            || ($recovery === null ? $this->recoveryPage !== null
                : ($this->openingRecovery !== $recovery || $recovery->enqueued || $recovery->started))) {
            return;
        }
        if (!$this->handshakeCompleted) {
            throw new InvalidStateException("Cannot send frame: WebSocket handshake not completed");
        }
        $this->effectiveDeliveryQueue()->enqueue($frame->withRecoveryScope($recovery?->openingId ?? $deliveryId), $this->deliveryNowMs());
        if ($recovery !== null) {
            $recovery->enqueued = true;
        }
        if ($recovery === null || $relay !== null) {
            $returnedId = $relay?->deliveryId ?? $deliveryId;
            $this->forgetPageReturnAdmission($returnedId);
            if ($this->isCurrentPageSubscription($page, $returnedId)) {
                $this->retirePagePublication();
                if ($recovery !== null) {
                    $recovery->publicationRetired = true;
                }
            }
        }
        $this->recoveryPage = $page;
        $this->finishFrameAdmission();
    }

    /** Release publication for the superseded opening. */
    private function retirePagePublication(): void
    {
        $this->wakeTranslationWriter();
        $this->subscribedPage = null;
        $this->subscriptionDeliveryId = null;
        $this->acceptedPageDeliveryId = null;
        $this->writtenNodeUpdateRegistration = null;
        $this->pageDeliveryIdentity = null;
        $this->pageDeliveryIdentityLost = false;
        $this->expiredPageDeliveryScope = null;
    }

    /** @return ?string Token scoping the browser control until its first accepted byte */
    private function recoveryDeliveryId(): ?string
    {
        return $this->openingRecovery === null ? ($this->recoveryPage === null ? null : $this->latestPageDeliveryId)
            : ($this->openingRecovery->enqueued ? $this->openingRecovery->openingId : null);
    }

    /**
     * @param string $page Page retained on this socket
     * @param array<string, string> $params Current page route params
     * @param string $previousId Authority of the subscription changing owners
     * @return ?WebSocketPageSubscribeSignalDTO New tracked request, absent if the socket has already left
     * @throws EventLoopException When its predecessor's protocol deadline cannot be rearmed
     * @throws InvalidFormatException When the delivery window cannot be read
     */
    public function beginPageHandoff(string $page, array $params, string $previousId): ?WebSocketPageSubscribeSignalDTO
    {
        if (!$this->isCurrentPageSubscription($page, $previousId)) {
            return null;
        }

        if ($this->isDeliveryPending($page, $previousId)) {
            $this->forgetDeliveryRequest($page, $previousId);
        }
        $deliveryId = $this->acceptKey . ':' . ++$this->deliverySequence;
        $request = new WebSocketPageSubscribeSignalDTO($this->acceptKey, $page, $params, deliveryId: $deliveryId);
        $this->effectiveDeliveryQueue()->holdPageHandoff($deliveryId, $this->deliveryNowMs());
        $this->wakeTranslationWriter();
        $this->openingRecovery = null;
        $this->recoveryPage = null;
        $this->writtenNodeUpdateRegistration = null;
        $this->unpreparedPageUpdates = [];
        $this->clearPageReturnAdmissions();
        $this->rememberDeliveryRequest($page, $deliveryId, $request);
        $this->pendingSubscribe = $request;
        $this->subscriptionDeliveryId = $deliveryId;
        $this->acceptedPageDeliveryId = $deliveryId;
        $this->pageOpeningIdentity = $this->readPageOpeningIdentity();
        $this->pageOpeningSessionHash = $this->sessionTokenHash;
        $this->pageDeliveryIdentity = null;
        $this->pageDeliveryIdentityLost = false;
        $this->expiredPageDeliveryScope = null;
        $this->rearmSocketWork();

        return $request;
    }

    /**
     * @param string $page Page named by the requests
     * @return bool Whether the socket still awaits a delivery on this page
     */
    public function hasPendingDeliveries(string $page): bool
    {
        return isset($this->deliveryRequestPages[$page]);
    }

    /**
     * @param string $deliveryId Exact update whose local registration verdict is now known
     * @param bool $accepted Whether the registry merged the update into the current opening
     */
    public function finishPageUpdatePreparation(string $deliveryId, bool $accepted = false): void
    {
        if (!isset($this->unpreparedPageUpdates[$deliveryId])) {
            return;
        }
        unset($this->unpreparedPageUpdates[$deliveryId]);
        if ($accepted) {
            $previous = $this->acceptedPageDeliveryId;
            $this->acceptedPageDeliveryId = $deliveryId;
            if ($previous !== null && !isset($this->deliveryRequests[$previous])
                && $this->pageReturnAdmission($previous)?->policySettlement === null) {
                $this->forgetPageReturnAdmission($previous);
            }
            if ($previous !== null && $previous === $this->writtenNodeUpdateDeliveryId) {
                $this->writtenNodeUpdateRegistration = null;
                // The earlier control carried the old params. The mirror can now recover the refined opening.
                $this->openingRecovery?->policy?->wake->__invoke();
            }
        }
        if ($this->unpreparedPageUpdates === [] && ($this->openingRecovery?->enqueued || $this->scopedWrites?->bottom()->nodeRecovery !== null)) {
            $this->markReady();
        }
    }

    /**
     * Abandons one delivery while leaving sibling updates and their transport state intact.
     *
     * @param string $page Page named by the request
     * @param string $deliveryId Exact socket-minted request token
     */
    public function cancelDelivery(string $page, string $deliveryId): void
    {
        if (!$this->isDeliveryPending($page, $deliveryId)) {
            return;
        }
        if ($this->pendingSubscribe?->deliveryId === $deliveryId) {
            $this->unstartedNodeRecovery = null;
        }
        $this->forgetDeliveryRequest($page, $deliveryId);
        $this->deliveryQueue?->cancelDelivery($deliveryId);
        $this->wakeAcceptedSocketWork();
    }

    /**
     * The accepted subscribe can precede its dispatch and the router's subscription record.
     * It cancels earlier requests on admission, so a still-pending subscribe is always first.
     *
     * @return ?WebSocketPageSubscribeSignalDTO Request holding this connection, absent after completion or cancellation
     */
    public function pendingPageSubscribe(): ?WebSocketPageSubscribeSignalDTO
    {
        return $this->pendingSubscribe;
    }

    /** @return ?string Subscription authority the socket can attest for a proof-bearing action */
    public function actionPageSubscriptionDeliveryId(): ?string
    {
        if ($this->pendingSubscribe !== null || $this->expiredPageDeliveryScope !== null
            || $this->pageDeliveryIdentity === null || !$this->hasCurrentPageDeliveryIdentity()) {
            return null;
        }

        return $this->subscriptionDeliveryId;
    }

    /**
     * Abandon incomplete work before an unsubscribe or recovery control frame is queued.
     *
     * @param ?string $page Page being left, or null when the connection navigates away
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function cancelDeliveries(?string $page = null): void
    {
        $this->deliveryCleanup ??= new DeliveryCleanup();
        if ($page === null || $page === $this->recoveryPage) {
            $this->recoveryPage = null;
        }
        if ($page === null || $page === $this->subscribedPage || $page === $this->openingRecovery?->page) {
            $this->acceptedPageDeliveryId = null;
            $this->writtenNodeUpdateRegistration = null;
            $this->unpreparedPageUpdates = [];
        }
        if ($page === null || $page === $this->openingRecovery?->page) {
            $this->openingRecovery = null;
        }
        $latest = $this->pageReturnAdmission(null);
        if ($page === null || $page === $latest?->page || $page === $this->syntheticPageReturnAdmission?->page
            || $page === $this->subscribedPage) {
            $this->clearPageReturnAdmissions();
        }
        if ($page === null || $this->subscribedPage === $page || $this->subscriptionDeliveryId === null) {
            $this->remotePageHandoffAt = null;
            $this->remotePageHandoffExpiry = null;
        }
        if ($page === null) {
            $this->deliveryGeneration++;
            $this->pendingSubscribe = null;
            $this->unstartedNodeRecovery = null;
            $this->deliveryQueue?->cancelPending();
            $this->deliveryCleanup->retire($this->deliveryRequests);
            $this->deliveryCleanup->retire($this->deliveryRequestPages);
            $this->deliveryCleanup->retire($this->deliveryRequestLifetimes);
            $this->deliveryCleanup->retire($this->deliveryPageLifetimes);
            $this->rearmSocketWork();
            return;
        }
        $lifetime = $this->deliveryPageLifetimes[$page] ?? null;
        if ($lifetime === null) {
            return;
        }
        $lifetime->active = false;
        unset($this->deliveryPageLifetimes[$page]);
        if ($this->pendingSubscribe?->page === $page) {
            $this->unstartedNodeRecovery = null;
            $this->deliveryQueue?->cancelDelivery($this->pendingSubscribe->deliveryId);
            $this->pendingSubscribe = null;
        }
        $tokens = $this->deliveryRequestPages[$page];
        unset($this->deliveryRequestPages[$page]);
        $this->deliveryCleanup->schedule($this->cancelPageDeliveryRequests($tokens, $lifetime));
        $this->rearmSocketWork();
    }

    /**
     * @param string $page Original request page
     * @param string $deliveryId Exact socket-minted request token
     */
    private function forgetDeliveryRequest(string $page, string $deliveryId): void
    {
        $this->finishPageUpdatePreparation($deliveryId);
        $this->openingRecovery?->forgetWaiting($deliveryId);
        unset($this->deliveryRequests[$deliveryId], $this->deliveryRequestLifetimes[$deliveryId], $this->deliveryRequestPages[$page][$deliveryId]);
        if ($this->deliveryRequestPages[$page] === []) {
            unset($this->deliveryRequestPages[$page], $this->deliveryPageLifetimes[$page]);
        }
        if ($this->pendingSubscribe?->deliveryId === $deliveryId) {
            $this->pendingSubscribe = null;
        }
        if (!$this->isAcceptedPageDelivery($deliveryId) && $this->pageReturnAdmission($deliveryId)?->policySettlement === null) {
            $this->forgetPageReturnAdmission($deliveryId);
        }
        if ($this->subscriptionDeliveryId === $deliveryId) {
            $this->remotePageHandoffAt = null;
            $this->remotePageHandoffExpiry = null;
        }
    }

    /**
     * @param string $page Requested page
     * @param string $deliveryId Token allocated by this socket
     * @param WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO $request Accepted request
     */
    private function rememberDeliveryRequest(
        string $page,
        string $deliveryId,
        WebSocketPageSubscribeSignalDTO|WebSocketPageUpdateSubscriptionSignalDTO $request,
    ): void {
        $this->deliveryRequests[$deliveryId] = $request;
        $this->deliveryRequestLifetimes[$deliveryId] = $this->deliveryPageLifetimes[$page]
            ??= new DeliveryRequestLifetime($this->deliveryGeneration);
        $this->deliveryRequestPages[$page][$deliveryId] = true;
        if ($request instanceof WebSocketPageUpdateSubscriptionSignalDTO
            && ($this->subscribedPage === $page || $this->pageOpeningRecovery($page)?->publicationRetired)) {
            $this->unpreparedPageUpdates[$deliveryId] = true;
        }
        $this->latestPageDeliveryId = $deliveryId;
        if ($this->openingRecovery === null) {
            $this->recoveryPage = null;
        }
    }

    /** @param string $deliveryId Original request that can no longer authorize a return */
    private function forgetPageReturnAdmission(string $deliveryId): void
    {
        $id = $this->pageReturnIds[$deliveryId] ?? null;
        if ($id !== null) {
            unset($this->pageReturnIds[$deliveryId], $this->pageReturnAdmissions[$id]);
            if ($this->windowSubscribeReturn?->peer->id === $id) {
                $this->windowSubscribeReturn->withdrawWindowSubscribe();
                $this->windowSubscribeReturn = null;
            }
        }
    }

    /** End every peer admission of the original socket opening. */
    private function clearPageReturnAdmissions(): void
    {
        $this->windowSubscribeReturn?->withdrawWindowSubscribe();
        $this->windowSubscribeReturn = null;
        $this->deliveryCleanup ??= new DeliveryCleanup();
        $this->deliveryCleanup->retire($this->pageReturnAdmissions);
        $this->deliveryCleanup->retire($this->pageReturnIds);
        $this->syntheticPageReturnAdmission = null;
    }

    /**
     * @param array<string, true> $tokens Detached original page index, excluding later requests
     * @param DeliveryRequestLifetime $lifetime Invalidated original page lifetime
     * @return Generator<int, void> One original request per step, without visiting other pages
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    private function cancelPageDeliveryRequests(array $tokens, DeliveryRequestLifetime $lifetime): Generator
    {
        yield;
        while (($deliveryId = array_key_last($tokens)) !== null) {
            if (($this->deliveryRequestLifetimes[$deliveryId] ?? null) === $lifetime) {
                $this->deliveryQueue?->cancelDelivery($deliveryId);
                unset($this->deliveryRequests[$deliveryId], $this->deliveryRequestLifetimes[$deliveryId]);
                $this->rearmSocketWork();
            }
            unset($tokens[$deliveryId]);
            yield;
        }
    }

    /**
     * Send WebSocket binary frame.
     *
     * @param string $data Binary data to send
     */
    public function sendFrameBinary(string $data): void
    {
        $this->writeTransportFrame(self::OPCODE_BINARY, $data);
    }

    /**
     * Send pong frame (response to ping).
     *
     * @param string $data Payload data
     */
    private function sendPong(string $data): void
    {
        $this->writeTransportFrame(self::OPCODE_PONG, $data);
    }

    /**
     * Send an RFC ping with an empty payload; the browser answers it with a pong on its own,
     * with no page code involved.
     */
    private function sendPing(): void
    {
        $this->writeTransportFrame(self::OPCODE_PING, '');
    }

    /**
     * Queue control output past the delivery queue. CLOSE takes the terminal position after the
     * graceful drain, and no further output is admitted once it has been requested.
     *
     * @param int $opcode Frame opcode
     * @param string $payload Payload data
     */
    private function writeTransportFrame(int $opcode, string $payload): void
    {
        if ($this->shouldClose || $this->terminalCloseFrame !== null) {
            return;
        }
        $frame = $this->buildFrameHeader(strlen($payload), $opcode) . $payload;
        if ($opcode === self::OPCODE_CLOSE) {
            $this->terminalCloseFrame = $frame;
            return;
        }
        if ($this->afterPacking !== null || (($this->closingDeliveryQueue ?? $this->deliveryQueue)?->hasPendingPacking() ?? false)) {
            $this->afterPacking ??= new SplQueue();
            $this->afterPacking->enqueue($frame);
            $this->afterPackingBytes += strlen($frame);
            $this->markReady();
        } else {
            $this->queueWrite($frame);
        }
        $this->enforceOutboundCap();
    }

    /**
     * Header bytes {@see buildFrameHeader()} puts before a payload of this length, so that what
     * waits to be framed can be counted before it is.
     *
     * @param int $length Payload length
     * @return int Header length in bytes
     */
    public static function frameHeaderBytes(int $length): int
    {
        if ($length < self::PAYLOAD_LEN_16BIT) {
            return self::HEADER_LEN_BASE;
        }
        if ($length <= self::PAYLOAD_LEN_16BIT_MAX) {
            return self::HEADER_LEN_16BIT;
        }

        return self::HEADER_LEN_64BIT;
    }

    /**
     * Build WebSocket frame header.
     *
     * @param int $length Payload length
     * @param int $opcode Frame opcode
     * @return string Frame header bytes
     */
    private function buildFrameHeader(int $length, int $opcode): string
    {
        $header = '';

        // FIN (bit 7) + opcode (bits 0-3)
        $header .= chr(self::FIN_MASK | $opcode);

        // Payload length encoding
        if ($length < self::PAYLOAD_LEN_16BIT) {
            // 7-bit length (0-125)
            $header .= chr($length);
        } elseif ($length <= self::PAYLOAD_LEN_16BIT_MAX) {
            // 16-bit length (126 + 2 bytes)
            $header .= chr(self::PAYLOAD_LEN_16BIT);
            $header .= pack(self::PACK_FORMAT_16BIT, $length);
        } else {
            // 64-bit length (127 + 8 bytes)
            $header .= chr(self::PAYLOAD_LEN_64BIT);
            $header .= pack(self::PACK_FORMAT_64BIT, $length);
        }

        return $header;
    }

    /**
     * Handle received WebSocket text frame.
     *
     * @param string $payload Frame payload (UTF-8 text)
     * @throws InvalidFrameException When JSON or signal fields are invalid
     * @throws LogicException When the upload owner refuses the real socket identity
     * @throws AgentUnknownActionException When action name is not allowed
     * @throws UnsupportedOperationException When an internal signal branch is unreachable
     * @throws InvalidArgumentException When the signal the frame turns into cannot be named
     * @throws InvalidFormatException When the effective delivery window is not positive
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    protected function onFrame(string $payload): void
    {
        $acceptKey = $this->acceptKey;
        // PHP's depth parameter is exclusive. The structural protocol limit is inclusive.
        $decoded = JsonHelper::tryDecode($payload, self::MAX_INBOUND_JSON_DEPTH + 1, $depthExceeded);
        if ($depthExceeded) {
            // The text byte limit already holds. Recover the action address and correlation for a refusal.
            $decoded = JsonHelper::tryDecode($payload);
        }
        if (!is_array($decoded)) {
            throw new InvalidFrameException('Invalid JSON payload');
        }

        $type = $decoded[SignalPayloadConstants::FIELD_TYPE] ?? null;
        if ($depthExceeded && $type !== SignalTypeConstants::ACTION) {
            throw new InvalidFrameException('Invalid JSON payload');
        }
        if (!is_string($type)) {
            throw new InvalidFrameException('Message type is required');
        }

        switch ($type) {
            case SignalTypeConstants::ANALYTICS_ENTRY: {
                if (strlen($payload) > static::MAX_INBOUND_MESSAGE_BYTES) {
                    $this->rejectInboundMessage();
                    break;
                }
                if (Hilos::$ac === null || $this->protectedModeLocksOut($acceptKey)) {
                    break;
                }
                $entry = AnalyticsBrowserEntry::fromBrowser(
                    $this->analyticsOriginHost,
                    $decoded[SignalPayloadConstants::FIELD_ENTRY_KEY] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_REFERRER_DOMAIN] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_UTM_SOURCE] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_UTM_MEDIUM] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_UTM_CAMPAIGN] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_UTM_TERM] ?? null,
                    $decoded[SignalPayloadConstants::FIELD_UTM_CONTENT] ?? null,
                );
                if ($entry !== null) {
                    Hilos::$ac->logBrowserEntry($acceptKey, $entry);
                }
                break;
            }

            case SignalTypeConstants::UPLOAD_CREDIT_REQUEST: {
                if ($this->uploadMemoryPoolSink === null) {
                    throw new InvalidFrameException('Upload credit is unavailable');
                }
                $this->uploadMemoryInput ??= $this->uploadMemoryPoolSink->getUploadInput($acceptKey);
                try {
                    $dto = UploadCreditRequestSignalData::fromArray([
                        ...$decoded,
                        'acceptKey' => $acceptKey,
                    ]);
                } catch (InvalidFormatException $failure) {
                    throw new InvalidFrameException($failure->getMessage());
                }
                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
                    new SignalName(SignalTypeConstants::UPLOAD_CREDIT_REQUEST),
                    $dto,
                );
                break;
            }

            case SignalTypeConstants::ACTION: {
                $actionName = isset($decoded[SignalPayloadConstants::FIELD_ACTION])
                    && is_string($decoded[SignalPayloadConstants::FIELD_ACTION])
                    ? $decoded[SignalPayloadConstants::FIELD_ACTION]
                    : throw new InvalidFrameException("Action name is required for {$type} signal");
                if ($actionName === '') {
                    throw new InvalidFrameException("Action name is empty for {$type} signal");
                }

                $this->onActionValidated($actionName);

                $requestId = isset($decoded[SignalPayloadConstants::FIELD_REQUEST_ID])
                    && is_string($decoded[SignalPayloadConstants::FIELD_REQUEST_ID])
                    && $decoded[SignalPayloadConstants::FIELD_REQUEST_ID] !== ''
                    ? $decoded[SignalPayloadConstants::FIELD_REQUEST_ID]
                    : null;

                if ($depthExceeded) {
                    $this->queueInboundActionError($acceptKey, new PageActionErrorSignalData(
                        $actionName,
                        SignalConstants::ACTION_DATA_TOO_DEEP_REASON,
                        $requestId,
                        SignalConstants::ACTION_DATA_TOO_DEEP_CODE,
                    ));
                    break;
                }

                if (strlen($payload) > (static::INBOUND_ACTION_MESSAGE_BYTES[$actionName] ?? static::MAX_INBOUND_MESSAGE_BYTES)) {
                    $this->queueInboundActionError($acceptKey, new PageActionErrorSignalData(
                        $actionName,
                        SignalConstants::ACTION_MESSAGE_TOO_LARGE_REASON,
                        $requestId,
                        SignalConstants::ACTION_MESSAGE_TOO_LARGE_CODE,
                    ));
                    break;
                }

                if ($actionName === HilosSignalConstants::HILOS_UPLOAD_INIT && $requestId === null) {
                    $this->queueInboundActionError($acceptKey, new PageActionErrorSignalData(
                        $actionName,
                        'Upload init requires a non-empty string requestId.',
                    ));
                    break;
                }

                $actionData = $decoded[SignalPayloadConstants::FIELD_DATA] ?? null;
                try {
                    $this->validateInboundActionData($actionName, $actionData);
                } catch (InvalidFormatException) {
                    $this->queueInboundActionError($acceptKey, new PageActionErrorSignalData(
                        $actionName,
                        SignalConstants::ACTION_FAILED_REASON,
                        $requestId,
                    ));
                    break;
                }

                // Who is asking rides with the action itself. There is no accept-key→IP map
                // anywhere to consult instead: the handshake is routed to the WebSocket
                // lifecycle agent and the action to the page agent, so nothing the worker can
                // reach knows both (HIL-420).
                $pageSubscriptionProof = PageSubscriptionProof::read($decoded[PageSubscriptionProof::pageSubscriptionProof] ?? null);
                $dto = new WebSocketActionSignalDTO(
                    acceptKey: $acceptKey,
                    action: $actionName,
                    data: is_array($actionData) ? $actionData : [],
                    requestId: $requestId,
                    clientIp: $this->handshakeClientIp,
                    sessionIdentity: $this->sessionIdentity,
                    pageSubscriptionProof: $pageSubscriptionProof,
                    pageSubscriptionDeliveryId: $pageSubscriptionProof === null ? null : $this->actionPageSubscriptionDeliveryId(),
                );

                $source = new SignalSource(SignalSource::WEBSOCKET);
                $ownerPage = Hilos::$sr->pageOwningAction($actionName);
                if ($ownerPage !== null) {
                    $recovery = $this->pageOpeningRecovery($ownerPage);
                    $delivery = $recovery?->currentAction();
                    if ($delivery === null && $this->subscribedPage === $ownerPage) {
                        $delivery = $this->actionPageDelivery($ownerPage, $this->latestPageDeliveryId, newAction: true)
                            ?? $this->actionPageDelivery($ownerPage, $this->acceptedPageDeliveryId, newAction: true)
                            ?? $this->actionPageDelivery($ownerPage, $this->subscriptionDeliveryId, newAction: true);
                    }
                    $delivery ??= $this->actionPageDelivery($ownerPage, $recovery?->pendingActionDeliveryId, newAction: true);
                    if ($delivery !== null) {
                        $source = new ActionRequestSource($source, pageDelivery: $delivery);
                    }
                }
                $this->acceptDeliveryRequest();
                $userActionKey = Hilos::$ac?->logUserAction($acceptKey, $actionName, $dto->data);
                $actionContext = $userActionKey === null ? null : $this->readActionAnalyticsContext();
                Hilos::$ac?->startUserActionCapture($userActionKey, $actionContext);
                try {
                    Hilos::$sr->queueSignal(
                        $source,
                        new SignalType(SignalTypeConstants::ACTION),
                        new SignalName($actionName),
                        $dto,
                    );
                } finally {
                    Hilos::$ac?->clearUserActionCapture();
                }
                $this->onActionQueued($actionName, $dto);
                break;
            }

            case SignalTypeConstants::PAGE_SUBSCRIBE:
            case SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $params = is_array($decoded[SignalPayloadConstants::FIELD_PARAMS] ?? null) ? $decoded[SignalPayloadConstants::FIELD_PARAMS] : [];
                $deliveryId = $acceptKey . ':' . ++$this->deliverySequence;
                try {
                    $dto = match ($type) {
                        SignalTypeConstants::PAGE_SUBSCRIBE => WebSocketPageSubscribeSignalDTO::fromArray([
                            ...$decoded,
                            WebSocketPageSubscribeSignalDTO::ACCEPT_KEY => $acceptKey,
                            WebSocketPageSubscribeSignalDTO::PAGE => $page,
                            WebSocketPageSubscribeSignalDTO::PARAMS => $params,
                            WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $deliveryId,
                        ]),
                        SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION => new WebSocketPageUpdateSubscriptionSignalDTO(
                            acceptKey: $acceptKey,
                            page: $page,
                            params: $params,
                            deliveryId: $deliveryId,
                        ),
                        default => throw new UnsupportedOperationException("Unsupported page signal type: {$type}"),
                    };
                } catch (InvalidFormatException $exception) {
                    throw new InvalidFrameException($exception->getMessage(), $exception);
                }

                if ($type === SignalTypeConstants::PAGE_SUBSCRIBE) {
                    $this->cancelDeliveries();
                    $this->effectiveDeliveryQueue()->beginSubscription($deliveryId, $this->deliveryNowMs());
                } else {
                    $this->effectiveDeliveryQueue()->beginUpdate($deliveryId, $this->deliveryNowMs());
                }
                $this->rearmSocketWork();
                $this->rememberDeliveryRequest($page, $deliveryId, $dto);
                if ($dto instanceof WebSocketPageSubscribeSignalDTO) {
                    $this->pendingSubscribe = $dto;
                    $this->subscribedPage = $page;
                    $this->translationOpening++;
                    $this->subscriptionDeliveryId = $deliveryId;
                    $this->acceptedPageDeliveryId = $deliveryId;
                    $this->pageOpeningIdentity = $this->readPageOpeningIdentity();
                    $this->pageOpeningSessionHash = $this->sessionTokenHash;
                    $this->pageDeliveryIdentity = null;
                    $this->pageDeliveryIdentityLost = false;
                    $this->expiredPageDeliveryScope = null;
                }
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType($type),
                    new SignalName($page),
                    $dto,
                );

                // Only parsing sees connection frames in order, the same order used for actions.
                // The queue cannot preserve it: DaemonManager::parkUntilIdentified() parks a
                // subscription whose page instance is the person until identity arrives; actions pass it.
                // The opening pair of a subscribe goes nowhere else: its DTO does not read it, and a
                // frame without a usable pair is an ordinary opening rather than a refusal.
                match ($type) {
                    SignalTypeConstants::PAGE_SUBSCRIBE => Hilos::$ac?->openPageSession(
                        $acceptKey,
                        $page,
                        $params,
                        AnalyticsPageView::fromBrowser(
                            $decoded[SignalPayloadConstants::FIELD_PAGE_OPENING_KEY] ?? null,
                            $decoded[SignalPayloadConstants::FIELD_PAGE_VIEW_KIND] ?? null,
                        ),
                    ),
                    SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION => Hilos::$ac?->updatePageSession($acceptKey, $page, $params),
                    default => throw new UnsupportedOperationException("Unsupported page signal type: {$type}"),
                };

                match ($type) {
                    SignalTypeConstants::PAGE_SUBSCRIBE => $this->onPageSubscribeParsed($page, $dto),
                    SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION => $this->onPageUpdateSubscriptionParsed($page, $dto),
                    default => throw new UnsupportedOperationException("Unsupported page signal type: {$type}"),
                };
                break;
            }

            case SignalTypeConstants::PAGE_UNSUBSCRIBE: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $dto = new WebSocketPageUnsubscribeSignalDTO(
                    acceptKey: $acceptKey,
                );

                $this->cancelDeliveries($page);
                if ($this->subscribedPage === $page) {
                    $this->retirePagePublication();
                }
                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                    new SignalName($page),
                    $dto,
                );

                // Keep the close in frame order with page opens and actions, before the project hook.
                Hilos::$ac?->closePageSession($acceptKey, $page);
                $this->onPageUnsubscribeParsed($page, $dto);
                break;
            }

            case SignalTypeConstants::TABLE_VIEWPORT: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $decoded[SignalPayloadConstants::FIELD_ACCEPT_KEY] = $acceptKey;

                // The viewport's shape is read by its DTO rather than field by field
                // here, so its refusal is translated into the type
                // the checks above throw. Either reader of the client closes the
                // connection on both classes now, so what the translation buys is one
                // vocabulary on this path: a frame that could not be read says so as a
                // frame error, and not as a payload refusal from somewhere below.
                try {
                    $dto = WebSocketTableViewportSignalDTO::fromArray($decoded);
                } catch (InvalidFormatException $exception) {
                    throw new InvalidFrameException($exception->getMessage(), $exception);
                }

                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::TABLE_VIEWPORT),
                    new SignalName($page),
                    $dto,
                );

                $this->onTableViewportParsed($page, $dto);
                break;
            }

            case SignalTypeConstants::TABLE_FACETS: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $decoded[SignalPayloadConstants::FIELD_ACCEPT_KEY] = $acceptKey;

                // Read by its DTO like the viewport frame above, and refused in the same vocabulary.
                try {
                    $dto = WebSocketTableFacetsSignalDTO::fromArray($decoded);
                } catch (InvalidFormatException $exception) {
                    throw new InvalidFrameException($exception->getMessage(), $exception);
                }

                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::TABLE_FACETS),
                    new SignalName($page),
                    $dto,
                );
                break;
            }

            case SignalTypeConstants::TABLE_RENDERED: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $decoded[SignalPayloadConstants::FIELD_ACCEPT_KEY] = $acceptKey;

                // Read by its DTO like the viewport frame above, and refused in the same vocabulary.
                try {
                    $dto = WebSocketTableRenderedSignalDTO::fromArray($decoded);
                } catch (InvalidFormatException $exception) {
                    throw new InvalidFrameException($exception->getMessage(), $exception);
                }

                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::TABLE_RENDERED),
                    new SignalName($page),
                    $dto,
                );
                break;
            }

            case SignalTypeConstants::TABLE_ROW_FOCUS: {
                $page = isset($decoded[SignalPayloadConstants::FIELD_PAGE])
                    && is_string($decoded[SignalPayloadConstants::FIELD_PAGE])
                    ? $decoded[SignalPayloadConstants::FIELD_PAGE]
                    : throw new InvalidFrameException("Page is required for {$type} signal");
                if ($page === '') {
                    throw new InvalidFrameException("Page is empty for {$type} signal");
                }

                $decoded[SignalPayloadConstants::FIELD_ACCEPT_KEY] = $acceptKey;

                // Read by its DTO like the viewport frame above, and refused in the same vocabulary.
                try {
                    $dto = WebSocketTableRowFocusSignalDTO::fromArray($decoded);
                } catch (InvalidFormatException $exception) {
                    throw new InvalidFrameException($exception->getMessage(), $exception);
                }

                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType(SignalTypeConstants::TABLE_ROW_FOCUS),
                    new SignalName($page),
                    $dto,
                );
                break;
            }

            case SignalTypeConstants::GROUP_SUBSCRIBE:
            case SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION:
            case SignalTypeConstants::GROUP_UNSUBSCRIBE: {
                $group = isset($decoded[SignalPayloadConstants::FIELD_GROUP])
                    && is_string($decoded[SignalPayloadConstants::FIELD_GROUP])
                    ? $decoded[SignalPayloadConstants::FIELD_GROUP]
                    : throw new InvalidFrameException("Group is required for {$type} signal");
                if ($group === '') {
                    throw new InvalidFrameException("Group is empty for {$type} signal");
                }

                $params = is_array($decoded[SignalPayloadConstants::FIELD_PARAMS] ?? null) ? $decoded[SignalPayloadConstants::FIELD_PARAMS] : [];
                $dto = match ($type) {
                    SignalTypeConstants::GROUP_SUBSCRIBE => new WebSocketGroupSubscribeSignalDTO(
                        acceptKey: $acceptKey,
                        group: $group,
                        params: $params,
                    ),
                    SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION => new WebSocketGroupUpdateSubscriptionSignalDTO(
                        acceptKey: $acceptKey,
                        group: $group,
                        params: $params,
                    ),
                    SignalTypeConstants::GROUP_UNSUBSCRIBE => new WebSocketGroupUnsubscribeSignalDTO(
                        acceptKey: $acceptKey,
                        group: $group,
                    ),
                    default => throw new UnsupportedOperationException("Unsupported group signal type: {$type}"),
                };

                $this->acceptDeliveryRequest();
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::WEBSOCKET),
                    new SignalType($type),
                    new SignalName($group),
                    $dto,
                );

                match ($type) {
                    SignalTypeConstants::GROUP_SUBSCRIBE => $this->onGroupSubscribeParsed($group, $dto),
                    SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION => $this->onGroupUpdateSubscriptionParsed($group, $dto),
                    SignalTypeConstants::GROUP_UNSUBSCRIBE => $this->onGroupUnsubscribeParsed($group, $dto),
                    default => throw new UnsupportedOperationException("Unsupported group signal type: {$type}"),
                };
                break;
            }

            default:
                $this->onUnknownFrame($type, $payload);
        }
    }

    /**
     * Hook: called after page subscribe payload is parsed and queued.
     *
     * @param string $page Page identifier
     * @param WebSocketPageSubscribeSignalDTO $dto Subscribe signal (acceptKey, params)
     */
    protected function onPageSubscribeParsed(string $page, WebSocketPageSubscribeSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after a table viewport payload is parsed and queued.
     *
     * @param string $page Page identifier
     * @param WebSocketTableViewportSignalDTO $dto Table viewport signal
     */
    protected function onTableViewportParsed(string $page, WebSocketTableViewportSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after page update subscription payload is parsed and queued.
     *
     * @param string $page Page identifier
     * @param WebSocketPageUpdateSubscriptionSignalDTO $dto Update subscription signal (acceptKey, params)
     */
    protected function onPageUpdateSubscriptionParsed(string $page, WebSocketPageUpdateSubscriptionSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after page unsubscribe payload is parsed and queued.
     *
     * @param string $page Page identifier
     * @param WebSocketPageUnsubscribeSignalDTO $dto Unsubscribe signal (acceptKey)
     */
    protected function onPageUnsubscribeParsed(string $page, WebSocketPageUnsubscribeSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after group subscribe payload is parsed and queued.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupSubscribeSignalDTO $dto Subscribe signal (acceptKey, params)
     */
    protected function onGroupSubscribeParsed(string $group, WebSocketGroupSubscribeSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after group update subscription payload is parsed and queued.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupUpdateSubscriptionSignalDTO $dto Update subscription signal (acceptKey, params)
     */
    protected function onGroupUpdateSubscriptionParsed(string $group, WebSocketGroupUpdateSubscriptionSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called after group unsubscribe payload is parsed and queued.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupUnsubscribeSignalDTO $dto Unsubscribe signal (acceptKey)
     */
    protected function onGroupUnsubscribeParsed(string $group, WebSocketGroupUnsubscribeSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: validate action name from parsed payload.
     *
     * @param string $actionName Action name (e.g. message, rename)
     * @throws AgentUnknownActionException When action name is not allowed
     */
    protected function onActionValidated(string $actionName): void
    {
        throw new AgentUnknownActionException("Unknown websocket action type: {$actionName}");
    }

    /**
     * Optionally validate decoded data for selected actions before delivery admission.
     * Overrides run on the master loop and must do bounded work without I/O.
     *
     * @param string $actionName Action name accepted by the project
     * @param mixed $actionData Decoded data before normalization, or null when omitted
     * @throws InvalidFormatException To send a private action error and skip queuing the action
     */
    protected function validateInboundActionData(string $actionName, mixed $actionData): void
    {
        // Default: leave payload validation to the action handler.
    }

    /**
     * Hook: called after action payload is parsed and queued.
     *
     * @param string $actionName Action name (e.g. message, rename)
     * @param WebSocketActionSignalDTO $dto Action signal payload (acceptKey, action, data)
     */
    protected function onActionQueued(string $actionName, WebSocketActionSignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Hook: called when message type is unknown.
     *
     * @param string $type Frame type (opcode)
     * @param string $payload Raw frame payload
     * @throws InvalidFrameException When frame type is unknown
     */
    protected function onUnknownFrame(string $type, string $payload): void
    {
        throw new InvalidFrameException("Unknown message type: {$type}");
    }

    /**
     * Handle received WebSocket binary frame.
     *
     * @param string $payload Frame payload (binary data)
     * @throws InvalidArgumentException When the signal the frame turns into cannot be named
     * @throws LogicException When the parser's admitted message parts were prematurely settled or assigned
     */
    protected function onFrameBinary(string $payload): void
    {
        $dto = new WebSocketFrameBinarySignalDTO(
            acceptKey: $this->acceptKey,
            payload: $payload,
        );

        $receipt = $this->uploadMemoryInput?->finishMessage();
        if ($receipt !== null) {
            $this->uploadMemoryPoolSink->onUploadFrameQueued($dto, $receipt);
        }

        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::FRAME_BINARY),
            new SignalName(SignalTypeConstants::FRAME_BINARY),
            $dto,
        );
        $this->onFrameBinaryQueued($dto);
    }

    /**
     * Hook: called after binary frame payload is queued.
     *
     * @param WebSocketFrameBinarySignalDTO $dto Binary frame signal (acceptKey, payload)
     */
    protected function onFrameBinaryQueued(WebSocketFrameBinarySignalDTO $dto): void
    {
        // Default: no-op
    }

    /**
     * Handle handshake with framework hook dispatch.
     *
     * This method is final to ensure framework-level handshake logic is always executed.
     * Child classes should override onHandshake() for custom behavior.
     *
     * @param array<string, string> $headers HTTP headers from handshake request (lowercase header names)
     * @param string $acceptKey Daemon-minted connection identifier (not the RFC Sec-WebSocket-Accept value)
     * @param array<string, string> $cookies Parsed cookies from Cookie header
     * @param ?string $clientIp Client IP (IPv4 or IPv6), or null when the peer name is unavailable
     * @param RequestQueryParams $queryParams Query parameters from request URL
     * @param string $sessionToken Session token resolved on the 101 (cookie value or freshly minted)
     * @throws InvalidArgumentException When the handshake signal cannot be named
     */
    final protected function handleHandshakeInternal(
        array $headers,
        string $acceptKey,
        array $cookies,
        ?string $clientIp,
        RequestQueryParams $queryParams,
        string $sessionToken = '',
    ): void {
        $this->acceptKey = $acceptKey;
        $this->handshakeClientIp = $clientIp;
        $this->sessionIdentity = ThrottleIdentity::forSession($sessionToken);
        $this->onHandshake($headers, $acceptKey, $cookies, $clientIp, $queryParams);

        // The master records the opening without a database call: resolving the browser
        // session costs a SELECT and an INSERT on the accept loop. The worker records the
        // session attachment when it picks the handshake signal up.
        if (Hilos::$ac !== null) {
            $this->analyticsOriginHost = AnalyticsBrowserEntry::originHost(HttpHeaderHelper::get($headers, HttpConstants::HEADER_ORIGIN));
            Hilos::$ac->openWsConnection($acceptKey, $clientIp);
        }

        $dto = new WebSocketHandshakeSignalDTO(
            headers: $headers,
            acceptKey: $acceptKey,
            cookies: $cookies,
            clientIp: $clientIp,
            queryParams: $queryParams,
            sessionToken: $sessionToken,
        );

        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::HANDSHAKE),
            new SignalName(SignalTypeConstants::HANDSHAKE),
            $dto,
        );
    }

    /**
     * Called when WebSocket handshake is completed.
     *
     * Called after successful handshake validation but before sending the response.
     * Can be used to inspect headers, cookies, client IP, etc.
     *
     * @param array<string, string> $headers HTTP headers from handshake request (lowercase header names)
     * @param string $acceptKey Daemon-minted connection identifier (not the RFC Sec-WebSocket-Accept value)
     * @param array<string, string> $cookies Parsed cookies from Cookie header
     * @param ?string $clientIp Client IP (IPv4 or IPv6), or null when the peer name is unavailable
     * @param RequestQueryParams $queryParams Query parameters from request URL
     */
    abstract protected function onHandshake(
        array $headers,
        string $acceptKey,
        array $cookies,
        ?string $clientIp,
        RequestQueryParams $queryParams,
    ): void;

    /**
     * Keeps this socket's liveness: closes it after the close timeout of silence, otherwise
     * settles whether it is probably offline, tells the connection's owner of a change, checks the
     * owner's row when the check is due and pings the browser when a ping is due.
     *
     * The decisions are {@see WebSocketLiveness}'s; this side only hands it the moment and
     * carries them out. During terminal drain only the original silence deadline applies.
     * When it expires, the server drops the socket on this tick, even with outbound bytes pending.
     * The ping is an RFC control frame written straight to the
     * transport buffer, as the pong is: it leaves the delivery queue, its window and any held
     * subscription as they were, and does not count as the browser speaking.
     *
     * The flag leaves this socket only as a signal to the owner of the connections: the master
     * writes no runtime row, and the owner writes one only when the flag changes. A change is
     * told at once; the check repeats it only when the row this process holds still disagrees
     * ({@see reconcileLiveness()}).
     *
     * @throws InvalidArgumentException When the liveness signal cannot be named
     * @throws InvalidFormatException When the socket has no accept key to name in the signal
     * @throws RtActionsStateCollectionNullException When the connections registry has no state collection behind it
     * @throws EventLoopException When the next protocol deadline cannot be armed
     */
    public function onTick(): void
    {
        try {
            if ($this->shouldClose) {
                return;
            }
            $nowMs = $this->deliveryNowMs();
            if (!$this->handshakeCompleted && $this->isRequestHeadExpired($nowMs)) {
                $this->markShouldClose();
                return;
            }
            if ($this->terminalCloseFrame === null) {
                $this->expireDuePageHandoff();
            }

            if ($this->liveness === null) {
                return;
            }
            if ($this->liveness->isCloseDue($nowMs)) {
                $this->markShouldClose();
                return;
            }
            if ($this->terminalCloseFrame !== null) {
                return;
            }
            $transitionDue = $this->liveness->isProbablyOfflineTransitionDue($nowMs);
            if ($transitionDue) {
                // Both transitions are found here, the one place the connection's owner hears of them.
                $this->liveness->settleProbablyOffline($nowMs);
                $this->queueLiveness($this->liveness->probablyOffline);
            }
            if ($this->liveness->isReconcileDue($nowMs)) {
                // A transition on this tick has just told the owner the very value a disagreeing row would repeat.
                if (!$transitionDue) {
                    $this->reconcileLiveness($this->liveness->probablyOffline);
                }
                $this->liveness->recordReconciled($nowMs);
            }
            if ($this->liveness->isPingDue($nowMs)) {
                $this->sendPing();
                $this->liveness->recordPingSent($nowMs);
            }
        } finally {
            $this->rearmSocketWork();
        }
    }

    /**
     * Brings one moment of this socket's liveness to now for a test-only command, and keeps the liveness at once.
     *
     * Counts only for a socket the liveness runs on - past its handshake and not marked to close.
     * The tick that follows is {@see onTick()} itself, in its usual order, so a socket that counts
     * has already done what the moment calls for: told its owner, pinged, been marked to close, or
     * been checked against its row.
     *
     * @param WebSocketLivenessMoment $moment Moment to bring to now
     * @return bool Whether this socket counts: false before the handshake and once it is marked to close
     * @throws InvalidArgumentException When the liveness signal cannot be named
     * @throws InvalidFormatException When the socket has no accept key to name in the signal
     * @throws RtActionsStateCollectionNullException When the connections registry has no state collection behind it
     * @throws EventLoopException When a client protocol deadline cannot be armed
     */
    public function bringLivenessMomentToNow(WebSocketLivenessMoment $moment): bool
    {
        if ($this->liveness === null || $this->shouldClose) {
            return false;
        }

        $this->liveness->bringToNow($moment, $this->deliveryNowMs());
        $this->onTick();

        return true;
    }

    /**
     * Called when socket connection is successfully closed.
     *
     * Deletes socket input and releases its obligations, then announces the close.
     * The subscriptions the accept key held are dropped by the master's own dispatch,
     * after the close has been routed
     * ({@see DaemonManager::forgetSubscriptionsAfterRouting()}): the records name the
     * agent instances serving this connection, and dropping them here would erase the
     * addressees before the close reached them (HIL-627). The page the connection sat
     * on is unsubscribed on the worker side by
     * {@see WorkerManager::dispatchPageUnsubscribeIfTrackedOnConnectionClose()},
     * which is the only side that knows which page that was.
     *
     * @throws InvalidArgumentException When the close signal cannot be named
     * @throws LogicException When an internal unused-capacity invariant is broken
     * @throws HilosException When unused peer upload grants cannot be canceled
     */
    protected function onClose(): void
    {
        if ($this->uploadMemoryPoolSink !== null && $this->acceptKey !== '') {
            $this->uploadMemoryInput ??= $this->uploadMemoryPoolSink->getUploadInput($this->acceptKey);
        }
        $this->discardUploadInput();
        $this->uploadMemoryInput?->close();
        if ($this->acceptKey !== '') {
            $this->uploadMemoryPoolSink?->onUploadConnectionClosed($this->acceptKey);
        }

        // WebSocket client cleanup if needed
        // Can be overridden in child classes
        if ($this->acceptKey === '') {
            return;
        }

        Hilos::$ac?->closeWsConnection($this->acceptKey);

        $closeDto = new WebSocketCloseSignalDTO(acceptKey: $this->acceptKey);
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
            new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            $closeDto,
        );
    }

    /**
     * @param string $acceptKey Connection that sent the refused action
     * @param PageActionErrorSignalData $error Action refusal to deliver
     * @throws InvalidArgumentException When the refusal signal cannot be named
     */
    private function queueInboundActionError(string $acceptKey, PageActionErrorSignalData $error): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::ACTION_ERROR),
            new WebSocketSignalData(data: $error, targetAcceptKey: $acceptKey),
        );
    }

    /**
     * Repeats this socket's flag to the connection's owner when the runtime row this process holds disagrees.
     *
     * The rare repair of a transition the owner missed - stopped, restarted, or cut off from this
     * node while it was told. The row is read by its own key out of the copy every process holds
     * ({@see RtContext::declareProcessWideReads()}): no database, no walk over the connections,
     * nothing written. A row or a registry that is not here is passed over until the next check:
     * the master registers no row and writes none, and the copy may simply not be back yet. An
     * equal row only spares a repeat; it is not an acknowledgement, so the next real transition
     * is told all the same.
     *
     * @param bool $probablyOffline Flag this socket holds now
     * @throws InvalidArgumentException When the liveness signal cannot be named
     * @throws InvalidFormatException When the socket has no accept key to name in the signal
     * @throws RtActionsStateCollectionNullException When the connections registry has no state collection behind it
     */
    private function reconcileLiveness(bool $probablyOffline): void
    {
        $connections = Hilos::$rt?->connectionsRegistry();
        if (!isset($connections[$this->acceptKey])) {
            return;
        }
        if ($connections[$this->acceptKey]->probablyOffline !== $probablyOffline) {
            $this->queueLiveness($probablyOffline);
        }
    }

    /**
     * Tells the owner of the connections which liveness state this socket is in.
     *
     * Queued as an internal WebSocket signal, as the close is, and routed by the type alone; the
     * owner writes the flag and skips an equal one without a sync.
     *
     * @param bool $probablyOffline Flag this socket holds now
     * @throws InvalidArgumentException When the liveness signal cannot be named
     * @throws InvalidFormatException When the socket has no accept key to name in the signal
     */
    private function queueLiveness(bool $probablyOffline): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_LIVENESS),
            new SignalName(SignalTypeConstants::CONNECTION_LIVENESS),
            new WebSocketLivenessSignalDTO(acceptKey: $this->acceptKey, probablyOffline: $probablyOffline),
        );
    }
}
