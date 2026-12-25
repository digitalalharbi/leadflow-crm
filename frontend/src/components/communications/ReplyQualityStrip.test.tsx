import { beforeAll, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import i18n from '@/i18n'
import { ReplyQualityStrip } from './ReplyQualityStrip'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/lib/api', () => ({ apiGet: (...a: unknown[]) => get(...a) }))
beforeAll(async () => { await i18n.changeLanguage('ar') })

const wrap = () => render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><ReplyQualityStrip /></MemoryRouter></QueryClientProvider>)

describe('ReplyQualityStrip', () => {
  it('shows the reply rate, the first reply and who is waiting, each opening its list', async () => {
    get.mockResolvedValue({
      period: { from: '2026-12-01', to: '2026-12-25' },
      metrics: {
        reply_rate: { value: 30, numerator: 12, denominator: 40, sample: 40, reason: null, window_days: 7 },
        first_reply_minutes: { median: 25, p90: 300, sample: 12, reason: null },
        unanswered: { count: 28, denominator: 40, sample: 40 },
      },
    })
    wrap()
    expect(await screen.findByTestId('metric-rq-rate')).toHaveTextContent('30')
    expect(screen.getByTestId('metric-rq-rate').getAttribute('href')).toContain('contact=cohort_replied')
    expect(screen.getByTestId('metric-rq-first')).toHaveTextContent('25')
    expect(screen.getByTestId('metric-rq-wait').getAttribute('href')).toContain('contact=cohort_unanswered')
  })

  it('is a dash, never a zero, when nobody has been written to, and absent when the person may not read reports', async () => {
    get.mockResolvedValue({
      period: { from: '2026-12-01', to: '2026-12-25' },
      metrics: {
        reply_rate: { value: null, numerator: 0, denominator: 0, sample: 0, reason: 'no_contacted_leads', window_days: 7 },
        first_reply_minutes: { median: null, p90: null, sample: 0, reason: 'no_replies' },
        unanswered: { count: 0, denominator: 0, sample: 0 },
      },
    })
    const first = wrap()
    expect(await screen.findByTestId('metric-rq-rate')).toHaveTextContent('—')
    expect(screen.getByTestId('metric-rq-wait')).toHaveTextContent('—')
    first.unmount()

    get.mockRejectedValue(new Error('403'))
    wrap()
    await new Promise((r) => setTimeout(r, 50))
    expect(screen.queryByTestId('reply-quality')).toBeNull()
  })
})
