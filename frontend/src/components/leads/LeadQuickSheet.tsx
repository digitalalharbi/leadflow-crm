import { useEffect, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Button, Input, Modal, Textarea } from '@/components/ui'
import { QuickTimeChips } from '@/components/leads/QuickTimeChips'
import { addLeadNote } from '@/features/leads'
import { apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { quickTime, toLocalInput } from '@/lib/quickTimes'

export type QuickMode = 'note' | 'followup'

/**
 * The two small things a rep does to a lead without opening it: leave a note, or set the next
 * reminder. One sheet, two modes; the reminder is a chip away (tomorrow, in three days) and the
 * exact time is still there for the rare case.
 */
export function LeadQuickSheet({ leadId, name, mode, onClose }: { leadId: string; name: string; mode: QuickMode | null; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [text, setText] = useState('')
  const [at, setAt] = useState('')

  useEffect(() => {
    if (mode === null) return
    setText('')
    setAt(mode === 'followup' ? toLocalInput(quickTime('tomorrow')) : '')
  }, [mode])

  const done = (message: string) => {
    toast(message, 'success')
    void queryClient.invalidateQueries({ queryKey: ['leads'] })
    void queryClient.invalidateQueries({ queryKey: ['lead-segments'] })
    void queryClient.invalidateQueries({ queryKey: ['follow-up-counts'] })
    onClose()
  }

  const save = useMutation({
    mutationFn: () =>
      mode === 'note'
        ? addLeadNote(leadId, text.trim())
        : apiPost('/follow-ups', { lead_id: leadId, due_at: new Date(at).toISOString(), note: text.trim() || undefined }),
    onSuccess: () => done(mode === 'note' ? t('leadsHub.noteSaved') : t('followUps.created')),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const ready = mode === 'note' ? text.trim().length > 0 : at !== '' && new Date(at).getTime() > Date.now()

  return (
    <Modal
      open={mode !== null}
      onClose={() => { if (!save.isPending) onClose() }}
      title={mode === 'note' ? t('leadsHub.note') : t('leadsHub.followUp')}
      description={name}
      footer={
        <Button size="lg" className="w-full" loading={save.isPending} disabled={!ready} data-testid="quick-save" onClick={() => save.mutate()}>
          {t('common.save')}
        </Button>
      }
    >
      <div className="space-y-3" data-testid="lead-quick-sheet">
        {mode === 'followup' && (
          <>
            <QuickTimeChips value={at} onPick={setAt} testId="quick-sheet-time" />
            <Input type="datetime-local" dir="ltr" value={at} min={toLocalInput(new Date())} aria-label={t('leadsHub.followUp')} onChange={(e) => setAt(e.target.value)} data-testid="quick-follow-up-at" />
          </>
        )}
        <Textarea
          label={mode === 'note' ? t('leadsHub.note') : t('leadsHub.reason')}
          rows={3}
          value={text}
          autoFocus={mode === 'note'}
          data-testid="quick-text"
          onChange={(e) => setText(e.target.value)}
        />
      </div>
    </Modal>
  )
}
