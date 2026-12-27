import { fetchChannels } from '@/features/communications'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Sparkles, Zap } from 'lucide-react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { SimulationPanel } from '@/components/automation/SimulationPanel'
import { DryRunPanel } from '@/components/automation/DryRunPanel'
import { RuleFlowBoard } from '@/components/automation/RuleFlowBoard'
import {
  createRule, deleteRule, fetchAutomationSummary, fetchMatchCounts, fetchInsights, fetchRules, fetchSchema, fetchTemplates,
  installTemplate, previewRule, updateRule, type AutomationRule, type HistoryResult,
  duplicateRule, SCHEDULE_TRIGGER,
} from '@/features/automation'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { useIsPhone } from '@/hooks/useIsPhone'
import {
  Button, Card, CardBody, CompactList, Drawer, EmptyState, ErrorState, Modal,
  PageHeader, SkeletonCards, Tabs,
} from '@/components/ui'
import { AutomationActivityChart, ChartLegend, SERIES } from '@/components/charts'
import { AutomationBoard } from '@/components/automation/AutomationBoard'
import { RuleRow, neededServices, ruleState, type Service } from '@/components/automation/RuleRow'
import { TemplateGallery } from '@/components/automation/TemplateGallery'
import { EnableSheet } from '@/components/automation/EnableSheet'
import { ActionHistory } from '@/components/automation/ActionHistory'
import { AgentsPanel, RoutinesPanel, ScoringCard } from '@/components/automation/CentrePanels'
import { RuleEditor } from '@/features/automation/RuleEditor'
import { ContactSequencePanel } from '@/components/automation/ContactSequencePanel'
import { QueryPanel, useStalled } from '@/components/automation/QueryPanel'
import { Hint } from '@/components/boards/Hint'
import { FilterChips } from '@/components/boards/FilterChips'

/**
 * The rules screen.
 *
 * Two things earn their place here over a plain list. The gallery, because a
 * workspace facing an empty form writes nothing and keeps doing the work by
 * hand. And preview, because a rule acts on real customers unattended — being
 * able to see what it would match before switching it on is the difference
 * between a feature people use and one they disable after the first surprise.
 */
const PHONE_RULES = 2

const TABS = ['rules', 'templates', 'history', 'routines', 'agents', 'sequence'] as const

