import { useEffect, useState, type FormEvent } from 'react'
import { Hint } from '@/components/boards/Hint'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing, Globe, Image as ImageIcon, LifeBuoy, Ban, ListPlus, CreditCard, Clock, Gauge, ListChecks, Mail, Palette, Plus, ShieldCheck, SlidersHorizontal, Target, UserCheck, Users as UsersIcon, KeyRound, ArrowRight, Lock } from 'lucide-react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BillingPanel } from '@/components/billing/BillingPanel'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { fetchQualificationRules } from '@/features/qualification'
import { fetchAnomalySettings } from '@/features/anomalySettings'
import { fetchSelfApproval } from '@/features/selfApproval'
import { can, useAuth, useEntitled } from '@/stores/auth'
import type { Thresholds } from '@/features/automation'
import { useUi } from '@/stores/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { SettingsHome, type HomeCard, type SettingsGroup } from '@/components/settings/SettingsHome'
import { SetupCheck } from '@/components/onboarding/SetupCheck'
import { AnomalySettingsPanel } from '@/components/settings/AnomalySettingsPanel'
import { EmailDeliveryPanel } from '@/components/settings/EmailDeliveryPanel'
import { QualificationRulesPanel } from '@/components/settings/QualificationRulesPanel'
import { InboundSilenceCard } from '@/components/settings/InboundSilenceCard'
import { SelfApprovalPanel } from '@/components/settings/SelfApprovalPanel'
import { PrivacyTab } from '@/components/settings/PrivacyTab'
import { SlaRulesCard } from '@/components/settings/SlaRulesCard'
import { StageLabelsCard } from '@/components/settings/StageLabelsCard'
import { useApiError } from '@/hooks/useApiError'
import { TIMEZONES } from '@/lib/locales'
import {
  BoardCard, BoardGrid, Button, Card, CardBody, CardHeader, CompactList, CompactRow, ErrorState, Input, Modal,
  PageHeader, ChoiceSelect, Skeleton, Textarea,
} from '@/components/ui'
import type { Branding, CustomField, LostReason, TenantSettings } from '@/types/api'
import { cn } from '@/lib/cn'

interface SettingsResponse {
  branding: Branding
  settings: TenantSettings
  thresholds?: Thresholds
  subscription: { plan: string; status: string; trial_ends_at: string | null; subscription_ends_at: string | null }
  lost_reasons: LostReason[]
  custom_fields: CustomField[]
}

const SUB_TONE: Record<string, HomeCard['status']['tone']> = {
  active: 'success', trialing: 'info', past_due: 'warning', suspended: 'danger', cancelled: 'danger', trial_expired: 'danger', expired: 'danger', disabled: 'danger',
}

type Tab = 'general' | 'branding' | 'leads' | 'scoring' | 'qualify' | 'alerts' | 'approvals' | 'delivery' | 'privacy' | 'subscription'


/**
 * The week, in ISO numbers because `Carbon::dayOfWeekIso` is what reads them on
 * the other side. Sunday is 7 and starts the list, which is the week here and
 * the easiest thing to get wrong.
 */
const WEEK = [
  { iso: 7, key: 'sun' },
  { iso: 1, key: 'mon' },
  { iso: 2, key: 'tue' },
  { iso: 3, key: 'wed' },
  { iso: 4, key: 'thu' },
  { iso: 5, key: 'fri' },
  { iso: 6, key: 'sat' },
] as const

