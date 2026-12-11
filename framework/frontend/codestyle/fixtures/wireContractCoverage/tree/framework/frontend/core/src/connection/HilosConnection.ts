/** The toy connection: it names the event, and subscribes nobody to it. */
export class HilosConnection {
  private readonly listeners: ((signal: { type: string }) => void)[] = []

  constructor(readonly options: { projectSchemas: Record<string, string> }) {}

  on(event: string, listener: (signal: { type: string }) => void): void {
    if (event === 'unknownSignal') this.listeners.push(listener)
  }
}
