// The group-join frames (`group_response` / `subscription_group_error`): the two
// answers a `group_subscribe` gets, and there is no third — a join that reaches
// nobody is refused by the master rather than dropped, and a group class that
// carries no content still answers with an empty frame. An accepted translated
// group (the list of languages, a strings group) gets either answer again, with
// no new join, when the tab takes another language decision. The list of
// languages can also come again as `group_response` after a change of the
// reference: docs/agents/signals/subscriptions.md, "The language list".
// Framework-owned like page_response, they ride the project-signal seam
// (registered in GROUP_SIGNAL_SCHEMAS) rather than a parse-boundary kind of
// their own.
//
// The response payload is deliberately unvalidated here: the frame type is common
// to every group, so what `payload` holds is whatever THAT group builds, and only
// the binder listening for its own group knows the shape. Each binder validates
// its own — see bindNotificationsScope.
import { z } from 'zod'
import {
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
} from './constants.js'

/**
 * The group-join answer (PHP `GroupResponseSignalData`): the FULL group name the
 * connection joined — which for a group the server addresses itself is not the
 * name the client sent — plus whatever that group answers with. The payload key
 * is absent when the group carries no content, which is a legitimate outcome. The
 * answer of a translated group also carries the number of the language decision it
 * was written for, when there is one, and language/translationSwitch.ts judges that
 * number before any binder hears the frame.
 */
export const groupResponseSchema = z.looseObject({
  group: z.string().min(1),
  translationRevision: z.int().positive().optional(),
  payload: z.record(z.string(), z.unknown()).optional(),
})

export type GroupResponse = z.infer<typeof groupResponseSchema>

/**
 * An early refusal echoes the requested group name. A failure while building
 * or refreshing an accepted translated group also carries the decision number
 * when known. Its requested name is already the full membership name. The browser
 * reads a numbered refusal as the loss of that decision's content alone, with the
 * join standing, and one without a number as no join (language/translatedGroups.ts).
 */
export const groupSubscriptionErrorSchema = z.looseObject({
  group: z.string().min(1),
  translationRevision: z.int().positive().optional(),
  httpCode: z.number().int(),
  errorCode: z.string(),
  message: z.string(),
})

export type GroupSubscriptionError = z.infer<
  typeof groupSubscriptionErrorSchema
>

/**
 * The group-join schemas keyed for a connection's `projectSchemas`, so the parse
 * boundary validates the envelope of both answers. {@link createHilosConnection}
 * merges them in, so a project never restates them.
 */
export const GROUP_SIGNAL_SCHEMAS = {
  [SIGNAL_TYPE_GROUP_RESPONSE]: groupResponseSchema,
  [SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR]: groupSubscriptionErrorSchema,
}