export function SettingsPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const setBranding = useAuth((s) => s.setBranding)
  const brandingOn = useEntitled('custom_branding')
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  // The board is the home; a section opens from it and the address remembers which, so a reload
  // or a shared link lands in the same place.
  const asked = params.get('s')
  const setTab = (next: Tab | null) => setParams(next ? { s: next } : {}, { replace: false })

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['settings'],
    queryFn: () => apiGet<SettingsResponse>('/settings'),
  })

  const canManage = can.manageTenant(user)
  // Light status reads for the home cards only; a failed read leaves the dash, never a made-up value.
  const onHome = asked === null || !canManage
  const rulesQ = useQuery({ queryKey: ['settings-home', 'qualification'], queryFn: fetchQualificationRules, enabled: canManage && onHome })
  const alertsQ = useQuery({ queryKey: ['settings-home', 'alerts'], queryFn: () => fetchAnomalySettings(), enabled: canManage && onHome })
  const approvalQ = useQuery({ queryKey: ['settings-home', 'approvals'], queryFn: () => fetchSelfApproval(), enabled: canManage && onHome })
  const tabs: Tab[] = canManage
    ? ['general', 'branding', 'leads', 'scoring', 'qualify', 'alerts', 'approvals', 'delivery', 'privacy', 'subscription']
    : ['subscription']
  const tab: Tab | null = tabs.includes(asked as Tab) ? (asked as Tab) : null


  const session = useAuth((s) => s.subscription)
  const dash = '—'
  const GROUP: Record<Tab, SettingsGroup> = {
    general: 'workspace', branding: 'workspace', privacy: 'workspace',
    leads: 'leads', scoring: 'leads', qualify: 'leads',
    alerts: 'messaging', delivery: 'messaging', approvals: 'messaging',
    subscription: 'account',
  }
  const cardOf = (key: Tab, icon: React.ReactNode, status: HomeCard['status'], line: string): HomeCard => ({
    key, icon, status, line, title: t(`settings.${key}`), onOpen: () => setTab(key), testId: `settings-tab-${key}`, group: GROUP[key],
  })
  const unknown: HomeCard['status'] = { label: dash, tone: 'neutral' }
  const settings = data?.settings
  const activeReasons = data?.lost_reasons?.filter((r) => r.is_active).length ?? 0
  const fieldCount = data?.custom_fields?.length ?? 0
  const alertsOn = alertsQ.data?.alerts.filter((a) => a.enabled).length ?? 0
  const cards: HomeCard[] = [
    ...(canManage ? [
      cardOf('general', <SlidersHorizontal />, settings ? { label: settings.assignment_mode === 'round_robin' ? t('setHome.auto') : t('setHome.manual'), tone: 'info' } : unknown,
        settings ? `${settings.currency} · ${settings.timezone}` : dash),
      cardOf('branding', <Palette />, !data ? unknown : brandingOn ? { label: t('setHome.on'), tone: 'success' } : { label: t('setHome.locked'), tone: 'warning' },
        data?.branding?.company_name || dash),
      cardOf('leads', <ListChecks />, !data ? unknown : activeReasons > 0 ? { label: t('setHome.ready'), tone: 'success' } : { label: dash, tone: 'neutral' },
        data ? [activeReasons > 0 ? t('setHome.reasonsCount', { count: activeReasons }) : null, fieldCount > 0 ? t('setHome.fieldsCount', { count: fieldCount }) : null].filter(Boolean).join(' · ') || dash : dash),
      cardOf('scoring', <Gauge />, unknown,
        settings ? t('setHome.scoreLine', { warm: settings.score_warm_threshold, hot: settings.score_hot_threshold }) : dash),
      cardOf('qualify', <Target />, rulesQ.data ? { label: rulesQ.data.is_enabled ? t('setHome.on') : t('setHome.off'), tone: rulesQ.data.is_enabled ? 'success' : 'neutral' } : unknown,
        rulesQ.data?.is_enabled ? t('setHome.minMatches', { count: rulesQ.data.min_matches }) : dash),
      cardOf('alerts', <BellRing />, alertsQ.data ? (alertsOn > 0 ? { label: t('setHome.on'), tone: 'success' } : { label: t('setHome.off'), tone: 'neutral' }) : unknown,
        alertsQ.data ? t('setHome.alertsLine', { on: alertsOn, total: alertsQ.data.alerts.length }) : dash),
      cardOf('approvals', <UserCheck />, approvalQ.data ? { label: approvalQ.data.enabled ? t('setHome.on') : t('setHome.off'), tone: approvalQ.data.enabled ? 'success' : 'neutral' } : unknown,
        approvalQ.data?.enabled ? t('setHome.approvalsLine', { count: approvalQ.data.actions.length }) : dash),
      cardOf('delivery', <Mail />, unknown, dash),
      cardOf('privacy', <ShieldCheck />, unknown, dash),
    ] : []),
    cardOf('subscription', <CreditCard />, !session ? unknown : { label: t(`billing.state.${session.state}`), tone: SUB_TONE[session.state] ?? 'neutral' },
      session?.plan?.name ?? dash),
    ...(can.has(user, 'users.view') ? [{ key: 'team', icon: <UsersIcon />, title: t('setHome.team'), status: unknown, line: dash, onOpen: () => navigate('/users'), testId: 'settings-link-team', group: 'account' } satisfies HomeCard] : []),
    ...(can.has(user, 'users.edit') ? [{ key: 'access', icon: <KeyRound />, title: t('setHome.access'), status: unknown, line: dash, onOpen: () => navigate('/access'), testId: 'settings-link-access', group: 'account' } satisfies HomeCard] : []),
  ]

  if (isError) {
    return (
      <>
        <PageHeader title={t('settings.title')} />
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
      </>
    )
  }

  return (
    <>
      <PageHeader title={t('settings.title')} />

      {tab === null ? (
        <SettingsHome cards={cards} />
      ) : (
        <div className="mb-4 flex min-w-0 flex-wrap items-center gap-2" data-testid="settings-section-bar">
          <button type="button" data-testid="settings-home-back" onClick={() => setTab(null)} aria-label={t('setHome.back')} title={t('setHome.back')} className="pressable inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-[var(--color-chrome-fill)]">
            <ArrowRight aria-hidden className="size-4 rtl:rotate-0 ltr:rotate-180" />
          </button>
          <OptionChips label={t('settings.title')} testId="settings-tab" value={tab} onChange={(k) => setTab(k as Tab)} options={tabs.map((key) => ({ key, label: t(`settings.${key}`) }))} />
        </div>
      )}

      {tab === null ? null : isLoading || !data ? (
        <Skeleton className="h-96" />
      ) : (
        <>
          {tab === 'branding' && canManage && !brandingOn && (
            <p className="mb-3 inline-flex items-center gap-1.5 rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-3 py-1 text-[0.875rem] font-semibold" data-testid="branding-locked">
              <Lock className="size-4" aria-hidden />
              {t('setHome.locked')}
              <Hint text={t('billing.brandingLocked')} />
            </p>
          )}
          {tab === 'branding' && canManage && (
            <BrandingForm
              branding={data.branding}
              onSaved={(updated) => {
                setBranding(updated)
                void queryClient.invalidateQueries({ queryKey: ['settings'] })
                toast(t('settings.saved'), 'success')
              }}
            />
          )}

          {tab === 'general' && canManage && (
            <div className="space-y-4">
              <GeneralForm
                settings={data.settings}
                section="general"
                onSaved={() => {
                  void queryClient.invalidateQueries({ queryKey: ['settings'] })
                  toast(t('settings.saved'), 'success')
                }}
              />
              {/*
                Under the general settings, because this is the thing to do
                after changing them: the only way to find out whether the
                workspace is actually set up is to send a lead through it.
              */}
              <SetupCheck />
            </div>
          )}

          {tab === 'scoring' && canManage && (
            <ScoringTab
              data={data}
              onSaved={() => {
                void queryClient.invalidateQueries({ queryKey: ['settings'] })
                toast(t('settings.saved'), 'success')
              }}
            />
          )}

          {/* Lead settings: the two lists that shape how leads are recorded. */}
          {tab === 'leads' && canManage && (
            <BoardGrid fill min="22rem" testId="leads-cards">
              <LostReasonsPanel reasons={data.lost_reasons ?? []} />
              <CustomFieldsPanel fields={data.custom_fields ?? []} />
              <InboundSilenceCard whatsapp={data.settings.whatsapp_silent_after_hours} email={data.settings.email_silent_after_hours} />
            </BoardGrid>
          )}

          {tab === 'qualify' && canManage && <QualificationRulesPanel />}

          {tab === 'alerts' && canManage && <AnomalySettingsPanel />}

          {tab === 'approvals' && canManage && <SelfApprovalPanel />}

          {tab === 'delivery' && canManage && <EmailDeliveryPanel />}

          {tab === 'privacy' && canManage && <PrivacyTab />}

          {tab === 'subscription' && <BillingPanel />}
        </>
      )}
    </>
  )
}

