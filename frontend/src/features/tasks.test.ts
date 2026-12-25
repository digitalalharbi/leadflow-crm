import { describe, expect, it } from 'vitest'
import { taskQuery } from './tasks'

describe('taskQuery', () => {
  it('sends mine as 1 or 0, which the server accepts, never as the word true', () => {
    expect(taskQuery({ bucket: 'today', mine: true })).toEqual({ bucket: 'today', mine: 1 })
    expect(taskQuery({ bucket: 'overdue', mine: false }).mine).toBe(0)
  })

  it('leaves mine out when it was not asked for', () => {
    expect(taskQuery({ lead: 'x', bucket: 'open' }).mine).toBeUndefined()
  })
})
