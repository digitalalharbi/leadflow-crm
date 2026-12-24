import { describe, expect, it } from 'vitest'

/**
 * Every public page wears the same header and footer as the front door: it is drawn by `PublicLayout`, so a page that
 * forgets it cannot exist quietly. Sign-in screens wear `AuthShell`, the one frame all of them share.
 */
const publicPages: Record<string, string> = import.meta.glob('/src/pages/public/*.tsx', { query: '?raw', import: 'default', eager: true })
const authPages: Record<string, string> = import.meta.glob(['/src/pages/Login.tsx', '/src/pages/PlatformLogin.tsx', '/src/pages/AccountAccess.tsx'], { query: '?raw', import: 'default', eager: true })

/**
 * Not marketing pages: `pages.tsx` only names DocumentPage (which wears the layout), and `LeadPage` is a workspace's own
 * landing page, drawn in the tenant's brand by its own shell on purpose.
 */
const OTHER_CHROME = ['/src/pages/public/pages.tsx', '/src/pages/public/LeadPage.tsx']

describe('public chrome', () => {
  const pages = Object.entries(publicPages).filter(([path]) => !path.endsWith('.test.tsx') && !OTHER_CHROME.includes(path))

  it('finds the public pages', () => {
    expect(pages.length).toBeGreaterThanOrEqual(6)
  })

  it('draws every public page with the shared PublicLayout', () => {
    expect(pages.filter(([, text]) => !text.includes('PublicLayout')).map(([path]) => path)).toEqual([])
  })

  it('draws every sign-in screen with the shared AuthShell', () => {
    expect(Object.entries(authPages).filter(([, text]) => !text.includes('AuthShell')).map(([path]) => path)).toEqual([])
  })
})
