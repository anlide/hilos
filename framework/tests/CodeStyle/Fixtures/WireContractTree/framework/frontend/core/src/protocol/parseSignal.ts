const ACTION_SUCCESS = 'action_success'

export function parseSignalValue(type: string): string | undefined {
  switch (type) {
    case ACTION_SUCCESS:
      return type
    default:
      return undefined
  }
}
