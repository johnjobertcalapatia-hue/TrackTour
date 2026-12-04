import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), del: vi.fn() }))
vi.mock('@/shared/services/api', () => api)

import TourismOfficeCategoryDocuments from '@/features/tourism-office/pages/TourismOfficeCategoryDocuments'

const doc = (id: number, name: string, archived = false) => ({
  id, business_category_id: 1, document_name: name, document_code: `doc_${id}`, description: null,
  is_required: true, has_expiration: false, validity_period: null, is_active: true,
  archived_at: archived ? '2026-11-01T00:00:00Z' : null, sort_order: id,
})

// get() returns the unwrapped array (no { data } envelope), as the real helper does.
const categories = [
  { id: 1, name: 'Restaurant', required_documents: [doc(1, 'Sanitary Permit'), doc(2, 'Old Permit', true)] },
  { id: 2, name: 'Hotel', required_documents: [] },
]

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter>
        <TourismOfficeCategoryDocuments />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('Tourism office category documents (Stage 7 defect 4 UI)', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.get.mockResolvedValue(categories)
  })

  it('lists the categories returned by the unwrapped API response', async () => {
    renderPage()
    expect(await screen.findByText('Restaurant')).toBeInTheDocument()
    expect(screen.getByText('Hotel')).toBeInTheDocument()
    expect(api.get).toHaveBeenCalledWith('/tourism-office/category-documents')
  })

  it('shows the active document types of the selected category, not archived ones', async () => {
    renderPage()
    fireEvent.click(await screen.findByText('Restaurant'))
    expect(await screen.findByText('Sanitary Permit')).toBeInTheDocument()
    expect(screen.queryByText('Old Permit')).not.toBeInTheDocument()
  })
})
