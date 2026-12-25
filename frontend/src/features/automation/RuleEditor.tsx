import { useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Bell, Brackets, Filter, Plus, Workflow, X, Zap } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, Modal, OptionPicker } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { FlowBuilder } from '@/components/automation/FlowBuilder'
import { LiveMatch } from '@/components/automation/LiveMatch'
import { DraftTryPanel } from '@/components/automation/DraftTryPanel'
import type { BoardRule } from '@/components/automation/RuleFlowBoard'
import { SimulationPanel } from '@/components/automation/SimulationPanel'
import { RuleStepRail, type RuleStepKey } from '@/components/automation/RuleStepRail'
import { fetchAssignableUsers, fetchLostReasons } from '@/features/leads'
import { fetchMessageTemplates } from '@/features/conversations'
import { CAP_CHOICES, SCHEDULE_TRIGGER, type RuleSchedule, isGroup, type AutomationRule, type AutomationSchema, type RuleAction, type RuleCondition, type RuleConditionItem } from '@/features/automation'

/** A short fixed choice as chips (never a list): a small caption, then the options. */
function Choice({ label, options, value, onChange, testId, disabled }: {
  label?: string
  options: { key: string; label: string }[]
  value: string
  onChange: (key: string) => void
  testId?: string
  disabled?: boolean
}) {
  return (
    <div className={disabled ? 'pointer-events-none opacity-50' : undefined} aria-disabled={disabled || undefined}>
      {label && <span className="t-caption mb-1 block">{label}</span>}
      <OptionChips label={label ?? ''} options={options} value={value} onChange={onChange} testId={testId} />
    </div>
  )
}

/**
 * The builder.
 *
 * Every dropdown here is populated from `/automation/schema` rather than from a
 * list typed into this file. The API checks each field, operator and action
 * against a closed list and refuses anything else, so a builder with its own
 * copy of that vocabulary would eventually offer something the server rejects —
 * and the customer would meet it as a validation error on a rule they had
 * already finished writing.
 *
 * Operators are not all alike: `exists` takes no value, `between` takes two,
 * `in` takes a list. The value input changes with the operator, because a lone
 * text box next to "between" is a question with no right answer.
 */

/**
 * What each action needs in order to do anything, seeded when it is chosen.
 *
 * The detail inputs below *display* a sensible default, but a displayed default
 * is not a stored one: a rule saved without touching the select would carry no
 * audience and no stage at all. The API now refuses that outright rather than
 * saving a rule that fails on every run, so the editor has to put the value in
 * the rule when the action is picked — not when somebody happens to change it.
 */
const ACTION_DEFAULTS: Record<string, Record<string, unknown>> = {
  assign: { strategy: 'round_robin' },
  change_stage: { status: 'contacted' },
  adjust_score: { by: 10 },
  schedule_follow_up: { in_hours: 24 },
  add_tag: { tag: '' },
  remove_tag: { tag: '' },
  create_task: { title: '', in_hours: 24 },
  escalate_sla: {},
  add_note: { body: '' },
  notify: { audience: 'owner', message: '' },
  stop_follow_ups: {},
  /*
   * No template id until one is chosen, which is what the required-field error
   * is for. Seeding the first template instead would send whichever message
   * happened to be at the top of somebody's list to real customers.
   */
  send_whatsapp: { template_uuid: '' },
  // Same reasoning as above: an email template is chosen, never defaulted.
  send_email: { template_uuid: '' },
  ask_qualification: {},
  set_priority: {},
  hand_off: { reason: 'needs_human' },
  set_temperature: { temperature: 'hot' },
  stop_automation: {},
  start_nurture: {},
  create_call_task: { in_hours: 1 },
  request_appointment: {},
  // Left empty on purpose: with no kind, the chooser reads the lead's own
  // answers, which is the behaviour worth having by default.
  share_file: { kind: '', send: true, channel: 'whatsapp' },
}

function withDefaults(type: string): RuleAction {
  return { type, ...ACTION_DEFAULTS[type] }
}

/**
 * The waits a rule can ask for, as durations rather than a number of minutes.
 *
 * A closed list because this is a sequence, not a scheduler: somebody writing
 * "follow up in two days" should pick two days, not work out that it is 2,880
 * minutes. The API accepts any minute count up to thirty days, so a rule
 * written elsewhere is still honoured.
 */
const PURPOSES = ['welcome', 'qualification', 'reminder', 'nurture', 'appointment', 'brochure'] as const

const DELAYS = [5, 15, 60, 240, 1440, 2880, 4320, 10080, 20160, 43200] as const

/** The three ways a rule can run: do it, suggest it, or only write it down. */
const MODES = ['auto', 'recommend', 'monitor'] as const

/**
 * What a project file can be, for the one action that may ask for a kind.
 *
 * A closed list rather than a free field, and the same list the API validates
 * against — a kind nobody uploads is a rule that reports "no file of this kind"
 * forever.
 */
const FILE_KINDS = [
  'brochure', 'profile', 'price_list', 'investment_deck', 'financing_guide', 'other',
] as const

