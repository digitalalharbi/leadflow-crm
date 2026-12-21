import { useState } from 'react'
import type { ReactNode } from 'react'
import { ArrowDown, ArrowUp, Filter, Plus, Workflow, X, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Input } from '@/components/ui'
import { cn } from '@/lib/cn'
import { isGroup, type AutomationSchema, type RuleAction, type RuleCondition, type RuleConditionItem } from '@/features/automation'

/** The waits an action can ask for, in minutes; the same closed list the form uses. */
export const FLOW_DELAYS = [5, 15, 60, 240, 1440, 2880, 4320, 10080, 20160, 43200] as const

const VALUELESS = new Set(['exists', 'not_exists'])
const LIST_VALUED = new Set(['in', 'not_in', 'between'])

interface Props {
  schema: AutomationSchema
  trigger: string
  onTrigger: (trigger: string) => void
  conditions: RuleConditionItem[]
  onConditions: (next: RuleConditionItem[]) => void
  conditionMatch: string
  onConditionMatch: (match: string) => void
  actions: RuleAction[]
  onActions: (next: RuleAction[]) => void
  elseActions: RuleAction[]
  onElseActions: (next: RuleAction[]) => void
  /** An agent runs on a timetable and has no otherwise branch. */
  scheduled: boolean
  blankCondition: () => RuleCondition
  /** A fresh action of this type with everything it needs seeded. */
  newAction: (type: string) => RuleAction
  /** The extra inputs one action needs (a stage, a template, an audience). */
  renderDetail: (action: RuleAction, onChange: (patch: Partial<RuleAction>) => void) => ReactNode
}

/**
 * A rule drawn as the path it takes: a trigger, what must be true, then the steps in order.
 *
 * It edits the same pieces the form edits and hands them back unchanged, so a rule saved from here
 * is the rule the form would have saved. Every choice is a chip: a trigger, a field, an operator, a
 * known value, a wait, a step. Steps move up and down rather than being dragged, which also works
 * with a thumb and a keyboard.
 */