function BrandingForm({ branding, onSaved }: { branding: Branding; onSaved: (b: Branding) => void }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)

  const [form, setForm] = useState({
    company_name: branding.company_name,
    // Empty means "not renamed": the product shows its own name.
    system_name: branding.system_name ?? '',
    logo_url: branding.logo_url ?? '',
    login_background_url: branding.login_background_url ?? '',
    primary_color: branding.primary_color,
    secondary_color: branding.secondary_color,
    support_email: branding.support_email ?? '',
    support_phone: branding.support_phone ?? '',
  })

  // Live preview: the colour picker updates the running app immediately.
  useEffect(() => {
    document.documentElement.style.setProperty('--brand', form.primary_color)
    document.documentElement.style.setProperty(
      '--brand-soft',
      `color-mix(in srgb, ${form.primary_color} 10%, white)`,
    )
  }, [form.primary_color])

  const mutation = useMutation({
    mutationFn: () =>
      apiPatch<{ branding: Branding }>('/settings/branding', {
        ...form,
        logo_url: form.logo_url || null,
        login_background_url: form.login_background_url || null,
        support_email: form.support_email || null,
        support_phone: form.support_phone || null,
      }),
    onSuccess: (result) => onSaved(result.branding),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    mutation.mutate()
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-4" data-testid="branding-form">
      <BoardGrid fill min="20rem" testId="branding-cards">
        <BoardCard icon={ImageIcon} tone="brand" title={t('settings.branding')} testId="branding-identity-card">
          <div className="space-y-3">
            <Input
              label={t('settings.companyName')}
              value={form.company_name}
              onChange={(e) => setForm((prev) => ({ ...prev, company_name: e.target.value }))}
            />
            <Input
              label={t('settings.systemName')}
              hint={t('settings.systemNameHint')}
              placeholder={t('common.appName')}
              value={form.system_name}
              onChange={(e) => setForm((prev) => ({ ...prev, system_name: e.target.value }))}
            />
          <Input
            dir="ltr"
            label={t('settings.logoUrl')}
            hint={t('common.optional')}
            value={form.logo_url}
            onChange={(e) => setForm((prev) => ({ ...prev, logo_url: e.target.value }))}
            placeholder="https://…"
          />

          </div>
        </BoardCard>
        <BoardCard icon={Palette} tone="brand" title={t('settings.primaryColor')} testId="branding-colors-card">
          <div className="space-y-3">
            <ColorInput
              label={t('settings.primaryColor')}
              value={form.primary_color}
              onChange={(value) => setForm((prev) => ({ ...prev, primary_color: value }))}
            />
            <ColorInput
              label={t('settings.secondaryColor')}
              value={form.secondary_color}
              onChange={(value) => setForm((prev) => ({ ...prev, secondary_color: value }))}
            />
          </div>
        </BoardCard>
        <BoardCard icon={LifeBuoy} tone="brand" title={t('settings.supportEmail')} testId="branding-support-card">
          <div className="space-y-3">
            <Input
              dir="ltr"
              type="email"
              label={t('settings.supportEmail')}
              hint={t('common.optional')}
              value={form.support_email}
              onChange={(e) => setForm((prev) => ({ ...prev, support_email: e.target.value }))}
            />
            <Input
              dir="ltr"
              label={t('settings.supportPhone')}
              hint={t('common.optional')}
              value={form.support_phone}
              onChange={(e) => setForm((prev) => ({ ...prev, support_phone: e.target.value }))}
            />
          </div>
        </BoardCard>
      </BoardGrid>
      <div className="flex justify-end">
        <Button type="submit" loading={mutation.isPending}>{t('common.save')}</Button>
      </div>
    </form>
  )
}

