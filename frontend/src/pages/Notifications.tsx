import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bell, BellOff, CheckCheck, Mail, MailOpen, Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { projectListQuery } from '@/features/leads'
import { NotificationChannels } from '@/components/communications/NotificationChannels'
import { NotificationPrefsCard } from '@/components/profile/NotificationPrefsCard'
import { Button, Card, CompactList, CompactRow, EmptyState, ErrorState, PageHeader, SkeletonTable, buttonClasses } from '@/components/ui'
import {
  fetchNotificationPage, markAllNotificationsRead, markNotificationRead, markNotificationUnread, notificationTarget,
  type NotificationFilters, type NotificationSeverity,
} from '@/features/notifications'
import { fetchNotificationPrefs, saveNotificationPrefs, type AlertCategory } from '@/features/notificationPrefs'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'
import type { AppNotification } from '@/types/api'

const SEVERITIES: NotificationSeverity[] = ['critical', 'warning', 'info']
const CATEGORIES: AlertCategory[] = ['customer_reply', 'approval_needed', 'new_lead', 'hot_lead', 'interested_lead', 'visit_requested', 'reservation_intent', 'sla_breach', 'task_due', 'appointment', 'reservation', 'sale', 'high_value', 'automation_failure', 'tracking_failure', 'budget_anomaly', 'integration_failure']

/**
 * The notification centre: everything the bell has ever said to this person, filterable by what matters
 * (unread, how serious, which kind), each one a way into the lead or screen it is about, and — on the
 * second tab — how and when they want to be told. The bell keeps showing the latest few.
 */
