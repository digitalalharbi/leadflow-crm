import { Link } from 'react-router-dom'
import { useEffect, useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Bot, FileBarChart, LineChart, Megaphone, Palette, Info, Plus, Users, Workflow, Send, ShieldOff, Sparkles, User as UserIcon, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, PageHeader, StatusMark, Tabs } from '@/components/ui'
import { OptionChips } from '@/components/boards'
import { BriefingsPanel } from '@/components/agents/BriefingsPanel'
import { CustomAgentsPanel } from '@/components/agents/CustomAgentsPanel'
import { MemoryCard } from '@/components/agents/MemoryCard'
import { MessageBlocks } from '@/components/agents/MessageBlocks'
import {
  AGENT_KEYS, forgetAiKey, sendMessage, startConversation, useAiStatus, useConversations, useThread,
  type AgentKey, type ChatMessage,
} from '@/features/agentChat'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { useIsPhone } from '@/hooks/useIsPhone'
import { cn } from '@/lib/cn'

const AGENT_ICON: Record<AgentKey, typeof Bot> = { orchestrator: Workflow, campaign: Megaphone, analyst: LineChart, creative: Palette, leads: Users, reports: FileBarChart }
const SUGGESTIONS = ['performance', 'analyse', 'propose', 'creatives', 'quality', 'report'] as const

/**
 * Talking to the agents.
 *
 * Ask in plain words; the answer comes back as a few lines and the figures
 * themselves — tables, rankings, findings — and any change the agent wants is
 * an action card with approve, reject and edit right there. Nothing the agent
 * says changes an ad account; only the approve button does, and only through
 * the gateway.
 *
 * Without an AI key the same conversation works from the agents' rules, and
 * every reply says so — the blocked state is shown, not hidden.
 */
