<?php

declare(strict_types=1);

namespace Hilos\Pages\Security;

use Hilos\AdminViewMode\WireField;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\Method\EnabledAuthMethods;
use Hilos\Auth\OAuth\OAuthConfigField;
use Hilos\Auth\OAuth\OAuthConfigResolver;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Item\OAuthProvider;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\Security\DTO\HilosOAuthProviderFieldReplyDTO;
use Hilos\Pages\Security\DTO\HilosOAuthProviderHeadData;
use Hilos\Pages\Security\DTO\HilosOAuthProviderResetActionDTO;
use Hilos\Pages\Security\DTO\HilosOAuthProviderSetActionDTO;
use Hilos\Tables\Security\HilosSecurityOAuthProviderFieldsTable;

/**
 * AbstractHilosSecurityOAuthProviderPage - one OAuth provider's configuration (HIL-286).
 *
 * Owns the two writes of a provider's fields: set one (client id, scope) and take
 * one back to its env/recipe value. The fields are this framework's own collection,
 * hilos_oauth_provider, and the agent serving the page holds it
 * ({@see AbstractHilosIndexAgent::OWNS_DB}), so the page writes the row itself - there is
 * no other owner to ask. What the provider runs on is shown by the tables bound to the page
 * ({@see HilosSecurityOAuthProviderFieldsTable}), which redraw off the same write.
 *
 * The client secret is kept in Integrations (OAuthServiceKeys): the page refuses its write and
 * reset and shows only whether one is in force.
 *
 * A write can move the provider's readiness - completing or breaking its client pair - and
 * with it the sign-in method set every sign-in surface offers from ({@see EnabledAuthMethods}).
 * So the page reads the set before and after the write and, when they differ, sends the new
 * one to every connection itself ({@see AuthMethodsSignalData}), as the settings library does
 * after a setting write (HIL-1080).
 *
 * The route's provider supplies the complete head in the first page response, before the
 * screen narrows its tables. An absent or undeclared provider yields a null head and the
 * existing client-side not-found state; an action naming one is refused like any other bad input.
 *
 * The page is an admin surface: the ADMIN access level inherited from AbstractHilosPage
 * closes its subscription and every action. Projects add a concrete subclass with a
 * `SUBSCRIPTION_AGENT_TYPE`; they add no action code of their own.
 */
