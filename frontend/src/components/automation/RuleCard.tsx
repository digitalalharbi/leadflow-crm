import { ArrowLeft, Copy, Eye, Filter, Gauge, Pencil, Trash2, Users, Zap } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { describeCondition } from '@/components/automation/RuleFlow'
import { ACTION_ICON } from '@/components/automation/RuleFlowBoard'
import { isGroup, type AutomationRule } from '@/features/automation'
import { formatNumber, formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'

type State = 'ok' | 'hold' | 'bad' | 'off'

/** The card's colour: a failing rule is red, a rule at its daily ceiling or one that only suggests is amber, off is grey. */
export function ruleState(rule: AutomationRule): State {
  if (!rule.is_enabled) return 'off'
  if ((rule.stats?.failed ?? 0) > 0 && rule.last_run?.outcome === 'failed') return 'bad'
  if (rule.cap_today && rule.cap_today.left === 0) return 'hold'
  if ((rule.mode ?? 'auto') !== 'auto') return 'hold'

  return 'ok'
}

const STATE_BOX: Record<State, string> = {
  ok: 'bg-[color-mix(in_srgb,var(--color-success)_13%,transparent)] text-[var(--color-ink)]',
  hold: 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-ink)]',
  bad: 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-ink)]',
  off: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
}

const STATE_DOT: Record<State, string> = {
  ok: 'bg-[var(--color-success)]',
  hold: 'bg-[var(--color-warning)]',
  bad: 'bg-[var(--color-danger)]',
  off: 'bg-[var(--color-border-strong)]',
}

/**
 * One rule as a card of the automation board: the head says what it is and whether it is on; a drawn
 * "why / when" box points to a "what it does" box tinted in the rule's state; the foot holds how it last
 * ran and the few actions. The "matches now" chip is the same count the Leads list opens.
 */
