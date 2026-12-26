import { beforeEach, describe, expect, it, vi } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { renderWithProviders } from '@/test/utils'
import { BriefingsPanel } from './BriefingsPanel'

const risk = {
  agent: 'lost_risk', uses_ai: false, basis: 'rules', scope: 'workspace', open: 40, generated_at: '2026-12-26T00:00:00Z',
  findings: [{
    metric: 'hot_unassigned', count: 7, share_of_open: 17.5, why: '7 عميل حار ما له مندوب',
    scopes: [{ kind: 'source', ref: 'snapchat', label: 'snapchat', count: 4, list: '/leads?view=hot_unassigned&platform[]=snap' }, { kind: 'campaign', ref: 'c-1', label: 'حملة أولى', count: 3, list: '/leads?view=hot_unassigned&campaign_id=c-1' }],
    evidence: [{ id: 'l1', name: 'سلمان', project: null, temperature: 'hot', days_idle: 3 }],
    proposal: { signal_kind: 'agent', signal_ref: 'lost_risk:hot_unassigned', action: 'assign_leads', owner_role: 'manager', metric: 'hot_unassigned', sensitive: false },
  }],
}
const today = { agent: 'today_priorities', uses_ai: false, counts: { total: 9 }, truncated: false, generated_at: '2026-12-26T00:00:00Z', items: [{ id: 'l2', name: 'نورة', project: null, kind: 'reply', temperature: null, due_at: null, minutes_left: null, why: 'العميل كتب وينتظر ردًا.' }] }

const conv = { agent: 'conversion', uses_ai: true, total: 10, biggest_leak: 'reached', generated_at: 'x', steps: [{ step: 'attempted', count: 8, from: 'total', rate: 80, lost: 2 }, { step: 'reached', count: 3, from: 'attempted', rate: 37.5, lost: 5 }], ai: { state: 'used', explanation: 'التسرّب عند الوصول للعميل.', confidence: 'low', sources: [{ rule: 'reached', count: 3, list: null }] } }

function mount(role: string) {
  useAuth.setState({ user: { id: 1, role } as never })
  vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.endsWith('lost-risk') ? { briefing: risk } : url.endsWith('conversion') ? { briefing: conv } : { briefing: today }) as never)
  const post = vi.spyOn(api, 'apiPost').mockResolvedValue({} as never)
  renderWithProviders(<BriefingsPanel />)

  return post
}

