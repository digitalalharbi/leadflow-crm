import { useState, type FormEvent } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { ApiError, apiPatch, apiPost } from '@/lib/api'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Button, Card, CardBody, CardHeader, Input, PageHeader } from '@/components/ui'
import { ProfileHero } from '@/components/profile/ProfileHero'
import { NotificationPrefsCard } from '@/components/profile/NotificationPrefsCard'
import { CalendarFeedCard } from '@/components/profile/CalendarFeedCard'
import { SecurityCard } from '@/components/profile/SecurityCard'

export function ProfilePage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const setUser = useAuth((s) => s.setUser)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [awayUntil, setAwayUntil] = useState(user?.away_until?.slice(0, 10) ?? '')
  const [form, setForm] = useState({ current_password: '', password: '', password_confirmation: '' })
  const sendVerification = useMutation({
    mutationFn: () => apiPost('/auth/email/verification'),
    onSuccess: () => toast(t('account.verificationSent'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})

  const away = useMutation({
    mutationFn: (until: string | null) =>
      apiPatch(`/users/${user?.id}`, { away_until: until }),
    onSuccess: (_result, until) => {
      if (user) setUser({ ...user, away_until: until })
      toast(t(until ? 'users.awaySaved' : 'users.backSaved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const mutation = useMutation({
    mutationFn: () => apiPost('/auth/password', form),
    onSuccess: () => {
      setForm({ current_password: '', password: '', password_confirmation: '' })
      toast(t('auth.passwordChanged'), 'success')
    },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.status === 422 && caught.errors) {
        const next: Record<string, string> = {}
        for (const [field, messages] of Object.entries(caught.errors)) {
          if (messages[0]) next[field] = messages[0]
        }
        setFieldErrors(next)
      } else {
        toast(translateError(caught), 'error')
      }
    },
  })

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    setFieldErrors({})
    mutation.mutate()
  }

  return (
    <>
      <PageHeader title={t('nav.profile')} />

      <div className="space-y-4">
        <ProfileHero
          name={user?.name}
          email={user?.email}
          role={user?.role ?? 'sales'}
          verified={user?.email_verified !== false}
          awayUntil={awayUntil}
          saving={away.isPending}
          onAwayChange={setAwayUntil}
          onSaveAway={() => away.mutate(awayUntil || null)}
          onBack={() => { setAwayUntil(''); away.mutate(null) }}
          onSendVerification={() => sendVerification.mutate()}
          sendingVerification={sendVerification.isPending}
        />

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <NotificationPrefsCard />

        <CalendarFeedCard />

        <SecurityCard />

        <Card>
          <CardHeader title={t('auth.changePassword')} />
          <CardBody>
            <form onSubmit={handleSubmit} className="space-y-4" noValidate>
              <Input
                required
                dir="ltr"
                type="password"
                autoComplete="current-password"
                label={t('auth.currentPassword')}
                value={form.current_password}
                error={fieldErrors.current_password}
                onChange={(e) => setForm((prev) => ({ ...prev, current_password: e.target.value }))}
              />
              <Input
                required
                dir="ltr"
                type="password"
                autoComplete="new-password"
                label={t('auth.newPassword')}
                value={form.password}
                error={fieldErrors.password}
                onChange={(e) => setForm((prev) => ({ ...prev, password: e.target.value }))}
              />
              <Input
                required
                dir="ltr"
                type="password"
                autoComplete="new-password"
                label={t('auth.confirmPassword')}
                value={form.password_confirmation}
                onChange={(e) => setForm((prev) => ({ ...prev, password_confirmation: e.target.value }))}
              />
              <div className="flex justify-end">
                <Button type="submit" loading={mutation.isPending}>{t('common.save')}</Button>
              </div>
            </form>
          </CardBody>
        </Card>
      </div>
      </div>
    </>
  )
}
