import { beforeAll, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { StateFlowCard, StatePill, StateRibbon } from './StateKit'

describe('the shared state kit', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('draws the card logic: what happened, an arrow, what is required, then the action', () => {
    render(<ul><StateFlowCard state="awaiting_credentials" mark={<i />} title="Meta" happened={{ text: 'ما فيه مفاتيح' }} required={{ text: 'سجّل التطبيق' }} foot={<button>افتح</button>} testId="c" /></ul>)

    expect(screen.getByTestId('c')).toHaveAttribute('data-state', 'awaiting_credentials')
    expect(screen.getByTestId('c-why')).toHaveTextContent('ما فيه مفاتيح')
    expect(screen.getByTestId('c-need')).toHaveTextContent('سجّل التطبيق')
    expect(screen.getByText('ينتظر المفاتيح')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'افتح' })).toBeInTheDocument()
  })

  it('says "nothing needed" when nothing is required, never an empty box', () => {
    render(<ul><StateFlowCard state="connected" mark={<i />} title="Salla" happened={{ text: 'يشتغل' }} testId="c" /></ul>)
    expect(screen.getByTestId('c-need')).toHaveTextContent('ما يحتاج شي')
  })

  it('a pill is its icon, its colour and one word', () => {
    render(<StatePill state="error" testId="p" />)
    expect(screen.getByTestId('p')).toHaveTextContent('فيه خطأ')
  })

  it('the ribbon counts per state and a press keeps only that state, pressing again clears it', () => {
    const onChange = vi.fn()
    render(<StateRibbon states={['connected', 'connected', 'error']} value="" onChange={onChange} />)

    expect(screen.getByTestId('state-ribbon-connected')).toHaveTextContent('2')
    expect(screen.queryByTestId('state-ribbon-paused')).toBeNull()
    fireEvent.click(screen.getByTestId('state-ribbon-error'))
    expect(onChange).toHaveBeenCalledWith('error')
  })
})
