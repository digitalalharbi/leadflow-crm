import { Download } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiDownload } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/** One icon that downloads the list it sits beside as CSV (server side, formulas neutralised); a failure says why in a toast. */
export function ExportButton({ path, params, filename, testId }: { path: string; params?: Record<string, unknown>; filename: string; testId: string }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  return (
    <button
      type="button"
      onClick={() => void apiDownload(path, params ?? {}, filename).catch((e) => toast(translateError(e), 'error'))}
      title={t('adAnalysis.export')} aria-label={t('adAnalysis.export')} data-testid={testId}
      className="inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-[var(--color-surface)] text-[var(--color-ink-muted)] shadow-[var(--shadow-card)] hover:text-[var(--color-ink)]"
    >
      <Download className="size-4" aria-hidden />
    </button>
  )
}
