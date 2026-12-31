<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * Base for the framed handshake messages (hello and welcome).
 *
 * Both carry the sender's self-declared identity (id, name, role, capabilities,
 * advertised address), the protocol version, the sender's markers ({@see PeerMarkers}),
 * the sender's start, transport byte limits, and the highest leader term the sender knows. The start has one
 * value per master process so a peer can tell a restart from a second link. The term lets
 * masters that all restarted elect above the term a surviving node took orders from.
 * The voting field carries the sender's file fact for a master and null for a slave.
 * Hello names the session held with the receiver, if any. Welcome names the session
 * the accepting node offers, and carries its verdict on the link ({@see PeerWelcomeDTO::$keepNew}).
 * The concrete classes supply the message type.
 */
abstract class PeerHandshakeDTO extends PeerDTO
{
    /** @var string Payload key: peer wire-protocol version */
    public const string FIELD_PROTOCOL_VERSION = 'protocolVersion';

    /** @var string Payload key: sender node id */
    public const string FIELD_NODE_ID = 'nodeId';

    /** @var string Payload key: sender readable node name */
    public const string FIELD_NODE_NAME = 'name';

    /** @var string Payload key: sender node role */
    public const string FIELD_NODE_ROLE = 'role';

    /** @var string Payload key: sender declared capability tags */
    public const string FIELD_NODE_CAPABILITIES = 'capabilities';

    /** @var string Payload key: sender advertised host:port address */
    public const string FIELD_ADDRESS = 'address';

    /** @var string Payload key: sender markers, one value per kind */
    public const string FIELD_MARKERS = 'markers';

    /** @var string Payload key: sender's master process start */
    public const string FIELD_START = 'start';

    /** @var string Payload key: highest leader term known to the sender */
    public const string FIELD_KNOWN_TERM = 'knownTerm';

    /** @var string Payload key for the sender's session claim or offer */
    public const string FIELD_SESSION = 'session';

    /** @var string Payload key for the sender's byte limits */
    public const string FIELD_LIMITS = 'limits';

    public const string FIELD_VOTING = 'voting';

    /**
     * @param int $protocolVersion Sender peer wire-protocol version
     * @param string $nodeId Sender self-declared node id
     * @param string $name Sender readable node name
     * @param NodeRole $role Sender self-declared role
     * @param list<string> $capabilities Sender declared capability tags
     * @param array<string, string> $markers Sender markers, one value per kind ({@see PeerMarkers})
     * @param string $start Sender's master process start
     * @param PeerHandshakeLimits $limits Sender's effective transport byte limits
     * @param ?MembershipVoting $voting Sender voter fact, null for a slave
     * @param ?PeerAddress $address Sender advertised address, or null when none is advertised
     * @param int $knownTerm Highest leader term the sender knows, or zero when it knows none
     * @param ?PeerHandshakeSession $session Session identity and receive cursor, or null on an initial hello
     */
    public function __construct(
        public readonly int $protocolVersion,
        public readonly string $nodeId,
        public readonly string $name,
        public readonly NodeRole $role,
        public readonly array $capabilities,
        public readonly array $markers,
        public readonly string $start,
        public readonly PeerHandshakeLimits $limits,
        public readonly ?MembershipVoting $voting,
        public readonly ?PeerAddress $address = null,
        public readonly int $knownTerm = 0,
        public readonly ?PeerHandshakeSession $session = null,
    ) {
    }

