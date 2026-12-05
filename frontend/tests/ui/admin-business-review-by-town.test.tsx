import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, openAuthenticatedDocument: vi.fn(), apiErrorMessage: (_e: unknown, f = 'Request failed.') => f }))

import AdminBusinessShow from '@/features/admin/pages/AdminBusinessShow'

const business = (extra: Record<string, unknown>) => ({
  id: 5, name: 'Gloria Falls', business_name: 'Gloria Falls', status: 'pending', municipality: 'Gloria',
  category: 'Tourist Attraction', documents: [], owner: { id: 2, name: 'Owner', email: 'owner@example.com' }, ...extra,
})

function renderWith(data: unknown) {
  api.get.mockResolvedValue(data)
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/admin/businesses/5']}>
        <Routes><Route path="/admin/businesses/:id" element={<AdminBusinessShow />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  vi.clearAllMocks()
})

describe('Admin business page: only the town office reviews', () => {
  it('hides approve and reject from Bansud for a business in another town, and says who reviews it', async () => {
    renderWith(business({ can_review: false, reviewing_office: 'Gloria Tourism Office' }))

    const note = await screen.findByRole('note')
    expect(note).toHaveTextContent('Reviewed by the Gloria Tourism Office.')
    expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reject' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Suspend' })).toBeInTheDocument()
  })

  it('offers approve and reject for a business in Bansud', async () => {
    renderWith(business({ municipality: 'Bansud', can_review: true, reviewing_office: 'Bansud Tourism Office' }))

    expect(await screen.findByRole('button', { name: 'Approve' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Reject' })).toBeInTheDocument()
    expect(screen.queryByRole('note')).not.toBeInTheDocument()
  })
})
