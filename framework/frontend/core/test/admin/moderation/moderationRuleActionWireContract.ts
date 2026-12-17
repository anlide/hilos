import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { type Socket } from '../../status/fixtures.js'
import { type WireContract } from '../../wireContract/wireContract.js'
import { submitCountryForm } from '../i18n/countryActionWireContract.js'
import { proveActionScenarios } from '../settings/settingsActionWireContract.js'

interface RuleActionOpening {
  readonly socket: Socket
  readonly close: () => void
  readonly finished: Promise<unknown>
}

interface RuleActionScenario {
  readonly send: (run: HilosActionRun) => RuleActionOpening
  readonly outcome: { readonly message: string } | { readonly refusal: string }
}

export async function proveModerationRuleAction(
  contract: WireContract,
  action: string,
  scenarios: Record<'refused' | 'saved', RuleActionScenario>,
): Promise<void> {
  const open = (send: RuleActionScenario['send']) => () => {
    const openings: RuleActionOpening[] = []
    // The scenario's own `finished` is awaited by the shared proof.
    const handle = submitCountryForm(async (run) => {
      openings.push(send(run))
    })

    return { ...openings[0]!, handle }
  }

  await proveActionScenarios(contract, action, {
    refused: {
      open: open(scenarios.refused.send),
      outcome: scenarios.refused.outcome,
    },
    saved: {
      open: open(scenarios.saved.send),
      outcome: scenarios.saved.outcome,
    },
  })
}
