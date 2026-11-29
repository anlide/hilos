/**
 * Set the document language and its direction on the root element when a DOM
 * exists. Both directions of Bootstrap read the root's `dir` attribute.
 *
 * @param code The code of the tab's active language.
 * @param rtl Whether the tab's active language reads right to left.
 */
export function applyDocumentLanguage(code: string, rtl: boolean): void {
  if (typeof globalThis.document === 'undefined') {
    return
  }

  const root = globalThis.document.documentElement
  root.setAttribute('lang', code)
  root.setAttribute('dir', rtl ? 'rtl' : 'ltr')
}