/** Operators that need no value at all. */
const VALUELESS = new Set(['exists', 'not_exists'])

/** Operators whose value is a list the user types comma-separated. */
const LIST_VALUED = new Set(['in', 'not_in', 'between'])

interface Props {
  rule: AutomationRule | null
  schema: AutomationSchema
  saving: boolean
  onCancel: () => void
  onSave: (payload: Record<string, unknown>) => void
}

export function RuleEditor({ rule, schema, saving, onCancel, onSave }: Props) {
  const { t } = useTranslation()

  const knownValues = (field: string) => schema.field_values?.[field]

  // Only the active ones, and only here: a rule written against a reason an
  // admin has since retired would fail on every run.
  const { data: lostReasons = [] } = useQuery({
    queryKey: ['lost-reasons'],
    queryFn: fetchLostReasons,
  })

  // Only the people a lead can actually be given to: a rule naming somebody who
  // cannot hold leads would fail on every run, in a trace nobody reads.
  const { data: assignees = [] } = useQuery({
    queryKey: ['assignable-users'],
    queryFn: fetchAssignableUsers,
  })

  /*
   * Active templates only, for the same reason as the lost reasons above: a
   * rule pointing at a message somebody has since paused reports a failure on
   * every run, in a trace nobody reads until a customer says they heard
   * nothing.
   */
  const { data: templates } = useQuery({
    queryKey: ['message-templates'],
    queryFn: () => fetchMessageTemplates(),
  })

  const { data: emailTemplates } = useQuery({
    queryKey: ['message-templates', 'email'],
    queryFn: () => fetchMessageTemplates(false, 'email'),
  })

  const [name, setName] = useState(rule?.name ?? '')
  const [trigger, setTrigger] = useState(rule?.trigger ?? schema.triggers[0])
  const [schedule, setSchedule] = useState<RuleSchedule>(rule?.schedule ?? { frequency: 'daily', hour: 9, repeat_after_days: 1 })
  const scheduled = trigger === SCHEDULE_TRIGGER
  const [priority, setPriority] = useState(String(rule?.priority ?? 100))
  // The most actions this rule may carry out in a day; '' is no ceiling.
  const [cap, setCap] = useState(rule?.daily_action_cap ? String(rule.daily_action_cap) : '')
  const [conditions, setConditions] = useState<RuleConditionItem[]>(rule?.conditions ?? [])
  const [conditionMatch, setConditionMatch] = useState(rule?.condition_match ?? 'all')
  const [actions, setActions] = useState<RuleAction[]>(
    rule?.actions ?? [withDefaults(schema.actions[0])],
  )
  const [mode, setMode] = useState<string>(rule?.mode ?? 'auto')
  const [elseActions, setElseActions] = useState<RuleAction[]>(rule?.else_actions ?? [])
  // The same rule, drawn as a path of cards instead of form rows; both edit the one state above.
  const [view, setView] = useState<'form' | 'flow'>('form')
  // The form shows one named step at a time (event, condition, action, wait); every step stays mounted so nothing typed is lost.
  const [step, setStep] = useState<RuleStepKey>('event')
  const STEPS: RuleStepKey[] = ['event', 'condition', 'action', 'wait']
  const shown = (key: RuleStepKey) => view === 'flow' || step === key

  const blankCondition = (): RuleCondition => ({
    field: schema.fields[0],
    operator: schema.operators[0],
    // A select has no empty option, so an unseeded condition would display its first value and save none.
    value: knownValues(schema.fields[0])?.[0] ?? '',
  })

  function patchCondition(index: number, patch: Partial<RuleCondition>, inner?: number) {
    setConditions((prev) => prev.map((c, i) => {
      if (i !== index) return c
      if (isGroup(c)) return { ...c, conditions: c.conditions.map((g, j) => (j === inner ? { ...g, ...patch } : g)) }
      return { ...c, ...patch }
    }))
  }

  function removeCondition(index: number, inner?: number) {
    setConditions((prev) => prev.flatMap((c, i) => {
      if (i !== index) return [c]
      if (!isGroup(c) || inner === undefined) return []
      const left = c.conditions.filter((_, j) => j !== inner)
      // A bracket with one condition left is just that condition.
      return left.length === 0 ? [] : left.length === 1 ? [left[0]] : [{ ...c, conditions: left }]
    }))
  }

  function patchActionIn(setList: typeof setActions, index: number, patch: Partial<RuleAction>) {
    setList((prev) =>
      prev.map((action, i) => {
        if (i !== index) return action

        // Changing the action replaces it rather than merging, so a stage left
        // over from "change_stage" does not ride along inside a "notify".
        return typeof patch.type === 'string' && patch.type !== action.type
          ? withDefaults(patch.type)
          : { ...action, ...patch }
      }),
    )
  }

  const cleanCondition = (condition: RuleCondition) => ({
    field: condition.field,
    operator: condition.operator,
    value: VALUELESS.has(condition.operator) ? null : (condition.value ?? null),
  })

  function submit() {
    onSave({
      name,
      trigger,
      priority: Number(priority) || 100,
      daily_action_cap: cap === '' ? null : Number(cap),
      // Sent even when empty: a rule with a trigger and no conditions fires on
      // every event of that kind, which is a thing people legitimately want.
      condition_match: conditionMatch,
      conditions: conditions.map((item) => (isGroup(item)
        ? { group: item.group, conditions: item.conditions.map(cleanCondition) }
        : cleanCondition(item))),
      actions,
      // An agent has no otherwise branch: it is run only for the leads its conditions pick.
      else_actions: scheduled ? [] : elseActions,
      mode,
      schedule: scheduled ? schedule : null,
    })
  }

  function renderActions(list: RuleAction[], setList: typeof setActions, prefix: string, optional = false) {
    return list.map((action, index) => (
            <div key={index} className="flex flex-wrap items-end gap-2">
              <ChipField label={index === 0 ? t('automation.action') : undefined} className="min-w-48 flex-1">
                <OptionChips
                  label={t('automation.action')}
                  testId={`${prefix}-type-${index}`}
                  value={action.type}
                  options={schema.actions.map((option) => ({ key: option, label: t(`automation.action_.${option}`, { defaultValue: option }) }))}
                  onChange={(type) => patchActionIn(setList, index, { type })}
                />
              </ChipField>

              <ActionDetail
                action={action}
                schema={schema}
                labelled={index === 0}
                lostReasons={lostReasons}
                assignees={assignees}
                templates={templates?.templates ?? []}
                emailTemplates={emailTemplates?.templates ?? []}
                onChange={(patch) => patchActionIn(setList, index, patch)}
              />

              {/*
                When, not just what.
                
                Every action happened the instant the rule ran, which left the
                most ordinary sequence in the business unwritable: "if nobody
                has replied in two days, send a WhatsApp". Blank means now, so
                every rule already written keeps meaning what it meant.
              */}
              <ChipField label={index === 0 ? t('automation.when') : undefined} className="min-w-32">
                <OptionChips
                  label={t('automation.when')}
                  testId={`${prefix}-delay-${index}`}
                  value={String(action.delay_minutes ?? '')}
                  options={[
                    { key: '', label: t('automation.delayNone') },
                    ...DELAYS.map((minutes) => ({ key: String(minutes), label: t('automation.delayAfter', { duration: t(`automation.delay_.${minutes}`) }) })),
                  ]}
                  onChange={(key) => patchActionIn(setList, index, { delay_minutes: key === '' ? undefined : Number(key) })}
                />
              </ChipField>

              {(list.length > 1 || optional) && (
                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={t('automation.removeAction')}
                  icon={<X className="size-4" aria-hidden />}
                  onClick={() => setList((prev) => prev.filter((_, i) => i !== index))}
                />
              )}
            </div>
          ))
  }

  const valid = name.trim().length > 0 && actions.length > 0 && (!scheduled || conditions.length > 0)

  return (
    <Modal
      open
      onClose={onCancel}
      size="lg"
      title={t(rule ? 'automation.editTitle' : 'automation.newTitle')}
      footer={
        <>
          <Button variant="ghost" onClick={onCancel}>
            {t('common.cancel')}
          </Button>
          {view === 'form' && step !== STEPS[0] && (
            <Button variant="ghost" onClick={() => setStep(STEPS[STEPS.indexOf(step) - 1])} data-testid="rule-step-back">
              {t('common.back')}
            </Button>
          )}
          {view === 'form' && step !== STEPS[STEPS.length - 1] && (
            <Button variant="secondary" onClick={() => setStep(STEPS[STEPS.indexOf(step) + 1])} data-testid="rule-step-next">
              {t('common.next')}
            </Button>
          )}
          <Button loading={saving} disabled={!valid} onClick={submit} data-testid="save-rule">
            {t('common.save')}
          </Button>
        </>
      }
    >
      <div className="space-y-5">
        <Input
          label={t('automation.name')}
          value={name}
          onChange={(e) => setName(e.target.value)}
          data-testid="rule-name"
        />

        <OptionChips
          label={t('automation.flow.view')}
          testId="rule-view"
          value={view}
          options={[
            { key: 'form', label: t('automation.flow.form') },
            { key: 'flow', label: t('automation.flow.canvas') },
          ]}
          onChange={(key) => setView(key === 'flow' ? 'flow' : 'form')}
        />

        {/* Who the conditions reach right now: the number updates as the chips change, nothing is sent. */}
        <div className="sticky top-0 z-10 -mx-1 space-y-1.5 bg-[var(--color-surface)] px-1 py-1">
          {view === 'form' && (
            <RuleStepRail
              draft={{ conditions: conditions.length, actions: actions.length, delayed: actions.filter((a) => Number(a.delay_minutes ?? 0) > 0).length, elseActions: elseActions.length, scheduled }}
              active={step}
              onJump={setStep}
            />
          )}
          <LiveMatch conditions={conditions} match={conditionMatch} testId="editor-match" />
        </div>

        <Step n={1} icon={Zap} title={t('automation.step.trigger')} />
        <div className="grid gap-3 sm:grid-cols-2" data-step="event" hidden={!shown('event')}>
          {view === 'form' && (
            <OptionPicker
              label={t('automation.whenLabel')}
              value={trigger}
              onChange={setTrigger}
              testId="rule-trigger"
              options={schema.triggers.map((option) => ({ key: option, label: t(`automation.trigger.${option}`) }))}
            />
          )}

          <Choice
            label={t('automation.cap.label')}
            testId="rule-cap"
            value={cap}
            onChange={setCap}
            options={[
              { key: '', label: t('automation.cap.none') },
              ...[...new Set([...CAP_CHOICES, ...(rule?.daily_action_cap ? [rule.daily_action_cap] : [])])].toSorted((a, b) => a - b).map((n) => ({ key: String(n), label: String(n) })),
            ]}
          />

          <Input
            label={t('automation.priority')}
            hint={t('automation.priorityHint')}
            type="number"
            value={priority}
            onChange={(e) => setPriority(e.target.value)}
          />
        </div>

        {scheduled && (
          <div className="grid gap-3 sm:grid-cols-4" data-testid="rule-schedule" hidden={!shown('event')}>
            <Choice
              label={t('automation.schedule.frequency')}
              testId="schedule-frequency"
              value={schedule.frequency}
              onChange={(key) => setSchedule({ ...schedule, frequency: key as RuleSchedule['frequency'] })}
              options={(['hourly', 'daily', 'weekly'] as const).map((f) => ({ key: f, label: t(`automation.schedule.${f}`) }))}
            />
            {schedule.frequency === 'weekly' && (
              <Choice
                label={t('automation.schedule.weekday')}
                testId="schedule-weekday"
                value={String(schedule.weekday ?? 0)}
                onChange={(key) => setSchedule({ ...schedule, weekday: Number(key) })}
                options={[0, 1, 2, 3, 4, 5, 6].map((d) => ({ key: String(d), label: t(`automation.schedule.day_.${d}`) }))}
              />
            )}
            {schedule.frequency !== 'hourly' && (
              <OptionPicker
                label={t('automation.schedule.hour')}
                value={String(schedule.hour ?? 9)}
                onChange={(key) => setSchedule({ ...schedule, hour: Number(key) })}
                testId="schedule-hour"
                options={Array.from({ length: 24 }, (_, h) => ({ key: String(h), label: `${String(h).padStart(2, '0')}:00` }))}
              />
            )}
            <Input
              type="number"
              min={1}
              max={90}
              label={t('automation.schedule.repeat')}
              value={String(schedule.repeat_after_days ?? 1)}
              onChange={(e) => setSchedule({ ...schedule, repeat_after_days: Math.min(90, Math.max(1, Number(e.target.value) || 1)) })}
            />
            {conditions.length === 0 && <p className="t-caption sm:col-span-4">{t('automation.schedule.needsCondition')}</p>}
          </div>
        )}

        {view === 'flow' ? (
          <FlowBuilder
            schema={schema}
            trigger={trigger}
            onTrigger={setTrigger}
            conditions={conditions}
            onConditions={setConditions}
            conditionMatch={conditionMatch}
            onConditionMatch={setConditionMatch}
            actions={actions}
            onActions={setActions}
            elseActions={elseActions}
            onElseActions={setElseActions}
            scheduled={scheduled}
            blankCondition={blankCondition}
            newAction={withDefaults}
            renderDetail={(action, onChange) => (
              <ActionDetail
                action={action}
                schema={schema}
                labelled={false}
                lostReasons={lostReasons}
                assignees={assignees}
                templates={templates?.templates ?? []}
                emailTemplates={emailTemplates?.templates ?? []}
                onChange={onChange}
              />
            )}
          />
        ) : (
          <>
        <section className="space-y-2" data-step="condition" hidden={!shown('condition')}>
          <Step n={2} icon={Filter} title={t('automation.step.conditions')} />
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <h3 className="t-body font-medium">{t('automation.ifLabel')}</h3>

              {/*
                Shown only once there are two conditions, because with one it is
                a choice between two identical outcomes — and a control that
                changes nothing is a thing somebody has to stop and think about.
              */}
              {conditions.length > 1 && (
                <OptionChips
                  label={t('automation.matchLabel')}
                  testId="condition-match"
                  value={conditionMatch}
                  onChange={setConditionMatch}
                  options={[{ key: 'all', label: t('automation.matchAll') }, { key: 'any', label: t('automation.matchAny') }]}
                />
              )}
            </div>
            <div className="flex gap-1">
              <Button
                size="sm"
                variant="ghost"
                icon={<Plus className="size-4" aria-hidden />}
                data-testid="add-condition"
                onClick={() => setConditions((prev) => [...prev, blankCondition()])}
              >
                {t('automation.addCondition')}
              </Button>
              <Button
                size="sm"
                variant="ghost"
                icon={<Brackets className="size-4" aria-hidden />}
                data-testid="add-condition-group"
                onClick={() => setConditions((prev) => [...prev, { group: 'any', conditions: [blankCondition(), blankCondition()] }])}
              >
                {t('automation.addGroup')}
              </Button>
            </div>
          </div>

          {conditions.length === 0 ? (
            // Said out loud, because an empty list reads as "unfinished" when
            // it actually means "every time this happens".
            <p className="t-caption">{t('automation.noConditions')}</p>
          ) : (
            conditions.map((item, index) => isGroup(item) ? (
              <div key={index} className="space-y-2 rounded-xl border border-dashed border-[var(--color-line)] p-3" data-testid="condition-group">
                <div className="flex items-center gap-2">
                  <OptionChips
                    label={t('automation.matchLabel')}
                    testId="condition-group-match"
                    value={item.group}
                    onChange={(key) => setConditions((prev) => prev.map((c, i) => (i === index && isGroup(c) ? { ...c, group: key as 'all' | 'any' } : c)))}
                    options={[{ key: 'all', label: t('automation.matchAll') }, { key: 'any', label: t('automation.matchAny') }]}
                  />
                  <span className="t-caption flex-1">{t('automation.groupHint')}</span>
                  <Button size="sm" variant="ghost" icon={<Plus className="size-4" aria-hidden />} onClick={() => setConditions((prev) => prev.map((c, i) => (i === index && isGroup(c) && c.conditions.length < 10 ? { ...c, conditions: [...c.conditions, blankCondition()] } : c)))}>
                    {t('automation.addCondition')}
                  </Button>
                </div>
                {item.conditions.map((condition, inner) => (
                  <ConditionRow
                    key={inner}
                    condition={condition}
                    schema={schema}
                    labelled={false}
                    onChange={(patch) => patchCondition(index, patch, inner)}
                    onRemove={() => removeCondition(index, inner)}
                  />
                ))}
              </div>
            ) : (
              <ConditionRow
                key={index}
                condition={item}
                schema={schema}
                labelled={index === 0}
                onChange={(patch) => patchCondition(index, patch)}
                onRemove={() => removeCondition(index)}
              />
            ))
          )}
        </section>

        <section className="space-y-2" data-step="action" hidden={!shown('action')}>
          <Step n={3} icon={Workflow} title={t('automation.step.action')} hint={t('automation.step.timingHint')} />
          <div className="flex items-center justify-between">
            <h3 className="t-body font-medium">{t('automation.thenLabel')}</h3>
            <Button
              size="sm"
              variant="ghost"
              icon={<Plus className="size-4" aria-hidden />}
              data-testid="add-action"
              onClick={() => setActions((prev) => [...prev, withDefaults(schema.actions[0])])}
            >
              {t('automation.addAction')}
            </Button>
          </div>

          {renderActions(actions, setActions, 'action')}
        </section>

        {/*
          The otherwise branch. A rule that only ever acts when it matches leaves "if they replied, hand off — else
          send the reminder" as two rules kept in step by hand.
        */}
        <section className="space-y-2" data-testid="else-branch" data-step="wait" hidden={!shown('wait')}>
          <div className="flex items-center justify-between">
            <h3 className="t-body font-medium">{t('automation.elseLabel')}</h3>
            <Button
              size="sm"
              variant="ghost"
              icon={<Plus className="size-4" aria-hidden />}
              data-testid="add-else-action"
              onClick={() => setElseActions((prev) => [...prev, withDefaults(schema.actions[0])])}
            >
              {t('automation.addAction')}
            </Button>
          </div>
          {elseActions.length === 0
            ? <p className="t-caption">{t('automation.noElse')}</p>
            : renderActions(elseActions, setElseActions, 'else-action', true)}
        </section>

          </>
        )}

        {/*
          How the rule runs. Auto is the default for the ordinary work —
          messages, follow-ups, scoring — and a person steps in only where a
          rule says Recommend.
        */}
        <section className="space-y-2" hidden={!shown('wait')}>
          <Step n={5} icon={Bell} title={t('automation.step.mode')} />
          <div className="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-label={t('automation.step.mode')} data-testid="rule-mode">
            {MODES.map((key) => (
              <button
                key={key}
                type="button"
                role="radio"
                aria-checked={mode === key}
                onClick={() => setMode(key)}
                data-testid={`mode-${key}`}
                className={
                  mode === key
                    ? 'rounded-xl border-2 border-[var(--brand)] bg-[color-mix(in_srgb,var(--brand)_8%,transparent)] p-3 text-start'
                    : 'rounded-xl border border-[var(--color-line)] p-3 text-start hover:bg-[var(--color-surface-muted)]'
                }
              >
                <span className="block text-[1rem] font-semibold">{t(`automation.mode.${key}`)}</span>
                <span className="block text-[0.8125rem] text-[var(--color-ink-muted)]">{t(`automation.modeHint.${key}`)}</span>
              </button>
            ))}
          </div>
        </section>

        {/* What the saved version of this rule would have done over the last days; nothing is carried out. */}
        <div hidden={!shown('wait')} className="space-y-5" data-testid="rule-preview">
        {(
          <DraftTryPanel
            board={{ trigger, conditions, condition_match: conditionMatch, actions, else_actions: scheduled ? [] : elseActions, mode: mode as BoardRule['mode'] }}
            payload={{
              name,
              trigger,
              condition_match: conditionMatch,
              conditions: conditions.map((item) => (isGroup(item) ? { group: item.group, conditions: item.conditions.map(cleanCondition) } : cleanCondition(item))),
              actions,
              else_actions: scheduled ? [] : elseActions,
              mode,
            }}
          />
        )}
        {rule && <SimulationPanel ruleId={rule.id} />}
        </div>
      </div>
    </Modal>
  )
}

