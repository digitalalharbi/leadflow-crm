import { useState } from 'react'
import { CalendarClock, StickyNote } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Button, Card, CardBody } from '@/components/ui'
import { formatDateTime, formatRelative } from '@/lib/format'
import type { FollowUp, LeadNote } from '@/types/api'

/**
 * Notes and follow-ups as one board: a card each (what is there, then the move), and the one the rep opens
 * lists its items below. Replaces two separate blocks side by side.
 */
export function LeadNotesBoard({ notes, followUps, nextFollowUpAt, overdue, onAddNote }: {
  notes: LeadNote[]
  followUps: FollowUp[]
  nextFollowUpAt: string | null | undefined
  overdue: boolean
  onAddNote: () => void
}) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const [open, setOpen] = useState<'notes' | 'followups'>('notes')
  const pending = followUps.filter((f) => f.status === 'pending')

  return (
    <section className="space-y-2" data-testid="lead-notes-board">
      <BoardGrid min="14rem">
        <BoardCard
          testId="nb-card-notes"
          title={t('leads.notes')}
          icon={StickyNote}
          tone={notes.length > 0 ? 'brand' : 'neutral'}
          active={open === 'notes'}
          onOpen={() => setOpen('notes')}
          attrs={{ 'data-selected': String(open === 'notes') }}
          figure={notes.length > 0 ? notes.length : undefined}
          what={<span className="line-clamp-2" title={notes[0]?.body}>{notes[0]?.body ?? t('leads.noNotes')}</span>}
          decision={t('leads.addNote')}
          foot={<Button size="sm" variant="ghost" icon={<StickyNote className="size-4" />} onClick={onAddNote} data-testid="nb-add-note">{t('leads.addNote')}</Button>}
        />
        <BoardCard
          testId="nb-card-followups"
          title={t('followUps.title')}
          icon={CalendarClock}
          tone={overdue ? 'bad' : pending.length > 0 ? 'warn' : 'neutral'}
          active={open === 'followups'}
          onOpen={() => setOpen('followups')}
          attrs={{ 'data-selected': String(open === 'followups') }}
          figure={pending.length > 0 ? pending.length : undefined}
          what={nextFollowUpAt ? formatDateTime(nextFollowUpAt, lang) : '—'}
          decision={overdue ? t('tasks.overdue') : t('leads.nextFollowUp')}
        />
      </BoardGrid>

      {open === 'notes' ? (
        <Card data-testid="nb-panel-notes">
          {notes.length === 0 ? (
            <p className="px-5 py-6 text-center text-[0.9375rem] text-[var(--color-ink-muted)]">{t('leads.noNotes')}</p>
          ) : (
            <CardBody>
              <ul className="space-y-2.5" data-testid="notes-list">
                {notes.map((entry) => (
                  <li key={entry.id} className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-3">
                    <p className="whitespace-pre-wrap text-[1rem] leading-relaxed">{entry.body}</p>
                    <p className="mt-1.5 truncate text-[0.875rem] text-[var(--color-ink-subtle)]" title={entry.user?.name}>
                      {entry.user?.name} · {formatRelative(entry.created_at, lang)}
                    </p>
                  </li>
                ))}
              </ul>
            </CardBody>
          )}
        </Card>
      ) : (
        <Card data-testid="nb-panel-followups">
          <CardBody>
            {pending.length === 0 ? (
              <p className="text-center text-[0.9375rem] text-[var(--color-ink-muted)]">—</p>
            ) : (
              <ul className="space-y-1.5">
                {pending.map((followUp) => (
                  <li key={followUp.id} className="text-[0.9375rem]">
                    <span className={followUp.is_overdue ? 'text-[var(--color-status-lost)]' : undefined}>{formatDateTime(followUp.due_at, lang)}</span>
                    {followUp.note && <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{followUp.note}</p>}
                  </li>
                ))}
              </ul>
            )}
          </CardBody>
        </Card>
      )}
    </section>
  )
}