abstract class AbstractHilosSecurityOAuthProviderPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER;

    public const PageReach REACH = PageReach::ROUTE;

    public const array ACTIONS = [
        HilosSignalConstants::SECURITY_OAUTH_PROVIDER_SET => HilosOAuthProviderSetActionDTO::class,
        HilosSignalConstants::SECURITY_OAUTH_PROVIDER_RESET => HilosOAuthProviderResetActionDTO::class,
    ];

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_SECURITY_OAUTH_PROVIDER,
    ];

    public const array READS_DB = [HilosDbContext::oauthProviders];

    /** Longest value a field holds: the width of its column in hilos_oauth_provider. */
    private const int VALUE_MAX_LENGTH = 255;

    /**
     * Routes the provider field set and reset actions to typed handlers.
     *
     * @param string $acceptKey WebSocket accept key for the client
     * @param string $action Action name from the WebSocket envelope
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Where the written field stands now
     * @throws AgentUnknownActionException When the action is not supported by this page
     * @throws InvalidActionPayloadException When the action payload does not match the action name
     * @throws TableActionException When the provider or field is unknown, the field is the client secret
     *     kept in Integrations, or the value is refused
     * @throws HilosException Whatever reading or writing the provider's row raises
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::SECURITY_OAUTH_PROVIDER_SET:
                if (!$dto instanceof HilosOAuthProviderSetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosOAuthProviderSetActionDTO::class, $dto);
                }

                return $this->handleSet($dto);

            case HilosSignalConstants::SECURITY_OAUTH_PROVIDER_RESET:
                if (!$dto instanceof HilosOAuthProviderResetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosOAuthProviderResetActionDTO::class, $dto);
                }

                return $this->handleReset($dto);

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * @param string $acceptKey Subscribing connection accept key
     * @param PageRouteParams $params Route params naming the provider
     * @return PagePayload Complete provider head, or a null head when the route names no declared provider
     * @throws DatabaseException When the provider's row cannot be read
     * @throws EnvException When the provider's environment configuration is invalid
     * @throws LogicException When collection classes are misconfigured or the descriptor has no recipe
     * @throws InvalidArgumentException When the provider row lookup is invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        $providerId = $params->getString('providerId');
        $descriptor = $providerId === null ? null : $this->providerDirectoryClass()::getByName($providerId);

        return new PagePayload(data: [
            HilosOAuthProviderHeadData::DATA => $descriptor === null ? null : HilosOAuthProviderHeadData::fromDescriptor($descriptor)->toArray(),
        ]);
    }

    /**
     * @return array<string, WireField> Provider metadata shown to an admin-view-mode viewer, as in the provider table
     */
    protected function dataFields(): array
    {
        return [HilosOAuthProviderHeadData::DATA => WireField::notPersonal()];
    }

    /**
     * Stores one field of one provider, bringing the provider's row into being if it has none.
     *
     * @param HilosOAuthProviderSetActionDTO $dto Set action payload
     * @return HilosOAuthProviderFieldReplyDTO Where the field stands now
     * @throws TableActionException When the provider or field is unknown, the field is the client secret
     *     kept in Integrations, or the value is empty or too long
     * @throws HilosException Whatever reading or writing the provider's row raises
     */
    private function handleSet(HilosOAuthProviderSetActionDTO $dto): HilosOAuthProviderFieldReplyDTO
    {
        $descriptor = $this->requireProvider($dto->providerKey);
        $field = $this->requireField($dto->field);

        $value = trim($dto->value);
        if ($value === '') {
            throw new TableActionException("{$field->label()} cannot be empty. Reset it to fall back to the environment value.");
        }
        if (mb_strlen($value) > self::VALUE_MAX_LENGTH) {
            throw new TableActionException("{$field->label()} cannot be longer than " . self::VALUE_MAX_LENGTH . ' characters.');
        }

        $methodsBefore = $this->offeredMethods();
        $this->write($this->providerRow($descriptor) ?? $this->db()->oauthProviders->actions->add($descriptor->key), $field, $value);
        $this->announceMethods($methodsBefore);
        $this->setActionSuccessMessage("{$descriptor->label} {$field->label()} saved.");

        return $this->reply($descriptor, $field);
    }

    /**
     * Takes one field of one provider back to its env/recipe value.
     *
     * A provider with no row has nothing stored to clear, and the reset answers as done.
     *
     * @param HilosOAuthProviderResetActionDTO $dto Reset action payload
     * @return HilosOAuthProviderFieldReplyDTO Where the field stands now
     * @throws TableActionException When the provider or field is unknown, or the field is the client secret
     *     kept in Integrations
     * @throws HilosException Whatever reading or writing the provider's row raises
     */
    private function handleReset(HilosOAuthProviderResetActionDTO $dto): HilosOAuthProviderFieldReplyDTO
    {
        $descriptor = $this->requireProvider($dto->providerKey);
        $field = $this->requireField($dto->field);

        $row = $this->providerRow($descriptor);
        if ($row !== null) {
            $methodsBefore = $this->offeredMethods();
            $this->write($row, $field, null);
            $this->announceMethods($methodsBefore);
        }
        $this->setActionSuccessMessage("{$descriptor->label} {$field->label()} is back to its default.");

        return $this->reply($descriptor, $field);
    }

    /**
     * Writes one field of a provider's row, or clears it with null.
     *
     * The secret never reaches here: requireField refused it.
     *
     * @param OAuthProvider $row Provider row
     * @param OAuthConfigField $field Field to write
     * @param ?string $value New value, or null to clear it
     * @throws HilosException Whatever the row's write raises
     */
    private function write(OAuthProvider $row, OAuthConfigField $field, ?string $value): void
    {
        match ($field) {
            OAuthConfigField::CLIENT_ID => $row->actions->updateClientId($value),
            OAuthConfigField::SCOPE => $row->actions->updateScope($value),
        };
    }

    /**
     * Reads the frame of the sign-in method set as a surface is handed it, or null when it cannot be read.
     *
     * The whole frame, the passkey policy included (HIL-1105), because the frame is what goes out:
     * a field write cannot move the policy, but the frame sent after it must carry the policy as
     * it stands, or a surface would take a stale one from it. A read that fails is logged and
     * answered with null rather than thrown: the field write this page is serving is answered
     * either way, and a set nobody could read is not a change anybody can announce.
     *
     * @return ?AuthMethodsSignalData The frame as it stands, or null when unread
     */
    private function offeredMethods(): ?AuthMethodsSignalData
    {
        try {
            return AuthMethodsSignalData::current();
        } catch (HilosException $e) {
            $this->logAgentError("Sign-in method set could not be read: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Tells every connection the new method set when the field write changed it.
     *
     * A write moves a provider's readiness when it completes or breaks the client pair, and
     * with it the entry the sign-in surfaces read. A set unread on either side of the write
     * sends nothing.
     *
     * @param ?AuthMethodsSignalData $methodsBefore Method-set frame before the write, or null when unread
     * @throws InvalidArgumentException When the new method set cannot be named or queued
     */
    private function announceMethods(?AuthMethodsSignalData $methodsBefore): void
    {
        if ($methodsBefore === null) {
            return;
        }

        $methodsAfter = $this->offeredMethods();
        if ($methodsAfter !== null && $methodsAfter->toArray() !== $methodsBefore->toArray()) {
            $this->sendToAllConnected(HilosSignalConstants::HILOS_AUTH_METHODS, $methodsAfter);
        }
    }

    /**
     * Resolves where a field stands after a write, for the reply.
     *
     * @param OAuthProviderDescriptor $descriptor Provider the field belongs to
     * @param OAuthConfigField $field Field that was written
     * @return HilosOAuthProviderFieldReplyDTO Where the field stands now
     * @throws HilosException Whatever resolving the field raises
     */
    private function reply(OAuthProviderDescriptor $descriptor, OAuthConfigField $field): HilosOAuthProviderFieldReplyDTO
    {
        $resolved = new OAuthConfigResolver()->resolve($descriptor, $field);

        return new HilosOAuthProviderFieldReplyDTO(
            providerKey: $descriptor->key,
            field: $field->value,
            source: $resolved->source->value,
            value: $resolved->value,
            setState: $resolved->isSet,
        );
    }

    /**
     * Resolves a declared provider by key.
     *
     * @param string $providerKey Provider key
     * @return OAuthProviderDescriptor Provider descriptor
     * @throws TableActionException When the project does not declare the provider
     */
    private function requireProvider(string $providerKey): OAuthProviderDescriptor
    {
        return $this->providerDirectoryClass()::get($providerKey)
            ?? throw new TableActionException("Unknown OAuth provider: {$providerKey}");
    }

    /**
     * The directory the page takes its providers from.
     *
     * A seam the framework reads from the project facade; tests bind their own directory.
     *
     * @return class-string<OAuthProviderDirectory> Directory class
     */
    protected function providerDirectoryClass(): string
    {
        return Hilos::oauthProviderDirectoryClass();
    }

    /**
     * Resolves a provider field this page writes, by name.
     *
     * The client secret is refused before any write and before the method set is read: it is
     * kept in Integrations, for set and reset alike.
     *
     * @param string $field Field name
     * @return OAuthConfigField Field
     * @throws TableActionException When no provider field carries the name, or it is the client secret
     */
    private function requireField(string $field): OAuthConfigField
    {
        $resolved = OAuthConfigField::tryFrom($field) ?? throw new TableActionException("Unknown field: {$field}");
        if ($resolved->isSecret()) {
            throw new TableActionException('Client secret is kept in Integrations. Change it on the Service keys tab.');
        }

        return $resolved;
    }

    /**
     * Reads a provider's row, or null when nothing has been stored for it yet.
     *
     * @param OAuthProviderDescriptor $descriptor Provider
     * @return ?OAuthProvider Provider row, or null
     * @throws TableActionException When no framework database is mounted
     * @throws HilosException Whatever the row lookup raises
     */
    private function providerRow(OAuthProviderDescriptor $descriptor): ?OAuthProvider
    {
        return $this->db()->oauthProviders[$descriptor->key] ?? null;
    }

    /**
     * The framework database context the provider rows live in.
     *
     * @return HilosDbContext Database context
     * @throws TableActionException When no framework database is mounted
     */
    private function db(): HilosDbContext
    {
        $db = Hilos::$db;
        if (!$db instanceof HilosDbContext) {
            throw new TableActionException('OAuth provider configuration is not available');
        }

        return $db;
    }
}
