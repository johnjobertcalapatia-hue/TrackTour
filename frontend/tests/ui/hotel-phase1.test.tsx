import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Hotels Phase 1: the hotel page (room types, no cottages), the reservation
 * builder in hotel mode, the tourist reservation page wording, the owner's
 * Room Types screens, and the Stays card.
 */
const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), del: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, default: { get: api.get }, apiErrorMessage: (_e: unknown, f: string) => f }))
vi.mock('@/features/tourist/components/RestaurantRouteMap', () => ({ default: () => <div data-testid="route-map" /> }))

import TouristExploreShow from '@/features/tourist/pages/TouristExploreShow'
import ReserveBuilder from '@/features/tourist/components/resort/ReserveBuilder'
import type { ResortOfferingItem } from '@/features/tourist/components/resort/ResortDetail'
import TouristReservationShow from '@/features/tourist/pages/TouristReservationShow'
import BusinessOwnerHotelRoomTypes from '@/features/business-owner/pages/BusinessOwnerHotelRoomTypes'
import BusinessOwnerHotelRoomTypeForm from '@/features/business-owner/pages/BusinessOwnerHotelRoomTypeForm'
import { useBusinessOwnerStore } from '@/features/business-owner/services/business-owner-store'
import { useAuthStore } from '@/features/auth/services/auth-store'
import type { User } from '@/shared/types'

const TOURIST: User = { id: 9, name: 'Ana Cruz', email: 'ana@example.com', role: 'tourist', account_status: 'approved', email_verified_at: null, created_at: '', updated_at: '' }
const client = () => new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })

const room = (o: Partial<ResortOfferingItem> & { id: number; name: string }): ResortOfferingItem => ({
  category: 'room', category_label: 'Room', description: null, booking_mode: 'overnight', pricing_basis: 'per_night', price: 2000,
  inventory_mode: 'units', inventory_quantity: 2, min_guests: null, max_guests: 2, duration_minutes: null, is_required: false,
  bookable_independently: true, requires_offering_name: null, requires_offering_id: null, images: [], ...o,
})
const DELUXE = room({ id: 11, name: 'Deluxe Queen', description: 'Balcony facing the bay', attributes: { bed_configuration: '1 queen bed', amenities: 'Air conditioning, Wi-Fi, TV' } })
const FAMILY = room({ id: 12, name: 'Family Suite', price: 3500, inventory_quantity: 1, max_guests: 4 })

const HOTEL_BUSINESS = {
  id: 30, name: 'Bansud Bay Hotel', business_name: 'Bansud Bay Hotel', description: 'A small hotel by the bay.',
  category: { id: 40, name: 'Hotel' }, business_category_id: 40, municipality: { name: 'Bansud' }, address: 'Poblacion',
  latitude: 12.86, longitude: 121.48, phone: '09171234567', email: null, cover_photo: null, logo: null, is_favorited: false, status: 'approved',
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  useAuthStore.setState({ user: TOURIST, loading: false })
})

describe('Hotel page', () => {
  it('shows room types with bed, guests, rooms, amenities and nightly rate, and no cottages or resort types', async () => {
    api.get.mockResolvedValue({
      business: HOTEL_BUSINESS, reviews: [], avgRating: 0, reviewsCount: 0, gallery: [], isFavorited: false, isOpen: true,
      resort: { kind: 'hotel', types: [], facilities: [], custom_facilities: [], offerings: [DELUXE, FAMILY], cancellation_policy: { free_days: 3, penalty_percent: 50, summary: 'Free cancellation until 3 days before check-in.' } },
    })
    render(
      <QueryClientProvider client={client()}>
        <MemoryRouter initialEntries={['/tourist/explore/30']}><Routes><Route path="/tourist/explore/:id" element={<TouristExploreShow />} /></Routes></MemoryRouter>
      </QueryClientProvider>,
    )

    const page = await screen.findByRole('main', { name: 'Bansud Bay Hotel hotel' })
    const rooms = within(page).getByRole('list', { name: 'Rooms' })
    const deluxe = within(rooms).getByTestId('room-type-11')
    expect(deluxe).toHaveTextContent('Deluxe Queen')
    expect(deluxe).toHaveTextContent('Balcony facing the bay')
    expect(deluxe).toHaveTextContent('₱2,000 / night')
    expect(within(deluxe).getByRole('list', { name: 'Deluxe Queen details' })).toHaveTextContent('1 queen bedSleeps up to 22 rooms')
    expect(within(deluxe).getByRole('list', { name: 'Deluxe Queen amenities' }).children).toHaveLength(3)
    expect(within(rooms).getByTestId('room-type-12')).toHaveTextContent('1 room')
    expect(screen.queryByText('Cottages & stays')).toBeNull()
    expect(screen.queryByRole('list', { name: 'Resort types' })).toBeNull()
    expect(screen.getByText(/Pick your dates and room type/)).toBeInTheDocument()
  })
})

