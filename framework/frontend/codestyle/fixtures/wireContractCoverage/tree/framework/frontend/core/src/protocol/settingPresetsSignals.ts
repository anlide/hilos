/** The one function a registry may be built by: it keys its schema by its argument. */
export function settingPresetsSignalSchemas(
  signal: string,
): Record<string, string> {
  return { [signal]: 'presets' }
}
