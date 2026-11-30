import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import TouristStays from '@/features/tourist/pages/TouristStays'

/** Hotels Phase 1: Stays tells hotels and resorts apart (own chip, category, rooms vs cottages). */
const api = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ get: api.get, post: vi.fn() }))
vi.mock('@/features/auth/services/auth-store', () => {
  const state = { user: { role: 'tourist', name: 'Test Tourist' } }
  return { useAuthStore: (selector?: (v: typeof state) => unknown) => (selector ? selector(state) : state) }
})

const card = (over: Record<string, unknown>) => ({
  cover_photo: null, logo: null, municipality: 'Bansud', address: null, price_range: null, rating: null, reviews_count: 0,
  accepts_reservation: true, is_open: true, resort_types: [], facilities: [], ...over,
})

describe('Stays: hotels and resorts', () => {
  it('shows a hotel with its rooms and nightly price, apart from a resort with cottages', async () => {
    api.get.mockResolvedValue({
      accommodations: [
        card({ id: 30, name: 'Bansud Bay Hotel', category: 'Hotel', room_count: 3, cottage_count: null, starting_price: 2000, starting_price_basis: 'per_night' }),
        card({ id: 9, name: 'RJM Beach Resort', category: 'Resort', room_count: null, cottage_count: 4, starting_price: 300, starting_price_basis: 'per_unit' }),
      ],
      types: ['Hotel', 'Resort'], promotions: [], meta: { current_page: 1, last_page: 1, total: 2 },
      filters: { resort_types: [{ slug: 'beach', name: 'Beach Resort', count: 1 }], facilities: [], custom_facilities: [] },
    })
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter><TouristStays /></MemoryRouter>
      </QueryClientProvider>,
    )

    const hotel = (await screen.findByText('Bansud Bay Hotel')).closest('article, li, a') as HTMLElement
    expect(hotel).toHaveTextContent('Hotel')
    expect(hotel).toHaveTextContent('3 rooms')
    expect(hotel).toHaveTextContent(/From ₱2,000\.00\s*\/ night/)
    expect(hotel).not.toHaveTextContent(/cottage/i)

    const resort = screen.getByText('RJM Beach Resort').closest('article, li, a') as HTMLElement
    expect(resort).toHaveTextContent('4 cottages')
    expect(resort).not.toHaveTextContent(/rooms?\b/)

    const chips = within(screen.getByRole('navigation', { name: 'Stay types' }))
    expect(chips.getByRole('button', { name: /Hotel/ })).toBeInTheDocument()
    expect(chips.getByRole('button', { name: /Resort/ })).toBeInTheDocument()

    // Resort types are resort filters: hidden while browsing hotels.
    expect(screen.getByRole('group', { name: 'Resort type' })).toBeInTheDocument()
    fireEvent.click(chips.getByRole('button', { name: /Hotel/ }))
    await waitFor(() => expect(screen.queryByRole('group', { name: 'Resort type' })).toBeNull())
  })
})