describe('Reservation builder (hotel)', () => {
  const renderBuilder = () => render(
    <QueryClientProvider client={client()}>
      <MemoryRouter><ReserveBuilder businessId={30} businessName="Bansud Bay Hotel" offerings={[DELUXE, FAMILY]} kind="hotel" onClose={() => {}} /></MemoryRouter>
    </QueryClientProvider>,
  )

  beforeEach(() => {
    api.get.mockResolvedValue({ closed_dates: [], offerings: [
      { id: 11, capacity: 2, booking_mode: 'overnight', dates: [{ date: '2099-01-01', available: 2, blocked: false, closed: false }] },
      { id: 12, capacity: 1, booking_mode: 'overnight', dates: [{ date: '2099-01-01', available: 0, blocked: false, closed: false }] },
    ] })
    api.post.mockImplementation(async (url: string, body: { lines: { offering_id: number; quantity: number }[] }) => {
      if (url.endsWith('/quote')) return { check_in: '2099-01-01', check_out: '2099-01-03', nights: 2, guests: 2, total: 4000, policy: { summary: 'Policy' },
        lines: body.lines.map((l) => ({ offering_id: l.offering_id, name: 'Deluxe Queen', amount: 4000, quantity: 1, people: 2, nights: 2, slot: null })) }
      return { id: 77, booking_number: 'RS-HOTEL-1' }
    })
  })

  it('asks for check-in and check-out, a room type and an optional room request, and pays at the hotel', async () => {
    renderBuilder()
    expect(screen.getByLabelText(/Check-in/)).toBeInTheDocument()
    expect(screen.getByLabelText(/Check-out/)).toBeInTheDocument() // before any room is chosen
    expect(screen.getByRole('heading', { name: 'Choose your room type' })).toBeInTheDocument()
    expect(screen.getByLabelText(/Pay at the hotel/)).toBeChecked()
    expect(await within(screen.getByTestId('rsv-offering-12')).findByText(/Fully booked/)).toBeInTheDocument()
    expect(screen.queryByText(/cottage/i)).toBeNull()

    fireEvent.click(await screen.findByRole('button', { name: 'More Deluxe Queen' }))
    fireEvent.change(screen.getByLabelText(/Room request/), { target: { value: 'High floor please' } })
    expect(await screen.findByTestId('rsv-total')).toHaveTextContent('₱4,000.00')
    expect(screen.getByText(/Deluxe Queen · 2 nights/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Mobile number'), { target: { value: '09171234567' } })
    fireEvent.click(screen.getByRole('button', { name: /Reserve · ₱4,000.00/ }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/tourist/resorts/30/reservations', expect.objectContaining({
      check_out: expect.any(String), notes: 'High floor please', payment_option: 'pay_at_resort',
      lines: [{ offering_id: 11, quantity: 1, guests: 2 }],
    })))
    expect(await screen.findByText('Reservation RS-HOTEL-1 sent')).toBeInTheDocument()
  })
})

describe('Tourist reservation page (hotel)', () => {
  it('says "the hotel"', async () => {
    api.get.mockResolvedValue({
      id: 77, booking_number: 'RS-HOTEL-1', booking_type: 'resort', business_kind: 'hotel', business: { id: 30, business_name: 'Bansud Bay Hotel' },
      customer_name: 'Ana Cruz', customer_phone: '09171234567', customer_email: 'ana@example.com', check_in_date: '2099-01-01', check_out_date: '2099-01-03',
      number_of_guests: 2, special_requests: 'High floor please', status: 'pending', subtotal: 4000, total_amount: 4000, paid_amount: 0,
      payment_status: 'unpaid', payment_option: 'pay_at_resort', cancellation_policy: null, cancellation_reason: null, created_at: '2098-12-01T00:00:00Z',
      items: [], status_logs: [], can_cancel: true,
    })
    render(
      <QueryClientProvider client={client()}>
        <MemoryRouter initialEntries={['/tourist/reservations/77']}><Routes><Route path="/tourist/reservations/:id" element={<TouristReservationShow />} /></Routes></MemoryRouter>
      </QueryClientProvider>,
    )
    expect(await screen.findByText('The hotel will confirm your reservation. We’ll notify you.')).toBeInTheDocument()
    expect(screen.queryByText(/resort/i)).toBeNull()
  })
})

