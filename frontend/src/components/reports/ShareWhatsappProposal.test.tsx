import { describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import i18n from '@/i18n'
import { renderWithProviders } from '@/test/utils'
import type { ReportShare } from '@/features/reportShares'
import { ShareWhatsappProposal } from './ShareWhatsappProposal'

const { fetchLeads, fetchShareProposals, proposeShareOnWhatsapp } = vi.hoisted(() => ({
  fetchLeads: vi.fn(() => Promise.resolve({ data: [{ id: 'lead-1', full_name: 'عميل تجريبي' }], meta: undefined })),
  fetchShareProposals: vi.fn(() => Promise.resolve({ proposals: [
    { id: 'p1', lead: { id: 'lead-1', name: 'عميل تجريبي' }, state: 'awaiting', at: null },
    { id: 'p2', lead: { id: 'lead-2', name: 'عميل آخر' }, state: 'sent', at: null },
  ] })),
  proposeShareOnWhatsapp: vi.fn(() => Promise.resolve({ proposal: { id: 'p1', result: 'needs_human', created: true } })),
}))
vi.mock('@/features/leads', async (orig) => ({ ...(await orig<typeof import('@/features/leads')>()), fetchLeads }))
vi.mock('@/features/reportWhatsapp', () => ({ fetchShareProposals, proposeShareOnWhatsapp }))

describe('share on WhatsApp is a proposal', () => {
  it('picking a customer only proposes, and each proposal shows where it stands', async () => {
    await i18n.changeLanguage('ar')
    renderWithProviders(<ShareWhatsappProposal share={{ id: 'sh1', name: 'تقرير' } as ReportShare} onClose={() => {}} />)

    await waitFor(() => expect(screen.getByTestId('share-wa-p1').getAttribute('data-state')).toBe('awaiting'))
    expect(screen.getByTestId('share-wa-p2').getAttribute('data-state')).toBe('sent')

    fireEvent.change(screen.getByTestId('share-wa-search'), { target: { value: 'عميل' } })
    fireEvent.click(await screen.findByTestId('share-wa-pick-lead-1'))
    await waitFor(() => expect(proposeShareOnWhatsapp).toHaveBeenCalledWith('sh1', 'lead-1'))
  })
})
