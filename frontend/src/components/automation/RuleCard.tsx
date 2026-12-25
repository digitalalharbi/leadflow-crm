import { Copy, Eye, Filter, Gauge, Pencil, Trash2, Users, Zap } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BoardCard, Button } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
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

const STATE_TONE: Record<State, Tone> = { ok: 'good', hold: 'warn', bad: 'bad', off: 'neutral' }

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

  const subtitle = `${t(rule.is_enabled ? 'automation.on' : 'automation.off')} · ${rule.project ?? t('automation.table.allProjects')}`

  return (
    <BoardCard
      as="li"
      testId={`rule-row-${rule.id}`}
      attrs={{ 'data-state': state }}
      tone={STATE_TONE[state]}
      title={rule.name}
      subtitle={subtitle}
      mark={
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
      }
      badge={
        <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={t(`automation.modeHint.${mode}`)} data-testid={`rule-mode-${rule.id}`}>
          {t(`automation.mode.${mode}`)}
        </span>
      }
      whatTestId={`rule-why-${rule.id}`}
      what={
        <span className="flex min-w-0 flex-col gap-1.5">
          <span className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-semibold text-[var(--color-ink)]">
            <Zap className="size-4 shrink-0 text-[var(--brand)]" aria-hidden />
            <span className="truncate" title={t(`automation.trigger.${rule.trigger}`)}>{t(`automation.trigger.${rule.trigger}`)}</span>
          </span>
          {rule.conditions.length === 0 ? (
            <span className="flex items-center gap-1.5"><Filter className="size-3.5 shrink-0" aria-hidden />{t('automation.conditionCount', { count: 0 })}</span>
          ) : (
            <>
              {shownConditions.map((item, i) => {
                const text = isGroup(item) ? t('automation.flow.group', { count: item.conditions.length }) : describeCondition(t, item)

                return (
                  <span key={i} className="flex min-w-0 items-center gap-1.5" title={text}>
                    <Filter className="size-3.5 shrink-0 text-[var(--color-warning)]" aria-hidden /><span className="truncate" title={text}>{text}</span>
                  </span>
                )
              })}
              {hiddenConditions > 0 && <span className="w-fit rounded-full bg-[var(--color-chrome-fill)] px-1.5 text-[0.75rem] font-semibold">+{hiddenConditions}</span>}
            </>
          )}
          <Link
            to={`/leads?rule_match=${rule.id}`}
            className="mt-auto inline-flex w-fit items-center gap-1.5 rounded-full bg-[var(--brand-soft)] min-h-7 px-2.5 py-0.5 text-[0.8125rem] font-bold text-[var(--brand)]"
            title={t('automation.designer.matchNowOpen')}
            data-testid={`rule-match-${rule.id}`}
          >
            <Users className="size-3.5" aria-hidden />
            <span className="tabular-nums" dir="ltr">{match ? `${formatNumber(match.count, i18n.language)}${match.capped ? '+' : ''}` : '—'}</span>
            <span className="font-semibold">{t('automation.designer.matchNowShort')}</span>
          </Link>
        </span>
      }
      decisionTestId={`rule-does-${rule.id}`}
      decision={
        <span className="flex min-w-0 flex-col gap-1.5 text-[var(--color-ink)]">
          {shownActions.map((action, i) => {
            const Icon = ACTION_ICON[action.type] ?? Zap
            const text = t(`automation.action_.${action.type}`, { defaultValue: action.type })

            return (
              <span key={i} className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-medium" title={text}>
                <Icon className="size-4 shrink-0 text-[var(--brand)]" aria-hidden /><span className="truncate" title={text}>{text}</span>
              </span>
            )
          })}
          {hiddenActions > 0 && <span className="w-fit rounded-full bg-[var(--color-surface)] px-1.5 text-[0.75rem] font-semibold">+{hiddenActions}</span>}
        </span>
      }
      foot={
        <>
          <span className="min-w-0 flex-1 truncate font-normal text-[var(--color-ink-subtle)]" title={rule.last_run ? `${t(`automation.outcome.${rule.last_run.outcome}`)} · ${formatRelative(rule.last_run.at, i18n.language)}` : undefined}>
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
        </>
      }
    />
  )
}