describe('Owner Room Types', () => {
  const HOTEL = { id: 30, name: 'Bansud Bay Hotel', category: 'Hotel', status: 'approved', logo: null, module_codes: ['room_management', 'reservation_management'] }
  const ownerRoom = (over: Record<string, unknown> = {}) => ({
    ...DELUXE, min_quantity: 1, max_quantity: null, is_published: true, sort_order: 0, attributes: DELUXE.attributes, ...over,
  })
  const entries = (fd: FormData) => Object.fromEntries(Array.from(fd.entries()).map(([k, v]) => [k, typeof v === 'string' ? v : (v as File).name]))
  const renderAt = (path: string, routePath: string, element: JSX.Element) => render(
    <QueryClientProvider client={client()}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path={routePath} element={element} />
          <Route path="/business-owner/hotel/room-types" element={<p>Room types list page</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )

  beforeEach(() => {
    useBusinessOwnerStore.setState({ businesses: [HOTEL], selectedBusinessId: 30 } as never)
  })

  it('lists room types and publishing keeps the bed and amenities', async () => {
    api.get.mockResolvedValue({ offerings: [ownerRoom({ is_published: false }), ownerRoom({ id: 13, name: 'Old cottage', category: 'cottage', booking_mode: 'day_use' })] })
    api.put.mockResolvedValue({})
    renderAt('/business-owner/hotel/room-types', '/business-owner/hotel/room-types', <BusinessOwnerHotelRoomTypes />)

    const list = await screen.findByRole('list', { name: 'Room types' })
    expect(within(list).getAllByRole('listitem')).toHaveLength(1) // not the cottage
    expect(list).toHaveTextContent('₱2,000 / night')
    expect(list).toHaveTextContent('2 rooms')
    expect(list).toHaveTextContent('1 queen bed')
    fireEvent.click(within(list).getByRole('button', { name: /Publish/ }))
    await waitFor(() => expect(api.put).toHaveBeenCalled())
    const [url, body] = api.put.mock.calls[0]!
    expect(url).toBe('/business-owner/businesses/30/resort-offerings/11')
    expect(entries(body as FormData)).toMatchObject({
      is_published: '1', category: 'room', booking_mode: 'overnight', pricing_basis: 'per_night',
      'attributes[bed_configuration]': '1 queen bed', 'attributes[amenities]': 'Air conditioning, Wi-Fi, TV',
    })
  })

  it('creates a room type with only room fields and shows server errors per field', async () => {
    api.get.mockResolvedValue({ offerings: [] })
    api.post.mockRejectedValueOnce({ response: { data: { message: 'Check the form.', errors: { max_guests: ['Set how many guests one room sleeps.'], inventory_quantity: ['Too many.'] } } } })
    renderAt('/business-owner/hotel/room-types/new', '/business-owner/hotel/room-types/new', <BusinessOwnerHotelRoomTypeForm />)

    expect(await screen.findByRole('heading', { name: 'Add room type' })).toBeInTheDocument()
    expect(screen.queryByLabelText('Category')).toBeNull()
    expect(screen.queryByRole('radiogroup', { name: 'Booking mode' })).toBeNull()
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Twin Room' } })
    fireEvent.change(screen.getByLabelText('Rate per night (₱)'), { target: { value: '1800' } })
    fireEvent.change(screen.getByLabelText('Number of rooms'), { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('Beds'), { target: { value: '2 single beds' } })
    fireEvent.change(screen.getByLabelText('Amenities'), { target: { value: 'Fan, Wi-Fi' } })
    fireEvent.click(screen.getByRole('button', { name: /Create room type/ }))

    expect(await screen.findByText('Set how many guests one room sleeps.')).toBeInTheDocument()
    expect(screen.getByText('Too many.')).toBeInTheDocument()
    expect(entries(api.post.mock.calls[0]![1] as FormData)).toMatchObject({
      name: 'Twin Room', price: '1800', inventory_quantity: '3', max_guests: '2', category: 'room', inventory_mode: 'units',
      'attributes[bed_configuration]': '2 single beds', 'attributes[amenities]': 'Fan, Wi-Fi',
    })

    api.post.mockResolvedValueOnce({})
    fireEvent.click(screen.getByRole('button', { name: /Create room type/ }))
    expect(await screen.findByText('Room types list page')).toBeInTheDocument()
  })

  it('tells a resort owner the page is for hotels', () => {
    useBusinessOwnerStore.setState({ businesses: [{ ...HOTEL, category: 'Resort', name: 'Blue Lagoon' }], selectedBusinessId: 30 } as never)
    renderAt('/business-owner/hotel/room-types', '/business-owner/hotel/room-types', <BusinessOwnerHotelRoomTypes />)
    expect(screen.getByText(/Room types are for Hotel businesses/)).toBeInTheDocument()
    expect(api.get).not.toHaveBeenCalled()
  })
})
