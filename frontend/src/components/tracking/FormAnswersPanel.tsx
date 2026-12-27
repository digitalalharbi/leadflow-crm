import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { CompactList, CompactRow, Skeleton } from '@/components/ui'
import { fetchFormAnswers, type FormAnswerField } from '@/features/hub'
import { formatNumber } from '@/lib/format'

/**
 * What people answered, for whatever the form asks: each question is a row (how many answered), and a question opens to its answers
 * with how many of each became qualified or won. Free words are only counted. No field is known in advance.
 */
export function FormAnswersPanel({ formId, days = 30 }: { formId: string; days?: number }) {
  const { t, i18n } = useTranslation()
  const [open, setOpen] = useState<string | null>(null)
  const { data, isLoading, isError } = useQuery({ queryKey: ['form-answers', formId, days], queryFn: () => fetchFormAnswers(formId, days) })
  const n = (v: number | null | undefined) => (v === null || v === undefined ? '—' : formatNumber(v, i18n.language))
  const pct = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${n(v)}%`)

  if (isLoading) return <Skeleton className="h-24" />
  if (isError || !data) return <p className="t-caption" data-testid="form-answers-error">—</p>

  const { totals } = data
  // Every number opens the people it counts: the server lists them by the rule that counted them.
  const list = (field: string, ref: string) => `/leads?${new URLSearchParams({ answer_form: formId, answer_field: field, answer: ref, date_from: data.range.from, date_to: data.range.to }).toString()}`
  const field = (f: FormAnswerField) => (
    <CompactRow key={f.key} testId={`answer-field-${f.key}`} title={f.label} subtitle={f.free_text ? t('hub.answers.free') : `${n(f.distinct)} ${t('hub.answers.kinds')}`}
      tone={f.answered_rate !== null && f.answered_rate < 50 ? 'warn' : 'good'} mark={t('hub.answers.completeness')} figure={pct(f.answered_rate)}
      onOpen={f.free_text && f.bands.length === 0 ? undefined : () => setOpen(open === f.key ? null : f.key)} />
  )

  return (
    <div className="space-y-2" data-testid="form-answers">
      <p className="t-caption" data-testid="form-answers-totals">
        {n(totals.unique)} {t('hub.answers.unique')} · {n(totals.repeats)} {t('hub.answers.repeats')} ({pct(totals.repeat_rate)}) · {t('hub.answers.completeness')} {pct(totals.completeness)}
      </p>
      {data.fields.length === 0 ? <p className="t-caption" data-testid="form-answers-none">—</p> : (
        <CompactList testId="form-answers-fields">
          {data.fields.map((f) => (
            <div key={f.key}>
              {field(f)}
              {open === f.key && (
                <ul className="space-y-1 bg-[var(--color-chrome-fill)] px-3 py-2" data-testid={`answer-groups-${f.key}`}>
                  {f.answers.map((g) => (
                    <li key={g.ref} title={g.originals.map((o) => `${o.text} ×${o.n}`).join(' · ')}>
                      <Link to={list(f.key, g.ref)} data-testid={`answer-open-${f.key}-${g.ref}`} className="flex items-center justify-between gap-2 text-sm">
                        <span className="min-w-0 flex-1 truncate font-semibold">{g.answer}{f.best === g.answer && <span className="ms-1 text-[var(--color-success)]" aria-label={t('hub.answers.best')}>★</span>}</span>
                        <span className="shrink-0 tabular-nums" dir="ltr">{n(g.n)} · {g.quality ? (g.quality.avg_score === null ? '—' : n(g.quality.avg_score)) : '—'} · {pct(g.quality ? g.quality.qualified_rate : g.qualified_rate)} · {pct(g.quality ? g.quality.won_rate : g.won_rate)}</span>
                      </Link>
                    </li>
                  ))}
                  {f.bands.map((b) => (
                    <li key={b.ref}>
                      <Link to={list(f.key, b.ref)} data-testid={`answer-band-${f.key}-${b.ref}`} className="flex items-center justify-between gap-2 text-sm">
                        <span className="min-w-0 flex-1 truncate font-semibold" dir="ltr">{n(b.from)} – {n(b.to)}</span>
                        <span className="shrink-0 tabular-nums" dir="ltr">{n(b.n)} · {pct(b.qualified_rate)} · {pct(b.won_rate)}</span>
                      </Link>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          ))}
        </CompactList>
      )}
    </div>
  )
}
