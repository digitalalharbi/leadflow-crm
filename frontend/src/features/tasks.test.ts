import { beforeEach, describe, expect, it, vi } from 'vitest'

const apiGet = vi.hoisted(() => vi.fn().mockResolvedValue([]))
vi.mock('@/lib/api', async (original) => ({ ...(await original<object>()), apiGet }))

import { fetchTasks } from './tasks'

describe('fetchTasks', () => {
  beforeEach(() => apiGet.mockClear())

  it('sends "mine" as 1: the server refuses the word "true" and the panel would never load', async () => {
    await fetchTasks({ bucket: 'today', mine: true })
    expect(apiGet).toHaveBeenCalledWith('/tasks', { bucket: 'today', mine: 1 })
  })

  it('leaves the flag out when it is not asked for', async () => {
    await fetchTasks({ bucket: 'open', lead: 'x' })
    expect(apiGet.mock.calls[0][1].mine).toBeUndefined()
  })
})
