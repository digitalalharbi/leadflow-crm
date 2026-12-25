import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { CalendarX2, ShieldCheck, UserX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Card, Modal } from '@/components/ui'
import { closeAutomatedFollowUps, fetchTeamHealth, reassignIdleLeads } from '@/features/myDay'
import { fetchQualificationRules, runQualificationRules, saveQualificationRules } from '@/features/qualification'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { useAuth, can } from '@/stores/auth'
import { useUi } from '@/stores/ui'

type Which = 'stale' | 'idle' | 'rules'

/**
 * Three decisions the team owes, each a card: what the server counted over every lead the manager may see, why it
 * matters, and the one action that clears it, asked for before it runs. Nothing is drawn for a team with none of them.
 */
export function TeamDecisions() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const manager = can.seeAllLeads(user)
  const [open, setOpen] = useState<Which | null>(null)
  const [days, setDays] = useState('30')
  const [to, setTo] = useState('')

  const health = useQuery({ queryKey: ['my-day-health'], queryFn: fetchTeamHealth, enabled: manager })
  const data = health.data
  const rules = useQuery({ queryKey: ['qualification-rules-state'], queryFn: fetchQualificationRules, enabled: Boolean(data?.can_change_rules) })
  const preview = useQuery({ queryKey: ['qualification-run-preview'], queryFn: () => runQualificationRules(true), enabled: open === 'rules' })

  const done = (message: string) => {
    setOpen(null)
    toast(message, 'success')
    for (const queryKey of [['my-day-health'], ['my-day-risk'], ['my-day'], ['follow-ups'], ['follow-up-counts'], ['leads'], ['dashboard'], ['qualification-rules-state'], ['qualification']]) void queryClient.invalidateQueries({ queryKey })
  }
  const fail = (caught: unknown) => toast(translateError(caught), 'error')

  const close = useMutation({ mutationFn: () => closeAutomatedFollowUps(Number(days)), onSuccess: (r) => done(t('teamDecisions.stale.done', { closed: r.closed, remaining: r.remaining })), onError: fail })
  const reassign = useMutation({ mutationFn: () => reassignIdleLeads(to), onSuccess: (r) => done(t('teamDecisions.idle.done', { moved: r.moved, skipped: r.skipped })), onError: fail })
  const activate = useMutation({
    mutationFn: async () => { await saveQualificationRules({ is_enabled: true }); return runQualificationRules(false) },
    onSuccess: (r) => done(t('teamDecisions.rules.done', { changed: r.changed })),
    onError: fail,
  })

  if (!manager || !data) return null

  const late = data.late_follow_ups
  const idle = data.idle_reps
  const q = data.qualification
  const rulesOff = rules.data ? !rules.data.is_enabled : false
  const cards: Array<{ key: Which; Icon: LucideIcon; show: boolean; why: string; extra?: string; action: boolean; link?: string }> = [
    { key: 'stale', Icon: CalendarX2, show: late.automated > 0, why: t('teamDecisions.stale.why', { automated: formatNumber(late.automated, i18n.language), total: formatNumber(late.total, i18n.language), days: late.oldest_days ?? 0 }), extra: late.worst_rep ? t('teamDecisions.stale.worst', { name: late.worst_rep.name, count: formatNumber(late.worst_rep.late, i18n.language) }) : undefined, action: true, link: '/follow-ups' },
    { key: 'idle', Icon: UserX, show: idle.open_leads > 0, why: t('teamDecisions.idle.why', { leads: formatNumber(idle.open_leads, i18n.language), reps: idle.rep_count }), extra: idle.reps.map((r) => r.name).slice(0, 3).join('، '), action: idle.candidates.length > 0 },
    { key: 'rules', Icon: ShieldCheck, show: q.unassessed > 0 && (rulesOff || q.qualified === 0), why: t('teamDecisions.rules.why', { unassessed: formatNumber(q.unassessed, i18n.language), qualified: formatNumber(q.qualified, i18n.language) }), action: data.can_change_rules && rulesOff, link: '/leads?qualification_status=unqualified' },
  ]
  const visible = cards.filter((c) => c.show)

  if (visible.length === 0) return null

  const approve = open === 'stale' ? () => close.mutate() : open === 'idle' ? () => reassign.mutate() : () => activate.mutate()
  const busy = close.isPending || reassign.isPending || activate.isPending

  return (
    <div className="mb-4 grid gap-2 sm:grid-cols-2 xl:grid-cols-3" data-testid="team-decisions">
      {visible.map(({ key, Icon, why, extra, action, link }) => (
        <Card key={key} className="min-w-0 p-3" data-testid={`decision-${key}`}>
          <p className="mb-1 flex items-center gap-1.5 font-semibold"><Icon className="size-4 shrink-0 text-[var(--color-warning)]" aria-hidden /><span className="truncate">{t(`teamDecisions.${key}.title`)}</span></p>
          <p className="text-[0.9375rem]">{why}</p>
          {extra && <p className="t-caption mt-0.5 truncate" title={extra}>{extra}</p>}
          <div className="mt-2 flex flex-wrap gap-1.5">
            {action && <Button size="sm" data-testid={`decide-${key}`} onClick={() => setOpen(key)}>{t(`teamDecisions.${key}.button`)}</Button>}
            {link && <Link to={link} className="inline-flex min-h-7 items-center text-[0.875rem] font-semibold text-[var(--brand)]">{t('teamDecisions.open')}</Link>}
          </div>
        </Card>
      ))}

      <Modal open={open !== null} onClose={() => setOpen(null)} title={open ? t(`teamDecisions.${open}.title`) : ''} description={t('teamDecisions.approval')}
        footer={(<><Button variant="ghost" onClick={() => setOpen(null)}>{t('common.cancel')}</Button><Button loading={busy} disabled={(open === 'idle' && to === '') || (open === 'rules' && !preview.data)} data-testid="decide-approve" onClick={approve}>{t('teamDecisions.approve')}</Button></>)}>
        {open === 'stale' && (
          <div className="space-y-2" data-testid="decide-dialog">
            <p className="text-[0.9375rem]">{t('teamDecisions.stale.scope', { automated: formatNumber(late.automated, i18n.language) })}</p>
            <OptionChips label={t('teamDecisions.stale.older')} testId="decide-days" value={days} onChange={setDays} options={['30', '60', '90'].map((d) => ({ key: d, label: t('teamDecisions.stale.days', { count: Number(d) }) }))} />
          </div>
        )}
        {open === 'idle' && (
          <div className="space-y-2" data-testid="decide-dialog">
            <p className="text-[0.9375rem]">{t('teamDecisions.idle.scope', { leads: formatNumber(idle.open_leads, i18n.language) })}</p>
            <OptionChips label={t('teamDecisions.idle.to')} testId="decide-to" value={to} onChange={setTo} options={idle.candidates.map((c) => ({ key: c.id, label: c.name }))} />
          </div>
        )}
        {open === 'rules' && (
          <div className="space-y-2" data-testid="decide-dialog">
            <p className="text-[0.9375rem]">{preview.data ? t('teamDecisions.rules.preview', { scanned: formatNumber(preview.data.scanned, i18n.language), changed: formatNumber(preview.data.changed, i18n.language) }) : t('teamDecisions.rules.loading')}</p>
          </div>
        )}
      </Modal>
    </div>
  )
}
