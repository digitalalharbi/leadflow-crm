import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { EmailDeliveryPanel } from './EmailDeliveryPanel'
import type { DeliveryStatusData } from '@/features/emailDeliveries'

const long = 'تقرير الأسبوع لحملة العميل بعنوان طويل جدًا يتجاوز عرض البطاقة على الجوال بكثير حتى يُقطع'

const data: DeliveryStatusData = {
  provider: { key: 'smtp', configured: true, delivers: true, requires: [] },
  providers: [{ key: 'smtp', configured: true, delivers: true, requires: [] }, { key: 'log', configured: true, delivers: false, requires: [] }],
  counts: { failed: 1, delivered: 1 },
  deliveries: [
    { id: 'd1', kind: 'report', to: 'a@example.test', subject: long, provider: 'smtp', status: 'failed', attempts: 2, max_attempts: 3, error: 'تعذّر الاتصال', created_at: null, sent_at: null, next_attempt_at: null, log: [{ attempt: 1, ok: false, retryable: true, error: 'timeout', at: null }] },
    { id: 'd2', kind: 'report', to: 'b@example.test', subject: 'تقرير', provider: 'smtp', status: 'delivered', attempts: 1, max_attempts: 3, error: null, created_at: null, sent_at: null, next_attempt_at: null, log: [] },
  ],
}

vi.mock('@/features/emailDeliveries', async (orig) => ({
  ...(await orig<typeof import('@/features/emailDeliveries')>()),
  useEmailDeliveries: () => ({ data, isError: false, refetch: vi.fn() }),
}))

describe('EmailDeliveryPanel', () => {
  it('draws each delivery as a card in the status tone, with the full subject on hover and a retry only on a failed one', () => {
    renderWithProviders(<EmailDeliveryPanel />)
    expect(screen.getByTestId('delivery-d1')).toHaveAttribute('data-tone', 'bad')
    expect(screen.getByTestId('delivery-d2')).toHaveAttribute('data-tone', 'good')
    expect(screen.getByTestId('delivery-d1').querySelector(`[title="${long}"]`)).not.toBeNull()
    expect(screen.getByTestId('delivery-retry-d1')).toBeInTheDocument()
    expect(screen.queryByTestId('delivery-retry-d2')).toBeNull()
    expect(screen.queryByTestId('delivery-attempts-d1')).toBeNull()
    fireEvent.click(screen.getByTestId('delivery-log-d1'))
    expect(screen.getByTestId('delivery-attempts-d1')).toHaveTextContent('#1')
  })
})
