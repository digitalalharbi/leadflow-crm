import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Lock, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { BoardCard, BoardGrid, Skeleton } from '@/components/ui'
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
      <h4 className="label-caps">{t('platformAdmin.matrix')} <Hint text={t('platformAdmin.matrixHint')} /></h4>
      <FilterChips label={t('platformAdmin.accessRole')} allLabel={t('platformAdmin.audit2.all')} testId="access-role" options={data.roles.map((r) => ({ key: r, label: label(r) }))} value={role} onChange={setRole} />
      <BoardGrid min="14rem" testId="access-grid" fill>
        {rows.map((row) => {
          const open = data.roles.filter((r) => row.roles[r])
          return (
            <BoardCard
              key={row.module}
              testId={`access-${row.module}`}
              title={t(`platformAdmin.module.${row.module}`)}
              icon={row.enabled ? ShieldCheck : Lock}
              tone={!row.enabled ? 'neutral' : open.length ? 'good' : 'warn'}
              figure={`${open.length}/${data.roles.length}`}
              share={data.roles.length ? (open.length / data.roles.length) * 100 : null}
              what={<span className="flex flex-wrap gap-1">
                {data.roles.map((r) => (
                  <span key={r} data-on={Boolean(row.roles[r])} className={cn('rounded-full px-2 py-0.5 text-[0.75rem]', row.roles[r] ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)] line-through')}>{label(r)}</span>
                ))}
              </span>}
              decision={!row.enabled ? t('platformAdmin.accessOff') : open.length ? t('platformAdmin.accessOpen', { count: open.length }) : t('platformAdmin.accessNone')}
            />
          )
        })}
      </BoardGrid>
    </section>
  )
}
