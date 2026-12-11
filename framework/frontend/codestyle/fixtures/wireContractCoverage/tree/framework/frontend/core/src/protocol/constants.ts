// The frame types of the toy parser, declared the way the core declares its own.

/** The reply to a tracked action: a contract of the action kind, no frame. */
export const SIGNAL_TYPE_ACTION_SUCCESS = 'action_success'

/** The reply to a page subscription: a contract of the page kind, no frame. */
export const SIGNAL_TYPE_PAGE_RESPONSE = 'page_response'

/** Covered: its sample, a PHP test and a browser test. */
export const SIGNAL_TYPE_LAMP_LIT = 'lamp_lit'

/** No sample and no test names it. */
export const SIGNAL_TYPE_LAMP_DIMMED = 'lamp_dimmed'
