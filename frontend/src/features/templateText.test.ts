import { describe, expect, it } from 'vitest'
import { insertVariable, placeholderKeys, unknownPlaceholders } from './templateText'

const known = ['name', 'agent', 'company', 'project', 'facts', 'link']

describe('template text rules', () => {
  it('puts a variable at the cursor, not at the end', () => {
    expect(insertVariable('Hello , welcome', 6, 'name')).toEqual({ text: 'Hello {{name}}, welcome', cursor: 14 })
    expect(insertVariable('Hello', null, 'project').text).toBe('Hello{{project}}')
    expect(insertVariable('Hi', 99, 'agent').text).toBe('Hi{{agent}}')
  })

  it('reads the key of a token, with or without a fallback', () => {
    expect(placeholderKeys('{{name}} {{ Project | our project }} {{')).toEqual(['name', 'project', ''])
  })

  it('flags what the server would remove and nothing it would fill', () => {
    expect(unknownPlaceholders('Hi {{name}}, {{project|the project}} {{ facts }}', known)).toEqual([])
    expect(unknownPlaceholders('Hi {{nmae}} {{1}} {{nmae}} {{name', known)).toEqual(['{{nmae}}', '{{1}}', '{{'])
  })
})
