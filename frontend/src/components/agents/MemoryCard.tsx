import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Input } from '@/components/ui'
import { apiDelete, apiGet, apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/** What the assistant keeps in mind about how you like to be answered. Yours to add and remove. */
export function MemoryCard() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [body, setBody] = useState('')
  const { data } = useQuery({ queryKey: ['agent-memory'], queryFn: () => apiGet<{ notes: { id: string; body: string }[] }>('/agents/memory') })
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['agent-memory'] })
  const onError = (e: unknown) => toast(translateError(e), 'error')
  const add = useMutation({ mutationFn: () => apiPost('/agents/memory', { body }), onSuccess: () => { setBody(''); refresh() }, onError })
  const remove = useMutation({ mutationFn: (id: string) => apiDelete(`/agents/memory/${id}`), onSuccess: refresh, onError })

  return (
    <Card data-testid="agent-memory">
      <CardBody className="space-y-1.5">
        <p className="text-[0.8125rem] font-medium text-[var(--color-ink-subtle)]">{t('agentChat.memory')}</p>
        <ul className="space-y-1">
          {(data?.notes ?? []).map((note) => (
            <li key={note.id} className="flex items-start gap-1 text-[0.875rem]">
              <span className="min-w-0 flex-1 break-words">{note.body}</span>
              <Button size="icon" variant="ghost" aria-label={t('common.delete')} onClick={() => remove.mutate(note.id)} icon={<X className="size-3.5" />} />
            </li>
          ))}
        </ul>
        <form className="flex gap-1" onSubmit={(e) => { e.preventDefault(); if (body.trim()) add.mutate() }}>
          <div className="min-w-0 flex-1">
            <Input value={body} maxLength={280} onChange={(e) => setBody(e.target.value)} placeholder={t('agentChat.memoryHint')} aria-label={t('agentChat.memory')} data-testid="agent-memory-input" />
          </div>
          <Button size="icon" variant="outline" type="submit" aria-label={t('common.add')} loading={add.isPending} disabled={!body.trim()} icon={<Plus className="size-4" />} />
        </form>
      </CardBody>
    </Card>
  )
}