export function NotificationsPage() {
  const { t, i18n } = useTranslation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'settings' ? 'settings' : 'inbox'

  const [filters, setFilters] = useState<NotificationFilters>({ read: 'all', severity: '', category: '', q: '' })
  const [showKind, setShowKind] = useState(false)
  const change = (next: Partial<NotificationFilters>) => setFilters((current) => ({ ...current, ...next }))

  const feed = useInfiniteQuery({
    queryKey: ['notifications', 'centre', filters],
    queryFn: ({ pageParam }) => fetchNotificationPage(filters, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta?.has_more ? last.meta.page + 1 : undefined),
    enabled: tab === 'inbox',
  })
  const projects = useQuery(projectListQuery)
  const prefs = useQuery({ queryKey: ['notification-prefs'], queryFn: fetchNotificationPrefs, staleTime: Infinity })

  const rows = feed.data?.pages.flatMap((p) => p.notifications) ?? []
  const counts = feed.data?.pages[0]?.counts
  const unread = feed.data?.pages[0]?.unread_count ?? 0
  const filtered = filters.severity !== '' || filters.category !== '' || !!filters.project || filters.q.trim() !== '' || filters.read !== 'all'

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['notifications'] })
  const onError = (caught: unknown) => toast(translateError(caught), 'error')
  const read = useMutation({ mutationFn: markNotificationRead, onSuccess: refresh, onError })
  const unreadAgain = useMutation({ mutationFn: markNotificationUnread, onSuccess: refresh, onError })
  const readAll = useMutation({
    mutationFn: () => markAllNotificationsRead({ ...(filters.severity ? { severity: filters.severity } : {}), ...(filters.category ? { category: filters.category } : {}) }),
    onSuccess: refresh,
    onError,
  })
  const resume = useMutation({
    mutationFn: () => saveNotificationPrefs({ snooze: 'off' }),
    onSuccess: (confirmed) => queryClient.setQueryData(['notification-prefs'], confirmed),
    onError,
  })

  const snoozedUntil = prefs.data?.snooze_until ?? null

  const open = (n: AppNotification) => {
    if (!n.read_at) read.mutate(n.id)
    const target = notificationTarget(n)
    if (target) navigate(target)
  }

  return (
    <div className="space-y-4" data-testid="notifications-page">
      <PageHeader
        title={t('notifications.centre.title')}
        subtitle={t('notifications.centre.subtitle')}
        actions={tab === 'inbox' && unread > 0 ? (
          <Button variant="secondary" icon={<CheckCheck className="size-4" aria-hidden />} loading={readAll.isPending} onClick={() => readAll.mutate()} data-testid="notifications-read-all">
            {filters.severity || filters.category ? t('notifications.centre.readShown') : t('notifications.markAllRead')}
          </Button>
        ) : undefined}
      />

      <div role="tablist" className="inline-flex gap-1 rounded-full bg-[var(--color-chrome-fill)] p-0.5">
        {(['inbox', 'settings'] as const).map((key) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={tab === key}
            data-testid={`notifications-tab-${key}`}
            onClick={() => setParams(key === 'inbox' ? {} : { tab: key }, { replace: true })}
            className={cn('pressable rounded-full px-4 py-1.5 text-[0.9375rem] font-semibold', tab === key ? 'bg-[var(--color-surface)] shadow-[var(--shadow-card)]' : 'text-[var(--color-ink-muted)]')}
          >
            {t(`notifications.centre.tab.${key}`)}
            {key === 'inbox' && unread > 0 && <span className="tabular ms-1.5 rounded-full bg-[var(--brand)] px-1.5 text-[0.75rem] text-[var(--brand-ink)]">{unread}</span>}
          </button>
        ))}
      </div>

      {snoozedUntil && (
        <p className="t-small flex flex-wrap items-center gap-2 rounded-xl bg-[color-mix(in_srgb,var(--color-warning)_12%,transparent)] p-2.5" data-testid="notifications-paused">
          <BellOff className="size-4 shrink-0 text-[var(--color-warning)]" aria-hidden />
          <span className="flex-1">{t('notifications.centre.paused', { time: formatRelative(snoozedUntil, i18n.language) })}</span>
          <button type="button" onClick={() => resume.mutate()} className="font-semibold text-[var(--brand)] underline" data-testid="notifications-resume">{t('notifications.centre.resume')}</button>
        </p>
      )}

      <NotificationChannels />

      {tab === 'settings' ? (
        <NotificationPrefsCard />
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-x-4 gap-y-2" data-testid="notifications-filters">
            <label className="relative block min-w-48 flex-1">
              <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-muted)]" aria-hidden />
              <input
                type="search"
                value={filters.q}
                onChange={(e) => change({ q: e.target.value })}
                placeholder={t('notifications.centre.search')}
                aria-label={t('notifications.centre.search')}
                data-testid="notifications-search"
                className="field !ps-9"
              />
            </label>
            <FilterChips
              label={t('notifications.centre.show')}
              testId="notifications-filter-read"
              value={filters.read === 'unread' ? 'unread' : ''}
              onChange={(key) => change({ read: key === 'unread' ? 'unread' : 'all' })}
              allLabel={t('notifications.centre.all')}
              options={[{ key: 'unread', label: `${t('notifications.centre.unread')}${unread ? ` (${unread})` : ''}` }]}
            />
            <FilterChips
              label={t('notifications.centre.severity')}
              testId="notifications-filter-severity"
              value={filters.severity}
              onChange={(key) => change({ severity: key as NotificationFilters['severity'] })}
              allLabel={t('notifications.centre.all')}
              options={SEVERITIES.map((key) => ({ key, label: `${t(`notifications.centre.level.${key}`)}${counts?.severity[key] ? ` (${counts.severity[key]})` : ''}` }))}
            />
            {(projects.data?.length ?? 0) > 1 && (
              <OptionChips
                label={t('notifications.centre.project')}
                testId="notifications-filter-project"
                value={filters.project ?? ''}
                onChange={(key) => change({ project: key })}
                options={[{ key: '', label: t('notifications.centre.allProjects') }, ...(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))]}
              />
            )}
            <button
              type="button"
              aria-pressed={showKind || filters.category !== ''}
              onClick={() => setShowKind((v) => !v)}
              data-testid="notifications-kind-toggle"
              className={cn('pressable min-h-7 rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium sm:hidden', showKind || filters.category !== '' ? 'bg-[var(--brand)] text-white' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
            >
              {t('notifications.centre.kind')}
            </button>
            <FilterChips
              className={cn(!showKind && filters.category === '' && 'max-sm:hidden')}
              label={t('notifications.centre.kind')}
              testId="notifications-filter-category"
              value={filters.category}
              onChange={(key) => change({ category: key as NotificationFilters['category'] })}
              allLabel={t('notifications.centre.all')}
              options={CATEGORIES.map((key) => ({ key, label: `${t(`alerts.category.${key}`)}${counts?.category[key] ? ` (${counts.category[key]})` : ''}` }))}
            />
          </div>

          <Card className="overflow-hidden" data-testid="notifications-list">
            {feed.isPending ? (
              <SkeletonTable rows={6} />
            ) : feed.isError ? (
              <ErrorState message={translateError(feed.error)} onRetry={() => void feed.refetch()} />
            ) : rows.length === 0 ? (
              <EmptyState
                icon={<Bell className="size-6" aria-hidden />}
                title={filtered ? t('notifications.centre.emptyFiltered') : t('notifications.centre.empty')}
                body={filtered ? undefined : t('notifications.centre.emptyBody')}
                actions={filtered
                  ? <Button variant="secondary" onClick={() => setFilters({ read: 'all', severity: '', category: '', q: '' })} data-testid="notifications-clear">{t('notifications.centre.clear')}</Button>
                  : <Link to="/settings/profile" className="t-small font-semibold text-[var(--brand)] underline">{t('notifications.centre.tab.settings')}</Link>}
              />
            ) : (
              <CompactList testId="notifications-cards" className="rounded-none border-0">
                {rows.map((n) => {
                  const target = notificationTarget(n)
                  const severity = n.data.severity
                  const title = n.data.title ?? t(`notifications.${n.type}`, { defaultValue: '' })
                  const kind = n.category ? t(`alerts.category.${n.category}`, { defaultValue: '' }) : ''

                  return (
                    <CompactRow
                      key={n.id}
                      testId="notification-row"
                      selected={!n.read_at}
                      tone={severity === 'critical' ? 'bad' : severity === 'warning' ? 'warn' : 'neutral'}
                      mark={severity ? t(`notifications.centre.level.${severity}`, { defaultValue: '' }) : ''}
                      icon={n.read_at ? MailOpen : Bell}
                      title={title || t('notifications.centre.untitled')}
                      subtitle={[kind, n.data.body].filter(Boolean).join(' — ') || null}
                      figure={<span className="text-[0.8125rem] font-medium">{formatRelative(n.created_at, i18n.language)}</span>}
                      action={(
                        <span className="flex items-center gap-1">
                          <button type="button" onClick={() => open(n)} disabled={!target && !!n.read_at} className={buttonClasses('outline', 'sm')} data-testid="notification-open">{target ? t('notifications.centre.open') : t('notifications.centre.markRead')}</button>
                          <button
                            type="button"
                            title={n.read_at ? t('notifications.centre.markUnread') : t('notifications.centre.markRead')}
                            aria-label={n.read_at ? t('notifications.centre.markUnread') : t('notifications.centre.markRead')}
                            data-testid={n.read_at ? 'notification-mark-unread' : 'notification-mark-read'}
                            onClick={() => (n.read_at ? unreadAgain.mutate(n.id) : read.mutate(n.id))}
                            className="pressable grid size-8 shrink-0 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--color-chrome-fill)]"
                          >
                            {n.read_at ? <Mail className="size-4" aria-hidden /> : <MailOpen className="size-4" aria-hidden />}
                          </button>
                        </span>
                      )}
                    />
                  )
                })}
              </CompactList>
            )}
            {feed.hasNextPage && (
              <div className="border-t border-[var(--color-border)] p-3 text-center">
                <Button variant="secondary" loading={feed.isFetchingNextPage} onClick={() => void feed.fetchNextPage()} data-testid="notifications-more">{t('notifications.centre.more')}</Button>
              </div>
            )}
          </Card>
        </>
      )}
    </div>
  )
}
