import { useMutation, useQuery } from '@tanstack/react-query'
import { Sparkles } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { draftReply, fetchDraftAvailability } from '@/features/conversations'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/**
 * Puts a suggested reply in the composer for the person to read and change.
 * Shown only where the workspace has the AI set up, so it is never a button that only fails.
 */
export function DraftReplyButton({ leadId, channel, onDraft }: { leadId: string; channel: 'whatsapp' | 'email'; onDraft: (text: string) => void }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const availability = useQuery({ queryKey: ['reply-draft', leadId], queryFn: () => fetchDraftAvailability(leadId), staleTime: 5 * 60 * 1000, retry: false })
  const draft = useMutation({
    mutationFn: () => draftReply(leadId, channel),
    onSuccess: (result) => onDraft(result.draft),
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (!availability.data?.available) return null

  return (
    <Button size="sm" variant="ghost" icon={<Sparkles className="size-4" aria-hidden />} loading={draft.isPending} onClick={() => draft.mutate()} data-testid={`draft-reply-${channel}`}>
      {t('whatsapp.suggestReply')}
    </Button>
  )
}
