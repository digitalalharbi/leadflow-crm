import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { fetchReadableQualificationRules, type CriterionKey } from '@/features/qualification'
import { formatNumber } from '@/lib/format'
import { isExternal } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'

const ORDER: CriterionKey[] = ['reached', 'replied', 'responded_within', 'budget', 'form_answers', 'city', 'source']

/**
 * The rules this customer is judged by, to read and not to change: which facts count, which are required and how many of the
 * rest are enough. For the rep, who needs to know what to ask for. Absent while the rules are off or unread.
 */
export function QualificationRulesRead({ projectId, titled = false }: { projectId?: string | null; titled?: boolean }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  // Internal roles that work on customers only: the server refuses the outside windows and finance, and the card is not drawn for them.
  const allowed = Boolean(user) && !isExternal(user!) && user!.role !== 'finance'
  const { data } = useQuery({ queryKey: ['qualification-rules-read', projectId ?? ''], queryFn: () => fetchReadableQualificationRules(projectId), staleTime: 5 * 60_000, enabled: allowed })

  if (!allowed || !data || !data.is_enabled) return null

  const on = ORDER.filter((key) => data.criteria?.[key]?.enabled)
  if (on.length === 0) return null

  const detail = (key: CriterionKey) => {
    const p = data.criteria[key].params
    if (key === 'responded_within' && p.minutes) return ` ${formatNumber(p.minutes, i18n.language)} ${t('qualify.rulesRead.minutes')}`
    if (key === 'budget' && p.min) return ` ≥ ${formatNumber(p.min, i18n.language)}`
    if (key === 'form_answers' && p.min) return ` ≥ ${formatNumber(p.min, i18n.language)}`
    if ((key === 'city' || key === 'source') && p.values && p.values.length > 0) return `: ${p.values.join('، ')}`
    return ''
  }

  const optional = on.filter((key) => data.criteria[key].mode !== 'required').length

  const body = (
    <div className="space-y-1.5" data-testid="qualification-rules-read">
      <ul className="flex flex-wrap gap-1.5">
        {on.map((key) => (
          <li key={key} data-mode={data.criteria[key].mode} className="inline-flex max-w-full items-center rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium">
            <span className="truncate">{t(`qualify.criteria.${key}.name`)}{detail(key)}{data.criteria[key].mode === 'required' ? ' *' : ''}</span>
          </li>
        ))}
      </ul>
      {optional > 0 && data.min_matches > 0 && (
        <p className="text-[0.8125rem] text-[var(--color-ink-muted)]">{t('qualify.rulesRead.enough', { n: Math.min(data.min_matches, optional) })}</p>
      )}
    </div>
  )

  if (!titled) return body

  return (
    <Card>
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('qualification.title')}</h3>
        {body}
      </CardBody>
    </Card>
  )
}
