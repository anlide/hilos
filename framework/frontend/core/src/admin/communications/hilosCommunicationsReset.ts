import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../../conflict/rowDelete.js'
import {
  hilosSignalRowEditSource,
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import { computedSignal, type ReadonlySignal } from '../../state/signal.js'
import { type TableViewportController } from '../../table/TableViewportController.js'
import { withHilosRowResetShown } from '../rowResetShown.js'
import {
  type HilosChannelFieldRow,
  type HilosCommunicationsActions,
  type HilosCommunicationsContext,
} from './hilosCommunications.js'
import {
  LETTER_FRAME_FIELD,
  type HilosLetterFrame,
} from './hilosCommunicationsChannelFrame.js'

export const HILOS_COMMUNICATIONS_RESET_COPY = {
  alreadyReset: 'Already reset elsewhere.',
} as const

export type HilosChannelFieldReset = Omit<
  HilosRowDelete<HilosChannelFieldRow>,
  'submit'
> & {
  readonly shown: ReadonlySignal<HilosChannelFieldRow | null>
  submit(run: HilosActionRun): Promise<void>
}

export type HilosChannelFrameReset = Omit<
  HilosRowDelete<HilosLetterFrame>,
  'submit'
> & {
  readonly shown: ReadonlySignal<HilosLetterFrame | null>
  submit(run: HilosActionRun): Promise<void>
}

/**
 * Confirm resetting a channel configuration field.
 *
 * @param context The page scopes.
 * @param controller The channel fields table that holds the row in focus.
 * @param actions The channel field reset action.
 * @param channel The current channel name from the route.
 */
export function createHilosChannelFieldReset(
  context: Pick<HilosCommunicationsContext, 'scopes'>,
  controller: TableViewportController<HilosChannelFieldRow>,
  actions: Pick<HilosCommunicationsActions, 'sendChannelReset'>,
  channel: ReadonlySignal<string>,
): HilosChannelFieldReset {
  const source = hilosTableRowEditSource(controller, (row) => row.key)
  const window = createHilosRowDelete({
    source,
    capture: (row) => row,
    sameTarget: (opened, live) =>
      live.key === opened.key && live.channel === opened.channel,
    offered: (live) => live.valueSource === 'settings',
    page: computedSignal(() => ({
      scope: context.scopes.page(),
      channel: channel.get(),
    })),
    words: { deleted: HILOS_COMMUNICATIONS_RESET_COPY.alreadyReset },
  })

  return withHilosRowResetShown(window, source.live, (target) =>
    actions.sendChannelReset(target.channel, target.field),
  )
}

/**
 * Confirm resetting the email letter frame.
 *
 * @param context The page scopes.
 * @param source The live letter frame from the page.
 * @param actions The channel field reset action.
 */
export function createHilosChannelFrameReset(
  context: Pick<HilosCommunicationsContext, 'scopes'>,
  source: ReadonlySignal<HilosLetterFrame | undefined>,
  actions: Pick<HilosCommunicationsActions, 'sendChannelReset'>,
): HilosChannelFrameReset {
  const window = createHilosRowDelete({
    source: hilosSignalRowEditSource(source),
    capture: (row) => row,
    offered: (live) => live.source === 'settings',
    page: { get: () => context.scopes.page() },
    words: { deleted: HILOS_COMMUNICATIONS_RESET_COPY.alreadyReset },
  })

  return withHilosRowResetShown(window, source, () =>
    actions.sendChannelReset('email', LETTER_FRAME_FIELD),
  )
}
