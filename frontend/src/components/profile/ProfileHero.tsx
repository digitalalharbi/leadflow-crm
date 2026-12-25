import { CalendarOff, MailCheck, MailWarning, Plane } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, StatusMark } from '@/components/ui'
import { OptionChips } from '@/components/boards'

/** The first letters of a name, up to two, for the avatar disc. */
export function initialsOf(name: string | undefined | null): string {
  const parts = (name ?? '').trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return '—'

  return parts.slice(0, 2).map((p) => Array.from(p)[0]).join('')
}

const DAY = 86_400_000

function dateIn(days: number): string {
  return new Date(Date.now() + days * DAY).toISOString().slice(0, 10)
}

/**
 * Who you are and when you are away, in one card: the avatar with the name, the role and the email (with its
 * verified state as a mark), then the "I am back on" date as quick choices and the date itself. A rep who is away
 * receives no new leads, so the state is shown here as a coloured mark, not a sentence.
 */
export function ProfileHero({
  name, email, role, verified, awayUntil, saving, onAwayChange, onSaveAway, onBack, onSendVerification, sendingVerification,
}: {
  name: string | undefined
  email: string | undefined
  role: string
  verified: boolean
  awayUntil: string
  saving: boolean
  onAwayChange: (date: string) => void
  onSaveAway: () => void
  onBack: () => void
  onSendVerification: () => void
  sendingVerification: boolean
}) {
  const { t } = useTranslation()
  const quick = [
    { key: dateIn(1), label: t('users.awayQuick.tomorrow') },
    { key: dateIn(3), label: t('users.awayQuick.days3') },
    { key: dateIn(7), label: t('users.awayQuick.week') },
  ]
  const away = awayUntil !== ''

  return (
    <section className="grid gap-4 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]" data-testid="profile-hero">
      <div className="flex min-w-0 items-center gap-3">
        <span className="grid size-14 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[1.25rem] font-extrabold text-[var(--brand-text)]" aria-hidden data-testid="profile-avatar">
          {initialsOf(name)}
        </span>
        <div className="min-w-0 flex-1">
          <h2 className="truncate text-[1.125rem] font-bold" title={name}>{name ?? '—'}</h2>
          <p className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] text-[var(--color-ink-muted)]">
            <span className="truncate" dir="ltr" title={email}>{email ?? '—'}</span>
            <StatusMark tone={verified ? 'good' : 'warn'} icon={verified ? MailCheck : MailWarning} label={t(verified ? 'account.verified' : 'account.emailUnverified')} testId={verified ? 'email-verified' : 'email-unverified'} />
          </p>
          <div className="mt-1.5 flex flex-wrap items-center gap-2">
            <span className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" data-testid="profile-role">{t(`roles.${role}`)}</span>
            {!verified && (
              <Button size="sm" variant="secondary" loading={sendingVerification} onClick={onSendVerification} data-testid="send-verification">{t('account.sendVerification')}</Button>
            )}
          </div>
        </div>
      </div>

      {/*
        "I am back on Sunday", said by the person who knows. A date rather than a switch: a switch is a thing somebody has
        to remember to turn off, and the Sunday they forget is a week of leads going nowhere.
      */}
      <div className="flex min-w-0 flex-col gap-2 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-3" data-testid="profile-away" data-state={away ? 'away' : 'present'}>
        <p className="flex min-w-0 items-center gap-1.5 text-[0.9375rem] font-semibold">
          {away ? <Plane className="size-4 shrink-0 text-[var(--color-warning)]" aria-hidden /> : <CalendarOff className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />}
          <span className="truncate" title={t('users.awayHint')}>{t('users.away')}</span>
          <StatusMark tone={away ? 'warn' : 'good'} label={t(away ? 'users.awayOn' : 'users.awayOff')} testId="away-state" />
        </p>
        <OptionChips label={t('users.awayUntil')} options={quick} value={quick.some((q) => q.key === awayUntil) ? awayUntil : ''} onChange={onAwayChange} testId="away-quick" />
        <div className="flex flex-wrap items-end gap-2">
          <div className="min-w-0 flex-1 basis-40">
            <Input type="date" label={t('users.awayUntil')} value={awayUntil} min={dateIn(0)} onChange={(event) => onAwayChange(event.target.value)} data-testid="away-until" />
          </div>
          <Button loading={saving} onClick={onSaveAway}>{t('common.save')}</Button>
          {away && <Button variant="ghost" onClick={onBack}>{t('users.backNow')}</Button>}
        </div>
      </div>
    </section>
  )
}
