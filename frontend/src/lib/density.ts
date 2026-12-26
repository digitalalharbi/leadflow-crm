/** How much a row, a strip or a table cell breathes. Compact is the default; comfortable is the person's own choice. */
export type Density = 'compact' | 'comfortable'

export const DENSITY_KEY = 'mohtam.density'

export const DEFAULT_DENSITY: Density = 'compact'

export function storedDensity(): Density {
  try {
    const value = localStorage.getItem(DENSITY_KEY)

    return value === 'comfortable' || value === 'compact' ? value : DEFAULT_DENSITY
  } catch {
    return DEFAULT_DENSITY
  }
}

/** Written on the root element so every compact primitive reads the same two variables (see index.css). */
export function applyDensity(density: Density): void {
  document.documentElement.dataset.density = density
}
