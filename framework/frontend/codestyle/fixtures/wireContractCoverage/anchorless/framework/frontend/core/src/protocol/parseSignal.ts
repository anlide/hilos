/** The parser under a name the guard does not know. */
export function parseFrame(value: { type: string }): string {
  switch (value.type) {
    default:
      return 'unknown'
  }
}
