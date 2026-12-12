import { useState } from 'react'
import { ArrowDown, ArrowUp, GripVertical, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, Textarea } from '@/components/ui'
import { EMAIL_BLOCKS, type EmailBlock } from '@/features/emailStudio'
import { cn } from '@/lib/cn'

const MAX = 12

/**
 * The extra parts of an email: added, dragged into order (or moved with the arrows, for touch and keyboard), removed.
 */
export function BlockList({ blocks, onChange }: { blocks: EmailBlock[]; onChange: (blocks: EmailBlock[]) => void }) {
  const { t } = useTranslation()
  const [dragged, setDragged] = useState<number | null>(null)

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
              <span className="t-small flex-1 font-semibold">{t(`studio.block.${block.type}`)}</span>
              <Button size="icon" variant="ghost" aria-label={t('studio.moveUp')} disabled={index === 0} onClick={() => move(index, index - 1)} icon={<ArrowUp className="size-4" />} />
              <Button size="icon" variant="ghost" aria-label={t('studio.moveDown')} disabled={index === blocks.length - 1} onClick={() => move(index, index + 1)} icon={<ArrowDown className="size-4" />} />
              <Button size="icon" variant="ghost" aria-label={t('common.delete')} onClick={() => onChange(blocks.filter((_, i) => i !== index))} icon={<Trash2 className="size-4" />} />
            </div>
            {block.type === 'text' && <Textarea rows={3} aria-label={t('studio.block.text')} value={block.text ?? ''} onChange={(e) => patch(index, { text: e.target.value })} />}
            {(block.type === 'heading' || block.type === 'button') && <Input aria-label={t(`studio.block.${block.type}`)} value={block.text ?? ''} onChange={(e) => patch(index, { text: e.target.value })} />}
            {(block.type === 'button' || block.type === 'image') && <Input dir="ltr" placeholder="https://" aria-label={t('studio.buttonUrl')} value={block.url ?? ''} onChange={(e) => patch(index, { url: e.target.value })} />}
          </li>
        ))}
      </ul>
      {blocks.length < MAX && (
        <div className="flex flex-wrap gap-1.5">
          {EMAIL_BLOCKS.map((type) => (
            <button key={type} type="button" data-testid={`add-block-${type}`} onClick={() => onChange([...blocks, { type }])} className="rounded-full border border-[var(--color-line)] px-2.5 py-1 text-[0.8125rem] hover:bg-[var(--color-surface-muted)]">
              + {t(`studio.block.${type}`)}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
