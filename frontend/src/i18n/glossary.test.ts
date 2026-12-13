import { describe, expect, it } from 'vitest'
import ar from './ar'

/** The interface speaks plain Saudi Arabic; these formal turns of phrase are the ones it kept drifting back to. */
const FORMAL = ['لا توجد', 'لا يوجد', 'ماذا', 'لماذا', 'يرجى', 'الرجاء', 'سوف ', ' قم ب', 'ليس لديك', 'لم يتم']

const strings = (value: unknown, path: string): [string, string][] =>
  typeof value === 'string'
    ? [[path, value]]
    : Object.entries((value ?? {}) as Record<string, unknown>).flatMap(([key, child]) => strings(child, path ? `${path}.${key}` : key))

describe('Arabic wording', () => {
  it('keeps to the everyday dialect', () => {
    const offending = strings(ar, '').filter(([, text]) => FORMAL.some((word) => text.includes(word)))

    expect(offending).toEqual([])
  })
})