function ColorInput({
  label,
  value,
  onChange,
}: {
  label: string
  value: string
  onChange: (value: string) => void
}) {
  return (
    <div>
      <p className="mb-1.5 text-[0.9375rem] font-medium">{label}</p>
      <div className="flex items-center gap-2">
        <input
          type="color"
          value={value}
          onChange={(e) => onChange(e.target.value)}
          aria-label={label}
          className="size-10 shrink-0 cursor-pointer rounded-[var(--radius-control)] border border-[var(--color-border-strong)] bg-transparent p-1"
        />
        <Input
          dir="ltr"
          value={value}
          onChange={(e) => onChange(e.target.value)}
          containerClassName="flex-1"
        />
      </div>
    </div>
  )
}

const SCORING_PARTS = ['scoring', 'sla', 'hours', 'guards', 'whatsapp', 'stages'] as const
type ScoringPart = (typeof SCORING_PARTS)[number]
const PART_LABEL: Record<ScoringPart, string> = { scoring: 'secScore', sla: 'secSla', hours: 'secHours', guards: 'secGuards', whatsapp: 'secWa', stages: 'secStages' }

/**
 * Scoring, reply times, working hours, guardrails, the WhatsApp message and the stage names are six independent
 * subjects, so one is shown at a time. Every part stays mounted (the others are only hidden), so an edit made in one
 * is still there after looking at another, and the one form still saves everything in a single request.
 */
function ScoringTab({ data, onSaved }: { data: SettingsResponse; onSaved: () => void }) {
  const { t } = useTranslation()
  const [part, setPart] = useState<ScoringPart>('scoring')

  return (
    <div className="space-y-3" data-testid="scoring-tab">
      <OptionChips
        label={t('settings.scoring')}
        testId="scoring-part"
        value={part}
        onChange={(k) => setPart(k as ScoringPart)}
        options={SCORING_PARTS.map((key) => ({ key, label: t(`settings.${PART_LABEL[key]}`) }))}
      />
      <div hidden={part === 'stages'}>
        <GeneralForm settings={data.settings} thresholds={data.thresholds} section="scoring" part={part} onSaved={onSaved} />
      </div>
      <div hidden={part !== 'sla'}>
        <SlaRulesCard rules={data.settings.sla_rules} base={data.settings.first_contact_target_minutes ?? 30} />
      </div>
      <div hidden={part !== 'stages'}>
        <StageLabelsCard labels={data.settings.stage_labels} />
      </div>
    </div>
  )
}

/**
 * Workspace basics and scoring share a form because they share one endpoint —
 * splitting them into two requests would let a half-saved workspace end up
 * with a currency from one submit and a threshold from another.
 */
