import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/** Hotels Phase 2: the owner's Rooms page (physical rooms and maintenance). */
const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), del: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, default: { get: api.get } }))

import BusinessOwnerHotelRooms from '@/features/business-owner/pages/BusinessOwnerHotelRooms'
import { useBusinessOwnerStore } from '@/features/business-owner/services/business-owner-store'
import { splitRoomNumbers } from '@/features/business-owner/services/hotel-room-types'
import { buildOwnerNav } from '@/features/business-owner/navigation/owner-nav'

const HOTEL = { id: 30, name: 'Bansud Bay Hotel', category: 'Hotel', status: 'approved', logo: null, module_codes: ['room_management'] }
const BASE = '/business-owner/businesses/30/hotel-rooms'
const room = (over: Record<string, unknown>) => ({ floor: '1', details: null, status: 'active', resort_offering_id: 11, room_type: 'Deluxe Queen', state: 'available', maintenance: [], ...over })
const PAYLOAD = {
  today: '2026-12-01',
  rooms: [
    room({ id: 1, identifier: '101', details: 'Sea view' }),
    room({ id: 2, identifier: '102', state: 'maintenance', maintenance: [{ id: 9, start_date: '2026-12-01', end_date: '2026-12-03', back_in_service: '2026-12-04', reason: 'Aircon repair', current: true }] }),
    room({ id: 3, identifier: '103', status: 'inactive', state: 'inactive' }),
  ],
  room_types: [
    { id: 11, name: 'Deluxe Queen', price: 2000, max_guests: 2, inventory_quantity: 2, is_published: true, rooms: 3, active_rooms: 2, in_service_tonight: 1 },
    { id: 12, name: 'Family Suite', price: 3500, max_guests: 4, inventory_quantity: 1, is_published: true, rooms: 0, active_rooms: 0, in_service_tonight: 1 },
  ],
}

const renderPage = () => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
    <MemoryRouter><BusinessOwnerHotelRooms /></MemoryRouter>
  </QueryClientProvider>,
)

beforeEach(() => {
  Object.values(api).forEach((f) => f.mockReset())
  useBusinessOwnerStore.setState({ businesses: [HOTEL], selectedBusinessId: 30 } as never)
  api.get.mockResolvedValue(PAYLOAD)
})