export function FlowBuilder(props: Props) {
  const { t } = useTranslation()
  const { schema, scheduled } = props
  const [openCondition, setOpenCondition] = useState<number | null>(null)

  const optionLabel = (prefix: string) => (key: string) => t(`${prefix}.${key}`, { defaultValue: key })
  const plain = props.conditions.filter((c): c is RuleCondition => !isGroup(c))

  const summary = (c: RuleCondition) =>
    [
      t(`automation.field_.${c.field}`, { defaultValue: c.field }),
      VALUELESS.has(c.operator) ? '' : t(`automation.operator_.${c.operator}`, { defaultValue: c.operator }),
      VALUELESS.has(c.operator) || c.value === undefined || c.value === null ? '' : String(c.value),
    ]
      .filter(Boolean)
      .join(' ')

  const patchCondition = (index: number, patch: Partial<RuleCondition>) =>
    props.onConditions(props.conditions.map((c, i) => (i === index && !isGroup(c) ? { ...c, ...patch } : c)))

  const removeCondition = (index: number) => {
    props.onConditions(props.conditions.filter((_, i) => i !== index))
    setOpenCondition(null)
  }

  return (
    <div className="space-y-0" data-testid="flow-builder">
      <Card icon={Zap} title={t('automation.step.trigger')} kind="trigger">
        <OptionChips
          label={t('automation.whenLabel')}
          testId="flow-trigger"
          value={props.trigger}
          options={schema.triggers.map((key) => ({ key, label: t(`automation.trigger.${key}`, { defaultValue: key }) }))}
          onChange={props.onTrigger}
        />
      </Card>

      <Link />

      <Card icon={Filter} title={t('automation.step.conditions')} kind="condition">
        {props.conditions.length > 1 && (
          <OptionChips
            label={t('automation.matchLabel')}
            testId="flow-match"
            value={props.conditionMatch}
            options={[
              { key: 'all', label: t('automation.matchAll') },
              { key: 'any', label: t('automation.matchAny') },
            ]}
            onChange={props.onConditionMatch}
          />
        )}

        {props.conditions.length === 0 && <p className="t-caption">{t('automation.noConditions')}</p>}

        <ul className="space-y-1.5">
          {props.conditions.map((item, index) =>
            isGroup(item) ? (
              <li key={index} className="flex items-center gap-2" data-testid="flow-condition-group">
                <span className="min-w-0 flex-1 truncate rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem]" title={item.conditions.map(summary).join(' · ')}>
                  {t('automation.flow.group', { count: item.conditions.length })}
                </span>
                <Button size="icon" variant="ghost" aria-label={t('automation.removeCondition')} icon={<X className="size-4" aria-hidden />} onClick={() => removeCondition(index)} />
              </li>
            ) : (
              <li key={index} className="space-y-2" data-testid="flow-condition">
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    title={summary(item)}
                    aria-expanded={openCondition === index}
                    data-testid={`flow-condition-${index}`}
                    onClick={() => setOpenCondition(openCondition === index ? null : index)}
                    className="pressable min-w-0 flex-1 truncate rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-3 py-1 text-start text-[0.875rem] font-medium text-[var(--color-warning)]"
                  >
                    {summary(item)}
                  </button>
                  <Button size="icon" variant="ghost" aria-label={t('automation.removeCondition')} icon={<X className="size-4" aria-hidden />} onClick={() => removeCondition(index)} />
                </div>

                {openCondition === index && (
                  <div className="space-y-2 rounded-xl border border-dashed border-[var(--color-line)] p-2.5" data-testid="flow-condition-editor">
                    <OptionChips
                      label={t('automation.field')}
                      testId="flow-field"
                      value={item.field}
                      options={schema.fields.map((key) => ({ key, label: t(`automation.field_.${key}`, { defaultValue: key }) }))}
                      // The old value belongs to the old field; carrying it over would hold a value the field never offered.
                      onChange={(field) => patchCondition(index, { field, value: schema.field_values?.[field]?.[0] ?? '' })}
                    />
                    <OptionChips
                      label={t('automation.operator')}
                      testId="flow-operator"
                      value={item.operator}
                      options={schema.operators.map((key) => ({ key, label: t(`automation.operator_.${key}`, { defaultValue: key }) }))}
                      onChange={(operator) => patchCondition(index, { operator })}
                    />
                    {!VALUELESS.has(item.operator) &&
                      (schema.field_values?.[item.field] && !LIST_VALUED.has(item.operator) ? (
                        <OptionChips
                          label={t('automation.value')}
                          testId="flow-value"
                          value={String(item.value ?? '')}
                          options={schema.field_values[item.field].map((key) => ({ key, label: t(`work.outcome.${key}`, { defaultValue: key }) }))}
                          onChange={(value) => patchCondition(index, { value })}
                        />
                      ) : (
                        <Input
                          label={t('automation.value')}
                          hint={LIST_VALUED.has(item.operator) ? t('automation.listHint') : undefined}
                          value={String(item.value ?? '')}
                          data-testid="flow-value-input"
                          onChange={(e) => patchCondition(index, { value: e.target.value })}
                        />
                      ))}
                  </div>
                )}
              </li>
            ),
          )}
        </ul>

        <Button
          size="sm"
          variant="ghost"
          icon={<Plus className="size-4" aria-hidden />}
          data-testid="flow-add-condition"
          onClick={() => {
            props.onConditions([...props.conditions, props.blankCondition()])
            setOpenCondition(props.conditions.length)
          }}
        >
          {t('automation.addCondition')}
        </Button>
        {plain.length === 0 && scheduled && <p className="t-caption">{t('automation.schedule.needsCondition')}</p>}
      </Card>

      <Link />

      <Steps
        id="action"
        title={t('automation.thenLabel')}
        list={props.actions}
        onChange={props.onActions}
        schema={schema}
        newAction={props.newAction}
        renderDetail={props.renderDetail}
        optional={false}
        optionLabel={optionLabel('automation.action_')}
      />

      {!scheduled && (
        <>
          <Link />
          <Steps
            id="else"
            title={t('automation.elseLabel')}
            list={props.elseActions}
            onChange={props.onElseActions}
            schema={schema}
            newAction={props.newAction}
            renderDetail={props.renderDetail}
            optional
            optionLabel={optionLabel('automation.action_')}
          />
        </>
      )}
    </div>
  )
}