export function AgentsPage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const user = useAuth((s) => s.user)

  const [view, setView] = useState<'chat' | 'mine' | 'brief'>('chat')
  const [face, setFace] = useState<'chat' | 'threads' | 'memory'>('chat')
  const [threadId, setThreadId] = useState<string | null>(null)
  const [agent, setAgent] = useState<AgentKey>('orchestrator')
  const [text, setText] = useState('')
  const bottom = useRef<HTMLDivElement>(null)

  const ai = useAiStatus()
  const threads = useConversations()
  const thread = useThread(threadId)

  const send = useMutation({
    mutationFn: (message: string) => (threadId ? sendMessage(threadId, message, agent) : startConversation(message, agent)),
    onSuccess: (result) => {
      setText('')
      setThreadId(result.id)
      queryClient.setQueryData(['agent-thread', result.id], result)
      void queryClient.invalidateQueries({ queryKey: ['agent-conversations'] })
      void queryClient.invalidateQueries({ queryKey: ['proposals'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const dropKey = useMutation({
    mutationFn: forgetAiKey,
    onSuccess: (status) => queryClient.setQueryData(['agent-ai'], status),
  })

  useEffect(() => {
    bottom.current?.scrollIntoView({ block: 'end' })
  }, [thread.data?.messages.length, send.isPending])

  const phone = useIsPhone()
  const ready = ai.data?.status.state === 'ready'
  const messages = (thread.data?.messages ?? []).filter((m) => m.role !== 'tool')
  const toolsUsed = (i: number) => {
    const all = thread.data?.messages ?? []
    const at = all.indexOf(messages[i])
    const out: string[] = []
    for (let j = at - 1; j >= 0 && all[j].role === 'tool'; j--) out.unshift(all[j].content)
    return out
  }

  return (
    <>
      <PageHeader title={t('agentChat.title')} />

      <Tabs
        className="mb-3"
        testId="agents-view"
        value={view}
        onChange={setView}
        items={[{ key: 'chat', label: t('agentChat.ask') }, { key: 'brief', label: t('briefings.tab') }, { key: 'mine', label: t('agents.custom.title') }]}
      />

      {view === 'brief' && <BriefingsPanel />}
      {view === 'mine' && <CustomAgentsPanel />}

      {/* One board for who answers and whether they can think: the agents as cards, the AI state as a mark. */}
      <section className={cn('mb-3 space-y-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2 sm:p-3', view !== 'chat' && 'hidden')} data-testid="agents-board">
        <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1" data-testid="ai-status" data-state={ai.data?.status.state ?? 'loading'}>
          <StatusMark tone={ready ? 'good' : 'warn'} icon={ready ? Sparkles : ShieldOff} label={t(ready ? 'agentChat.aiOn' : 'agentChat.aiOff')} />
          <span className="text-[0.9375rem] font-semibold">{ready ? t('agentChat.aiOn') : t('agentChat.aiOff')}</span>
          {ready ? (
            <span className="min-w-0 truncate text-[0.875rem] text-[var(--color-ink-muted)]" data-testid="ai-source">
              {t(`agentChat.source.${ai.data?.source ?? 'platform'}`)}
              {ai.data?.quota?.limit != null && <span dir="ltr"> · {ai.data.quota.used ?? 0} / {ai.data.quota.limit}</span>}
            </span>
          ) : (
            <span className="inline-flex" title={t(`agentChat.reason.${ai.data?.quota?.reason ?? ai.data?.status.reason ?? 'platform_closed'}`, { defaultValue: t('agentChat.aiOffHint') })} aria-label={t('agentChat.aiOffHint')} role="img" data-testid="ai-off-hint">
              <Info className="size-4 text-[var(--color-ink-subtle)]" aria-hidden />
            </span>
          )}
          {ai.data?.last_error && <span className="min-w-0 truncate text-[0.8125rem] text-[var(--color-danger)]" title={ai.data.last_error}>{ai.data.last_error}</span>}
          {can.manageIntegrations(user) && ai.data?.source === 'workspace' && (
            <Button size="sm" variant="ghost" className="ms-auto" loading={dropKey.isPending} onClick={() => dropKey.mutate()} data-testid="ai-key-remove">{t('agentChat.removeKey')}</Button>
          )}
        </div>
        <div className="grid grid-cols-3 gap-1.5 sm:grid-cols-3 sm:gap-2 lg:grid-cols-6" role="group" aria-label={t('agentChat.askWho')}>
          {AGENT_KEYS.map((key) => {
            const Icon = AGENT_ICON[key] ?? Bot

            return (
              <button
                key={key}
                type="button"
                onClick={() => setAgent(key)}
                aria-pressed={agent === key}
                data-testid={`pick-${key}`}
                className={cn(
                  'flex min-w-0 items-center gap-2 rounded-[var(--radius-control)] p-2 text-start',
                  agent === key ? 'bg-[var(--brand-soft)] text-[var(--brand-text)] ring-1 ring-[var(--brand)]' : 'bg-[var(--color-surface-muted)] hover:bg-[var(--color-chrome-fill)]',
                )}
              >
                {!phone && <Icon className="size-5 shrink-0" aria-hidden />}
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-[0.9375rem] font-semibold" title={t(`agents.name.${key}`)}>{t(`agents.name.${key}`)}</span>
                  {!phone && <span className="block truncate text-[0.8125rem] font-normal text-[var(--color-ink-muted)]" title={t(`agents.role.${key}`)}>{t(`agents.role.${key}`)}</span>}
                </span>
              </button>
            )
          })}
        </div>
      </section>

      {/* On a phone the conversation, the history and what the agent remembers are one panel switched by chips; from lg they sit side by side. */}
      <OptionChips
        label={t('agentChat.title')}
        testId="agents-face"
        className={cn('mb-3 lg:hidden', view !== 'chat' && 'hidden')}
        value={face}
        onChange={(key) => setFace(key as 'chat' | 'threads' | 'memory')}
        options={[{ key: 'chat', label: t('agentChat.face.chat') }, { key: 'threads', label: t('agentChat.face.threads') }, { key: 'memory', label: t('agentChat.face.memory') }]}
      />

      <div className={cn('grid gap-3 lg:grid-cols-12', view !== 'chat' && 'hidden')}>
        <aside className={cn('space-y-3 lg:col-span-3', face === 'chat' && 'max-lg:hidden')}>
          <div className={cn(face === 'threads' && 'max-lg:hidden')}><MemoryCard /></div>

          <Card className={cn(face === 'memory' && 'max-lg:hidden')}>
            <CardBody className="space-y-1">
              <Button size="sm" variant="ghost" icon={<Plus className="size-4" />} onClick={() => { setThreadId(null); setFace('chat') }} data-testid="new-conversation">
                {t('agentChat.new')}
              </Button>
              {(threads.data ?? []).slice(0, 12).map((th) => (
                <button
                  key={th.id}
                  type="button"
                  onClick={() => { setThreadId(th.id); setFace('chat') }}
                  className={cn('block w-full truncate rounded-[var(--radius-control)] px-2 py-1.5 text-start text-[0.875rem]', th.id === threadId ? 'bg-[var(--color-surface-muted)] font-medium' : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-muted)]')}
                  dir="auto"
                  title={th.title}
                >
                  {th.title}
                </button>
              ))}
            </CardBody>
          </Card>
        </aside>

        <section className={cn('flex min-h-[32rem] flex-col lg:col-span-9', face !== 'chat' && 'max-lg:hidden')} data-testid="conversation">
          <div className="flex-1 space-y-4 pb-3">
            {messages.length === 0 && !send.isPending && (
              <Card>
                <CardBody className="space-y-3 py-8 text-center">
                  <Bot className="mx-auto size-8 text-[var(--brand)]" aria-hidden />
                  <p className="text-[1.0625rem] font-semibold">{t('agentChat.emptyTitle')}</p>
                  <div className="flex flex-wrap justify-center gap-2">
                    {SUGGESTIONS.map((s) => (
                      <button key={s} type="button" onClick={() => send.mutate(t(`agentChat.suggest.${s}`))} title={t(`agentChat.suggest.${s}`)} className="max-w-full truncate rounded-full bg-[var(--color-surface-muted)] px-3 py-1.5 text-[0.875rem] hover:bg-[var(--brand-soft)]" data-testid={`suggest-${s}`}>
                        {t(`agentChat.suggest.${s}`)}
                      </button>
                    ))}
                  </div>
                </CardBody>
              </Card>
            )}

            {messages.map((m, i) => <Bubble key={i} message={m} tools={m.role === 'agent' ? toolsUsed(i) : []} />)}

            {send.isPending && (
              <p className="flex items-center gap-2 text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="agent-thinking">
                <Bot className="size-4 animate-pulse" aria-hidden />
                {t('agentChat.thinking', { agent: t(`agents.name.${agent}`) })}
              </p>
            )}
            <div ref={bottom} />
          </div>

          <form
            className="sticky bottom-0 flex items-end gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2 shadow-[var(--shadow-raised)]"
            onSubmit={(e) => {
              e.preventDefault()
              if (text.trim() !== '' && !send.isPending) send.mutate(text.trim())
            }}
          >
            <textarea
              value={text}
              onChange={(e) => setText(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                  e.preventDefault()
                  if (text.trim() !== '' && !send.isPending) send.mutate(text.trim())
                }
              }}
              rows={1}
              placeholder={t('agentChat.placeholder', { agent: t(`agents.name.${agent}`) })}
              className="max-h-40 min-h-10 flex-1 resize-none bg-transparent px-2 py-2 text-[1rem] outline-none"
              data-testid="chat-input"
              dir="auto"
            />
            <Button type="submit" icon={<Send className="size-4" />} loading={send.isPending} disabled={text.trim() === ''} data-testid="chat-send" aria-label={t('agentChat.send')} />
          </form>
        </section>
      </div>
    </>
  )
}

export function Bubble({ message, tools }: { message: ChatMessage; tools: string[] }) {
  const { t } = useTranslation()
  const mine = message.role === 'user'
  const blocks = message.data?.blocks ?? []

  return (
    <div className={cn('flex gap-2.5', mine && 'flex-row-reverse')} data-testid={mine ? 'msg-user' : 'msg-agent'} data-mode={message.data?.mode}>
      <span className={cn('grid size-8 shrink-0 place-items-center rounded-full', mine ? 'bg-[var(--color-chrome-fill)]' : 'bg-[var(--brand)] text-[var(--brand-contrast)]')} aria-hidden>
        {mine ? <UserIcon className="size-4" /> : <Bot className="size-4" />}
      </span>
      <div className={cn('min-w-0 max-w-full flex-1 space-y-2', mine && 'flex flex-col items-end')}>
        {!mine && (
          <p className="flex flex-wrap items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-subtle)]">
            <span className="font-semibold text-[var(--color-ink)]">{t(`agents.name.${message.agent ?? 'orchestrator'}`)}</span>
            {message.data?.mode === 'rules' && <span className="rounded-full bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] px-1.5 text-[var(--color-warning)]" data-testid="rules-mode">{t('agentChat.rulesMode')}</span>}
            {tools.length > 0 && (
              <span className="inline-flex max-w-full min-w-0 items-center gap-1 truncate" title={tools.join(', ')}>
                <Wrench className="size-3" aria-hidden />
                {tools.map((tool) => t(`agentChat.tool.${tool}`, { defaultValue: tool })).join(' · ')}
              </span>
            )}
          </p>
        )}
        <div className={cn('inline-block max-w-[48rem] whitespace-pre-wrap [overflow-wrap:anywhere] rounded-[var(--radius-card)] px-3.5 py-2.5 text-[1rem] leading-relaxed', mine ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'bg-[var(--color-surface)] shadow-[var(--shadow-card)]')} dir="auto">
          {message.content}
        </div>
        {blocks.length > 0 && <div className="w-full"><MessageBlocks blocks={blocks} /></div>}
        {message.data?.why && (
          <p className="flex min-w-0 flex-wrap items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="routine-why">
            <span className="rounded-full bg-[var(--brand-soft)] px-2 py-0.5 font-semibold text-[var(--brand)]" data-testid="routine-why-confidence">{t(`briefings.confidence.${message.data.why.confidence}`)}</span>
            {Object.entries(message.data.why.evidence).map(([k, n]) => (
              <span key={k} className="min-w-0 truncate" data-testid={`routine-why-${k}`}>{t(`routineWhy.${k}`, { defaultValue: k })} <b dir="ltr">{n}</b></span>
            ))}
            {message.data.why.link && <Link to={message.data.why.link} className="font-semibold text-[var(--brand)] hover:underline" data-testid="routine-why-link">{t('routineWhy.open')}</Link>}
          </p>
        )}
        {message.data?.explained && (
          <p className="flex min-w-0 flex-wrap items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="routine-explained">
            <span className="rounded-full bg-[var(--brand-soft)] px-2 py-0.5 font-semibold text-[var(--brand)]" data-testid="routine-explained-confidence">{t(`briefings.confidence.${message.data.confidence ?? 'low'}`)}</span>
            <span>{t('briefings.sources')}</span>
            {message.data.sources?.map((s) => (s.list
              ? <Link key={s.rule} to={s.list} className="font-semibold text-[var(--brand)] hover:underline" data-testid={`routine-source-${s.rule}`}>{t(`briefings.metric.${s.rule}`, { defaultValue: s.rule })} {s.count}</Link>
              : <span key={s.rule}>{t(`briefings.metric.${s.rule}`, { defaultValue: s.rule })} {s.count}</span>))}
          </p>
        )}
      </div>
    </div>
  )
}
