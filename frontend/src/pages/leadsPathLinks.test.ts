import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { FUNNEL_STEPS } from '@/features/leads'

/**
 * Every number in the path strip is a link; its count equals the list only if the leads page applies what the link
 * carries (the server test SourcePathTest proves the counts equal /leads?{query}). Here: every step's `funnel` value is
 * one the page accepts, and the page reads `hier`, `date_from`, `date_to` and `status`.
 */
describe('path strip links are read by the leads page', () => {
  const stepKeys = ['qualified', 'interested', 'opportunity', 'visit', 'reservation', 'won']
  const page = readFileSync('src/pages/Leads.tsx', 'utf8')

  it('accepts every funnel step the strip links to', () => {
    for (const key of stepKeys) expect(FUNNEL_STEPS as readonly string[]).toContain(key)
  })

  it('reads the other params the strip sends', () => {
    expect(page).toMatch(/hier\\\[\(source\|account\|campaign\|ad_set\|ad\|content\|form\)\\\]/)
    for (const name of ['date_from', 'date_to']) expect(page).toContain(`searchParams.get('${name}')`)
    expect(page).toMatch(/multi\('status'\)/)
  })
})
