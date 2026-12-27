import { ArrowRight, Copy, Eye, Gauge, Pencil, PlugZap, Trash2, TriangleAlert, Users } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Button, StatusMark } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { describeCondition } from '@/components/automation/RuleFlow'
import { ACTION_ICON } from '@/components/automation/RuleFlowBoard'
import { isGroup, type AutomationRule } from '@/features/automation'
import { formatNumber, formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'
import { percentOf } from '@/components/boards/boardMath'

type State = 'ok' | 'hold' | 'bad' | 'off'
export type Service = 'whatsapp' | 'email'

const WHATSAPP_ACTIONS = ['send_whatsapp', 'ask_qualification', 'request_appointment', 'start_nurture']

/** The customer channels a rule's actions write to: what has to be connected for the rule to reach anybody. */
export function neededServices(rule: Pick<AutomationRule, 'actions'> & { else_actions?: AutomationRule['actions'] }): Service[] {
  const needs = new Set<Service>()
  for (const action of [...rule.actions, ...(rule.else_actions ?? [])]) {
    if (WHATSAPP_ACTIONS.includes(action.type)) needs.add('whatsapp')
    else if (action.type === 'send_email') needs.add('email')
    else if (action.type === 'share_file') needs.add((action as { channel?: string }).channel === 'email' ? 'email' : 'whatsapp')
  }

  return [...needs]
}

/**
 * The row's colour: a rule that writes to a channel that is not connected waits (amber), whatever its history says,
 * because its failures are the workspace's set-up and not the rule's; a failing rule is red; a rule at its daily
 * ceiling or one that only suggests is amber; off is grey.
 */
export function ruleState(rule: AutomationRule, waiting: Service[] = []): State {
  if (!rule.is_enabled) return 'off'
  if (waiting.length > 0) return 'hold'
  if ((rule.stats?.failed ?? 0) > 0 && rule.last_run?.outcome === 'failed') return 'bad'
  if (rule.cap_today && rule.cap_today.left === 0) return 'hold'
  if ((rule.mode ?? 'auto') !== 'auto') return 'hold'

  return 'ok'
}

const STATE_TONE: Record<State, Tone> = { ok: 'good', hold: 'warn', bad: 'bad', off: 'neutral' }

/**
 * One rule as one line of the rules list: switch, name, the trigger leading to its actions as icons, what it matches
 * now (the same count the Leads list opens), how it last ran and the few actions. A rule that waits on a channel that
 * is not connected says which, and links to where it is connected; the rest is behind the preview.
 */
export function RuleRow({
  rule, match, busy, waiting = [], onToggle, onPreview, onEdit, onDuplicate, onDelete, className,
}: {
  rule: AutomationRule
  className?: string
  match?: { count: number; capped: boolean } | null
  busy?: boolean
  /** Services this rule writes to that are not connected yet. */
  waiting?: Service[]
  onToggle: (rule: AutomationRule) => void
  onPreview: (rule: AutomationRule) => void
  onEdit: (rule: AutomationRule) => void
  onDuplicate: (rule: AutomationRule) => void
  onDelete: (rule: AutomationRule) => void
}) {
  const { t, i18n } = useTranslation()
  const state = ruleState(rule, waiting)
  const mode = rule.mode ?? 'auto'
  const attempts = (rule.stats?.applied ?? 0) + (rule.stats?.failed ?? 0)
  const failed = rule.stats?.failed ?? 0
  const triggerText = t(`automation.trigger.${rule.trigger}`)
  const conditionsText = rule.conditions.map((item) => (isGroup(item) ? t('automation.flow.group', { count: item.conditions.length }) : describeCondition(t, item))).join(' · ')
  const actionsText = rule.actions.map((action) => t(`automation.action_.${action.type}`, { defaultValue: action.type })).join(' · ')
  const flowTitle = [triggerText, conditionsText, actionsText].filter(Boolean).join(' ← ')

  return (
    <li
      data-testid={`rule-row-${rule.id}`}
      data-state={state}
      data-tone={STATE_TONE[state]}
      className={cn('flex min-h-[var(--row-h)] flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-[var(--color-border)] px-[var(--row-px)] py-1.5 last:border-b-0', className, state === 'off' && 'opacity-80')}
    >
      <button
        type="button"
        aria-pressed={rule.is_enabled}
        aria-label={t(rule.is_enabled ? 'automation.turnOff' : 'automation.turnOn')}
        onClick={() => onToggle(rule)}
        disabled={busy}
        data-testid={`toggle-${rule.id}`}
        className={cn('relative h-6 w-11 shrink-0 rounded-full transition-colors', rule.is_enabled ? 'bg-[var(--brand)]' : 'bg-[var(--color-border-strong)]')}
      >
        <span className={cn('absolute top-0.5 size-5 rounded-full bg-white shadow transition-all', rule.is_enabled ? 'start-[1.375rem]' : 'start-0.5')} />
        <span className="sr-only">{t(rule.is_enabled ? 'automation.turnOff' : 'automation.turnOn')}</span>
      </button>

      <div className="min-w-0 flex-1 basis-[calc(100%-4rem)] sm:basis-48" data-testid={`rule-why-${rule.id}`}>
        <div className="flex min-w-0 items-center gap-1.5">
          <StatusMark tone={STATE_TONE[state]} label={t(rule.is_enabled ? 'automation.on' : 'automation.off')} />
          <span className="sr-only">{t(rule.is_enabled ? 'automation.on' : 'automation.off')}</span>
          <span className="min-w-0 truncate text-[0.9375rem] font-semibold" title={rule.name}>{rule.name}</span>
          {mode !== 'auto' && (
            <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 text-[0.75rem] font-semibold text-[var(--color-ink-muted)]" title={t(`automation.modeHint.${mode}`)} data-testid={`rule-mode-${rule.id}`}>
              {t(`automation.mode.${mode}`)}
            </span>
          )}
        </div>
        <div className="mt-0.5 flex min-w-0 items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" title={flowTitle} data-testid={`rule-does-${rule.id}`}>
          <span className="min-w-0 truncate">{triggerText}</span>
          <span className="shrink-0 text-[var(--color-ink-subtle)]" data-testid={`rule-conditions-${rule.id}`}>{t('automation.conditionCount', { count: rule.conditions.length })}</span>
          <ArrowRight className="size-3 shrink-0 rtl:rotate-180" aria-hidden />
          <span className="flex shrink-0 items-center gap-0.5 text-[var(--brand)]">
            {rule.actions.slice(0, 4).map((action, i) => {
              const Icon = ACTION_ICON[action.type]

              return Icon ? <Icon key={i} className="size-3.5" aria-hidden /> : <span key={i} className="size-1.5 rounded-full bg-[var(--brand)]" aria-hidden />
            })}
            {rule.actions.length > 4 && <span className="text-[0.75rem] font-semibold">+{rule.actions.length - 4}</span>}
          </span>
          <span className="min-w-0 truncate">{actionsText}</span>
        </div>
      </div>

      {waiting.length > 0 && (
        <Link
          to="/integrations"
          className="inline-flex min-h-7 shrink-0 items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-2.5 text-[0.8125rem] font-semibold text-[color-mix(in_srgb,var(--color-warning)_80%,black)]"
          title={t('automation.waiting.hint', { service: waiting.map((s) => t(`automation.waiting.${s}`)).join(' + ') })}
          data-testid={`rule-waiting-${rule.id}`}
        >
          <PlugZap className="size-3.5" aria-hidden />{t('automation.waiting.chip', { service: waiting.map((s) => t(`automation.waiting.${s}`)).join(' + ') })}
        </Link>
      )}

      {rule.is_enabled && (rule.conflicts?.length ?? 0) > 0 && (
        <span
          className="inline-flex min-h-7 min-w-0 max-w-full shrink-0 items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-2.5 text-[0.8125rem] font-semibold text-[color-mix(in_srgb,var(--color-warning)_80%,black)]"
          title={rule.conflicts!.map((c) => t(`automation.conflict.${c.kind}`, { name: c.with.name }) + ' · ' + t(`automation.conflict.${c.audience}`)).join('\n')}
          data-testid={`rule-conflict-${rule.id}`}
        >
          <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
          <span className="min-w-0 truncate">{t(`automation.conflict.${rule.conflicts![0].kind}`, { name: rule.conflicts![0].with.name })}{rule.conflicts!.length > 1 ? ` +${rule.conflicts!.length - 1}` : ''}</span>
        </span>
      )}

      <Link
        to={`/leads?rule_match=${rule.id}`}
        className="inline-flex min-h-7 shrink-0 items-center gap-1.5 rounded-full bg-[var(--brand-soft)] px-2.5 text-[0.8125rem] font-bold text-[var(--brand)]"
        title={t('automation.designer.matchNowOpen')}
        data-testid={`rule-match-${rule.id}`}
      >
        <Users className="size-3.5" aria-hidden />
        <span className="tabular-nums" dir="ltr">{match ? `${formatNumber(match.count, i18n.language)}${match.capped ? '+' : ''}` : '—'}</span>
        <span className="font-semibold">{t('automation.designer.matchNowShort')}</span>
      </Link>

      <span
        className="min-w-0 shrink basis-40 truncate text-[0.8125rem] text-[var(--color-ink-subtle)]"
        title={rule.last_run ? `${t(`automation.outcome.${rule.last_run.outcome}`)} · ${formatRelative(rule.last_run.at, i18n.language)}` : undefined}
      >
        {rule.last_run ? (
          <>
            <span className={cn('font-semibold', rule.last_run.outcome === 'failed' ? 'text-[var(--color-danger)]' : rule.last_run.outcome === 'applied' ? 'text-[var(--brand)]' : 'text-[var(--color-ink-muted)]')}>{t(`automation.outcome.${rule.last_run.outcome}`)}</span>
            {' · '}{formatRelative(rule.last_run.at, i18n.language)}
            {attempts > 0 && (
              <span className="contents" data-testid={`rule-stats-${rule.id}`}>
                {' · '}{t('automation.table.success', { rate: percentOf(rule.stats?.applied ?? 0, attempts) ?? 0 })}
                {failed > 0 && <span className="contents text-[var(--color-danger)]"> · {t('automation.table.failures', { n: failed })}</span>}
              </span>
            )}
          </>
        ) : (
          t('automation.table.neverRan')
        )}
      </span>

      {rule.cap_today && (
        <span
          className={cn('inline-flex shrink-0 items-center gap-1 rounded-full px-1.5 py-0.5 text-[0.8125rem] tabular-nums', rule.cap_today.left === 0 ? 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]' : 'bg-[var(--color-chrome-fill)]')}
          title={t('automation.cap.today', { used: rule.cap_today.used, cap: rule.cap_today.cap })}
          data-testid={`rule-cap-${rule.id}`}
        >
          <Gauge className="size-3" aria-hidden />{rule.cap_today.used}/{rule.cap_today.cap}
        </span>
      )}

      <span className="flex shrink-0 items-center gap-0.5">
        <Button size="icon" variant="ghost" aria-label={t('automation.preview')} title={t('automation.preview')} onClick={() => onPreview(rule)} icon={<Eye className="size-4" />} data-testid={`rule-flow-open-${rule.id}`} />
        <Button size="icon" variant="ghost" aria-label={t('automation.edit')} title={t('automation.edit')} onClick={() => onEdit(rule)} icon={<Pencil className="size-4" />} />
        <Button size="icon" variant="ghost" aria-label={t('automation.duplicate')} title={t('automation.duplicate')} onClick={() => onDuplicate(rule)} icon={<Copy className="size-4" />} data-testid={`duplicate-rule-${rule.id}`} />
        <Button size="icon" variant="ghost" aria-label={t('automation.delete')} title={t('automation.delete')} onClick={() => onDelete(rule)} icon={<Trash2 className="size-4" />} />
      </span>
    </li>
  )
}
