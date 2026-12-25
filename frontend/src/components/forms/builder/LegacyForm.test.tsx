import { describe, expect, it, vi, beforeAll } from 'vitest'
import { screen } from '@testing-library/react'
import { DesignPanel } from './DesignPanel'
import { ThanksPanel } from './ThanksPanel'
import { renderWithProviders } from '@/test/utils'
import { withDesign, withSettings, DEFAULT_DESIGN, type FormDesign, type FormSettings } from '@/features/hub'
import i18n from '@/i18n'

describe('a form saved before the design and the thanks step existed', () => {
  beforeAll(async () => { await i18n.changeLanguage('ar') })

  it('the design panel opens on defaults when the design is empty or has a colour that is gone', () => {
    const legacy = { header: {}, style: { primary: 'chartreuse' } } as unknown as FormDesign
    renderWithProviders(<DesignPanel design={legacy} logoUrl={null} imageUrl={null} onDesign={vi.fn()} onLogo={vi.fn()} onImage={vi.fn()} />)

    expect(screen.getByTestId('design-panel')).toBeInTheDocument()
    expect(screen.getByTestId('design-primary-emerald')).toHaveAttribute('aria-checked', 'true')
    expect(screen.getByTestId('design-price')).toHaveValue(null)
    expect(screen.getByTestId('design-panel').textContent).not.toMatch(/NaN|undefined|null/)
  })

  it('the design panel survives no design at all', () => {
    renderWithProviders(<DesignPanel design={undefined as unknown as FormDesign} logoUrl={null} imageUrl={null} onDesign={vi.fn()} onLogo={vi.fn()} onImage={vi.fn()} />)
    expect(screen.getByTestId('header-layouts')).toBeInTheDocument()
  })

  it('the thanks panel opens with no thanks block, and a bad delay reads as the default, never NaN', () => {
    const none = {} as unknown as FormSettings
    const { unmount } = renderWithProviders(<ThanksPanel title="" message="" settings={none} onTitle={vi.fn()} onMessage={vi.fn()} onSettings={vi.fn()} />)
    expect(screen.getByTestId('thanks-delay')).toHaveValue(5)
    expect(screen.getByTestId('thanks-add-action')).toBeEnabled()
    unmount()

    const bad = { thanks: { actions: null, redirect_url: null, redirect_delay: 'abc' } } as unknown as FormSettings
    renderWithProviders(<ThanksPanel title="" message="" settings={bad} onTitle={vi.fn()} onMessage={vi.fn()} onSettings={vi.fn()} />)
    expect(screen.getByTestId('thanks-delay')).toHaveValue(5)
  })

  it('the defaults keep what a form already had', () => {
    expect(withDesign(null)).toEqual(DEFAULT_DESIGN)
    expect(withDesign({ style: { primary: 'rose' } as FormDesign['style'] }).style.primary).toBe('rose')
    const s = withSettings({ mode: 'multi', thanks: { actions: [{ type: 'call', label: 'x', value: '1' }], redirect_url: 'https://a.sa', redirect_delay: 0 } } as Partial<FormSettings>)
    expect(s.mode).toBe('multi')
    expect(s.thanks.redirect_delay).toBe(0)
    expect(s.thanks.actions).toHaveLength(1)
    expect(s.signals).toEqual([])
  })
})