function GeneralForm({
  settings,
  thresholds,
  section,
  part = 'scoring',
  onSaved,
}: {
  settings: TenantSettings
  thresholds?: Thresholds
  section: 'general' | 'scoring'
  part?: ScoringPart
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [form, setForm] = useState({
    locale: settings.locale,
    currency: settings.currency,
    timezone: settings.timezone,
    default_country_code: settings.default_country_code,
    assignment_mode: settings.assignment_mode,
    assignment_strategy: settings.assignment_strategy ?? 'workload',
    sla_hot_minutes: settings.sla_hot_minutes ?? '',
    sla_interested_minutes: settings.sla_interested_minutes ?? '',
    sla_visit_minutes: settings.sla_visit_minutes ?? '',
    sla_reservation_minutes: settings.sla_reservation_minutes ?? '',
    score_warm_threshold: settings.score_warm_threshold,
    score_hot_threshold: settings.score_hot_threshold,
    score_priority_threshold: settings.score_priority_threshold ?? '',
    high_value_from: settings.high_value_from ?? '',
    stalled_after_days: settings.stalled_after_days ?? '',
    stalled_stage_factor: settings.stalled_stage_factor ?? '',
    first_contact_target_minutes: settings.first_contact_target_minutes ?? 30,
    whatsapp_template: settings.whatsapp_template ?? '',
    work_days: settings.work_days ?? [],
    work_starts_at: settings.work_starts_at?.slice(0, 5) ?? '09:00',
    work_ends_at: settings.work_ends_at?.slice(0, 5) ?? '18:00',
    quiet_hours_enabled: settings.quiet_hours_enabled ?? false,
    quiet_hours_start: settings.quiet_hours_start?.slice(0, 5) ?? '21:00',
    quiet_hours_end: settings.quiet_hours_end?.slice(0, 5) ?? '08:00',
    max_contacts_per_day: settings.max_contacts_per_day ?? 6,
    contact_cooldown_minutes: settings.contact_cooldown_minutes ?? 0,
  })

  const mutation = useMutation({
    mutationFn: () => apiPatch('/settings', {
      ...form,
      // A blank is "the default", sent as null so the server puts it back.
      score_priority_threshold: form.score_priority_threshold === '' ? null : Number(form.score_priority_threshold),
      high_value_from: form.high_value_from === '' ? null : Number(form.high_value_from),
      stalled_after_days: form.stalled_after_days === '' ? null : Number(form.stalled_after_days),
      stalled_stage_factor: form.stalled_stage_factor === '' ? null : Number(form.stalled_stage_factor),
      sla_hot_minutes: form.sla_hot_minutes === '' ? null : Number(form.sla_hot_minutes),
      sla_interested_minutes: form.sla_interested_minutes === '' ? null : Number(form.sla_interested_minutes),
      sla_visit_minutes: form.sla_visit_minutes === '' ? null : Number(form.sla_visit_minutes),
      sla_reservation_minutes: form.sla_reservation_minutes === '' ? null : Number(form.sla_reservation_minutes),
      /*
       * No days chosen means always open, and the hours go with it — sending
       * times beside an empty week would store an opinion nobody expressed.
       */
      work_days: form.work_days.length ? form.work_days : null,
      work_starts_at: form.work_days.length ? form.work_starts_at : null,
      work_ends_at: form.work_days.length ? form.work_ends_at : null,
    }),
    onSuccess: onSaved,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Card>
      <CardHeader
        title={t(section === 'general' ? 'settings.general' : 'settings.scoring')}
        description={t(section === 'general' ? 'settings.generalHint' : 'settings.scoringHint')}
      />
      <CardBody>
        <form
          onSubmit={(e) => {
            e.preventDefault()
            mutation.mutate()
          }}
          className="space-y-4"
        >
          {section === 'general' ? (
            <BoardGrid fill min="20rem" testId="general-cards">
              <BoardCard icon={Globe} tone="brand" title={t('settings.general')} testId="general-locale-card">
                <div className="space-y-3">
            <OptionChips
              label={t('settings.language')}
              value={form.locale}
              onChange={(v) => setForm((prev) => ({ ...prev, locale: v as 'ar' | 'en' }))}
              options={[{ key: 'ar', label: 'العربية' }, { key: 'en', label: 'English' }]}
            />
            <Input
              dir="ltr"
              label={t('settings.currency')}
              value={form.currency}
              maxLength={3}
              onChange={(e) => setForm((prev) => ({ ...prev, currency: e.target.value.toUpperCase() }))}
            />
            <Input
              dir="ltr"
              label={t('settings.countryCode')}
              value={form.default_country_code}
              onChange={(e) => setForm((prev) => ({ ...prev, default_country_code: e.target.value }))}
            />
            <ChoiceSelect
              label={t('settings.timezone')}
              value={form.timezone}
              onChange={(e) => setForm((prev) => ({ ...prev, timezone: e.target.value }))}
            >
              {TIMEZONES.map((zone) => (
                <option key={zone} value={zone}>
                  {zone}
                </option>
              ))}
            </ChoiceSelect>
                </div>
              </BoardCard>
              <BoardCard icon={UsersIcon} tone="brand" title={t('settings.assignmentMode')} testId="general-assignment-card">
                <div className="space-y-3">
              <OptionChips
                label={t('settings.assignmentMode')}
                testId="assignment-mode"
                value={form.assignment_mode}
                onChange={(v) => setForm((prev) => ({ ...prev, assignment_mode: v as 'manual' | 'round_robin' }))}
                options={[{ key: 'manual', label: t('settings.manual') }, { key: 'round_robin', label: t('settings.roundRobin') }]}
              />
              {/* Who is chosen once the rules (project, language, city, deal type, who is in) have narrowed the team. */}
              {form.assignment_mode === 'round_robin' && (
                <OptionChips
                  label={t('settings.assignmentStrategy')}
                  testId="assignment-strategy"
                  value={form.assignment_strategy}
                  onChange={(v) => setForm((prev) => ({ ...prev, assignment_strategy: v as 'workload' | 'round_robin' | 'performance' }))}
                  options={(['workload', 'round_robin', 'performance'] as const).map((k) => ({ key: k, label: t(`settings.strategy.${k}`) }))}
                />
              )}
                </div>
              </BoardCard>
            </BoardGrid>
          ) : (
            <>
              {/*
                The thresholds decide what "hot" means in this workspace, which
                is the number a manager sorts by — it belongs with scoring, not
                buried under currency and timezone.
              */}
              <div hidden={part !== 'scoring'}>
              <BoardGrid fill min="18rem" testId="scoring-cards">
                <BoardCard icon={Gauge} tone="brand" title={t('settings.scoring')} testId="scoring-thresholds-card">
                  <div className="grid grid-cols-2 gap-2 sm:gap-3">
                <Input
                  type="number"
                  min={1}
                  max={99}
                  label={t('settings.warmThreshold')}
                  value={form.score_warm_threshold}
                  onChange={(e) => setForm((prev) => ({ ...prev, score_warm_threshold: Number(e.target.value) }))}
                />
                <Input
                  type="number"
                  min={2}
                  max={100}
                  label={t('settings.hotThreshold')}
                  value={form.score_hot_threshold}
                  onChange={(e) => setForm((prev) => ({ ...prev, score_hot_threshold: Number(e.target.value) }))}
                />
                <Input
                  type="number"
                  min={1}
                  max={100}
                  label={t('thresholds.priority_from')}
                  placeholder={String(thresholds?.priority_from.default ?? 88)}
                  value={form.score_priority_threshold}
                  data-testid="threshold-priority"
                  onChange={(e) => setForm((prev) => ({ ...prev, score_priority_threshold: e.target.value }))}
                />
                  </div>
                </BoardCard>
                <BoardCard icon={Target} tone="warn" title={t('thresholds.stalled_after_days')} testId="scoring-limits-card">
                  <div className="grid grid-cols-2 gap-2 sm:gap-3">
                <Input
                  type="number"
                  min={1}
                  label={t('thresholds.high_value_from')}
                  hint={t('thresholds.high_value_hint')}
                  placeholder={String(thresholds?.high_value_from.default ?? 500000)}
                  value={form.high_value_from}
                  data-testid="threshold-high-value"
                  onChange={(e) => setForm((prev) => ({ ...prev, high_value_from: e.target.value }))}
                />
                <Input
                  type="number"
                  min={1}
                  max={90}
                  label={t('thresholds.stalled_after_days')}
                  hint={t('thresholds.stalled_hint')}
                  placeholder={String(thresholds?.stalled_after_days.default ?? 3)}
                  value={form.stalled_after_days}
                  data-testid="threshold-stalled"
                  onChange={(e) => setForm((prev) => ({ ...prev, stalled_after_days: e.target.value }))}
                />
                <Input
                  type="number"
                  min={2}
                  max={20}
                  label={t('thresholds.stalled_stage_factor')}
                  hint={t('thresholds.stalled_stage_hint')}
                  placeholder={String(thresholds?.stalled_stage_factor.default ?? 3)}
                  value={form.stalled_stage_factor}
                  data-testid="threshold-stalled-stage"
                  onChange={(e) => setForm((prev) => ({ ...prev, stalled_stage_factor: e.target.value }))}
                />
                  </div>
                </BoardCard>
              </BoardGrid>
              </div>
              <div hidden={part !== 'sla'}>
              <BoardGrid fill min="22rem" testId="scoring-sla-cards">
                <BoardCard icon={Clock} tone="good" title={t('settings.firstContactTarget')} testId="scoring-times-card">
                  <div className="grid grid-cols-2 gap-2 sm:gap-3">
                {/* How long an interested lead may wait for a person, by how far along they are. */}
                {(['sla_reservation_minutes', 'sla_visit_minutes', 'sla_hot_minutes', 'sla_interested_minutes'] as const).map((key) => (
                  <Input
                    key={key}
                    type="number"
                    min={1}
                    max={10_080}
                    label={t(`thresholds.${key}`)}
                    placeholder={String(thresholds?.[key]?.default ?? '—')}
                    value={form[key]}
                    data-testid={`threshold-${key}`}
                    onChange={(e) => setForm((prev) => ({ ...prev, [key]: e.target.value }))}
                  />
                ))}
                <Input
                  type="number"
                  min={1}
                  max={10_080}
                  label={t('settings.firstContactTarget')}
                  hint={t('settings.firstContactHint')}
                  value={form.first_contact_target_minutes}
                  onChange={(e) =>
                    setForm((prev) => ({ ...prev, first_contact_target_minutes: Number(e.target.value) }))
                  }
                />
                  </div>
                </BoardCard>
              </BoardGrid>
              </div>

              {/*
                When the business is open.

                The response-time clock counted wall-clock minutes, so a lead
                arriving at two in the morning was escalated to the management
                before anybody could have called. Leaving every day unticked
                means always open, which is where every workspace starts.
              */}
              <div hidden={part !== 'hours'}>
              <BoardGrid fill min="22rem" testId="scoring-hours-cards">
                <BoardCard icon={Clock} tone="brand" title={t('settings.workingHours')} testId="scoring-hours-card">
              <fieldset className="space-y-2">
                <legend className="sr-only">{t('settings.workingHours')}</legend>
                <Hint text={t('settings.workingHoursHint')} />

                <div className="flex flex-wrap gap-2" data-testid="work-days">
                  {WEEK.map(({ iso, key }) => {
                    const on = form.work_days.includes(iso)

                    return (
                      <button
                        key={iso}
                        type="button"
                        aria-pressed={on}
                        data-testid={`work-day-${iso}`}
                        onClick={() =>
                          setForm((prev) => ({
                            ...prev,
                            work_days: on
                              ? prev.work_days.filter((d) => d !== iso)
                              : [...prev.work_days, iso].sort((a, b) => a - b),
                          }))
                        }
                        className={cn(
                          'pressable rounded-full border px-3 py-1 text-[0.9375rem]',
                          on
                            ? 'border-[var(--brand)] bg-[var(--brand)] text-[var(--brand-ink)]'
                            : 'border-[var(--color-border)] text-[var(--color-ink-muted)]',
                        )}
                      >
                        {t(`settings.weekday.${key}`)}
                      </button>
                    )
                  })}
                </div>

                {form.work_days.length > 0 && (
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Input
                      type="time"
                      dir="ltr"
                      label={t('settings.workStarts')}
                      value={form.work_starts_at}
                      data-testid="work-starts-at"
                      onChange={(e) => setForm((prev) => ({ ...prev, work_starts_at: e.target.value }))}
                    />
                    <Input
                      type="time"
                      dir="ltr"
                      label={t('settings.workEnds')}
                      value={form.work_ends_at}
                      data-testid="work-ends-at"
                      onChange={(e) => setForm((prev) => ({ ...prev, work_ends_at: e.target.value }))}
                    />
                  </div>
                )}
              </fieldset>
                </BoardCard>
              </BoardGrid>
              </div>
              <div hidden={part !== 'guards'}>
              <BoardGrid fill min="22rem" testId="scoring-guards-cards">
                <BoardCard icon={ShieldCheck} tone="warn" title={t('settings.guardrails')} testId="scoring-guardrails-card">
              <fieldset className="space-y-3" data-testid="guardrails">
                <legend className="sr-only">{t('settings.guardrails')}</legend>
                <Hint text={t('settings.guardrailsHint')} />

                <div className="flex flex-wrap items-center gap-3">
                  <button
                    type="button"
                    aria-pressed={form.quiet_hours_enabled}
                    data-testid="quiet-hours-toggle"
                    onClick={() => setForm((prev) => ({ ...prev, quiet_hours_enabled: !prev.quiet_hours_enabled }))}
                    className={cn(
                      'pressable rounded-full border px-3 py-1 text-[0.9375rem]',
                      form.quiet_hours_enabled
                        ? 'border-[var(--brand)] bg-[var(--brand)] text-[var(--brand-ink)]'
                        : 'border-[var(--color-border)] text-[var(--color-ink-muted)]',
                    )}
                  >
                    {t('settings.quietHours')}
                  </button>
                  {form.quiet_hours_enabled && (
                    <>
                      <Input
                        type="time"
                        dir="ltr"
                        aria-label={t('settings.quietFrom')}
                        value={form.quiet_hours_start}
                        data-testid="quiet-hours-start"
                        onChange={(e) => setForm((prev) => ({ ...prev, quiet_hours_start: e.target.value }))}
                      />
                      <span className="t-caption">{t('settings.quietTo')}</span>
                      <Input
                        type="time"
                        dir="ltr"
                        aria-label={t('settings.quietTo')}
                        value={form.quiet_hours_end}
                        data-testid="quiet-hours-end"
                        onChange={(e) => setForm((prev) => ({ ...prev, quiet_hours_end: e.target.value }))}
                      />
                    </>
                  )}
                </div>
                <Hint text={t('settings.quietHoursHint')} />

                <div className="grid gap-4 sm:grid-cols-2">
                  <Input
                    type="number"
                    min={1}
                    max={50}
                    label={t('settings.maxContacts')}
                    value={form.max_contacts_per_day}
                    data-testid="max-contacts"
                    onChange={(e) => setForm((prev) => ({ ...prev, max_contacts_per_day: Number(e.target.value) }))}
                  />
                  <Input
                    type="number"
                    min={0}
                    max={1440}
                    label={t('settings.cooldown')}
                    hint={t('settings.cooldownHint')}
                    value={form.contact_cooldown_minutes}
                    data-testid="contact-cooldown"
                    onChange={(e) => setForm((prev) => ({ ...prev, contact_cooldown_minutes: Number(e.target.value) }))}
                  />
                </div>
              </fieldset>
                </BoardCard>
              </BoardGrid>
              </div>

              <div hidden={part !== 'whatsapp'}>
              <Textarea
                label={t('settings.whatsappTemplate')}
                hint={t('settings.whatsappHint')}
                value={form.whatsapp_template}
                onChange={(e) => setForm((prev) => ({ ...prev, whatsapp_template: e.target.value }))}
                rows={3}
              />
              </div>
            </>
          )}

          <div className="flex justify-end">
            <Button type="submit" loading={mutation.isPending}>{t('common.save')}</Button>
          </div>
        </form>
      </CardBody>
    </Card>
  )
}

function LostReasonsPanel({ reasons }: { reasons: LostReason[] }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const [label, setLabel] = useState('')

  const create = useMutation({
    mutationFn: () => apiPost('/settings/lost-reasons', { label }),
    onSuccess: () => {
      setLabel('')
      void queryClient.invalidateQueries({ queryKey: ['settings'] })
      toast(t('settings.saved'), 'success')
    },
  })

  const toggle = useMutation({
    mutationFn: (reason: LostReason) =>
      apiPatch(`/settings/lost-reasons/${reason.id}`, { is_active: !reason.is_active }),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['settings'] }),
  })

  return (
    <BoardCard icon={Ban} tone="brand" title={t('settings.lostReasons')} testId="lost-reasons-card" figure={String(reasons.length)}>
      <div className="space-y-3">
        <CompactList testId="lost-reasons-list">
          {reasons.map((reason) => (
            <CompactRow
              key={reason.id}
              testId={`lost-reason-${reason.id}`}
              tone={reason.is_active ? 'good' : 'neutral'}
              mark={reason.is_active ? t('users.activate') : t('users.deactivate')}
              title={reason.label}
              className={cn(!reason.is_active && 'text-[var(--color-ink-subtle)]')}
              action={(
                <Button variant="ghost" size="sm" onClick={() => toggle.mutate(reason)}>
                  {reason.is_active ? t('users.deactivate') : t('users.activate')}
                </Button>
              )}
            />
          ))}
        </CompactList>

        <form
          onSubmit={(e) => {
            e.preventDefault()
            if (label.trim()) create.mutate()
          }}
          className="flex gap-2 border-t border-[var(--color-border)] pt-3"
        >
          <Input
            value={label}
            onChange={(e) => setLabel(e.target.value)}
            placeholder={t('settings.addLostReason')}
            containerClassName="flex-1"
          />
          <Button type="submit" loading={create.isPending} disabled={!label.trim()} icon={<Plus className="size-4" />}>
            {t('common.add')}
          </Button>
        </form>
      </div>
    </BoardCard>
  )
}

