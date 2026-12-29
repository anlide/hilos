// Wire constants shared with the backend. Values must stay byte-identical to
// their PHP counterparts; each constant names its server-side source.

/** Signal `type` of the framework welcome frame (PHP `SignalTypeConstants::HANDSHAKE`). */
export const SIGNAL_TYPE_HANDSHAKE = 'handshake'

/** Browser arrival signal (PHP SignalTypeConstants::ANALYTICS_ENTRY). */
export const SIGNAL_TYPE_ANALYTICS_ENTRY = 'analytics_entry'

/**
 * Signal `type` of the session-scope response a project sends after the
 * handshake, carrying the session scope payload. Each project keeps its backend
 * signal byte-equal (e.g. PHP `ChatSignalConstants::HANDSHAKE_RESPONSE`). It
 * lives with the wire constants, not with the session reader, so a module that
 * routes on it does not load the session scope.
 */
export const SIGNAL_HANDSHAKE_RESPONSE = 'handshake_response'

/** Transport wrapper (PHP `SignalTypeConstants::SIGNAL_BATCH`). */
export const SIGNAL_TYPE_SIGNAL_BATCH = 'signal_batch'

/** Server frame `type` announcing the protected-mode state (PHP `SignalTypeConstants::PROTECTED_MODE`). */
export const SIGNAL_TYPE_PROTECTED_MODE = 'protected_mode'

/** Server frame `type` asking this tab to reconnect through the shared entrance (PHP `SignalTypeConstants::CONNECTION_MOVE`). */
export const SIGNAL_TYPE_CONNECTION_MOVE = 'connection_move'

/**
 * Server frame `type` saying whether anything this connection's page reads is a
 * frozen replica (PHP `SignalTypeConstants::RT_STALENESS`).
 */
export const SIGNAL_TYPE_RT_STALENESS = 'rt_staleness'

/**
 * Upgrade-request query parameter a verifier's protected-mode pass rides in (PHP
 * `ProtectedModeAdmissionConstants::HILOS_PASS_QUERY_PARAM`).
 *
 * A query parameter and not a frame, because while the mode holds this client is
 * refused every outbound frame — admission has to be decided on the 101, where the
 * initiator's own exemption is decided.
 */
export const PROTECTED_MODE_PASS_PARAM = 'hilosPass'

/** Server frame `type` handing one connection a session-rotation ticket (PHP `HilosSignalConstants::HILOS_SESSION_ROTATE`). */
export const SIGNAL_TYPE_SESSION_ROTATE = 'hilos_session_rotate'

/**
 * Appended to the session cookie name to name the cookie a rotation ticket travels
 * back in (PHP `SessionRotationTicket::COOKIE_NAME_SUFFIX`). The session cookie name
 * itself is not a constant on either side — it is deployment configuration, and the
 * welcome frame tells the client which one this deployment uses.
 */
export const SESSION_ROTATE_COOKIE_SUFFIX = '_rotate'

/** Client frame `type` subscribing the page (PHP `SignalTypeConstants::PAGE_SUBSCRIBE`). */
export const SIGNAL_TYPE_PAGE_SUBSCRIBE = 'page_subscribe'

/** Client frame `type` leaving the page (PHP `SignalTypeConstants::PAGE_UNSUBSCRIBE`). */
export const SIGNAL_TYPE_PAGE_UNSUBSCRIBE = 'page_unsubscribe'

/** Server frame `type` answering a page subscription (PHP `SignalTypeConstants::PAGE_RESPONSE`). */
export const SIGNAL_TYPE_PAGE_RESPONSE = 'page_response'

/** Server request to repeat a live page subscription (PHP `SignalConstants::PAGE_RESUBSCRIBE`). */
export const SIGNAL_TYPE_PAGE_RESUBSCRIBE = 'page_resubscribe'

/** Server frame `type` reporting a page subscription error (PHP `SignalConstants::SUBSCRIPTION_PAGE_ERROR`). */
export const SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR = 'subscription_page_error'

/** The page lives at another address now (PHP `SignalConstants::PAGE_MOVED`). */
export const SIGNAL_TYPE_PAGE_MOVED = 'page_moved'

/** Client frame `type` joining a WebSocket group (PHP `SignalTypeConstants::GROUP_SUBSCRIBE`). */
export const SIGNAL_TYPE_GROUP_SUBSCRIBE = 'group_subscribe'

