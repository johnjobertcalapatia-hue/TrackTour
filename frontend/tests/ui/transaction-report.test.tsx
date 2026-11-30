import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReactNode } from 'react'

const api = vi.hoisted(() => ({ get: vi.fn(), apiErrorMessage: (_e: unknown, fallback: string) => fallback }))
vi.mock('@/shared/services/api', () => ({ ...api, default: { get: api.get } }))

import TransactionReport, { type TransactionReportData } from '@/features/admin/components/TransactionReport'
import AdminReports from '@/features/admin/pages/AdminReports'
import { BANSUD_PORTAL, MUNICIPAL_PORTAL, OfficePortalProvider } from '@/features/admin/office-portal'

const totals = {
  total_transactions: 3, completed_transactions: 2, needs_review: 0, total_value: 360, office_recorded: 22,
  office_review: 0, office_calculated: 0, owed_by_driver: 60, business_earnings: 88, rider_earnings: 90,
  cashouts_paid: 0, refunds: 0,
}

const report: TransactionReportData = {
  filters: { from: '2026-11-01', to: '2026-11-30', municipality_id: null, type: null, status: null, payment_method: null },
  municipalities: [{ id: 4, name: 'Gloria' }, { id: 7, name: 'Roxas' }],
  summary: { totals, municipalities: [{ ...totals, municipality_id: 4, municipality: 'Gloria' }], tracktour_earnings: null },
  rows: [
    {
      key: 'food-1-2', type: 'food', reference: 'TT-1', date: '2026-11-15 10:00', municipality: 'Gloria', municipality_inferred: false,
      party: 'Gloria Grill', payment_method: 'cash', status: 'completed', counted: true, gross: 160, paid_amount: null,
      business_amount: 88, rider_amount: 50, office_recorded: 22, office_review: 0, office_calculated: 0, owed_by_driver: 0,
      fees: 10, fast_fee: 0, deductions: 0, refunds_amount: 0, tracktour_earnings: null, notes: [],
    },
    {
      key: 'ride-2', type: 'ride', reference: 'TRP-2', date: '2026-11-15 11:00', municipality: 'Gloria', municipality_inferred: true,
      party: 'Driver', payment_method: 'cash', status: 'completed', counted: true, gross: 100, paid_amount: null,
      business_amount: null, rider_amount: 40, office_recorded: 0, office_review: 0, office_calculated: 0, owed_by_driver: 60,
      fees: 0, fast_fee: 0, deductions: 0, refunds_amount: 0, tracktour_earnings: null, notes: ['inferred_town', 'owed'],
    },
  ],
  notes: { inferred_town: 'Town inferred.', owed: 'Owed by driver, not verified.' },
}

const response = (data = report, meta = { current_page: 1, last_page: 3, per_page: 25, total: 60 }) => ({ data, meta })

let location = ''
function LocationProbe() {
  location = useLocation().search
  return null
}

function renderReport(portal = BANSUD_PORTAL, url = '/admin/reports?tab=transactions'): void {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[url]}>
        <OfficePortalProvider value={portal}>
          <Routes>
            <Route path="*" element={<><TransactionReport /><LocationProbe /></>} />
          </Routes>
        </OfficePortalProvider>
      </MemoryRouter>
    </QueryClientProvider> as ReactNode,
  )
}

const lastParams = () => api.get.mock.calls.at(-1)?.[1]?.params

beforeEach(() => {
  api.get.mockReset()
  api.get.mockResolvedValue(response())
})

