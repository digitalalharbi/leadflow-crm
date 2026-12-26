import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Lock, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { BoardGrid, Skeleton } from '@/components/ui'
import { FilterChips, Hint } from '@/components/boards'
import { cn } from '@/lib/cn'

interface Matrix {
  roles: string[]
  custom_labels?: Record<string, string>
  rows: Array<{ module: string; enabled: boolean; roles: Record<string, boolean> }>
}

/**
 * Who can reach what in this company, as one card per module: the roles that reach it are lit, the rest are dim, and a
 * module the owner switched off is shown as locked. Choosing a role narrows the board to what that role can open.
 * The chain is the one the API applies; project limits narrow it further for each person.
 */
export function AccessMatrix({ tenantId }: { tenantId: string }) {
  const { t } = useTranslation()
  const [role, setRole] = useState('')
  const { data, isLoading } = useQuery({
    queryKey: ['platform-access-matrix', tenantId],
    queryFn: () => apiGet<Matrix>(`/super-admin/tenants/${tenantId}/access-matrix`),
  })

  if (isLoading || !data) return <Skeleton className="h-32" />

  const label = (r: string) => data.custom_labels?.[r] ?? t(`roles.${r}`, { defaultValue: r })
  const rows = role ? data.rows.filter((row) => row.roles[role]) : data.rows

  return (
    <section className="space-y-2" data-testid="access-matrix">
      <p className="flex items-center gap-1 t-caption"><Hint text={t('platformAdmin.matrixHint')} /></p>
      <FilterChips label={t('platformAdmin.accessRole')} allLabel={t('platformAdmin.audit2.all')} testId="access-role" options={data.roles.map((r) => ({ key: r, label: label(r) }))} value={role} onChange={setRole} />
      <BoardGrid min="15rem" testId="access-grid" fill>
        {rows.map((row) => {
          const open = data.roles.filter((r) => row.roles[r])
          const share = data.roles.length ? (open.length / data.roles.length) * 100 : 0
          return (
            <div key={row.module} data-testid={`access-${row.module}`} data-enabled={row.enabled} className={cn('flex min-w-0 flex-col gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', !row.enabled && 'opacity-70')}>
              <div className="flex min-w-0 items-center gap-2">
                {row.enabled ? <ShieldCheck className="size-4 shrink-0 text-[var(--brand)]" aria-hidden /> : <Lock className="size-4 shrink-0" aria-hidden />}
                <p className="min-w-0 flex-1 truncate text-[0.9375rem] font-bold" title={t(`platformAdmin.module.${row.module}`)}>{t(`platformAdmin.module.${row.module}`)}</p>
                <span className="shrink-0 text-[0.875rem] font-bold tabular-nums" dir="ltr">{open.length}/{data.roles.length}</span>
              </div>
              <div className="h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden><div className="h-full rounded-full bg-[var(--brand)]" style={{ width: `${share}%` }} /></div>
              <span className="flex flex-wrap gap-1" title={!row.enabled ? t('platformAdmin.accessOff') : undefined}>
                {!row.enabled ? <span className="t-caption">{t('platformAdmin.accessOff')}</span> : open.length === 0 ? <span className="t-caption">{t('platformAdmin.accessNone')}</span> : open.map((r) => (
                  <span key={r} data-on className="max-w-full truncate rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--brand)]" title={label(r)}>{label(r)}</span>
                ))}
              </span>
            </div>
          )
        })}
      </BoardGrid>
    </section>
  )
}
