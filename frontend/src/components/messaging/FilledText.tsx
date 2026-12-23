import { fillParts, type VariableValues } from '@/features/messaging'

/** A message with its variables filled in, each filled value marked so the writer sees which words are theirs and which are the customer's. */
export function FilledText({ text, values }: { text: string; values: VariableValues }) {
  return (
    <>
      {fillParts(text, values).map((part, index) =>
        part.variable ? (
          <mark key={index} data-variable={part.variable} className="rounded-sm bg-[var(--brand-soft)] px-0.5 text-inherit">{part.text}</mark>
        ) : (
          <span key={index}>{part.text}</span>
        ),
      )}
    </>
  )
}