/** One condition: a field, how it is compared, and the value — as a row, at the top level or inside a bracket. */
function ConditionRow({
  condition,
  schema,
  labelled,
  onChange,
  onRemove,
}: {
  condition: RuleCondition
  schema: AutomationSchema
  labelled: boolean
  onChange: (patch: Partial<RuleCondition>) => void
  onRemove: () => void
}) {
  const { t } = useTranslation()
  const knownValues = (field: string) => schema.field_values?.[field]

  return (
    <div className="flex flex-wrap items-end gap-2" data-testid="condition-row">
                <OptionPicker
                  className="min-w-40 flex-1"
                  label={labelled ? t('automation.field') : undefined}
                  placeholder={t('automation.field')}
                  testId="condition-field"
                  value={condition.field}
                  onChange={(field) =>
                    onChange({
                      field,
                      // The old value belongs to the old field. Carrying it over
                      // leaves a picker showing a value the rule does not hold.
                      value: knownValues(field)?.[0] ?? '',
                    })
                  }
                  options={schema.fields.map((field) => ({ key: field, label: t(`automation.field_.${field}`, { defaultValue: field }) }))}
                />

                <ChipField label={labelled ? t('automation.operator') : undefined} className="min-w-36">
                  <OptionChips
                    label={t('automation.operator')}
                    testId="condition-operator"
                    value={condition.operator}
                    options={schema.operators.map((operator) => ({ key: operator, label: t(`automation.operator_.${operator}`, { defaultValue: operator }) }))}
                    onChange={(operator) => onChange({ operator })}
                  />
                </ChipField>

                {/*
                  A picker where the server knows the answers.

                  `last_outcome` is the case that forced this: its values are
                  internal strings, and a manager writing "لم يرد" or "no answer"
                  instead of `no_answer` gets a rule that saves, runs, matches
                  nothing and reports no error — the hardest kind of rule to
                  debug, because every screen says it is fine.

                  Still a text box for `in` and `between`, which take several
                  values; a multi-select for those is worth doing, and is not
                  worth guessing at here.
                */}
                {!VALUELESS.has(condition.operator) &&
                  (knownValues(condition.field) && !LIST_VALUED.has(condition.operator) ? (
                    <OptionPicker
                      className="min-w-32 flex-1"
                      label={labelled ? t('automation.value') : undefined}
                      placeholder={t('automation.value')}
                      testId="condition-value"
                      value={String(condition.value ?? '')}
                      onChange={(value) => onChange({ value })}
                      options={knownValues(condition.field)!.map((option) => ({ key: option, label: t(`work.outcome.${option}`, { defaultValue: option }) }))}
                    />
                  ) : (
                    <Input
                      className="min-w-32 flex-1"
                      label={labelled ? t('automation.value') : undefined}
                      hint={LIST_VALUED.has(condition.operator) ? t('automation.listHint') : undefined}
                      value={String(condition.value ?? '')}
                      onChange={(e) => onChange({ value: e.target.value })}
                    />
                  ))}

                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={t('automation.removeCondition')}
                  icon={<X className="size-4" aria-hidden />}
                  onClick={onRemove}
                />
              </div>
  )
}