export function AutomationPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [editing, setEditing] = useState<AutomationRule | 'new' | null>(null)
  const [previewing, setPreviewing] = useState<AutomationRule | null>(null)
  const [confirmDelete, setConfirmDelete] = useState<AutomationRule | null>(null)
  // A rule being switched ON waits here: who it reaches now, a dry run, then the last button.
  const [enabling, setEnabling] = useState<AutomationRule | null>(null)

  // The builder's catalogue is needed only once somebody opens the editor.
  const schema = useQuery({ queryKey: ['automation-schema'], queryFn: fetchSchema, enabled: editing !== null })
  // An alert links here with `?tab=history&rule=<id>`: open that rule's history.
  const [params] = useSearchParams()
  const linkedRule = /^[0-9a-f-]{36}$/i.test(params.get('rule') ?? '') ? (params.get('rule') as string) : ''
  const phone = useIsPhone()
  const [tab, setTab] = useState<'rules' | 'templates' | 'history' | 'routines' | 'agents' | 'sequence'>(TABS.find((key) => key === params.get('tab')) ?? 'rules')
  const [days, setDays] = useState(7)
  const [search, setSearch] = useState('')
  // The rules board's one filter: the state a rule is in, or the ready-made ones not installed yet.
  const [stateFilter, setStateFilter] = useState('')
  const [allShown, setAllShown] = useState(false)
  // A home card links here with `?tab=history&result=…&window=7&pending=1`: the list opens already filtered like the count.
  const linkedResult = (['completed', 'waiting', 'failed', 'skipped', 'needs_human', 'recovered'] as const).find((r) => r === params.get('result')) ?? ''
  const [historyResult, setHistoryResult] = useState<HistoryResult | ''>(linkedResult)
  const linkedWindow = Number(params.get('window')) > 0 ? Number(params.get('window')) : 0
  const linkedPending = params.get('pending') === '1'
  const [historyReason, setHistoryReason] = useState('')
  const navigate = useNavigate()
  // Few calls at once: the weak server queues parallel requests, so what sits below the fold waits for what is above it.
  const summary = useQuery({ queryKey: ['automation-summary', days], queryFn: () => fetchAutomationSummary(days) })
  const rules = useQuery({ queryKey: ['automation-rules'], queryFn: fetchRules })
  const aboveFoldDone = !summary.isLoading && !rules.isLoading
  const insights = useQuery({ queryKey: ['automation-insights', days], queryFn: () => fetchInsights(Math.max(7, days)), enabled: aboveFoldDone && tab === 'rules' })
  const templates = useQuery({ queryKey: ['automation-templates'], queryFn: fetchTemplates, enabled: !rules.isLoading && (tab === 'rules' || tab === 'templates') })
  // Which customer channels are connected: a rule that writes to one that is not says so, instead of failing every time.
  const channels = useQuery({ queryKey: ['communications-channels'], queryFn: fetchChannels, enabled: !rules.isLoading && (tab === 'rules' || tab === 'templates'), staleTime: 60_000 })
  // One scan answers every card's "matches now"; it follows the rules so the weak server is not asked twice at once.
  const matchCounts = useQuery({ queryKey: ['automation-match-counts'], queryFn: fetchMatchCounts, enabled: !rules.isLoading && tab === 'rules', staleTime: 60_000 })
  const rulesStalled = useStalled(rules.isLoading)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['automation-rules'] })
    void queryClient.invalidateQueries({ queryKey: ['automation-templates'] })
    void queryClient.invalidateQueries({ queryKey: ['automation-summary'] })
    void queryClient.invalidateQueries({ queryKey: ['automation-match-counts'] })
  }

  const install = useMutation({
    mutationFn: installTemplate,
    onSuccess: () => {
      refresh()
      setStateFilter('')
      // Says "added, switched off" rather than "added": somebody who assumes
      // it is live will not come back to turn it on.
      toast(t('automation.templateInstalled'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const toggle = useMutation({
    mutationFn: ({ rule, enabled }: { rule: AutomationRule; enabled: boolean }) =>
      // Switching ON goes through the enable sheet (who it reaches, the board, a dry run): that is the preview the
      // server asks the admin to have seen. Switching OFF never asks.
      updateRule(rule.id, enabled ? { is_enabled: true, approved_preview: true } : { is_enabled: false }),
    onSuccess: (_result, { enabled }) => {
      setEnabling(null)
      refresh()
      toast(t(enabled ? 'automation.enabled' : 'automation.disabled'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const save = useMutation({
    mutationFn: ({ rule, payload }: { rule: AutomationRule | 'new'; payload: Record<string, unknown> }) =>
      rule === 'new' ? createRule(payload) : updateRule(rule.id, payload),
    onSuccess: () => {
      setEditing(null)
      refresh()
      toast(t('automation.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const remove = useMutation({
    mutationFn: (rule: AutomationRule) => deleteRule(rule.id),
    onSuccess: () => {
      setConfirmDelete(null)
      refresh()
      toast(t('automation.deleted'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const duplicate = useMutation({
    mutationFn: (id: string) => duplicateRule(id),
    onSuccess: (result) => {
      refresh()
      toast(t('automation.duplicated'), 'success')
      // Straight into the copy: duplicating is the first half of editing, and
      // it arrives switched off, so the next thing anybody does is change it.
      setEditing(result.rule)
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const preview = useQuery({
    queryKey: ['automation-preview', previewing?.id],
    queryFn: () => previewRule(previewing!.id),
    enabled: previewing !== null,
  })

  if (rules.isError) {
    return (
      <div className="space-y-6">
        <PageHeader title={t('automation.title')} />
        <ErrorState message={translateError(rules.error)} onRetry={() => void rules.refetch()} />
      </div>
    )
  }

  const uninstalled = (templates.data?.templates ?? []).filter((template) => !template.installed)
  const allRules = rules.data?.rules ?? []
  // Channels that are not connected: the rules that write to them wait and say so, whatever their history reads.
  const notReady: Service[] = channels.data
    ? ([...(channels.data.whatsapp.can_send ? [] : ['whatsapp']), ...(channels.data.email.can_send ? [] : ['email'])] as Service[])
    : []
  const waitingOf = (rule: AutomationRule) => (rule.is_enabled ? neededServices(rule).filter((service) => notReady.includes(service)) : [])
  const counts = { ok: 0, attention: 0, off: 0 }
  for (const rule of allRules) {
    const state = ruleState(rule, waitingOf(rule))
    if (state === 'ok') counts.ok += 1
    else if (state === 'off') counts.off += 1
    else counts.attention += 1
  }
  const view = stateFilter
  const shownRules = allRules.filter((rule) => {
    if (search.trim() !== '' && !rule.name.includes(search.trim())) return false
    const state = ruleState(rule, waitingOf(rule))
    if (view === 'ok') return state === 'ok'
    if (view === 'attention') return state === 'bad' || state === 'hold'
    if (view === 'off') return state === 'off'

    return true
  })

  function drill(target: HistoryResult | 'rules' | 'leads' | '', reason = '') {
    if (target === 'rules') {
      document.querySelector('[data-testid="rules-list"]')?.scrollIntoView({ behavior: 'smooth', block: 'start' })

      return
    }

    if (target === 'leads') {
      navigate('/leads')

      return
    }

    setHistoryResult(target)
    setHistoryReason(reason)
    setTab('history')
  }

  return (
    <div className="space-y-5">
      <LastUpdated at={summary.dataUpdatedAt || undefined} />
      <PageHeader
        title={t('automation.title')}
        subtitle={t('automation.subtitle')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Tabs
              dense
              testId="automation-tabs"
              value={tab}
              onChange={(key) => setTab(key as typeof tab)}
              items={[
                { key: 'rules', label: t('automation.tabs.rules'), count: rules.data?.rules.length },
                { key: 'templates', label: t('automation.tabs.templates'), count: uninstalled.length || undefined },
                { key: 'history', label: t('automation.tabs.history') },
                { key: 'routines', label: t('automation.tabs.routines') },
                { key: 'agents', label: t('automation.tabs.agents') },
                { key: 'sequence', label: t('automation.tabs.sequence') },
              ]}
            />
            <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>
              {t('automation.newRule')}
            </Button>
          </div>
        }
      />

      {tab === 'rules' && (
        <>
          <QueryPanel query={summary} count={4} testId="automation-summary">
            {(data) => (
              <AutomationBoard
                data={data}
                onDrill={drill}
                days={days}
                onDays={setDays}
                activity={
                  insights.data && insights.data.summary.runs > 0 ? (
                    <div data-testid="automation-activity" className="space-y-2">
                      <ChartLegend
                        items={[
                          { key: 'applied', label: t('charts.automation.applied'), color: SERIES[0] },
                          { key: 'skipped', label: t('charts.automation.skipped'), color: SERIES[1] },
                          { key: 'failed', label: t('charts.automation.failed'), color: 'var(--color-status-lost)' },
                        ]}
                      />
                      <AutomationActivityChart days={insights.data.daily} height={phone ? 120 : 190} />
                    </div>
                  ) : undefined
                }
              />
            )}
          </QueryPanel>

          {/* The rules this workspace runs, one line each: the chips are the states. The ready-made rules have their own tab. */}
          <section className="space-y-2" data-testid="rules-board">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <FilterChips
                label={t('automation.rulesTitle')}
                testId="rules-state"
                value={view}
                onChange={setStateFilter}
                allLabel={`${t('automation.ctr.all')} · ${allRules.length}`}
                options={[
                  { key: 'ok', label: `${t('automation.ctr.ok')} · ${counts.ok}`, color: 'var(--color-success)' },
                  { key: 'attention', label: `${t('automation.ctr.attention')} · ${counts.attention}`, color: 'var(--color-warning)' },
                  { key: 'off', label: `${t('automation.ctr.off')} · ${counts.off}`, color: 'var(--color-border-strong)' },
                ]}
              />
              <input
                type="search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder={t('automation.searchRules')}
                className="field !h-10 w-64 max-w-full"
                data-testid="rules-search"
              />
            </div>

            {rulesStalled ? (
              <ErrorState className="py-6" message={t('automation.slow')} onRetry={() => void rules.refetch()} />
            ) : rules.isLoading ? (
              <SkeletonCards count={3} />
            ) : allRules.length === 0 ? (
              <Card>
                <CardBody>
                  <EmptyState
                    icon={<Zap className="size-6" aria-hidden />}
                    title={t('automation.empty.title')}
                    body={t('automation.empty.description')}
                    actions={uninstalled.length > 0 ? <Button size="sm" icon={<Sparkles className="size-3.5" aria-hidden />} onClick={() => setTab('templates')} data-testid="open-templates">{t('automation.tabs.templates')} · {uninstalled.length}</Button> : undefined}
                  />
                </CardBody>
              </Card>
            ) : (
              <CompactList testId="rules-list" label={t('automation.rulesTitle')}>
                <>
                  {shownRules.map((rule, index) => (
                    <RuleRow
                      key={rule.id}
                      rule={rule}
                      className={!allShown && index >= PHONE_RULES ? 'max-sm:hidden' : undefined}
                      match={matchCounts.data?.counts[rule.id] ?? null}
                      waiting={waitingOf(rule)}
                      busy={toggle.isPending && toggle.variables?.rule.id === rule.id}
                      // On passes through the sheet; off is immediate.
                      onToggle={(r) => (r.is_enabled ? toggle.mutate({ rule: r, enabled: false }) : setEnabling(r))}
                      onPreview={setPreviewing}
                      onEdit={setEditing}
                      onDuplicate={(r) => duplicate.mutate(r.id)}
                      onDelete={setConfirmDelete}
                    />
                  ))}
                </>
              </CompactList>
            )}
            {!allShown && shownRules.length > PHONE_RULES && (
              <button type="button" onClick={() => setAllShown(true)} className="pressable min-h-11 w-full rounded-[var(--radius-control)] border border-[var(--color-line)] text-[0.875rem] font-semibold text-[var(--brand)] sm:hidden" data-testid="rules-more">
                {t('boards.more', { count: shownRules.length - PHONE_RULES })}
              </button>
            )}
          </section>

          <ScoringCard />
        </>
      )}

      {tab === 'templates' && (
        templates.isError ? (
          <ErrorState className="py-6" message={translateError(templates.error)} onRetry={() => void templates.refetch()} />
        ) : templates.isLoading ? (
          <SkeletonCards count={3} />
        ) : (
          <TemplateGallery templates={uninstalled} installing={install.isPending ? (install.variables ?? null) : null} notReady={notReady} onInstall={(key) => install.mutate(key)} />
        )
      )}

      {tab === 'history' && <ActionHistory key={`${historyResult}:${historyReason}`} initialResult={historyResult} initialReason={historyReason} initialRule={linkedRule} window={linkedWindow} pending={linkedPending} />}
      {tab === 'routines' && <RoutinesPanel />}
      {tab === 'agents' && <AgentsPanel />}
      {tab === 'sequence' && <ContactSequencePanel />}

      <EnableSheet
        rule={enabling}
        busy={toggle.isPending}
        onCancel={() => setEnabling(null)}
        onEnable={(rule) => toggle.mutate({ rule, enabled: true })}
      />

      {editing && schema.data && (
        <RuleEditor
          rule={editing === 'new' ? null : editing}
          schema={schema.data}
          saving={save.isPending}
          onCancel={() => setEditing(null)}
          onSave={(payload) => save.mutate({ rule: editing, payload })}
        />
      )}

      {/*
        What a rule would do, in a drawer: it is something to read against the
        rule list, and the next question after reading it is almost always about
        the rule beside it.
      */}
      <Drawer
        open={previewing !== null}
        onClose={() => setPreviewing(null)}
        testId="automation-preview-drawer"
        title={t('automation.previewTitle', { name: previewing?.name ?? '' })}
      >
        {previewing && <div className="mb-4"><RuleFlowBoard rule={previewing} testId="preview-board" /></div>}
        {previewing && previewing.trigger !== SCHEDULE_TRIGGER && <div className="mb-4 border-b border-[var(--color-border)] pb-4"><DryRunPanel key={previewing.id} rule={previewing} /></div>}
        {preview.isLoading ? (
          <SkeletonCards count={1} />
        ) : preview.data ? (
          <div className="space-y-3" data-testid="preview-result">
            <p className="t-body">
              {t('automation.previewMatched', { count: preview.data.would_match })}{' '}
              {t('automation.previewSampled', { count: preview.data.sampled })}
            </p>
            {preview.data.examples.length > 0 && (
              <ul className="space-y-1">
                {preview.data.examples.map((example) => (
                  <li key={example.id} className="t-caption">
                    {example.full_name}
                  </li>
                ))}
              </ul>
            )}
            <Hint text={t('automation.previewNote')} />
          </div>
        ) : preview.isError ? (
          <ErrorState className="py-6" message={translateError(preview.error)} onRetry={() => void preview.refetch()} />
        ) : null}
        {previewing && previewing.trigger !== SCHEDULE_TRIGGER && <div className="mt-5 border-t border-[var(--color-border)] pt-4"><SimulationPanel ruleId={previewing.id} /></div>}
      </Drawer>

      <Modal
        open={confirmDelete !== null}
        onClose={() => setConfirmDelete(null)}
        title={t('automation.deleteTitle')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setConfirmDelete(null)}>
              {t('common.cancel')}
            </Button>
            <Button
              variant="danger"
              loading={remove.isPending}
              onClick={() => confirmDelete && remove.mutate(confirmDelete)}
            >
              {t('automation.delete')}
            </Button>
          </>
        }
      >
        <p className="t-body">{t('automation.deleteBody', { name: confirmDelete?.name ?? '' })}</p>
      </Modal>
    </div>
  )
}
