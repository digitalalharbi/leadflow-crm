import { useEffect, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { PartyPopper } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, EmptyState, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { DayCard, KIND_STYLE } from '@/components/myday/DayCard'
import { OutcomeSheet } from '@/components/myday/OutcomeSheet'
import { TeamBoard } from '@/components/myday/TeamBoard'
import { DAY_KINDS, fetchMyDay, type DayItem, type DayKind } from '@/features/myDay'
import { logContact, recordOutcome } from '@/features/work'
import { apiPatch } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

/**
 * «يومي» — everything a person owes today as one queue.
 *
 * First contacts racing their clock, customers waiting for an answer, today's visits, promises that slipped and
 * promises due today: one row per lead, most urgent first, with the phone, WhatsApp, the result sheet and the
 * snooze one tap away. For those who see every lead the same board turns into the team's queue health.
 */
export function MyDayPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  // The server decides (a rep reading the team board is refused); this only decides whether to offer it.
  const isManager = Boolean(user && user.role !== 'sales' && !user.partner)

  const [view, setView] = useState<'mine' | 'team'>('mine')
  const [kind, setKind] = useState<'' | DayKind>('')
  const [sheet, setSheet] = useState<DayItem | null>(null)

  // One clock for every countdown on the page.
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 30_000)

    return () => window.clearInterval(id)
  }, [])

  const { data, isLoading, isError, error, refetch, dataUpdatedAt } = useQuery({ queryKey: ['my-day'], queryFn: fetchMyDay, refetchInterval: 60_000 })

  const refresh = () => {
    for (const key of ['my-day', 'my-day-team', 'work-summary', 'work-next', 'leads', 'follow-up-counts']) void queryClient.invalidateQueries({ queryKey: [key] })
  }

  const done = useMutation({
    mutationFn: (item: DayItem) => recordOutcome({ lead_id: item.id, outcome: 'contacted' }),
    onSuccess: () => { toast(t('work.recorded.contacted'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const snooze = useMutation({
    mutationFn: ({ item, until }: { item: DayItem; until: string }) => apiPatch(`/follow-ups/${item.follow_up_id}`, { due_at: until }),
    onSuccess: () => { toast(t('myDay.snoozed'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // Pressing call or WhatsApp is the contact: it starts the record the result sheet then closes.
  const contact = (item: DayItem, channel: 'call' | 'whatsapp') => { void logContact(item.id, { channel }).then(refresh).catch(() => undefined) }

  const items = useMemo(() => (data?.items ?? []).filter((item) => !kind || item.kinds.includes(kind)), [data, kind])

  const header = (
    <PageHeader
      title={t('myDay.title')}
      actions={<LastUpdated at={dataUpdatedAt || undefined} />}
    />
  )

  return (
    <div className="space-y-2.5" data-testid="my-day">
      {header}
      {isManager && (
        <OptionChips label={t('myDay.view')} testId="day-view" value={view} onChange={(v) => setView(v as 'mine' | 'team')}
          options={[{ key: 'mine', label: t('myDay.mine') }, { key: 'team', label: t('myDay.team.title') }]} />
      )}

      {view === 'team' ? <TeamBoard /> : isLoading ? (
        <Skeleton className="h-64 w-full" />
      ) : isError ? (
        <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
      ) : data && (
        <>
          <FilterChips
            label={t('myDay.kinds')}
            testId="day-kind"
            value={kind}
            onChange={(k) => setKind(k as '' | DayKind)}
            allLabel={`${t('myDay.all')} ${data.counts.total}`}
            options={DAY_KINDS.map((k) => ({ key: k, label: `${t(`myDay.kind.${k}`)} ${data.counts[k]}`, color: KIND_STYLE[k].color }))}
          />
          {items.length === 0 ? (
            <Card><CardBody data-testid="day-empty"><EmptyState icon={<PartyPopper className="size-6" aria-hidden />} title={t('myDay.empty.title')} body={t('myDay.empty.body')} /></CardBody></Card>
          ) : (
            <div className="grid grid-cols-1 gap-2 lg:grid-cols-2" data-testid="day-list">
              {items.map((item) => (
                <DayCard key={item.id} item={item} snooze={data.snooze} now={now} busy={done.isPending}
                  onDone={(i) => done.mutate(i)} onOutcome={setSheet} onCall={contact}
                  onSnooze={(i, until) => snooze.mutate({ item: i, until })} />
              ))}
            </div>
          )}
          {data.truncated && <p className="t-caption" data-testid="day-truncated">{t('myDay.truncated')}</p>}
          <OutcomeSheet item={sheet} snooze={data.snooze} onClose={() => setSheet(null)} />
        </>
      )}
    </div>
  )
}
