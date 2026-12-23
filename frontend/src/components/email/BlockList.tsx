import { useState } from 'react'
import { ArrowDown, ArrowUp, ChevronDown, GripVertical, Heading, ImageIcon, Minus, MousePointerClick, Trash2, Type, type LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, Textarea } from '@/components/ui'
import { EMAIL_BLOCKS, type EmailBlock } from '@/features/emailStudio'
import { cn } from '@/lib/cn'

const MAX = 12

const ICONS: Record<EmailBlock['type'], LucideIcon> = { heading: Heading, text: Type, button: MousePointerClick, image: ImageIcon, divider: Minus }

/**
 * The extra parts of an email: added, dragged into order (or moved with the arrows, for touch and keyboard), removed.
 */
export function BlockList({ blocks, onChange }: { blocks: EmailBlock[]; onChange: (blocks: EmailBlock[]) => void }) {
  const { t } = useTranslation()
  const [dragged, setDragged] = useState<number | null>(null)
  // A block just added opens for typing; the rest stay one line, so a long email stays readable.
  const [open, setOpen] = useState<number | null>(null)

  const move = (from: number, to: number) => {
    if (from === to || to < 0 || to >= blocks.length) return
    const next = [...blocks]
    next.splice(to, 0, ...next.splice(from, 1))
    onChange(next)
  }
  const patch = (index: number, change: Partial<EmailBlock>) => onChange(blocks.map((block, i) => (i === index ? { ...block, ...change } : block)))

  return (
    <div className="space-y-2" data-testid="email-blocks">
      <p className="t-label">{t('studio.blocks')}</p>
      <ul className="space-y-2">
        {blocks.map((block, index) => (
          <li
            key={index}
            data-testid={`email-block-${block.type}`}
            onDragOver={(e) => e.preventDefault()}
            onDrop={() => { if (dragged !== null) move(dragged, index); setDragged(null) }}
            className={cn('space-y-2 rounded-[var(--radius-card)] border border-[var(--color-line)] p-2', dragged === index && 'opacity-50')}
          >
            <div className="flex items-center gap-1">
              {/* Only the handle drags, so text in the fields can still be selected. */}
              <span draggable onDragStart={(e) => { e.dataTransfer.setData('text/plain', String(index)); setDragged(index) }} onDragEnd={() => setDragged(null)} className="cursor-grab p-1 text-[var(--color-ink-subtle)]" aria-hidden>
                <GripVertical className="size-4" />
              </span>
              <button type="button" onClick={() => setOpen(open === index ? null : index)} aria-expanded={open === index} className="flex min-w-0 flex-1 items-center gap-2 text-start">
                {(() => { const Icon = ICONS[block.type]; return <Icon className="size-4 shrink-0 text-[var(--brand)]" aria-hidden /> })()}
                <span className="t-small shrink-0 font-semibold">{t(`studio.block.${block.type}`)}</span>
                <span className="t-caption min-w-0 flex-1 truncate" title={block.text ?? undefined}>{block.text ?? ''}</span>
                {block.type !== 'divider' && <ChevronDown className={cn('size-4 shrink-0 transition-transform', open === index && 'rotate-180')} aria-hidden />}
              </button>
              <Button size="icon" variant="ghost" aria-label={t('studio.moveUp')} disabled={index === 0} onClick={() => move(index, index - 1)} icon={<ArrowUp className="size-4" />} />
              <Button size="icon" variant="ghost" aria-label={t('studio.moveDown')} disabled={index === blocks.length - 1} onClick={() => move(index, index + 1)} icon={<ArrowDown className="size-4" />} />
              <Button size="icon" variant="ghost" aria-label={t('common.delete')} onClick={() => onChange(blocks.filter((_, i) => i !== index))} icon={<Trash2 className="size-4" />} />
            </div>
            {open === index && block.type === 'text' && <Textarea rows={3} aria-label={t('studio.block.text')} value={block.text ?? ''} onChange={(e) => patch(index, { text: e.target.value })} />}
            {open === index && (block.type === 'heading' || block.type === 'button') && <Input aria-label={t(`studio.block.${block.type}`)} value={block.text ?? ''} onChange={(e) => patch(index, { text: e.target.value })} />}
            {open === index && (block.type === 'button' || block.type === 'image') && <Input dir="ltr" placeholder="https://" aria-label={t('studio.buttonUrl')} value={block.url ?? ''} onChange={(e) => patch(index, { url: e.target.value })} />}
          </li>
        ))}
      </ul>
      {blocks.length < MAX && (
        <div className="flex flex-wrap gap-1.5">
          {EMAIL_BLOCKS.map((type) => (
            <button key={type} type="button" data-testid={`add-block-${type}`} onClick={() => { onChange([...blocks, { type }]); setOpen(blocks.length) }} className="inline-flex items-center gap-1 rounded-full border border-[var(--color-line)] px-2.5 py-1 text-[0.8125rem] hover:bg-[var(--color-surface-muted)]">
              {(() => { const Icon = ICONS[type]; return <Icon className="size-3.5" aria-hidden /> })()}{t(`studio.block.${type}`)}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
