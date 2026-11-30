import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import RiderDashboard from '@/features/rider/pages/RiderDashboard'
import { useAuthStore } from '@/features/auth/services/auth-store'
import type { User } from '@/shared/types'

const api = vi.hoisted(() => ({
  get: vi.fn(async (url: string) => {
    if (url === '/rider/dashboard') {
      return {
        pending_deliveries: 0,
        active_deliveries: 1,
        completed_today: 0,
        earnings_today: 0,
        total_earnings: 0,
        rating: 0,
      }
    }
    if (url === '/rider/deliveries/active') {
      return [{
        id: 16,
        order_type: 'delivery',
        status: 'arrived_pickup',
        order: {
          id: 16,
          order_number: 'TT-66514',
          customer_name: 'Tourist Rider',
          business: { name: 'Bansud Cafe', business_name: 'Bansud Cafe' },
        },
      }]
    }
    return []
  }),
}))

vi.mock('@/shared/services/api', () => ({ get: api.get }))

const BUSY_RIDER: User = {
  id: 5,
  name: 'John Rider',
  email: 'rider@example.com',
  role: 'rider',
  account_status: 'active',
  email_verified_at: null,
  created_at: '2026-11-01T00:00:00Z',
  updated_at: '2026-11-01T00:00:00Z',
  rider_status: 'busy',
  current_service: 'food',
}

describe('Rider dashboard active delivery', () => {
  beforeEach(() => {
    api.get.mockClear()
    useAuthStore.setState({ user: BUSY_RIDER, loading: false })
  })

  afterEach(() => {
    useAuthStore.setState({ user: null, loading: false })
  })

  it('fetches and shows an active delivery while the rider is busy', async () => {
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    })

    render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter>
          <RiderDashboard />
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(await screen.findByText('ACTIVE DELIVERY')).toBeInTheDocument()
    expect(screen.getByText('Order TT-66514')).toBeInTheDocument()
    expect(screen.getByText('Bansud Cafe → Tourist Rider')).toBeInTheDocument()
    expect(screen.queryByText('OFFLINE')).not.toBeInTheDocument()
    expect(api.get).toHaveBeenCalledWith('/rider/deliveries/active')
    expect(api.get).not.toHaveBeenCalledWith('/rider/deliveries/pending')
  })
})
