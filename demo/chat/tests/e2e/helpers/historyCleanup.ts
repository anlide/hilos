import {
  cancelCronPause,
  pauseCronRule,
} from '../../../../../framework/frontend/scripts/daemonMoments.mjs'

/**
 * Hold the scheduled history cleanup for one scenario.
 *
 * The cleanup deletes messages together with their files, so a scheduled run
 * can take away a published file the scenario has yet to read. Take the hold
 * before the scenario's first person and register the returned function at once:
 * in the `cleanup` fixture, or in the scenario's own `finally`.
 *
 * @returns Cancels this hold only; it rejects when the command refuses.
 * @throws {Error} When the pause command refuses.
 */
export async function pauseHistoryCleanup(): Promise<() => Promise<void>> {
  const { pauseId } = await pauseCronRule('daemon/cleanup_history')

  return () => cancelCronPause(pauseId)
}
