import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Upload } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { Hint } from '@/components/boards/Hint'
import { HistoryImportPanel, useHistoryImportEnabled } from '@/components/integrations/command/HistoryImportPanel'
import { Button, Modal } from '@/components/ui'
import { projectListQuery } from '@/features/leads'
import { apiGet, apiPost, http } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/** Upload -> preview -> map -> import, in one dialog. */
/** The project a person came from, when they opened this page from its sources. */
export function projectFromLink() {
  return new URLSearchParams(window.location.search).get('project')
}

export function ImportModal({ open, onClose, projectFromLink: fromLink }: { open: boolean; onClose: () => void; projectFromLink: string | null }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const fileRef = useRef<HTMLInputElement>(null)

  const [step, setStep] = useState<'upload' | 'map' | 'done'>('upload')
  const [project, setProject] = useState(fromLink ?? '')
  const { data: projects } = useQuery({ ...projectListQuery, enabled: open })
  const [importId, setImportId] = useState('')
  const [headers, setHeaders] = useState<string[]>([])
  const [targets, setTargets] = useState<string[]>([])
  const [mapping, setMapping] = useState<Record<string, string>>({})
  const historyAllowed = useHistoryImportEnabled(open)
  const [history, setHistory] = useState(false)
  const [result, setResult] = useState<{ imported: number; duplicates: number; failed: number } | null>(null)

  const upload = useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('file', file)

      const response = await http.post('/imports', body, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })

      return response.data.data as {
        import: { id: string }
        headers: string[]
        suggested_mapping: Record<string, string>
        target_fields: string[]
      }
    },
    onSuccess: (data) => {
      setImportId(data.import.id)
      setHeaders(data.headers)
      setMapping(data.suggested_mapping)
      setTargets(data.target_fields)
      setStep('map')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const process = useMutation({
    mutationFn: () => apiPost(`/imports/${importId}/process`, { mapping, ...(project ? { project_id: project } : {}) }),
    onSuccess: async () => {
      const detail = await apiGet<{
        import: { imported_rows: number; duplicate_rows: number; failed_rows: number }
      }>(`/imports/${importId}`)

      setResult({
        imported: detail.import.imported_rows,
        duplicates: detail.import.duplicate_rows,
        failed: detail.import.failed_rows,
      })
      setStep('done')

      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  function reset() {
    setStep('upload')
    setImportId('')
    setHeaders([])
    setMapping({})
    setResult(null)
    setHistory(false)
    onClose()
  }

  return (
    <Modal
      open={open}
      onClose={reset}
      title={t('imports.title')}
      size="lg"
      footer={
        step === 'map' ? (
          <>
            <Button variant="ghost" onClick={reset}>{t('common.cancel')}</Button>
            <Button
              loading={process.isPending}
              disabled={Object.keys(mapping).length === 0 || history}
              onClick={() => process.mutate()}
            >
              {t('imports.startImport')}
            </Button>
          </>
        ) : (
          <Button onClick={reset}>{t('common.close')}</Button>
        )
      }
    >
      {step === 'upload' && (
        <div className="py-6 text-center">
          <input
            ref={fileRef}
            type="file"
            accept=".csv,text/csv"
            className="sr-only"
            onChange={(e) => {
              const file = e.target.files?.[0]
              if (file) upload.mutate(file)
            }}
          />
          <Button
            size="lg"
            loading={upload.isPending}
            icon={<Upload className="size-4" />}
            onClick={() => fileRef.current?.click()}
          >
            {t('imports.upload')}
          </Button>
          <Hint className="mt-3" text={t('imports.uploadHint')} />
        </div>
      )}

      {step === 'map' && (
        <div className="space-y-3">
          <Hint text={t('imports.mappingHint')} />

          {historyAllowed && (
            <OptionChips label={t('historyImport.mode')} testId="import-history-mode" value={history ? 'history' : ''} onChange={(key) => setHistory(key === 'history')}
              options={[{ key: '', label: t('imports.title') }, { key: 'history', label: t('historyImport.mode') }]} />
          )}
          {history && <HistoryImportPanel importId={importId} mapping={mapping} />}

          <FilterChips
            label={t('imports.project')}
            allLabel={t('imports.noProject')}
            testId="import-project"
            value={project}
            onChange={setProject}
            options={(projects ?? []).map((row) => ({ key: String(row.id), label: row.name }))}
          />

          {headers.map((header) => (
            <div key={header} className="space-y-1.5 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2" data-testid={`map-${header}`}>
              <code className="block min-w-0 truncate text-[0.9375rem] font-semibold" title={header}>{header}</code>
              <OptionChips
                label={header}
                testId={`map-${header}-target`}
                value={mapping[header] ?? ''}
                onChange={(key) => {
                  const next = { ...mapping }
                  if (key) next[header] = key
                  else delete next[header]
                  setMapping(next)
                }}
                options={[{ key: '', label: t('imports.ignore') }, ...(history ? [...targets, 'received_at'] : targets).map((field) => ({ key: field, label: field === 'received_at' ? t('historyImport.date') : t(`leads.${field}`, { defaultValue: field }) }))]}
              />
            </div>
          ))}
        </div>
      )}

      {step === 'done' && result && (
        <div className="py-6 text-center">
          <div className="mx-auto mb-4 grid size-12 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-status-won)_12%,transparent)] text-[var(--color-status-won)]">
            <Check className="size-6" aria-hidden />
          </div>
          <h3 className="text-[1.0625rem] font-semibold">{t('imports.done')}</h3>
          <div className="mt-4 flex justify-center gap-6 text-[0.9375rem]">
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-won)]">{result.imported}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.imported')}</p>
            </div>
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-new)]">{result.duplicates}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.duplicates')}</p>
            </div>
            <div>
              <p className="tabular text-xl font-semibold text-[var(--color-status-lost)]">{result.failed}</p>
              <p className="text-[var(--color-ink-muted)]">{t('imports.failed')}</p>
            </div>
          </div>
        </div>
      )}
    </Modal>
  )
}