/** Client frame `type` leaving a WebSocket group (PHP `SignalTypeConstants::GROUP_UNSUBSCRIBE`). */
export const SIGNAL_TYPE_GROUP_UNSUBSCRIBE = 'group_unsubscribe'

/** Server frame `type` answering a group join (PHP `SignalTypeConstants::GROUP_RESPONSE`). */
export const SIGNAL_TYPE_GROUP_RESPONSE = 'group_response'

/** Server frame `type` refusing a group join (PHP `SignalConstants::SUBSCRIPTION_GROUP_ERROR`). */
export const SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR = 'subscription_group_error'

/** Client frame `type` invoking a page action (PHP `SignalTypeConstants::ACTION`). */
export const SIGNAL_TYPE_ACTION = 'action'

/** Server frame `type` reporting a failed page action (PHP `SignalConstants::ACTION_ERROR`). */
export const SIGNAL_TYPE_ACTION_ERROR = 'action_error'

/** Server frame `type` confirming a tracked page action committed (PHP `SignalConstants::ACTION_SUCCESS`). */
export const SIGNAL_TYPE_ACTION_SUCCESS = 'action_success'

/** Client frame `type` setting a table's window (PHP `SignalTypeConstants::TABLE_VIEWPORT`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT = 'table_viewport'

/** Client frame `type` naming the options of a table's filters to count (PHP `SignalTypeConstants::TABLE_FACETS`). */
export const SIGNAL_TYPE_TABLE_FACETS = 'table_facets'

/** Client frame `type` naming the fields of a table's rows its columns draw (PHP `SignalTypeConstants::TABLE_RENDERED`). */
export const SIGNAL_TYPE_TABLE_RENDERED = 'table_rendered'

/** Client frame `type` naming the row of a table a tab holds in focus for an open dialog (PHP `SignalTypeConstants::TABLE_ROW_FOCUS`). */
export const SIGNAL_TYPE_TABLE_ROW_FOCUS = 'table_row_focus'

/** Server frame `type` replying a table window snapshot (PHP `SignalTypeConstants::TABLE_WINDOW`). */
export const SIGNAL_TYPE_TABLE_WINDOW = 'table_window'

/** Server frame `type` refusing a table window (PHP `SignalTypeConstants::TABLE_WINDOW_REFUSED`). */
export const SIGNAL_TYPE_TABLE_WINDOW_REFUSED = 'table_window_refused'

/** Server frame `type` saying one table's window stopped receiving its live changes (PHP `SignalTypeConstants::TABLE_VIEWPORT_FROZEN`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_FROZEN = 'table_viewport_frozen'

/** Server frame `type` carrying a live table pending change (PHP `SignalTypeConstants::TABLE_VIEWPORT_DELTA`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_DELTA = 'table_viewport_delta'

/** Server frame `type` carrying a live table count update (PHP `SignalTypeConstants::TABLE_VIEWPORT_COUNT`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_COUNT = 'table_viewport_count'

/** Server frame `type` carrying the counts beside a table's filter options (PHP `SignalTypeConstants::TABLE_FACET_COUNTS`). */
export const SIGNAL_TYPE_TABLE_FACET_COUNTS = 'table_facet_counts'

/** Server frame `type` carrying a live table tail append (PHP `SignalTypeConstants::TABLE_VIEWPORT_APPEND`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_APPEND = 'table_viewport_append'

/** Server frame `type` carrying the author's own new row, already placed (PHP `SignalTypeConstants::TABLE_VIEWPORT_OWN_CREATE`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_OWN_CREATE = 'table_viewport_own_create'

/** Server frame `type` announcing a row a window has not shown, created or edited in (PHP `SignalTypeConstants::TABLE_VIEWPORT_ANNOUNCE`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_ANNOUNCE = 'table_viewport_announce'

/** Server frame `type` taking back the word of an announced row that left the set (PHP `SignalTypeConstants::TABLE_VIEWPORT_UNANNOUNCE`). */
export const SIGNAL_TYPE_TABLE_VIEWPORT_UNANNOUNCE = 'table_viewport_unannounce'

/** Server frame `type` carrying a bar of work running on a table (PHP `SignalTypeConstants::TABLE_PROGRESS`). */
export const SIGNAL_TYPE_TABLE_PROGRESS = 'table_progress'

/** Server frame `type` carrying how a bulk run judged the rows it reached (PHP `SignalTypeConstants::TABLE_BULK_REPORT`). */
export const SIGNAL_TYPE_TABLE_BULK_REPORT = 'table_bulk_report'

