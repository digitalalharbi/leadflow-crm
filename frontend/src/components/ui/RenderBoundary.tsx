import { Component, type ErrorInfo, type ReactNode } from 'react'
import { useLocation } from 'react-router-dom'
import { ErrorState } from './States'

interface Props { children: ReactNode; /** Changes when the person goes somewhere else, so one broken page never traps the next one. */ resetKey: string }

/**
 * A page that throws while drawing (an answer in a shape nobody expected) becomes the designed error state with a
 * retry, never a white screen. The shell, the menu and the other pages stay alive.
 */
class Boundary extends Component<Props, { failed: boolean }> {
  state = { failed: false }

  static getDerivedStateFromError() {
    return { failed: true }
  }

  componentDidUpdate(prev: Props) {
    if (this.state.failed && prev.resetKey !== this.props.resetKey) this.setState({ failed: false })
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    console.error('page render failed', error, info.componentStack)
  }

  render() {
    if (this.state.failed) {
      return <div data-testid="render-failed"><ErrorState onRetry={() => this.setState({ failed: false })} /></div>
    }
    return this.props.children
  }
}

export function RenderBoundary({ children }: { children: ReactNode }) {
  const { pathname, search } = useLocation()
  return <Boundary resetKey={pathname + search}>{children}</Boundary>
}
