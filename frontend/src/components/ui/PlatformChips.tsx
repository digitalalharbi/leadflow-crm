import { platformColor } from '@/components/charts/palette'
import { FilterChips } from '@/components/boards/FilterChips'

/**
 * The platform filter the live report uses, for any list: one chip per platform with its own colour mark, "all" clears.
 * Colours come from the chart palette, never from the tenant's brand, so a platform looks the same in every screen.
 */
/**
 * Imported by path (`@/components/ui/PlatformChips`), never through the ui barrel: it reads the chart palette, and the barrel
 * is on the phone lead screen's import chain, which must stay free of `components/charts` (mobileLeadImports.test.ts).
 */
export function PlatformChips({ label, platforms, value, onChange, allLabel, names, testId = 'platform-chips', className }: {
  label: string
  platforms: string[]
  value: string
  onChange: (platform: string) => void
  allLabel: string
  /** Display names by platform key; the key itself is shown when a name is missing. */
  names?: Record<string, string>
  testId?: string
  className?: string
}) {
  const unique = Array.from(new Set(platforms.filter(Boolean)))

  return (
    <FilterChips
      label={label}
      allLabel={allLabel}
      value={value}
      onChange={onChange}
      testId={testId}
      className={className}
      options={unique.map((key) => ({ key, label: names?.[key] ?? key, color: platformColor(key) }))}
    />
  )
}