/** Frame envelope key carrying the message type (PHP `SignalPayloadConstants::FIELD_TYPE`). */
export const FIELD_TYPE = 'type'

/** Subscribe frame key carrying the page key (PHP `SignalPayloadConstants::FIELD_PAGE`). */
export const FIELD_PAGE = 'page'

/** Page subscribe key naming the opening its view belongs to, beside the view's kind (PHP `SignalPayloadConstants::FIELD_PAGE_OPENING_KEY`). */
export const FIELD_PAGE_OPENING_KEY = 'pageOpeningKey'

/** Page subscribe key saying why the page is asked for: `open`, `change` or `repeat` (PHP `SignalPayloadConstants::FIELD_PAGE_VIEW_KIND`). */
export const FIELD_PAGE_VIEW_KIND = 'pageViewKind'

/** Group frame key carrying the group identifier (PHP `SignalPayloadConstants::FIELD_GROUP`). */
export const FIELD_GROUP = 'group'

/** Subscribe frame key carrying the route params (PHP `SignalPayloadConstants::FIELD_PARAMS`). */
export const FIELD_PARAMS = 'params'

/** Action frame key carrying the action name (PHP `SignalPayloadConstants::FIELD_ACTION`). */
export const FIELD_ACTION = 'action'

/** Action frame key carrying the action payload (PHP `SignalPayloadConstants::FIELD_DATA`). */
export const FIELD_DATA = 'data'

/** Action/reply frame key carrying the client-minted request id (PHP `SignalPayloadConstants::FIELD_REQUEST_ID`). */
export const FIELD_REQUEST_ID = 'requestId'

/** Browser arrival fields (PHP SignalPayloadConstants). */
export const FIELD_ENTRY_KEY = 'entryKey'
export const FIELD_REFERRER_DOMAIN = 'referrerDomain'
export const FIELD_UTM_SOURCE = 'utmSource'
export const FIELD_UTM_MEDIUM = 'utmMedium'
export const FIELD_UTM_CAMPAIGN = 'utmCampaign'
export const FIELD_UTM_TERM = 'utmTerm'
export const FIELD_UTM_CONTENT = 'utmContent'

/** Viewport frame key carrying the table key (PHP `SignalPayloadConstants::FIELD_TABLE_KEY`). */
export const FIELD_TABLE_KEY = 'tableKey'

/** Viewport frame key carrying the filter map (PHP `SignalPayloadConstants::FIELD_FILTER`). */
export const FIELD_FILTER = 'filter'

/** Facets frame key carrying the options to count, by filter key (PHP `WebSocketTableFacetsSignalDTO::FACETS`). */
export const FIELD_FACETS = 'facets'

/** Viewport frame key carrying the order as a list of `{field, direction}` (PHP `SignalPayloadConstants::FIELD_SORT`). */
export const FIELD_SORT = 'sort'

/** Viewport frame key carrying the window limit (PHP `SignalPayloadConstants::FIELD_LIMIT`). */
export const FIELD_LIMIT = 'limit'

/** Viewport frame key carrying the place the window is taken from (PHP `SignalPayloadConstants::FIELD_ANCHOR`). */
export const FIELD_ANCHOR = 'anchor'

/** Viewport frame key carrying the side of the anchor (PHP `SignalPayloadConstants::FIELD_ANCHOR_DIRECTION`). */
export const FIELD_ANCHOR_DIRECTION = 'anchorDirection'

/** Viewport frame key carrying the page a jump asks for (PHP `SignalPayloadConstants::FIELD_PAGE_INDEX`). */
export const FIELD_PAGE_INDEX = 'pageIndex'

/** Viewport frame key carrying the fields of a row the table draws (PHP `SignalPayloadConstants::FIELD_RENDERED`). */
export const FIELD_RENDERED = 'rendered'

/** Focus frame key carrying the row a tab holds in focus for an open dialog (PHP `SignalPayloadConstants::FIELD_ROW_KEY`). */
export const FIELD_ROW_KEY = 'rowKey'

/**
 * Subscribe frame key carrying the windows this tab is holding, by table key
 * (PHP `SignalPayloadConstants::FIELD_TABLE_WINDOWS`).
 */
export const FIELD_TABLE_WINDOWS = 'tableWindows'

/** Keepalive text frame the client sends (PHP `WebSocketConstants::KEEPALIVE_TEXT_PING`). */
export const KEEPALIVE_TEXT_PING = 'ping'
