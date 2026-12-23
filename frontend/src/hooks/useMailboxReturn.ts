import { useEffect } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'

/**
 * Back from Gmail or Outlook's approval screen on a page that is not the integrations screen (a person's own mailbox
 * is connected from the conversation): say how it went, refresh the mailboxes, and clean the address.
 */
export function useMailboxReturn() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const queryClient = useQueryClient()
  const [params, setParams] = useSearchParams()
  const provider = params.get('mailbox')
  const result = params.get('result')

  useEffect(() => {
    if (!provider || !result) return

    if (result === 'connected') {
      toast(t('mailbox.connectedMsg'), 'success')
    } else {
      const reason = params.get('reason') ?? 'refused'
      toast(t(`mailbox.error.${reason}`, { defaultValue: t('mailbox.error.refused') }), 'error')
    }

    void queryClient.invalidateQueries({ queryKey: ['my-mailboxes'] })
    void queryClient.invalidateQueries({ queryKey: ['email-capability'] })

    const next = new URLSearchParams(params)
    next.delete('mailbox')
    next.delete('result')
    next.delete('reason')
    setParams(next, { replace: true })
  }, [provider, result, params, setParams, toast, t, queryClient])
}
