import { beforeEach, describe, expect, it, vi } from 'vitest'

const apiGet = vi.fn()

vi.mock('@/lib/api', async (original) => ({
  ...(await original<typeof import('@/lib/api')>()),
  apiGet: (...args: unknown[]) => apiGet(...args),
  tokenStorage: { get: () => 'token', set: vi.fn(), clear: vi.fn() },
}))

import { useAuth } from './auth'

describe('restoring the session', () => {
  beforeEach(() => {
    apiGet.mockReset()
  })

  it('sends one /auth/me however many callers ask at once', async () => {
    apiGet.mockResolvedValue({ user: { id: 'u1', role: 'admin' }, branding: null, is_super_admin: false, workspace_language: null, demo_mode: false })

    await Promise.all([useAuth.getState().restore(), useAuth.getState().restore(), useAuth.getState().restore()])

    expect(apiGet).toHaveBeenCalledTimes(1)
    expect(useAuth.getState().status).toBe('authenticated')
  })

  it('asks again later, once the first answer is in', async () => {
    apiGet.mockResolvedValue({ user: { id: 'u1', role: 'admin' }, branding: null, is_super_admin: false, workspace_language: null, demo_mode: false })

    await useAuth.getState().restore()
    await useAuth.getState().restore()

    expect(apiGet).toHaveBeenCalledTimes(2)
  })
})
