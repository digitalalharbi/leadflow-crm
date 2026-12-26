import { describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import '@/i18n'
import { DecisionCard } from '@/components/ui'

/*
 * Usage, the one story every lane copies:
 *
 *   <DecisionCard
 *     title="عملاء ينتظرون أول تواصل"
 *     what="820 عميل تجاوزوا هدف الرد"
 *     why="أقدمهم منتظر من 9 أيام ولا مندوب مسؤول عنهم"
 *     action={{ label: 'وزّعهم', href: '/leads?view=awaiting_contact' }}
 *     owner="مدير المبيعات"
 *     impact={{ before: '820', after: '640', status: 'improved' }}
 *     severity="critical"
 *   />
 */
const story = {
  title: 'عملاء ينتظرون أول تواصل',
  what: '820 عميل تجاوزوا هدف الرد',
  why: 'أقدمهم منتظر من 9 أيام',
  owner: 'مدير المبيعات',
  impact: { before: '820', after: '640', status: 'improved' as const },
  severity: 'critical' as const,
}

describe('DecisionCard', () => {
  it('answers what, why, who and whether it worked, and the action opens its list', () => {
    render(<MemoryRouter><DecisionCard {...story} action={{ label: 'وزّعهم', href: '/leads?view=awaiting_contact' }} /></MemoryRouter>)
    expect(screen.getByTestId('decision-card')).toHaveAttribute('data-severity', 'critical')
    expect(screen.getByTestId('decision-what')).toHaveTextContent('820 عميل')
    expect(screen.getByTestId('decision-why')).toHaveTextContent('9 أيام')
    expect(screen.getByTestId('decision-owner')).toHaveTextContent('مدير المبيعات')
    expect(screen.getByTestId('decision-impact')).toHaveAttribute('data-status', 'improved')
    expect(screen.getByTestId('decision-impact')).toHaveTextContent('820 → 640')
    expect(screen.getByTestId('decision-action')).toHaveAttribute('href', '/leads?view=awaiting_contact')
  })

  it('onRun makes the action a button that does the step', () => {
    const onRun = vi.fn()
    render(<MemoryRouter><DecisionCard title="x" action={{ label: 'نفّذ', onRun }} /></MemoryRouter>)
    fireEvent.click(screen.getByRole('button', { name: /نفّذ/ }))
    expect(onRun).toHaveBeenCalledTimes(1)
  })

  it('draws no control when the action has nothing to run, and no owner or impact when none is given', () => {
    render(<MemoryRouter><DecisionCard title="x" what="y" action={{ label: 'بلا وجهة' }} /></MemoryRouter>)
    expect(screen.queryByTestId('decision-action')).toBeNull()
    expect(screen.queryByTestId('decision-owner')).toBeNull()
    expect(screen.queryByTestId('decision-impact')).toBeNull()
    expect(screen.queryByTestId('decision-why')).toBeNull()
  })

  it('a missing figure is a dash, never zero, and an unmeasured impact says so', () => {
    render(<MemoryRouter><DecisionCard title="x" impact={{ before: null, status: 'unknown' }} /></MemoryRouter>)
    expect(screen.getByTestId('decision-impact')).toHaveTextContent('— → —')
    expect(screen.getByTestId('decision-impact')).toHaveAttribute('data-status', 'unknown')
  })

  it('dense keeps what, why, owner, impact and a real action, with the action as an icon that still has its name', () => {
    render(<MemoryRouter><DecisionCard dense testId="d" title="عملاء بلا متابعة" what={<b>30</b>} why="ما أحد تواصل معهم" owner="المندوب" impact={{ before: 30, after: 20, status: 'improved' }} action={{ label: 'افتح القائمة', href: '/leads' }} /></MemoryRouter>)
    expect(screen.getByTestId('d-what')).toHaveTextContent('30')
    expect(screen.getByTestId('d-why')).toHaveTextContent('ما أحد تواصل معهم')
    expect(screen.getByTestId('d-owner')).toHaveTextContent('المندوب')
    expect(screen.getByTestId('d-impact')).toHaveAttribute('data-status', 'improved')
    expect(screen.getByTestId('d-action')).toHaveAttribute('href', '/leads')
    expect(screen.getByTestId('d-action')).toHaveAccessibleName('افتح القائمة')
  })
})
