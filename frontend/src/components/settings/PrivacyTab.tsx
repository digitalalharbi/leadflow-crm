import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards'
import { CompanyExportCard } from '@/components/settings/CompanyExportCard'
import { SuppressionsPanel } from '@/components/settings/SuppressionsPanel'
import { cn } from '@/lib/cn'

type Part = 'suppressions' | 'export'

/**
 * Who may not be contacted, and what the company keeps about people. On a phone the two cards are one panel switched by
 * chips (both stay mounted); from `sm` up they sit one under the other as before.
 */
export function PrivacyTab() {
  const { t } = useTranslation()
  const [part, setPart] = useState<Part>('suppressions')

  return (
    <div className="flex flex-col gap-4">
      <OptionChips
        label={t('settings.privacy')}
        testId="privacy-part"
        className="sm:hidden"
        value={part}
        onChange={(key) => setPart(key as Part)}
        options={[
          { key: 'suppressions', label: t('suppressions.title') },
          { key: 'export', label: t('exports.companyTitle') },
        ]}
      />
      <div className={cn(part !== 'suppressions' && 'max-sm:hidden')}><SuppressionsPanel /></div>
      <div className={cn(part !== 'export' && 'max-sm:hidden')}><CompanyExportCard /></div>
    </div>
  )
}
