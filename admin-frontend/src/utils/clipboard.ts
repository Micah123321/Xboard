export async function copyToClipboard(text: string, signal?: AbortSignal): Promise<boolean> {
  if (!text || signal?.aborted) return false
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text)
      return true
    }
  } catch { /* Older browsers or denied permissions may still allow a copy event. */ }
  if (signal?.aborted) return false

  const previous = document.activeElement instanceof HTMLElement ? document.activeElement : null
  const input = document.createElement('textarea')
  input.value = text
  input.readOnly = true
  input.tabIndex = -1
  input.style.cssText = 'position:fixed;left:0;top:0;width:1px;height:1px;opacity:0;font-size:16px'
  // Stay inside the active modal's focus trap when copying a generated command.
  ;(previous?.closest('[role="dialog"]') ?? document.body).appendChild(input)
  try {
    input.focus({ preventScroll: true })
    input.select()
    return document.execCommand('copy') === true
  } catch {
    return false
  } finally {
    input.value = ''
    input.remove()
    previous?.focus({ preventScroll: true })
  }
}
