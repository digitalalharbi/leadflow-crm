import { describe, expect, it } from 'vitest'
import { managerWindow } from './HomeBoard'

describe('managerWindow', () => {
  it('maps the page period to the nearest manager window that covers it', () => {
    expect(managerWindow(1)).toBe(7)
    expect(managerWindow(7)).toBe(7)
    expect(managerWindow(8)).toBe(30)
    expect(managerWindow(30)).toBe(30)
    expect(managerWindow(31)).toBe(90)
    expect(managerWindow(90)).toBe(90)
  })
})
