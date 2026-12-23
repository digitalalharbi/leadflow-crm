import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { FolderLock, UserRoundX } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CapabilityMatrix } from '@/components/access/CapabilityMatrix'
import { SeenBoard } from '@/components/access/SeenBoard'
import { OptionChips } from '@/components/boards/FilterChips'
import { Badge, Drawer, Skeleton } from '@/components/ui'
import { fetchRoles } from '@/features/roles'

/**
 * Who can do what: role chips on top, and under the chosen role the areas of the product with the
 * actions it holds, plus what that role sees. It is read from the same table the API enforces, so
 * what it shows is what happens.
 */
export function RolesMatrix({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { t } = useTranslation()
  const { data } = useQuery({ queryKey: ['roles'], queryFn: fetchRoles, enabled: open, staleTime: 5 * 60_000 })
  const [picked, setPicked] = useState('')

  const role = data?.roles.find((r) => r.role === picked) ?? data?.roles[0]
  const held = new Set(Object.entries(role?.grants ?? {}).flatMap(([resource, actions]) => actions.map((a) => `${resource}.${a}`)))

  return (
    <Drawer open={open} onClose={onClose} title={t('roles.matrixTitle')} size="lg" testId="roles-matrix">
      {!data || !role ? (
        <Skeleton className="h-64" />
      ) : (
        <div className="space-y-3" data-testid="roles-matrix-grid">
          <OptionChips
            label={t('users.role')}
            testId="role-row"
            value={role.role}
            onChange={setPicked}
            options={data.roles.map((r) => ({ key: r.role, label: r.custom ? r.label : t(`roles.${r.role}`) }))}
          />
          <div className="flex flex-wrap gap-1">
            {role.scoped && <Badge tone="info"><FolderLock className="size-3" aria-hidden />{t('roles.scoped')}</Badge>}
            {role.external && <Badge tone="warning"><UserRoundX className="size-3" aria-hidden />{t('roles.external')}</Badge>}
          </div>
          <SeenBoard resources={data.resources} held={held} testId="roles-seen" />
          <CapabilityMatrix resources={data.resources} actions={data.actions} grants={role.grants} readOnly cellPrefix={role.role} />
        </div>
      )}
    </Drawer>
  )
}
