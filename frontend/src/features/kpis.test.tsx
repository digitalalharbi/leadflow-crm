import { beforeEach, describe, expect, it, vi } from 'vitest'
import { renderHook, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'

const apiGet = vi.fn(() => Promise.resolve({ kpis: [{ key: 'hot', label: 'ساخن', formula: 'x', source: 's', href: '/leads?view=hot', count: 1 }] }))
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => apiGet(...(a as [])) }))

import { useKpis } from './kpis'
import { useAuth } from '@/stores/auth'

const wrap = ({ children }: { children: ReactNode }) => <QueryClientProvider client={new QueryClient()}>{children}</QueryClientProvider>

describe('useKpis', () => {
  beforeEach(() => apiGet.mockClear())

  it('never asks the server for the registry when the role lacks analytics', async () => {
    useAuth.setState({ user: { id: 'b', role: 'broker_viewer', name: 'B', permissions: ['leads.view'] } as never })
    const { result } = renderHook(() => useKpis(), { wrapper: wrap })
    await new Promise((r) => setTimeout(r, 30))
    expect(apiGet).not.toHaveBeenCalled()
    expect(result.current).toEqual({})
  })

  it('reads it for a role that holds analytics', async () => {
    useAuth.setState({ user: { id: 'm', role: 'manager', name: 'M', permissions: ['leads.view', 'analytics.view'] } as never })
    const { result } = renderHook(() => useKpis(), { wrapper: wrap })
    await waitFor(() => expect(result.current.hot?.href).toBe('/leads?view=hot'))
  })
})
