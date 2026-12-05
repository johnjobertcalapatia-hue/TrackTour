import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ get: api.get, apiErrorMessage: (_e: unknown, f: string) => f, default: { get: api.get } }))

import BusinessOwnerPendingApplications from '@/features/business-owner/pages/BusinessOwnerPendingApplications'

/**
 * Pending Applications (2026-12-05): the owner's businesses that are still
 * registering (under_review), in review (pending) or returned (rejected).
 * Approved, suspended and archived ones stay on My Businesses only.
 */
const BUSINESSES = [
  { id: 1, name: 'Ekslusibo Grill', category: 'Restaurant', municipality: 'Bansud', status: 'approved', logo: null, created_at: '2026-10-19T07:20:00Z' },
  { id: 2, name: 'Draft Cafe', category: 'Café', municipality: 'Gloria', status: 'under_review', logo: null, created_at: '2026-12-01T02:00:00Z' },
  { id: 3, name: 'Waiting Resort', category: 'Resort', municipality: 'Bongabong', status: 'pending', logo: null, created_at: '2026-12-02T02:00:00Z' },
  { id: 4, name: 'Returned Inn', category: 'Hotel', municipality: 'Mansalay', status: 'rejected', logo: null, created_at: '2026-12-03T02:00:00Z' },
  { id: 5, name: 'Old Kiosk', category: 'Restaurant', municipality: 'Bansud', status: 'archived', logo: null, created_at: '2026-09-01T02:00:00Z' },
]

const VERIFICATION: Record<number, object> = {
  2: { current_status: 'under_review', remarks: '', required_documents: [{ type: 'Mayor\'s Permit', uploaded: true }, { type: 'DTI', uploaded: false }] },
  3: { current_status: 'pending', remarks: 'Business submitted for review by owner.', required_documents: [{ type: 'Mayor\'s Permit', uploaded: true }] },
  4: { current_status: 'rejected', remarks: 'Mayor\'s permit is expired.', required_documents: [] },
}

function respond(list: object[]) {
  api.get.mockImplementation((url: string) => {
    const m = url.match(/businesses\/(\d+)\/verification$/)
    return Promise.resolve(m ? VERIFICATION[Number(m[1])] : list)
  })
}

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/business-owner/applications']}>
        <Routes>
          <Route path="/business-owner/applications" element={<BusinessOwnerPendingApplications />} />
          <Route path="/business-owner/businesses/:id/verification" element={<p>verification page</p>} />
          <Route path="/business-owner/businesses/create" element={<p>create page</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  api.get.mockReset()
})

describe('Pending Applications', () => {
  it('lists only registering, in-review and returned businesses', async () => {
    respond(BUSINESSES)
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Pending Applications' })).toBeInTheDocument()
    const names = screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent)
    expect(names).toEqual(['Draft Cafe', 'Waiting Resort', 'Returned Inn'])
    expect(api.get).toHaveBeenCalledWith('/business-owner/businesses')
    expect(api.get).not.toHaveBeenCalledWith('/business-owner/businesses/1/verification')
  })

  it('shows each stage, document progress and the office remark on a returned application', async () => {
    respond(BUSINESSES)
    renderPage()

    const card = async (name: string) => within((await screen.findByRole('heading', { name })).closest('li')!)

    const draft = await card('Draft Cafe')
    expect(draft.getByText('Registering')).toBeInTheDocument()
    expect(await draft.findByText('Documents 1 of 2 uploaded')).toBeInTheDocument()
    expect(draft.getByRole('button', { name: 'Continue Registration' })).toBeInTheDocument()

    const waiting = await card('Waiting Resort')
    expect(waiting.getByText('In Review')).toBeInTheDocument()
    expect(waiting.getByRole('button', { name: 'View Status' })).toBeInTheDocument()
    // The submit log line is not an office remark: shown only for returned applications.
    expect(waiting.queryByText(/submitted for review by owner/)).not.toBeInTheDocument()

    const returned = await card('Returned Inn')
    expect(returned.getByText('Needs Changes')).toBeInTheDocument()
    expect(await returned.findByText('Mayor\'s permit is expired.')).toBeInTheDocument()

    fireEvent.click(returned.getByRole('button', { name: 'Fix and Resubmit' }))
    expect(await screen.findByText('verification page')).toBeInTheDocument()
  })

  it('says so when nothing is pending', async () => {
    respond(BUSINESSES.filter((b) => b.status === 'approved'))
    renderPage()

    expect(await screen.findByText('No pending applications')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: /Register a Business/ }))
    expect(await screen.findByText('create page')).toBeInTheDocument()
  })
})