describe('Hotel rooms (owner)', () => {
  it('lists rooms by room type with their state, maintenance and the set number of a type without rooms', async () => {
    renderPage()
    const deluxe = within(await screen.findByRole('region', { name: 'Deluxe Queen rooms' }))
    expect(deluxe.getByText(/2 of 3 active · 1 in service tonight/)).toBeInTheDocument()
    expect(within(deluxe.getByTestId('room-101')).getByText('Available')).toBeInTheDocument()
    expect(within(deluxe.getByTestId('room-101')).getByText('Sea view')).toBeInTheDocument()
    const r102 = within(deluxe.getByTestId('room-102'))
    expect(r102.getByText('Under maintenance')).toBeInTheDocument()
    expect(r102.getByRole('list', { name: 'Room 102 maintenance' })).toHaveTextContent(/Out of service now .* Aircon repair/)
    expect(within(deluxe.getByTestId('room-103')).getByText('Inactive')).toBeInTheDocument()
    expect(within(deluxe.getByTestId('room-103')).getByRole('button', { name: /Activate/ })).toBeInTheDocument()
    expect(screen.getByRole('region', { name: 'Family Suite rooms' })).toHaveTextContent('No rooms yet: guests book its set number (1)')
    expect(api.get).toHaveBeenCalledWith(BASE)
  })

  it('adds several rooms at once', async () => {
    api.post.mockResolvedValue([])
    renderPage()
    const form = within(await screen.findByRole('form', { name: 'Add rooms' }))
    fireEvent.change(form.getByLabelText(/Room numbers/), { target: { value: '104, 105 ;106' } })
    fireEvent.change(form.getByLabelText(/Floor/), { target: { value: '1' } })
    fireEvent.click(form.getByRole('button', { name: 'Add 3 rooms' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith(BASE, { resort_offering_id: 11, identifiers: ['104', '105', '106'], floor: '1' }))
    expect(await screen.findByText('3 rooms added.')).toBeInTheDocument()
    expect(splitRoomNumbers('A-1\nA-2,,')).toEqual(['A-1', 'A-2'])
  })

  it('deactivates a room, and shows why the server refuses', async () => {
    api.put.mockRejectedValueOnce({ response: { data: { message: 'The given data was invalid.', errors: { rooms: ['This would leave fewer rooms than are already booked. Deluxe Queen: 2 booked on Dec 5, 2026, only 1 room would be left.'] } } } })
    renderPage()
    fireEvent.click(within(await screen.findByTestId('room-101')).getByRole('button', { name: /Deactivate/ }))
    await waitFor(() => expect(api.put).toHaveBeenCalledWith(`${BASE}/1`, { status: 'inactive' }))
    expect(await screen.findByText(/This would leave fewer rooms than are already booked/)).toBeInTheDocument()

    api.put.mockResolvedValueOnce({})
    fireEvent.click(within(screen.getByTestId('room-103')).getByRole('button', { name: /Activate/ }))
    await waitFor(() => expect(api.put).toHaveBeenCalledWith(`${BASE}/3`, { status: 'active' }))
    expect(await screen.findByText('Room 103 is active again.')).toBeInTheDocument()
  })

  it('plans maintenance, ends it, and edits a room', async () => {
    api.post.mockResolvedValue({})
    api.put.mockResolvedValue({})
    api.del.mockResolvedValue({})
    renderPage()
    const r101 = within(await screen.findByTestId('room-101'))
    fireEvent.click(r101.getByRole('button', { name: /Maintenance/ }))
    const m = within(screen.getByRole('form', { name: 'Maintenance for room 101' }))
    fireEvent.change(m.getByLabelText('First night out'), { target: { value: '2026-12-05' } })
    fireEvent.change(m.getByLabelText('Last night out'), { target: { value: '2026-12-06' } })
    fireEvent.change(m.getByLabelText('Reason'), { target: { value: 'Repainting' } })
    fireEvent.click(m.getByRole('button', { name: 'Take out of service' }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith(`${BASE}/1/maintenance`, { start_date: '2026-12-05', end_date: '2026-12-06', reason: 'Repainting' }))

    fireEvent.click(within(screen.getByRole('list', { name: 'Room 102 maintenance' })).getByRole('button', { name: 'End' }))
    await waitFor(() => expect(api.del).toHaveBeenCalledWith('/business-owner/businesses/30/hotel-room-maintenance/9'))

    fireEvent.click(within(screen.getByTestId('room-101')).getByRole('button', { name: /Edit/ }))
    const edit = within(screen.getByRole('form', { name: 'Edit room 101' }))
    fireEvent.change(edit.getByLabelText('Room number'), { target: { value: '101A' } })
    fireEvent.change(edit.getByLabelText('Room type'), { target: { value: '12' } })
    fireEvent.click(edit.getByRole('button', { name: 'Save room' }))
    await waitFor(() => expect(api.put).toHaveBeenCalledWith(`${BASE}/1`, { identifier: '101A', floor: '1', details: 'Sea view', resort_offering_id: 12 }))
  })

  it('tells a resort owner the page is for hotels', () => {
    useBusinessOwnerStore.setState({ businesses: [{ ...HOTEL, category: 'Resort' }], selectedBusinessId: 30 } as never)
    renderPage()
    expect(screen.getByText(/Rooms are for Hotel businesses/)).toBeInTheDocument()
    expect(api.get).not.toHaveBeenCalled()
  })
})

describe('Hotel sidebar (Phase 2)', () => {
  it('a hotel has Rooms next to Room Types; a resort does not', () => {
    const items = (category: string) => buildOwnerNav([{ id: 1, category, module_codes: ['room_management', 'reservation_management'] } as never], 1)
      .flatMap((s) => s.items.map((i) => [i.label, i.to]))
    expect(items('Hotel')).toEqual(expect.arrayContaining([['Room Types', '/business-owner/hotel/room-types'], ['Rooms', '/business-owner/hotel/rooms']]))
    expect(items('Resort').map(([l]) => l)).not.toContain('Rooms')
  })
})