function CustomFieldsPanel({ fields }: { fields: CustomField[] }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [open, setOpen] = useState(false)
  const [form, setForm] = useState({ key: '', label: '', type: 'text', options: '' })

  const create = useMutation({
    mutationFn: () =>
      apiPost('/settings/custom-fields', {
        key: form.key,
        label: form.label,
        type: form.type,
        options:
          form.type === 'select'
            ? form.options.split('\n').map((line) => line.trim()).filter(Boolean)
            : undefined,
      }),
    onSuccess: () => {
      setOpen(false)
      setForm({ key: '', label: '', type: 'text', options: '' })
      void queryClient.invalidateQueries({ queryKey: ['settings'] })
      toast(t('settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <>
      <BoardCard icon={ListPlus} tone="brand" title={t('settings.customFields')} testId="custom-fields-card" figure={String(fields.length)}>
        <div className="space-y-3">
          <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setOpen(true)}>
            {t('common.add')}
          </Button>
          {fields.length === 0 ? (
            <p className="py-6 text-center text-[0.9375rem] text-[var(--color-ink-muted)]">
              {t('common.noResults')}
            </p>
          ) : (
            <CompactList testId="custom-fields-list">
              {fields.map((field) => (
                <CompactRow
                  key={field.id}
                  testId={`custom-field-${field.id}`}
                  title={field.label}
                  subtitle={field.key}
                  figure={t(`settings.type${(field.type ?? 'text')[0].toUpperCase()}${(field.type ?? 'text').slice(1)}`, { defaultValue: field.type ?? '—' })}
                />
              ))}
            </CompactList>
          )}
        </div>
      </BoardCard>

      <Modal
        open={open}
        onClose={() => setOpen(false)}
        title={t('settings.addCustomField')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)}>{t('common.cancel')}</Button>
            <Button loading={create.isPending} onClick={() => create.mutate()}>{t('common.save')}</Button>
          </>
        }
      >
        <div className="space-y-4">
          <Input
            dir="ltr"
            label={t('settings.fieldKey')}
            hint="a-z, 0-9, _"
            value={form.key}
            onChange={(e) => setForm((prev) => ({ ...prev, key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') }))}
          />
          <Input
            label={t('settings.fieldLabel')}
            value={form.label}
            onChange={(e) => setForm((prev) => ({ ...prev, label: e.target.value }))}
          />
          <OptionChips
            label={t('settings.fieldType')}
            testId="field-type"
            value={form.type}
            onChange={(v) => setForm((prev) => ({ ...prev, type: v }))}
            options={(['text', 'number', 'select', 'date', 'boolean'] as const).map((k) => ({ key: k, label: t(`settings.type${k[0].toUpperCase()}${k.slice(1)}`) }))}
          />
          {form.type === 'select' && (
            <Textarea
              label={t('settings.fieldOptions')}
              value={form.options}
              onChange={(e) => setForm((prev) => ({ ...prev, options: e.target.value }))}
              rows={4}
            />
          )}
        </div>
      </Modal>
    </>
  )
}
