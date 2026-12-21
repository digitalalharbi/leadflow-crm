/**
 * The writing rules for a saved message, in one place so the editor and the server agree.
 * The server (TemplateRenderer) fills the variables it knows, takes {{name|fallback}} as the writer's own safe
 * words, and removes every other braced token before a customer can read it. These helpers tell the writer
 * which of their tokens would be removed, and put a variable where the cursor is.
 */

/** The key of every {{…}} token, without a fallback: {{ name | friend }} gives "name". Half-written braces give "". */
export function placeholderKeys(text: string): string[] {
  const keys: string[] = []
  for (const match of text.matchAll(/\{\{([^}\n]*)\}?\}?/g)) {
    const complete = /^\{\{[^}\n]*\}\}/.test(match[0])
    keys.push(complete ? match[1].split('|')[0].trim().toLowerCase() : '')
  }

  return keys
}

/** Tokens the server would drop: not one of the workspace's variables, or not closed. Each is listed once. */
export function unknownPlaceholders(text: string, known: string[]): string[] {
  const allowed = new Set(known.map((key) => key.toLowerCase()))

  return [...new Set(placeholderKeys(text).filter((key) => key === '' || !allowed.has(key)))].map((key) => (key === '' ? '{{' : `{{${key}}}`))
}

/** Puts {{variable}} at the cursor (or the end), returning the new text and where the cursor belongs after it. */
export function insertVariable(text: string, at: number | null, variable: string): { text: string; cursor: number } {
  const position = Math.min(Math.max(at ?? text.length, 0), text.length)
  const token = `{{${variable}}}`

  return { text: `${text.slice(0, position)}${token}${text.slice(position)}`, cursor: position + token.length }
}
