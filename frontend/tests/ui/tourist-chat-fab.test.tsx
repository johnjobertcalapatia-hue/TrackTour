import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import TouristChatFab from '@/features/tourist/components/layout/TouristChatFab'

const { getMock } = vi.hoisted(() => ({ getMock: vi.fn() }))

vi.mock('@/shared/services/api', () => ({
  get: getMock,
  post: vi.fn(),
  default: { get: getMock },
}))

vi.mock('@/features/auth/services/auth-store', () => ({
  useAuthStore: (selector?: (state: { user: { role: string } }) => unknown) => {
    const state = { user: { role: 'tourist' } }
    return selector ? selector(state) : state
  },
}))

function renderAt(path: string) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/tourist/*" element={<TouristChatFab />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('Tourist floating chat shortcut', () => {
  beforeEach(() => {
    getMock.mockReset()
    getMock.mockResolvedValue([
      { id: 1, unread: 2 },
      { id: 2, unread: 3 },
    ])
  })

  it('links to Messages and shows the combined unread count', async () => {
    renderAt('/tourist/dashboard')

    const link = await screen.findByRole('link', { name: 'Messages, 5 unread' })
    expect(link).toHaveAttribute('href', '/tourist/messages')
    expect(link).toHaveClass('fixed', 'rounded-full')
    expect(getMock).toHaveBeenCalledWith('/tourist/chats')
  })

  it.each(['/tourist/messages', '/tourist/messages/12'])(
    'does not show the floating shortcut on %s',
    (path) => {
    renderAt(path)
    expect(screen.queryByRole('link', { name: /Messages/ })).not.toBeInTheDocument()
    },
  )
})
