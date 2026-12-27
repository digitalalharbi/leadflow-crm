import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen, waitFor } from '@testing-library/react'
import { QuickStageSheet } from './QuickStageSheet'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

vi.mock('@/features/leads', () => ({ changeLeadStatus: vi.fn().mockResolvedValue({ lead: {} }), fetchLostReasons: vi.fn().mockResolvedValue([]) }))
const { changeLeadStatus } = await import('@/features/leads')

const open = () => renderWithProviders(<QuickStageSheet leadId="l1" name="عميل" current="contacted" open onClose={() => {}} />)

describe('QuickStageSheet decision reason', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.mocked(changeLeadStatus).mockClear() })

  it('offers ready reasons and a short note for the stages a manager asks about, with no dropdown', async () => {
    open()
    fireEvent.click(await screen.findByRole('radio', { name: 'موعد' }))
    expect(await screen.findByTestId('quick-why')).toBeTruthy()
    expect(document.querySelector('select')).toBeNull()
    fireEvent.click(screen.getByRole('radio', { name: 'طلب زيارة' }))
    fireEvent.change(screen.getByTestId('quick-why-note'), { target: { value: 'الخميس' } })
    fireEvent.click(screen.getByTestId('stage-apply'))
    await waitFor(() => expect(changeLeadStatus).toHaveBeenCalledWith('l1', 'appointment', { decision_reason: 'طلب زيارة — الخميس' }))
  })

  it('does not block the move when no reason is given, and sends none', async () => {
    open()
    fireEvent.click(await screen.findByRole('radio', { name: 'تم البيع' }))
    fireEvent.click(screen.getByTestId('stage-apply'))
    await waitFor(() => expect(changeLeadStatus).toHaveBeenCalledWith('l1', 'won', undefined))
  })

  it('does not ask for a reason on the other stages', async () => {
    open()
    fireEvent.click(await screen.findByRole('radio', { name: 'تم التواصل' }))
    expect(screen.queryByTestId('quick-why')).toBeNull()
  })
})
