<?php

declare(strict_types=1);

namespace Hilos\Core\Feature;

use Hilos\Core\Feature\Definition\LogsFeature;
use Hilos\Hilos;

/**
 * The framework-owned features a project can switch on.
 *
 * One case per unit of activation: something a project can take or leave on its own,
 * independently of the others. The project declares the ones it carries in
 * {@see Hilos::FEATURES}, and that declaration is the only place activation is stated -
 * before it existed, a feature was "on" because someone had mounted its runtime row or
 * registered its page, so the switch was spread across registries and could be half-flipped
 * without anyone noticing.
 *
 * The line between one case and two is drawn where the real projects diverge: the chat demo
 * delivers notifications over channels while the polls and tasks demos only store them, so
 * delivery is its own case. Everything else is taken whole or not at all.
 *
 * A case is a unit of activation, not a switch for turning behavior off at a running
 * installation: whether the throttle layer actually refuses anything is an env value, the
 * same division {@see LogsFeature} draws between carrying log rotation and running it.
 *
 * Node freeze is deliberately absent and must not be added here: it is not optional surface but
 * the safeguard that has to exist wherever a destructive operation can be started, which is why
 * its runtime row is mounted for every project unconditionally and the freeze itself is switched
 * on by a CLI command rather than by a declaration.
 */
enum HilosFeature: string
{
    /** Admin settings page backed by the framework settings table and the project settings catalog. */
    case SETTINGS = 'settings';

    /** Framework user list and user detail admin pages over the project's own user table. */
    case HILOS_USERS = 'hilos_users';

    /** Backup subsystem: catalog, agent pair, history index and admin page. */
    case BACKUP = 'backup';

    /** Log archive admin pages plus the log overview and rotation agents. */
    case LOGS = 'logs';

    /** Daemon section pages served by the node, collector and page agents. */
    case DAEMON = 'daemon';

    /** Language, country and locale reference managed by one framework library. */
    case I18N = 'i18n';

    /** Durable notifications: storage, per-user preferences and the notifications page. */
    case NOTIFICATIONS = 'notifications';

    /** Delivery of notifications over channels (mail, SMS, push) on top of NOTIFICATIONS. */
    case NOTIFICATION_DELIVERY = 'notification_delivery';

    /** Anti-abuse throttling of expensive auth actions: window counters, durable blocks and their agent. */
    case AUTH_THROTTLE = 'auth_throttle';

    /** Delivery of one-time login codes over a registry of channels (SMS, messengers) and its agent. */
    case CODE_CHANNELS = 'code_channels';

    /** The sign-in surface's commands and the users library that owns them and the user set. */
    case AUTH = 'auth';

    /** Registry of published files: the table, its library and the janitor of unbound files (HIL-336). */
    case FILES = 'files';

    /** Upload sessions: declaring a file, receiving its signed chunks, checks, the temporary file until a consumer takes it (HIL-135). */
    case UPLOADS = 'uploads';

    /** Image variants: registry picture copies in declared sizes, drawn on the first request by their agent (HIL-141). */
    case IMAGES = 'images';

    /** A person's photo, uploaded, optionally checked, and shown through the files registry. */
    case PROFILE_PHOTO = 'profile_photo';

    /** Moderation: kinds of check declared in a directory, each verdict sent to the agent its kind names (HIL-1623). */
    case MODERATION = 'moderation';

    /** Analytics through node journals: the collector in every process, the journal agent of each node and the cluster writer (HIL-1154). */
    case ANALYTICS = 'analytics';

    /** Database change log: the derived journal, cluster reader and three admin pages. */
    case CHANGE_LOG = 'change_log';

    /** Permanent agent components, current Status counts and durable incident history. */
    case STATUS = 'status';

    /** Public contacts directory: contact blocks, contacts, intro line and single library owner. */
    case CONTACTS = 'contacts';
}
