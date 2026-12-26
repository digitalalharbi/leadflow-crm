import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Lock, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { CompactList, CompactRow, Skeleton } from '@/components/ui'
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
      <CompactList testId="access-grid">
        {rows.map((row) => {
          const open = data.roles.filter((r) => row.roles[r])
          const who = !row.enabled ? t('platformAdmin.accessOff') : open.length === 0 ? t('platformAdmin.accessNone') : open.map(label).join(' · ')

          return (
            <CompactRow
              key={row.module}
              testId={`access-${row.module}`}
              tone={!row.enabled ? 'bad' : open.length === 0 ? 'neutral' : 'good'}
              mark={!row.enabled ? t('platformAdmin.accessOff') : who}
              icon={row.enabled ? ShieldCheck : Lock}
              title={t(`platformAdmin.module.${row.module}`)}
              subtitle={who}
              figure={`${open.length}/${data.roles.length}`}
              className={cn(!row.enabled && 'opacity-70')}
            >
              <span hidden data-enabled={row.enabled} />
            </CompactRow>
          )
        })}
      </CompactList>
    </section>
  )
}
