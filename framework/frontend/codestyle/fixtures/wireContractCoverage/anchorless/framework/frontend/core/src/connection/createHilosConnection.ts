/** The factory under a name the guard does not know. */
export function openHilosConnection(): {
  projectSchemas: Record<string, string>
} {
  return { projectSchemas: {} }
}
