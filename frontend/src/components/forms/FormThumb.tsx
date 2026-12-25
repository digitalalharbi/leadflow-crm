import type { LandingForm } from '@/features/hub'
import { PALETTE_HEX, inkOn } from '@/lib/formDesign'
import { askedFields } from '@/lib/formState'

/**
 * The page as a small phone: its own colour, headline, the number of questions it asks as grey bars and its button.
 * Drawn from the form's real design and fields — never a stock picture, so two pages never look alike by accident.
 */
export function FormThumb({ form, compact }: { form: LandingForm; compact?: boolean }) {
  const primary = PALETTE_HEX[form.design?.style?.primary] ?? PALETTE_HEX.emerald
  const n = Math.min(compact ? 2 : 4, askedFields(form).length)

  return (
    <div className={compact ? 'flex h-12 w-9 shrink-0 flex-col overflow-hidden rounded-md border border-[var(--color-line)] bg-white' : "mx-auto flex h-full min-h-28 w-20 shrink-0 flex-col overflow-hidden rounded-xl border border-[var(--color-line)] bg-white"} aria-hidden data-testid={`form-thumb-${form.id}`}>
      <div className="px-1.5 py-2" style={{ background: primary, color: inkOn(primary) }}>
        <span className="block h-1.5 w-3/4 rounded-full bg-current opacity-90" />
        <span className="mt-1 block h-1 w-1/2 rounded-full bg-current opacity-50" />
      </div>
      <div className="flex flex-1 flex-col gap-1 p-1.5">
        {Array.from({ length: n }).map((_, i) => <span key={i} className="block h-2.5 rounded bg-[var(--color-chrome-fill)]" />)}
        <span className="mt-auto block h-3 rounded-md" style={{ background: primary }} />
      </div>
    </div>
  )
}
