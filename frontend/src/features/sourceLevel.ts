import { useQuery } from '@tanstack/react-query'
import { apiGet } from '@/lib/api'

export type SourceKind = 'ad' | 'form' | 'sheet' | 'webhook' | 'chat' | 'import' | 'manual' | 'other' | 'unknown'
export type StepAvailability = 'yes' | 'partial' | 'no' | null

/** One source family at the top of the hierarchy: ad platforms and every other door in one list, each with its mark. */
export interface SourceLevelRow {
  level: 'source'
  id: string
  kind: SourceKind
  /** The number of leads; the length of the list `href` opens. */
  leads: number
  /** Null (a dash) when no registration event was recorded: a typed or imported row is not "zero registrations". */
  registrations: number | null
  duplicates: number | null
  /** What the source can ever give below it, per step. Null where it is not known. */
  levels: { campaign: StepAvailability; ad_set: StepAvailability; ad: StepAvailability; form: StepAvailability }
  href: string
}

export function useSourceLevel(range: { date_from?: string; date_to?: string }) {
  return useQuery({
    queryKey: ['source-level', range],
    queryFn: () => apiGet<{ rows: SourceLevelRow[] }>('/ad-hierarchy', { level: 'source', ...range }).then((r) => r.rows),
  })
}
