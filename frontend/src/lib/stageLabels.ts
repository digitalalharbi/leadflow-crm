import i18n from '@/i18n'

const LANGUAGES = ['ar', 'en'] as const

/** The product's own word for each stage by `language:stage`, kept so a workspace without its own names (or a switch to another workspace) gets it back. */
const original = new Map<string, string>()
let applied: string[] = []

/**
 * A workspace's own names for the fixed sales stages. Every screen reads `status.<stage>`, so overriding that one
 * translation key renames the stage everywhere at once, in both languages: the name is the workspace's own word, not a translation.
 */
export function applyStageLabels(labels: Record<string, string> | null | undefined): void {
  for (const key of applied) {
    for (const lng of LANGUAGES) {
      const was = original.get(`${lng}:${key}`)
      if (was !== undefined) i18n.addResource(lng, 'translation', `status.${key}`, was)
    }
  }
  applied = []

  for (const [key, label] of Object.entries(labels ?? {})) {
    const name = label?.trim()
    if (!name) continue

    for (const lng of LANGUAGES) {
      const was = i18n.getResource(lng, 'translation', `status.${key}`)
      if (typeof was === 'string' && !original.has(`${lng}:${key}`)) original.set(`${lng}:${key}`, was)
      i18n.addResource(lng, 'translation', `status.${key}`, name)
    }
    applied.push(key)
  }
}
