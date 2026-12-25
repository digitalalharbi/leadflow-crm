import { describe, expect, it } from 'vitest'

/**
 * No native list anywhere in the app.
 *
 * Every choice is a chip or a searchable picker (`ChoiceSelect`, `OptionChips`, `OptionPicker`, and the
 * form's own `FormSelect`). A native `<select>` opens the phone's wheel, ignores the product's look and
 * cannot be searched, so it never comes back through a screen that was written in a hurry. The browser
 * sweep (`e2e/specs/mobile-sweep.spec.ts`) asks the same of what is drawn; this one asks of what is written.
 */
const sources: Record<string, string> = import.meta.glob('/src/**/*.{ts,tsx}', { query: '?raw', import: 'default', eager: true })

describe('no native select', () => {
  it('writes no <select> element and no <Select> component', () => {
    const found = Object.entries(sources)
      .filter(([path]) => !/\.test\.tsx?$/.test(path))
      .flatMap(([path, text]) => text.split('\n').flatMap((line, i) => (!/^\s*(\*|\/\/|\/\*)/.test(line) && /<select[\s>]|<Select[\s>]|createElement\(['"]select['"]/.test(line) ? [`${path}:${i + 1}`] : [])))

    expect(found).toEqual([])
  })

  it('opens no floating or popup list either: a choice is a tap on a chip drawn in the page', () => {
    // The form renderer's own `FormSelect` (public landing pages) is the one popup left; it is the forms lane's to convert.
    const found = Object.entries(sources)
      .filter(([path]) => !/\.test\.tsx?$/.test(path) && !path.endsWith('/forms/FormSelect.tsx'))
      .flatMap(([path, text]) => text.split('\n').flatMap((line, i) => (!/^\s*(\*|\/\/|\/\*)/.test(line) && /aria-haspopup=["{']+listbox|role=["{']+listbox/.test(line) ? [`${path}:${i + 1}`] : [])))

    expect(found).toEqual([])
  })
})