describe('BriefingsPanel', () => {
  it('shows the model explanation with its confidence and where the numbers come from', async () => {
    useAuth.setState({ user: { id: 1, role: 'admin' } as never })
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.endsWith('conversion') ? { briefing: conv } : url.endsWith('lost-risk')
      ? { briefing: { ...risk, uses_ai: true, basis: 'rules+model', ai: { state: 'used', model: 'm', explanation: 'الحار بلا مندوب أهم.', confidence: 'medium', sources: [{ rule: 'hot_unassigned', count: 7, list: '/leads?view=hot_unassigned' }] } } }
      : { briefing: today }) as never)
    renderWithProviders(<BriefingsPanel />)

    expect(await screen.findByTestId('briefing-ai')).toHaveTextContent('الحار بلا مندوب أهم.')
    expect(screen.getByTestId('briefing-ai-confidence')).toHaveTextContent('ثقة متوسطة')
    expect(screen.getByTestId('briefing-ai-sources').querySelector('a')?.getAttribute('href')).toBe('/leads?view=hot_unassigned')
    expect(screen.getByTestId('briefing-rules-note').getAttribute('aria-label')).toMatch(/نموذج ذكاء اصطناعي/)
  })

  it('shows the funnel with the biggest leak marked and its explanation', async () => {
    mount('admin')
    expect(await screen.findByTestId('conversion-ai')).toHaveTextContent('التسرّب عند الوصول')
    expect(screen.getByTestId('step-reached').getAttribute('data-leak')).toBe('true')
    expect(screen.getByTestId('step-attempted').getAttribute('data-leak')).toBe('false')
    expect(screen.getByTestId('step-reached')).toHaveTextContent('37.5%')
  })

  it('shows no model block when the model is not available', async () => {
    mount('admin')
    await screen.findByTestId('risk-hot_unassigned-what')
    expect(screen.queryByTestId('briefing-ai')).toBeNull()
  })

  beforeEach(async () => {
    vi.restoreAllMocks()
    await i18n.changeLanguage('ar')
  })

  it('shows each finding with its numbers and evidence, and says it uses no model', async () => {
    mount('admin')

    expect(await screen.findByTestId('risk-hot_unassigned-what')).toHaveTextContent('7 عميل حار')
    expect(screen.getByTestId('risk-hot_unassigned-why')).toHaveTextContent('سلمان')
    expect(screen.getByTestId('briefing-rules-note').getAttribute('aria-label')).toMatch(/بدون نموذج/)
    expect(await screen.findByTestId('today-l2-what')).toHaveTextContent('ينتظر ردًا')
    expect(screen.getByText(/تعرض 1 من 9/)).toBeTruthy()
  })

  it('files the proposal for the team, and sends nothing else', async () => {
    const post = mount('admin')
    await userEvent.click(await screen.findByTestId('risk-hot_unassigned-action'))

    await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
    expect(post).toHaveBeenCalledWith('/recommended-actions', expect.objectContaining({ signal_kind: 'agent', metric: 'hot_unassigned', action: 'assign_leads', reason: '7 عميل حار ما له مندوب' }))
  })

  it('files on the chosen source and measures there; a rep gets that scope as a list that opens the same leads', async () => {
    const post = mount('admin')
    await userEvent.click(await screen.findByTestId('risk-hot_unassigned-scope-source'))
    await userEvent.click(screen.getByTestId('risk-hot_unassigned-action'))

    await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
    expect(post).toHaveBeenCalledWith('/recommended-actions', expect.objectContaining({ metric: 'hot_unassigned', scope_kind: 'source', scope_ref: 'snapchat' }))
  })

  it('without a chosen part nothing is scoped', async () => {
    const post = mount('admin')
    await userEvent.click(await screen.findByTestId('risk-hot_unassigned-action'))

    await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
    expect(post.mock.calls[0]?.[1]).not.toHaveProperty('scope_kind')
  })

  it('a rep opens the scoped list behind the chip', async () => {
    mount('sales')
    await userEvent.click(await screen.findByTestId('risk-hot_unassigned-scope-campaign'))

    expect(screen.getByTestId('risk-hot_unassigned-action').getAttribute('href')).toBe('/leads?view=hot_unassigned&campaign_id=c-1')
  })

  it('on a phone every decision stays: one dense row each, the figure and the action in view, today cut to three until opened', async () => {
    const many = { ...today, items: ['a', 'b', 'c', 'd', 'e'].map((id) => ({ ...today.items[0], id, name: `عميل ${id}`, why: 'ينتظر ردًا' })) }
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: true, media: q, addEventListener: () => undefined, removeEventListener: () => undefined }))
    useAuth.setState({ user: { id: 1, role: 'admin' } as never })
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.endsWith('lost-risk') ? { briefing: risk } : url.endsWith('conversion') ? { briefing: conv } : { briefing: many }) as never)
    vi.spyOn(api, 'apiPost').mockResolvedValue({} as never)
    renderWithProviders(<BriefingsPanel />)

    expect(await screen.findByTestId('risk-hot_unassigned-what')).toHaveTextContent('7')
    expect(screen.getByTestId('risk-hot_unassigned-action')).toBeTruthy()
    expect(screen.getByTestId('risk-hot_unassigned-why')).toHaveTextContent('7 عميل حار')
    expect(await screen.findByTestId('today-a-action')).toBeTruthy()
    expect(screen.queryByTestId('today-d')).toBeNull()
    expect(screen.getByText(/تعرض 5 من 9/)).toBeTruthy()

    await userEvent.click(screen.getByTestId('today-toggle'))
    expect(await screen.findByTestId('today-e')).toBeTruthy()
    vi.unstubAllGlobals()
  })
  
  it('offers the list, not the filing, to a seat that sees every lead but lacks the analytics screen or is external', async () => {
    for (const user of [{ id: 1, role: 'marketing_manager', permissions: ['leads.view'] }, { id: 1, role: 'client_viewer', permissions: ['analytics.view'], external: true }]) {
      useAuth.setState({ user: user as never })
      vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url.endsWith('lost-risk') ? { briefing: risk } : url.endsWith('conversion') ? { briefing: conv } : { briefing: today }) as never)
      const post = vi.spyOn(api, 'apiPost').mockResolvedValue({} as never)
      const view = renderWithProviders(<BriefingsPanel />)

      expect((await screen.findByTestId('risk-hot_unassigned-action')).getAttribute('href')).toBe('/leads?view=hot_unassigned')
      expect(post).not.toHaveBeenCalled()
      view.unmount()
      vi.restoreAllMocks()
    }
  })

  it('offers a rep the list to open instead of filing', async () => {
    const post = mount('sales')

    expect((await screen.findByTestId('risk-hot_unassigned-action')).getAttribute('href')).toBe('/leads?view=hot_unassigned')
    expect(post).not.toHaveBeenCalled()
  })

  it('names what a finding counts from the KPI registry, with an icon and a tooltip', async () => {
    useAuth.setState({ user: { id: 1, role: 'manager', permissions: ['leads.view', 'analytics.view'] } as never })
    vi.spyOn(api, 'apiGet').mockImplementation(async (url: string) => (url === '/kpis'
      ? { kpis: [{ key: 'hot_unassigned', label: 'ساخن بلا مسؤول', formula: 'ساخن ولا مالك له', source: 'LeadCounters::hot_unassigned', href: '/leads?view=hot_unassigned', count: 7 }] }
      : url.endsWith('lost-risk') ? { briefing: risk } : url.endsWith('conversion') ? { briefing: conv } : { briefing: today }) as never)
    renderWithProviders(<BriefingsPanel />)

    expect(await screen.findByTestId('kpi-hint-hot_unassigned')).toHaveAttribute('aria-label', 'ساخن ولا مالك له')
  })
})