    /**
     * Serializes the handshake frame to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => $this->getType(),
            self::FIELD_PROTOCOL_VERSION => $this->protocolVersion,
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_NODE_NAME => $this->name,
            self::FIELD_NODE_ROLE => $this->role->value,
            self::FIELD_NODE_CAPABILITIES => $this->capabilities,
            self::FIELD_ADDRESS => $this->address?->toString(),
            self::FIELD_MARKERS => $this->markers,
            self::FIELD_START => $this->start,
            self::FIELD_KNOWN_TERM => $this->knownTerm,
            self::FIELD_SESSION => $this->session?->toArray(),
            self::FIELD_LIMITS => $this->limits->toArray(),
            self::FIELD_VOTING => $this->voting?->toArray(),
        ];
    }

    /**
     * Restores a concrete handshake frame from its wire array.
     *
     * Presence and type are answered by the payload helpers, and their refusal is
     * re-thrown as the one exception this transport speaks - {@see PeerLink} drops
     * the link on it and on nothing else. What stays a check of its own is what the
     * helpers cannot answer: a blank id, name, or start, a role outside {@see NodeRole},
     * a negative known term, voting that disagrees with the role, a malformed session or limit, and a marker whose kind or value is
     * not a non-empty string. The advertised address is the only optional field.
     * The writer uses null for an unadvertised address, null for an initial hello's
     * session, and an empty map when the sender has no markers.
     *
     * @param array<string, mixed> $data Frame payload
     * @return static Restored handshake frame
     * @throws PeerTransportException When a field is missing or invalid, or the protocol version is incompatible
     */
    public static function fromArray(array $data): static
    {
        try {
            $protocolVersion = self::requireInt($data, self::FIELD_PROTOCOL_VERSION);
            $nodeId = trim(self::requireString($data, self::FIELD_NODE_ID));
            $name = trim(self::requireString($data, self::FIELD_NODE_NAME));
            $roleValue = self::requireString($data, self::FIELD_NODE_ROLE);
            $capabilities = self::requireArray($data, self::FIELD_NODE_CAPABILITIES);
            $address = self::optionalString($data, self::FIELD_ADDRESS);
            $markers = self::requireArray($data, self::FIELD_MARKERS);
            $start = trim(self::requireString($data, self::FIELD_START));
            $knownTerm = self::requireInt($data, self::FIELD_KNOWN_TERM);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer handshake is malformed: ' . $exception->getMessage(), 0, $exception);
        }

        if ($nodeId === '') {
            throw new PeerTransportException('Peer handshake is missing the node id');
        }
        if ($name === '') {
            throw new PeerTransportException('Peer handshake is missing the node name');
        }
        if ($start === '') {
            throw new PeerTransportException('Peer handshake is missing the start');
        }
        if ($knownTerm < 0) {
            throw new PeerTransportException('Peer handshake carries a negative known term');
        }

        $role = NodeRole::tryFrom($roleValue);
        if ($role === null) {
            throw new PeerTransportException("Peer handshake has an invalid node role '{$roleValue}'");
        }

        foreach ($markers as $kind => $marker) {
            if (!is_string($kind) || $kind === '' || !is_string($marker) || $marker === '') {
                throw new PeerTransportException('Peer handshake carries a malformed marker');
            }
        }

        if (!array_key_exists(self::FIELD_SESSION, $data)) {
            throw new PeerTransportException('Peer handshake is missing the session field');
        }
        $session = $data[self::FIELD_SESSION];
        if (!is_array($session) && ($session !== null || static::sessionRequired())) {
            throw new PeerTransportException('Peer handshake requires a session object');
        }
        $session = $session === null ? null : PeerHandshakeSession::fromArray($session);

        // A complete handshake from an older release gets the version refusal before the new field is read.
        if (!PeerProtocol::isCompatible($protocolVersion)) {
            throw new PeerTransportException("Incompatible peer protocol version {$protocolVersion}, expected " . PeerProtocol::VERSION);
        }
        try {
            $limits = PeerHandshakeLimits::fromArray(self::requireArray($data, self::FIELD_LIMITS));
            $voting = self::requireNullableArray($data, self::FIELD_VOTING);
            $voting = $voting === null ? null : MembershipVoting::fromArray($voting);
            MembershipVoting::requireRole($role, $voting);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer handshake is malformed: ' . $exception->getMessage(), 0, $exception);
        }

        return static::restore(
            $data,
            $protocolVersion,
            $nodeId,
            $name,
            $role,
            PeerDTO::normalizeCapabilities($capabilities),
            $markers,
            $start,
            $limits,
            $voting,
            $address === null ? null : PeerAddress::fromString($address),
            $knownTerm,
            $session,
        );
    }

    /**
     * Builds the concrete frame from the fields hello and welcome share. A frame with a field of its own reads
     * that field from the payload here.
     *
     * @param array<string, mixed> $data Frame payload
     * @param int $protocolVersion Sender peer wire-protocol version
     * @param string $nodeId Sender self-declared node id
     * @param string $name Sender readable node name
     * @param NodeRole $role Sender self-declared role
     * @param list<string> $capabilities Sender declared capability tags
     * @param array<string, string> $markers Sender markers, one value per kind ({@see PeerMarkers})
     * @param string $start Sender's master process start
     * @param PeerHandshakeLimits $limits Sender's effective transport byte limits
     * @param ?MembershipVoting $voting Sender voter fact, null for a slave
     * @param ?PeerAddress $address Sender advertised address, or null when none is advertised
     * @param int $knownTerm Highest leader term the sender knows, or zero when it knows none
     * @param ?PeerHandshakeSession $session Session identity and receive cursor, or null on an initial hello
     * @return static Restored handshake frame
     * @throws PeerTransportException When a field of the concrete frame is missing or mistyped
     */
    protected static function restore(
        array $data,
        int $protocolVersion,
        string $nodeId,
        string $name,
        NodeRole $role,
        array $capabilities,
        array $markers,
        string $start,
        PeerHandshakeLimits $limits,
        ?MembershipVoting $voting,
        ?PeerAddress $address,
        int $knownTerm,
        ?PeerHandshakeSession $session,
    ): static {
        return new static($protocolVersion, $nodeId, $name, $role, $capabilities, $markers, $start, $limits, $voting, $address, $knownTerm, $session);
    }

    /** @return bool Whether this handshake must name a session */
    protected static function sessionRequired(): bool
    {
        return false;
    }
}
