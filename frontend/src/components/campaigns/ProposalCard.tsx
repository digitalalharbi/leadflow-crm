import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  Bot, Check, CirclePause, CirclePlay, Copy, Megaphone, Pencil, ShieldAlert, Sparkles, Target, Wallet, X,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, BoardCard, Button, Input, Modal } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { StatusPill, type StatusKey } from '@/components/visual'
import { approveProposal, editProposal, rejectProposal, type Proposal } from '@/features/proposals'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatMoneyCompact, formatNumber, formatRelative } from '@/lib/format'

const ACTION_ICON: Record<string, LucideIcon> = {
  pause: CirclePause,
  resume: CirclePlay,
  update_budget: Wallet,
  duplicate_ad_set: Copy,
  create_campaign: Megaphone,
  update_creative: Sparkles,
  update_targeting: Target,
}

const STATUS: Record<Proposal['status'], StatusKey> = {
  pending: 'pending',
  approved: 'active',
  executing: 'active',
  executed: 'completed',
  rejected: 'paused',
  failed: 'risk',
  blocked: 'attention',
}

const TONE: Record<Proposal['status'], Tone> = { pending: 'warn', approved: 'good', executing: 'good', executed: 'good', rejected: 'neutral', failed: 'bad', blocked: 'bad' }

/**
 * One change somebody wants made, as an action card: what, to which campaign,
 * why, what it should do — and approve, reject or edit. The same card in the
 * approval inbox and inside an agent's reply, so deciding works the same way
 * wherever the proposal turns up.
 */
export function ProposalCard({ proposal: initial, currency }: { proposal: Proposal; currency: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [p, setP] = useState(initial)
  const [editing, setEditing] = useState(false)
  const [budget, setBudget] = useState(String(Number(initial.payload.daily_budget_minor ?? 0) / 100))

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['proposals'] })
    void queryClient.invalidateQueries({ queryKey: ['campaigns'] })
  }

  const decide = useMutation({
    mutationFn: (how: 'approve' | 'reject') => (how === 'approve' ? approveProposal(p.id) : rejectProposal(p.id)),
    onSuccess: ({ proposal }) => {
      setP(proposal)
      refresh()
      toast(t(`proposals.result.${proposal.status}`, { defaultValue: t('proposals.result.default') }), proposal.status === 'failed' || proposal.status === 'blocked' ? 'error' : 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const edit = useMutation({
    mutationFn: () => editProposal(p.id, { ...p.payload, daily_budget_minor: Math.round(Number(budget) * 100) }),
    onSuccess: ({ proposal }) => {
      setP(proposal)
      setEditing(false)
      refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const Icon = ACTION_ICON[p.action] ?? Sparkles
  const open = p.status === 'pending' || p.status === 'blocked'
  const money = (minor: unknown) => formatMoneyCompact(typeof minor === 'number' ? minor / 100 : null, currency, i18n.language)

  return (
    <>
      <BoardCard
        testId="proposal-card"
        attrs={{ 'data-status': p.status, 'data-approval': p.approval }}
        tone={TONE[p.status]}
        icon={Icon}
        className={open ? undefined : 'opacity-70'}
        title={t(`proposals.action.${p.action}`, { defaultValue: p.action })}
        subtitle={[p.campaign?.name, p.ad_set, p.ad].filter(Boolean).join(' › ') || undefined}
        figure={p.action === 'update_budget' ? <span className="text-[1rem]" dir="ltr">{money(p.campaign?.daily_budget_minor)} → {money(p.payload.daily_budget_minor)}</span> : undefined}
        badge={
          <span className="flex shrink-0 flex-col items-end gap-1">
            <StatusPill status={STATUS[p.status]} />
            {p.approval === 'self' && <Badge tone="info">{t('proposals.selfBadge')}</Badge>}
          </span>
        }
        what={<span dir="auto" title={p.reason}>{p.reason}</span>}
        whatIcon={Bot}
        decision={
          <span className="flex min-w-0 flex-col gap-1">
            {p.effect && (
              <span className="flex min-w-0 flex-wrap items-center gap-1" data-testid="proposal-effect">
                <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold" dir="ltr">{formatNumber(p.effect.customers_tied, i18n.language)} {t('proposalEffect.customers')}</span>
                {p.effect.change_pct !== null && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold" dir="ltr" data-testid="proposal-effect-pct">{p.effect.change_pct > 0 ? '+' : ''}{formatNumber(p.effect.change_pct, i18n.language)}%</span>}
                {p.effect.status_to && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold">{t(`proposalEffect.status.${p.effect.status_to}`)}</span>}
                <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold">{t('proposalEffect.waits')}</span>
              </span>
            )}
            {p.expected_impact ? <span dir="auto">↗ {p.expected_impact}</span> : p.policy.blocks.length === 0 && !p.error ? '—' : null}
            {p.policy.blocks.length > 0 && (
              <ul className="space-y-1" data-testid="proposal-blocks">
                {p.policy.blocks.map((b) => (
                  <li key={b} className="flex items-center gap-1.5 text-[var(--color-danger)]">
                    <ShieldAlert className="size-3.5 shrink-0" aria-hidden />
                    {t(`proposals.block.${b}`, {
                      ...p.policy.limits,
                      max: money(p.policy.limits.max_minor),
                      min: money(p.policy.limits.min_minor),
                      ceiling: money(p.policy.limits.ceiling_minor),
                      defaultValue: b,
                    })}
                  </li>
                ))}
              </ul>
            )}
            {p.error && <span className="text-[var(--color-danger)]">{p.error}</span>}
          </span>
        }
        meta={
          <span className="inline-flex items-center gap-1.5">
            {p.proposed_by === 'agent' && <Bot className="size-3.5" aria-hidden />}
            {p.agent ? t(`agents.name.${p.agent}`, { defaultValue: p.agent }) : p.proposer}
            {p.created_at && ` · ${formatRelative(p.created_at, i18n.language)}`}
          </span>
        }
        foot={open ? (
          <>
            {p.status === 'pending' && (
              <Button size="sm" icon={<Check className="size-4" />} loading={decide.isPending && decide.variables === 'approve'} onClick={() => decide.mutate('approve')} data-testid="proposal-approve">
                {t('proposals.approve')}
              </Button>
            )}
            <Button size="sm" variant="ghost" icon={<X className="size-4" />} loading={decide.isPending && decide.variables === 'reject'} onClick={() => decide.mutate('reject')} data-testid="proposal-reject">
              {t('proposals.reject')}
            </Button>
            {p.action === 'update_budget' && (
              <Button size="sm" variant="ghost" icon={<Pencil className="size-4" />} onClick={() => setEditing(true)} data-testid="proposal-edit">
                {t('proposals.edit')}
              </Button>
            )}
          </>
        ) : undefined}
      />

      <Modal
        open={editing}
        onClose={() => setEditing(false)}
        title={t('proposals.editTitle')}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setEditing(false)}>{t('common.cancel')}</Button>
            <Button loading={edit.isPending} onClick={() => edit.mutate()} data-testid="proposal-save">{t('common.save')}</Button>
          </>
        }
      >
        <Input label={t('proposals.newBudget')} type="number" min="1" step="1" dir="ltr" value={budget} onChange={(e) => setBudget(e.target.value)} data-testid="proposal-budget" />
      </Modal>
    </>
  )
}