/** A numbered step of the builder: what to decide here, in two or three words. */
function Step({ n, icon: Icon, title, hint }: { n: number; icon: LucideIcon; title: string; hint?: string }) {
  return (
    <div className="flex items-center gap-2.5">
      <span className="grid size-7 shrink-0 place-items-center rounded-full bg-[var(--brand)] text-[0.875rem] font-bold text-[var(--brand-contrast)]" aria-hidden>
        {n}
      </span>
      <Icon className="size-4 text-[var(--color-ink-muted)]" aria-hidden />
      <h3 className="text-[1.0625rem] font-semibold">{title}</h3>
      {hint && <span className="t-caption">{hint}</span>}
    </div>
  )
}

/**
 * The one extra field an action needs, if it needs one.
 *
 * "Change stage" without a stage, or "wait" without a duration, is a rule that
 * saves cleanly and then does nothing — the exact failure the closed vocabulary
 * elsewhere is designed to prevent, reappearing one level down.
 */
export function ActionDetail({
  action,
  schema,
  labelled,
  lostReasons,
  assignees,
  templates,
  emailTemplates,
  onChange,
}: {
  action: RuleAction
  schema: AutomationSchema
  labelled: boolean
  lostReasons: { id: string; label: string }[]
  assignees: { id: string; name: string }[]
  templates: { id: string; name: string }[]
  emailTemplates: { id: string; name: string }[]
  onChange: (patch: Partial<RuleAction>) => void
}) {
  const { t } = useTranslation()

  switch (action.type) {
    case 'change_stage':
      return (
        <>
          <OptionPicker
            className="min-w-40 flex-1"
            label={labelled ? t('automation.stage') : undefined}
            placeholder={t('automation.stage')}
            testId="action-stage"
            value={String(action.status ?? schema.stages[0])}
            options={schema.stages.map((stage) => ({ key: stage, label: t(`status.${stage}`, { defaultValue: stage }) }))}
            onChange={(status) =>
              onChange({
                status,
                // A reason belongs to "lost" and to nothing else. Carrying it
                // into another stage leaves the rule holding a field the
                // executor will not read and nobody can see.
                lost_reason_id: status === 'lost' ? (lostReasons[0]?.id ?? '') : undefined,
              })
            }
          />

          {/*
            A lost lead carries why it was lost, whoever closed it.

            The executor refuses to close one without a reason, which is the
            point — a sale lost for "price" and one lost for "wrong city" call
            for opposite decisions, and a pipeline full of unexplained losses
            answers neither. Without this input the rule could not supply one,
            so the refusal would have landed in a trace nobody reads instead of
            on the screen where the rule is written.
          */}
          {action.status === 'lost' && (
            <OptionPicker
              className="min-w-40 flex-1"
              label={labelled ? t('automation.lostReason') : undefined}
              placeholder={lostReasons.length === 0 ? t('automation.noLostReasons') : t('automation.lostReason')}
              testId="action-lost-reason"
              value={String(action.lost_reason_id ?? '')}
              onChange={(lost_reason_id) => onChange({ lost_reason_id })}
              options={lostReasons.map((reason) => ({ key: reason.id, label: reason.label }))}
            />
          )}
        </>
      )

    case 'adjust_score':
      return (
        <Input
          className="min-w-32"
          type="number"
          label={labelled ? t('automation.scoreBy') : undefined}
          value={String(action.by ?? 10)}
          onChange={(e) => onChange({ by: Number(e.target.value) })}
        />
      )

    case 'schedule_follow_up':
      return (
        <Input
          className="min-w-32"
          type="number"
          label={labelled ? t('automation.inHours') : undefined}
          value={String(action.in_hours ?? 24)}
          onChange={(e) => onChange({ in_hours: Number(e.target.value) })}
        />
      )

    case 'create_task':
      return (
        <Input
          className="min-w-40 flex-1"
          label={labelled ? t('automation.taskTitle') : undefined}
          value={String(action.title ?? '')}
          onChange={(e) => onChange({ title: e.target.value })}
        />
      )

    case 'remove_tag':
    case 'add_tag':
      return (
        <Input
          className="min-w-40 flex-1"
          label={labelled ? t('automation.tag') : undefined}
          value={String(action.tag ?? '')}
          onChange={(e) => onChange({ tag: e.target.value })}
        />
      )

    case 'add_note':
      return (
        <Input
          className="min-w-40 flex-1"
          label={labelled ? t('automation.noteBody') : undefined}
          value={String(action.body ?? '')}
          onChange={(e) => onChange({ body: e.target.value })}
        />
      )

    case 'notify':
      return (
        <>
          <Choice
            label={labelled ? t('automation.audience') : undefined}
            testId="action-audience"
            value={String(action.audience ?? 'owner')}
            onChange={(key) => onChange({ audience: key })}
            options={[{ key: 'owner', label: t('automation.audienceOwner') }, { key: 'managers', label: t('automation.audienceManagers') }]}
          />
          <Input
            className="min-w-40 flex-1"
            label={labelled ? t('automation.message') : undefined}
            value={String(action.message ?? '')}
            onChange={(e) => onChange({ message: e.target.value })}
          />
        </>
      )

    /*
      The wording lives in the workspace's saved messages, not in the rule.
      A manager changing what the product says to customers should change it
      where the messages are listed — not by opening six rules to find which of
      them carries that sentence.
    */
    case 'send_whatsapp':
    case 'send_email': {
      const list = action.type === 'send_email' ? emailTemplates : templates
      const value = action.purpose ? `purpose:${String(action.purpose)}` : action.template_uuid ? `template:${String(action.template_uuid)}` : ''

      return (
        <OptionPicker
          className="min-w-48 flex-1"
          label={labelled ? t(action.type === 'send_email' ? 'automation.emailTemplate' : 'automation.template') : undefined}
          placeholder={t('automation.pickTemplate')}
          value={value}
          testId="action-message"
          /* By purpose is the usual choice: each lead then gets the version written for its project, language and stage. */
          options={[
            ...PURPOSES.map((purpose) => ({ key: `purpose:${purpose}`, label: t(`templates.purpose.${purpose}`), group: t('automation.byPurpose') })),
            ...list.map((template) => ({ key: `template:${template.id}`, label: template.name, group: t('automation.byTemplate') })),
          ]}
          onChange={(picked) => {
            const [kind, id] = picked.split(':')
            onChange(kind === 'purpose' ? { purpose: id, template_uuid: undefined } : { template_uuid: id, purpose: undefined })
          }}
        />
      )
    }

    case 'set_temperature':
      return (
        <Choice
          label={labelled ? t('automation.classification') : undefined}
          testId="action-temperature"
          value={String(action.temperature ?? 'hot')}
          onChange={(key) => onChange({ temperature: key })}
          options={['hot', 'warm', 'cold'].map((key) => ({ key, label: t(`temperature.${key}`, { defaultValue: key }) }))}
        />
      )

    case 'create_call_task':
      return (
        <Input
          className="min-w-32"
          type="number"
          label={labelled ? t('automation.inHours') : undefined}
          value={String(action.in_hours ?? 1)}
          onChange={(e) => onChange({ in_hours: Number(e.target.value) })}
        />
      )

    case 'hand_off':
      return (
        <Choice
          label={labelled ? t('automation.handOffReason') : undefined}
          testId="action-handoff-reason"
          value={String(action.reason ?? 'needs_human')}
          onChange={(key) => onChange({ reason: key })}
          options={['needs_human', 'replied', 'qualified', 'no_reply', 'asked_for_human'].map((key) => ({ key, label: t(`workspace.handoff.${key}`) }))}
        />
      )

    case 'share_file':
      return (
        <>
          {/*
            The default is not "brochure" — it is "whatever this lead's own
            answers point at". Someone buying to invest wants the numbers.
          */}
          <OptionPicker
            className="min-w-40 flex-1"
            label={labelled ? t('automation.fileKind') : undefined}
            placeholder={t('automation.fileKind')}
            testId="action-file-kind"
            value={String(action.kind ?? '')}
            onChange={(kind) => onChange({ kind: kind || undefined })}
            options={[
              { key: '', label: t('automation.fileKindAuto') },
              ...FILE_KINDS.map((kind) => ({ key: kind, label: t(`files.kind.${kind}`, { defaultValue: kind }) })),
            ]}
          />

          <Choice
            label={labelled ? t('automation.delivery') : undefined}
            testId="action-delivery"
            value={action.send === false ? 'prepare' : 'send'}
            onChange={(key) => onChange({ send: key === 'send' })}
            options={[{ key: 'send', label: t('automation.deliverySend') }, { key: 'prepare', label: t('automation.deliveryPrepare') }]}
          />

          {/* By which channel. WhatsApp unless the rule says email. */}
          <Choice
            label={labelled ? t('automation.fileChannel') : undefined}
            testId="file-channel"
            value={String(action.channel ?? 'whatsapp')}
            disabled={action.send === false}
            onChange={(key) => onChange({ channel: key })}
            options={[{ key: 'whatsapp', label: t('whatsapp.channel') }, { key: 'email', label: t('email.channel') }]}
          />
        </>
      )

    case 'assign':
      return (
        <>
          <Choice
            label={labelled ? t('automation.strategy') : undefined}
            testId="action-strategy"
            value={String(action.strategy ?? 'round_robin')}
            onChange={(key) =>
              onChange({
                strategy: key,
                // The rep belongs to "a specific person" and to nothing else.
                // Left behind, the rule would carry a name the executor ignores.
                user_id: key === 'specific' ? (assignees[0]?.id ?? '') : undefined,
              })
            }
            options={[
              { key: 'round_robin', label: t('automation.strategyRoundRobin') },
              // Unselectable until there is somebody to name, so a rule is never saved holding an empty rep.
              ...(assignees.length > 0 ? [{ key: 'specific', label: t('automation.strategySpecific') }] : []),
            ]}
          />

          {/*
            The executor has always supported naming a rep, and nothing could
            say one: the builder offered a single strategy, and the API dropped
            `strategy` and `user_id` on the way in because neither had a
            validation rule. So "every lead from this campaign goes to نورة" —
            which is how a developer actually runs a project launch — could not
            be written at all.
          */}
          {action.strategy === 'specific' && (
            <OptionPicker
              className="min-w-40 flex-1"
              label={labelled ? t('automation.assignee') : undefined}
              placeholder={assignees.length === 0 ? t('automation.noAssignees') : t('automation.assignee')}
              testId="action-assignee"
              value={String(action.user_id ?? '')}
              onChange={(user_id) => onChange({ user_id })}
              options={assignees.map((user) => ({ key: user.id, label: user.name }))}
            />
          )}
        </>
      )

    default:
      return null
  }
}


/** A small caption over a group of chips, so a chip group reads like the labelled field it replaced. */
function ChipField({ label, className, children }: { label?: string; className?: string; children: ReactNode }) {
  return (
    <div className={className}>
      {label && <span className="mb-1 block text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{label}</span>}
      {children}
    </div>
  )
}