describe('Municipality Transaction Reports', () => {
  it('shows the summary with recorded, unavailable and not-collected figures kept apart', async () => {
    renderReport()

    expect(await screen.findByText('Tourism Office earnings (recorded)')).toBeInTheDocument()
    expect(api.get.mock.calls[0][0]).toBe('/admin/reports/transactions')
    const tracktour = screen.getByText('TrackTour system earnings').closest('div') as HTMLElement
    expect(within(tracktour).getByText('—')).toBeInTheDocument()
    expect(screen.getByText('Owed by driver (not verified)')).toBeInTheDocument()
    expect(screen.getAllByText(/Not counted as collected/).length).toBeGreaterThan(0)
    expect(screen.getAllByText('Not office income')).toHaveLength(2)
    expect(screen.getByText('Owed, not verified')).toHaveAttribute('title', 'Owed by driver, not verified.')
    expect(screen.getByText('Subtotals by municipality')).toBeInTheDocument()
    expect(screen.getByText('Showing 1–25 of 60')).toBeInTheDocument()
  })

  it('sends each filter to the server, keeps it in the URL and restarts at page 1', async () => {
    renderReport(BANSUD_PORTAL, '/admin/reports?tab=transactions&page=2')
    await screen.findByText('Showing 1–25 of 60')
    expect(lastParams()).toMatchObject({ page: 2 })

    fireEvent.change(screen.getByLabelText('Municipality'), { target: { value: '4' } })
    await waitFor(() => expect(lastParams()).toMatchObject({ municipality_id: '4', page: 1 }))
    fireEvent.change(screen.getByLabelText('Transaction type'), { target: { value: 'ride' } })
    fireEvent.change(screen.getByLabelText('Payment method'), { target: { value: 'cash' } })
    fireEvent.change(screen.getByLabelText('Transaction status'), { target: { value: 'completed' } })
    fireEvent.change(screen.getByLabelText('Start date'), { target: { value: '2026-11-01' } })

    await waitFor(() =>
      expect(lastParams()).toMatchObject({ municipality_id: '4', type: 'ride', payment_method: 'cash', status: 'completed', from: '2026-11-01', page: 1 }),
    )
    expect(location).toContain('tab=transactions')
    expect(location).toContain('type=ride')
    expect(location).not.toContain('page=')
  })

  it('pages keep the selected filters', async () => {
    renderReport(BANSUD_PORTAL, '/admin/reports?tab=transactions&type=food&status=completed')
    await screen.findByText('Showing 1–25 of 60')

    fireEvent.click(screen.getByRole('button', { name: 'Next page' }))
    await waitFor(() => expect(lastParams()).toMatchObject({ type: 'food', status: 'completed', page: 2 }))
    expect(location).toContain('page=2')
  })

  it('a municipal office uses its own endpoint and has no municipality choice', async () => {
    api.get.mockResolvedValue(response({ ...report, municipalities: [{ id: 4, name: 'Gloria' }] }))
    renderReport(MUNICIPAL_PORTAL, '/municipal/reports?tab=transactions')

    expect(await screen.findByText('Gloria', { selector: 'p' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Transaction Report' })).toBeInTheDocument()
    expect(api.get.mock.calls[0][0]).toBe('/municipal/reports/transactions')
    expect(screen.queryByLabelText('Municipality')).not.toBeInTheDocument()
    expect(screen.queryByText('Subtotals by municipality')).not.toBeInTheDocument()
    expect(lastParams()).not.toHaveProperty('municipality_id')
  })

  it('exports exactly the filters on screen, without the page number', async () => {
    const createObjectURL = vi.fn(() => 'blob:report')
    Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() })
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    api.get.mockImplementation((url: string) =>
      url.endsWith('/export')
        ? Promise.resolve({ data: new Blob(['x']), headers: { 'content-disposition': 'attachment; filename="tracktour-transactions-gloria.xlsx"' } })
        : Promise.resolve(response()),
    )
    renderReport(BANSUD_PORTAL, '/admin/reports?tab=transactions&municipality_id=4&type=ride&status=completed&page=3')
    await screen.findByText('Showing 1–25 of 60')

    fireEvent.click(screen.getByRole('button', { name: /Export Excel/ }))
    await waitFor(() => expect(click).toHaveBeenCalled())
    const [url, config] = api.get.mock.calls.find(([u]) => String(u).endsWith('/export'))!
    expect(url).toBe('/admin/reports/transactions/export')
    expect(config).toMatchObject({ responseType: 'blob', params: { municipality_id: '4', type: 'ride', status: 'completed', format: 'xlsx' } })
    expect(config.params).not.toHaveProperty('page')
    expect(config.params).not.toHaveProperty('per_page')
    expect(createObjectURL).toHaveBeenCalled()
    click.mockRestore()
  })

  it('shows the server message when an export is refused', async () => {
    api.get.mockImplementation((url: string) =>
      url.endsWith('/export')
        ? Promise.reject({ response: { data: new Blob([JSON.stringify({ message: 'This export would have 3,000 rows; the PDF limit is 2,000.' })]) } })
        : Promise.resolve(response()),
    )
    renderReport(MUNICIPAL_PORTAL, '/municipal/reports?tab=transactions')
    await screen.findByText('Showing 1–25 of 60')

    fireEvent.click(screen.getByRole('button', { name: /Export PDF/ }))
    expect(await screen.findByText('This export would have 3,000 rows; the PDF limit is 2,000.')).toBeInTheDocument()
    expect(api.get.mock.calls.find(([u]) => String(u).endsWith('/export'))![0]).toBe('/municipal/reports/transactions/export')
  })

  it('the Bansud Reports page has no dead Export Report button; exports live on the Transactions tab', async () => {
    api.get.mockImplementation((url: string) =>
      url === '/admin/reports/summary'
        ? Promise.resolve({ total_users: 1, total_businesses: 1, total_orders: 1, total_revenue: 1, total_bookings: 0, new_users_this_month: 0, new_businesses_this_month: 0 })
        : url === '/admin/reports'
          ? Promise.resolve({ data: [] })
          : Promise.resolve(response()),
    )
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter initialEntries={['/admin/reports']}>
          <Routes><Route path="*" element={<><AdminReports /><LocationProbe /></>} /></Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(await screen.findByText('Total Users')).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'Overview' })).toHaveAttribute('aria-selected', 'true')
    expect(screen.queryByRole('button', { name: /Export Report/ })).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('tab', { name: 'Transactions' }))
    expect(await screen.findByRole('heading', { name: 'Municipality Transaction Reports' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Export Excel/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Export PDF/ })).toBeInTheDocument()
    expect(location).toContain('tab=transactions')
  })

  it('says so when nothing matches', async () => {
    api.get.mockResolvedValue(response({ ...report, rows: [], summary: { ...report.summary, municipalities: [] } }, { current_page: 1, last_page: 1, per_page: 25, total: 0 }))
    renderReport()

    expect(await screen.findByText('No transactions match these filters.')).toBeInTheDocument()
    expect(screen.getByText('No results')).toBeInTheDocument()
  })
})
