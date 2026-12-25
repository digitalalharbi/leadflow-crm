import { create } from 'zustand'
import { DENSITY_KEY, applyDensity, storedDensity, type Density } from '@/lib/density'
import { APPEARANCE_KEY, applyAppearance, storedAppearance, type Appearance } from '@/lib/appearance'

export { applyAppearance, type Appearance }

export interface Toast {
  id: number
  message: string
  variant: 'success' | 'error' | 'info'
}

const RAIL_KEY = 'mohtam.rail'

/** Names beside the icons where there is room for them; the person's own choice wins over the guess. */
function storedRail(): boolean {
  try {
    const saved = localStorage.getItem(RAIL_KEY)
    if (saved !== null) return saved === 'open'
  } catch {
    // No storage: decide by the width alone.
  }

  // 1440, not 1280: at 1366×768 the named rail narrows the page enough that the work screen no longer fits one screen.
  return typeof window !== 'undefined' && window.matchMedia?.('(min-width: 1440px)').matches === true
}

interface UiState {
  sidebarOpen: boolean
  /** The laptop rail showing names and sections, or icons only. */
  railExpanded: boolean
  toggleRail: () => void
  /** A screen that is a task of its own (the lead, the work queue on a phone): no app bar, no tab bar, its own action bar. */
  focusMode: boolean
  appearance: Appearance
  /** Row height and padding of the compact primitives; remembered on this device. */
  density: Density
  setDensity: (density: Density) => void
  toasts: Toast[]
  setSidebarOpen: (open: boolean) => void
  setFocusMode: (on: boolean) => void
  toggleSidebar: () => void
  setAppearance: (appearance: Appearance) => void
  toast: (message: string, variant?: Toast['variant']) => void
  dismissToast: (id: number) => void
}

let nextToastId = 1

export const useUi = create<UiState>((set) => ({
  sidebarOpen: false,
  railExpanded: storedRail(),
  toggleRail: () => set((state) => {
    try {
      localStorage.setItem(RAIL_KEY, state.railExpanded ? 'closed' : 'open')
    } catch {
      // Applies to this session only.
    }

    return { railExpanded: !state.railExpanded }
  }),
  focusMode: false,
  appearance: storedAppearance(),
  density: storedDensity(),
  toasts: [],

  setSidebarOpen: (sidebarOpen) => set({ sidebarOpen }),
  setFocusMode: (focusMode) => set({ focusMode }),
  toggleSidebar: () => set((state) => ({ sidebarOpen: !state.sidebarOpen })),

  setAppearance: (appearance) => {
    applyAppearance(appearance)

    try {
      localStorage.setItem(APPEARANCE_KEY, appearance)
    } catch {
      // The choice still applies to this session; it just will not be
      // remembered, which is better than refusing to switch.
    }

    set({ appearance })
  },

  setDensity: (density) => {
    applyDensity(density)

    try {
      localStorage.setItem(DENSITY_KEY, density)
    } catch {
      // Applies to this session only.
    }

    set({ density })
  },

  toast: (message, variant = 'info') => {
    const id = nextToastId++

    set((state) => ({ toasts: [...state.toasts, { id, message, variant }] }))

    setTimeout(() => {
      set((state) => ({ toasts: state.toasts.filter((t) => t.id !== id) }))
    }, 5000)
  },

  dismissToast: (id) => set((state) => ({ toasts: state.toasts.filter((t) => t.id !== id) })),
}))