export function RuleCard({
  rule, match, busy, onToggle, onPreview, onEdit, onDuplicate, onDelete,
}: {
  rule: AutomationRule
  match?: { count: number; capped: boolean } | null
  busy?: boolean
  onToggle: (rule: AutomationRule) => void
  onPreview: (rule: AutomationRule) => void
  onEdit: (rule: AutomationRule) => void
  onDuplicate: (rule: AutomationRule) => void
  onDelete: (rule: AutomationRule) => void
}) {
  const { t, i18n } = useTranslation()
  const state = ruleState(rule)
  const mode = rule.mode ?? 'auto'
  const shownConditions = rule.conditions.slice(0, 2)
  const hiddenConditions = rule.conditions.length - shownConditions.length
  const shownActions = rule.actions.slice(0, 3)
  const hiddenActions = rule.actions.length - shownActions.length
  const attempts = (rule.stats?.applied ?? 0) + (rule.stats?.failed ?? 0)

  return (
    <li
      className="flex min-w-0 flex-col gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3.5 shadow-[var(--shadow-card)]"
      data-testid={`rule-row-${rule.id}`}
      data-state={state}
    >
      <header className="flex min-w-0 items-center gap-2.5">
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
        <div className="min-w-0 flex-1">
          <h3 className="truncate text-[1rem] font-bold" title={rule.name}>{rule.name}</h3>
          <p className="flex items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
            <span className={cn('size-2 shrink-0 rounded-full', STATE_DOT[state])} aria-hidden />
            <span>{t(rule.is_enabled ? 'automation.on' : 'automation.off')}</span>
            <span aria-hidden>·</span>
            <span className="truncate">{rule.project ?? t('automation.table.allProjects')}</span>
          </p>
        </div>
        <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={t(`automation.modeHint.${mode}`)} data-testid={`rule-mode-${rule.id}`}>
          {t(`automation.mode.${mode}`)}
        </span>
      </header>

      <div className="grid flex-1 grid-cols-1 items-stretch gap-1.5 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]">
        <div className="flex min-w-0 flex-col gap-1.5 rounded-xl bg-[var(--color-surface-muted)] p-2.5" data-testid={`rule-why-${rule.id}`}>
          <p className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-semibold">
            <Zap className="size-4 shrink-0 text-[var(--brand)]" aria-hidden />
            <span className="truncate" title={t(`automation.trigger.${rule.trigger}`)}>{t(`automation.trigger.${rule.trigger}`)}</span>
          </p>
          {rule.conditions.length === 0 ? (
            <p className="flex items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]"><Filter className="size-3.5 shrink-0" aria-hidden />{t('automation.conditionCount', { count: 0 })}</p>
          ) : (
            <>
              {shownConditions.map((item, i) => {
                const text = isGroup(item) ? t('automation.flow.group', { count: item.conditions.length }) : describeCondition(t, item)

                return (
                  <p key={i} className="flex min-w-0 items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" title={text}>
                    <Filter className="size-3.5 shrink-0 text-[var(--color-warning)]" aria-hidden /><span className="truncate">{text}</span>
                  </p>
                )
              })}
              {hiddenConditions > 0 && <span className="w-fit rounded-full bg-[var(--color-chrome-fill)] px-1.5 text-[0.75rem] font-semibold text-[var(--color-ink-muted)]">+{hiddenConditions}</span>}
            </>
          )}
          <Link
            to={`/leads?rule_match=${rule.id}`}
            className="mt-auto inline-flex w-fit items-center gap-1.5 rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.8125rem] font-bold text-[var(--brand)]"
            title={t('automation.designer.matchNowOpen')}
            data-testid={`rule-match-${rule.id}`}
          >
            <Users className="size-3.5" aria-hidden />
            <span className="tabular-nums" dir="ltr">{match ? `${formatNumber(match.count, i18n.language)}${match.capped ? '+' : ''}` : '—'}</span>
            <span className="font-semibold">{t('automation.designer.matchNowShort')}</span>
          </Link>
        </div>

        <ArrowLeft className="mx-auto size-5 shrink-0 rotate-[-90deg] self-center text-[var(--color-ink-subtle)] sm:rotate-0 ltr:sm:rotate-180" aria-hidden />

        <div className={cn('flex min-w-0 flex-col gap-1.5 rounded-xl p-2.5', STATE_BOX[state])} data-testid={`rule-does-${rule.id}`}>
          {shownActions.map((action, i) => {
            const Icon = ACTION_ICON[action.type] ?? Zap
            const text = t(`automation.action_.${action.type}`, { defaultValue: action.type })

            return (
              <p key={i} className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-medium" title={text}>
                <Icon className="size-4 shrink-0 text-[var(--brand)]" aria-hidden /><span className="truncate">{text}</span>
              </p>
            )
          })}
          {hiddenActions > 0 && <span className="w-fit rounded-full bg-[var(--color-surface)] px-1.5 text-[0.75rem] font-semibold">+{hiddenActions}</span>}
        </div>
      </div>

      <footer className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5 text-[0.8125rem]">
        <span className="min-w-0 flex-1 truncate text-[var(--color-ink-subtle)]">
          {rule.last_run ? (
            <>
              <span className={cn('font-semibold', rule.last_run.outcome === 'failed' ? 'text-[var(--color-danger)]' : rule.last_run.outcome === 'applied' ? 'text-[var(--brand)]' : 'text-[var(--color-ink-muted)]')}>{t(`automation.outcome.${rule.last_run.outcome}`)}</span>
              {' · '}{formatRelative(rule.last_run.at, i18n.language)}
              {attempts > 0 && (
                <span data-testid={`rule-stats-${rule.id}`}>
                  {' · '}{t('automation.table.success', { rate: Math.round(((rule.stats?.applied ?? 0) / attempts) * 100) })}
                  {(rule.stats?.failed ?? 0) > 0 && <span className="text-[var(--color-danger)]"> · {t('automation.table.failures', { n: rule.stats?.failed })}</span>}
                </span>
              )}
            </>
          ) : (
            t('automation.table.neverRan')
          )}
        </span>
        {rule.cap_today && (
          <span
            className={cn('inline-flex shrink-0 items-center gap-1 rounded-full px-1.5 py-0.5 tabular-nums', rule.cap_today.left === 0 ? 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]' : 'bg-[var(--color-chrome-fill)]')}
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
      </footer>
    </li>
  )
}
