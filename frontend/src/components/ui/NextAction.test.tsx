import { describe, expect, it, vi } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import '@/i18n'
import { NextAction } from './NextAction'

const call = { action: 'call_now', urgency: 'critical', reason: 'ينتظر من 40 دقيقة' }

describe('NextAction', () => {
  it('draws nothing when there is nothing to do', () => {
    const { container } = render(<NextAction action={{ action: 'wait', urgency: 'low', reason: 'x' }} />)
    expect(container).toBeEmptyDOMElement()
    const none = render(<NextAction action={{ action: 'none', urgency: 'none', reason: 'x' }} variant="row" />)
    expect(none.container).toBeEmptyDOMElement()
    expect(render(<NextAction action={undefined} />).container).toBeEmptyDOMElement()
  })

  it('the banner is the control: clicking it does the suggested step and the reason stays visible', () => {
    const onAct = vi.fn()
    render(<NextAction action={call} onAct={onAct} />)
    expect(screen.getByText(call.reason)).toBeInTheDocument()
    fireEvent.click(screen.getByTestId('next-best-action'))
    expect(onAct).toHaveBeenCalledWith('call_now')
    expect(screen.getByTestId('next-best-action')).toHaveAttribute('data-urgency', 'critical')
  })

  it('the row links to where the step is done', () => {
    render(<MemoryRouter><NextAction action={call} variant="row" href="/leads/abc" testId="home-next" /></MemoryRouter>)
    expect(screen.getByTestId('home-next')).toHaveAttribute('href', '/leads/abc')
    expect(screen.getByText(call.reason)).toBeInTheDocument()
  })

  it('the chip keeps the reason as its tooltip, not as text', () => {
    render(<NextAction action={call} variant="chip" />)
    expect(screen.getByTestId('next-action')).toHaveAttribute('title', call.reason)
  })
})
