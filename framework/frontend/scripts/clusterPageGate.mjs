import { createHash } from 'node:crypto'

const PAGE_GATE_COMMAND = 'test:cluster:page:gate'
const phases = {
  arm: ['armed'],
  status: ['armed', 'held', 'released', 'retired', 'expired'],
  release: ['released', 'retired', 'expired'],
  cancel: ['canceled'],
}

/**
 * Use the same session fingerprint as the master does at the socket upgrade.
 *
 * @param {string} sessionToken Browser session cookie value.
 * @returns {string} Lowercase SHA-256 digest.
 */
export function pageGateSessionHash(sessionToken) {
  return createHash('sha256').update(sessionToken).digest('hex')
}

/**
 * Bind one page gate run to the command channel of the browser's entry master.
 *
 * @param {ReturnType<typeof import('./commandChannel.mjs').createCommandChannel>} send Bound command channel.
 * @param {{ token: string, page: string, kind: 'page_subscribe' | 'page_update_subscription', nodeId: string }} target Run token and remote page coordinates.
 */
export function createClusterPageGate(send, { token, page, kind, nodeId }) {
  /**
   * @param {keyof typeof phases} operation Page gate operation.
   * @param {Record<string, unknown>} fields Additional fields for arm.
   */
  async function request(operation, fields = {}) {
    const reply = await send(PAGE_GATE_COMMAND, { operation, token, ...fields })
    const { phase, deliveryId } = reply ?? {}
    if (
      reply?.token !== token ||
      typeof phase !== 'string' ||
      !phases[operation].includes(phase) ||
      (operation !== 'cancel' &&
        (reply.page !== page ||
          reply.kind !== kind ||
          reply.nodeId !== nodeId)) ||
      ((phase === 'held' || phase === 'released' || deliveryId !== undefined) &&
        (typeof deliveryId !== 'string' ||
          !/^[1-9][0-9]*$/.test(deliveryId) ||
          phase === 'armed' ||
          phase === 'canceled'))
    ) {
      throw new Error(`Invalid ${PAGE_GATE_COMMAND} ${operation} reply`)
    }

    return operation === 'cancel'
      ? { phase, token }
      : {
          phase,
          token,
          page,
          kind,
          nodeId,
          ...(typeof deliveryId === 'string' ? { deliveryId } : {}),
        }
  }

  return {
    /** @param {string} sessionTokenHash Fingerprint of the selected browser session. */
    async arm(sessionTokenHash) {
      if (!/^[a-f0-9]{64}$/.test(sessionTokenHash)) {
        throw new Error(
          'The page gate arm requires a SHA-256 session fingerprint',
        )
      }
      return request('arm', { sessionTokenHash, page, kind, nodeId })
    },
    status: () => request('status'),
    release: () => request('release'),
    cancel: () => request('cancel'),
  }
}