/** The ordered steps of one branch: each a card with its action, its wait, and move/remove. */
function Steps({
  id,
  title,
  list,
  onChange,
  schema,
  newAction,
  renderDetail,
  optional,
  optionLabel,
}: {
  id: 'action' | 'else'
  title: string
  list: RuleAction[]
  onChange: (next: RuleAction[]) => void
  schema: AutomationSchema
  newAction: (type: string) => RuleAction
  renderDetail: Props['renderDetail']
  optional: boolean
  optionLabel: (key: string) => string
}) {
  const { t } = useTranslation()
  const [open, setOpen] = useState<number | null>(null)

  const patch = (index: number, change: Partial<RuleAction>) =>
    onChange(
      list.map((action, i) => {
        if (i !== index) return action
        // A new type replaces the action rather than merging, so a stage left over from one action does not ride into another.
        return typeof change.type === 'string' && change.type !== action.type ? newAction(change.type) : { ...action, ...change }
      }),
    )

  const move = (index: number, by: -1 | 1) => {
    const target = index + by
    if (target < 0 || target >= list.length) return
    const next = [...list]
    ;[next[index], next[target]] = [next[target], next[index]]
    onChange(next)
    setOpen(null)
  }

  return (
    <Card icon={Workflow} title={title} kind="action" testId={`flow-${id}s`}>
      {list.length === 0 && <p className="t-caption">{t('automation.noElse')}</p>}

      <ol className="space-y-2">
        {list.map((action, index) => {
          const delay = typeof action.delay_minutes === 'number' ? String(action.delay_minutes) : ''
          return (
            <li key={index} className="space-y-2 rounded-xl border border-[var(--color-line)] p-2.5" data-testid={`flow-${id}-step-${index}`}>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  aria-expanded={open === index}
                  data-testid={`flow-${id}-open-${index}`}
                  onClick={() => setOpen(open === index ? null : index)}
                  className="pressable min-w-0 flex-1 truncate rounded-full bg-[var(--brand-soft)] px-3 py-1 text-start text-[0.875rem] font-medium text-[var(--brand)]"
                  title={optionLabel(action.type)}
                >
                  {index + 1}. {optionLabel(action.type)}
                </button>
                <Button size="icon" variant="ghost" aria-label={t('automation.flow.up')} disabled={index === 0} data-testid={`flow-${id}-up-${index}`} icon={<ArrowUp className="size-4" aria-hidden />} onClick={() => move(index, -1)} />
                <Button size="icon" variant="ghost" aria-label={t('automation.flow.down')} disabled={index === list.length - 1} data-testid={`flow-${id}-down-${index}`} icon={<ArrowDown className="size-4" aria-hidden />} onClick={() => move(index, 1)} />
                {(list.length > 1 || optional) && (
                  <Button
                    size="icon"
                    variant="ghost"
                    aria-label={t('automation.removeAction')}
                    data-testid={`flow-${id}-remove-${index}`}
                    icon={<X className="size-4" aria-hidden />}
                    onClick={() => {
                      onChange(list.filter((_, i) => i !== index))
                      setOpen(null)
                    }}
                  />
                )}
              </div>

              {open === index && (
                <OptionChips
                  label={t('automation.action')}
                  testId={`flow-${id}-type-${index}`}
                  value={action.type}
                  options={schema.actions.map((key) => ({ key, label: optionLabel(key) }))}
                  onChange={(type) => patch(index, { type })}
                />
              )}

              <div className="flex flex-wrap items-end gap-2">{renderDetail(action, (change) => patch(index, change))}</div>

              <OptionChips
                label={t('automation.when')}
                testId={`flow-${id}-delay-${index}`}
                value={delay}
                options={[
                  { key: '', label: t('automation.delayNone') },
                  ...FLOW_DELAYS.map((minutes) => ({ key: String(minutes), label: t('automation.delayAfter', { duration: t(`automation.delay_.${minutes}`) }) })),
                ]}
                onChange={(key) => patch(index, { delay_minutes: key === '' ? undefined : Number(key) })}
              />
            </li>
          )
        })}
      </ol>

      <Button
        size="sm"
        variant="ghost"
        icon={<Plus className="size-4" aria-hidden />}
        data-testid={`flow-add-${id}`}
        onClick={() => {
          onChange([...list, newAction(schema.actions[0])])
          setOpen(list.length)
        }}
      >
        {t('automation.addAction')}
      </Button>
    </Card>
  )
}

const KIND = {
  trigger: 'border-[var(--brand)]',
  condition: 'border-[var(--color-warning)]',
  action: 'border-[var(--color-line)]',
} as const

function Card({ icon: Icon, title, kind, testId, children }: { icon: typeof Zap; title: string; kind: keyof typeof KIND; testId?: string; children: ReactNode }) {
  return (
    <section className={cn('space-y-2.5 rounded-2xl border-s-4 border border-[var(--color-line)] bg-[var(--color-surface)] p-3', KIND[kind])} data-testid={testId}>
      <h3 className="flex items-center gap-2 text-[1rem] font-semibold">
        <Icon className="size-4 text-[var(--color-ink-muted)]" aria-hidden />
        {title}
      </h3>
      {children}
    </section>
  )
}

/** The line that joins one card to the next. */
function Link() {
  return <div className="mx-auto h-4 w-px bg-[var(--color-line)]" aria-hidden />
}
