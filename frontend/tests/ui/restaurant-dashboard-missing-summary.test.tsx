import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Regression (2026-11-30): RestaurantOwnerDashboard read
 * `monthSales?.summary.total_revenue`, so a sales report without `summary`
 * (no sales yet, an error body, an older API) threw "Cannot read properties of
 * undefined (reading 'total_revenue')" and blanked the whole dashboard.
 */
const api = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ get: api.get, apiErrorMessage: (_e: unknown, f: string) => f, default: { get: api.get } }))
const auth = vi.hoisted(() => ({ logout: vi.fn(), user: { id: 1, name: 'Ana Reyes', role: 'business_owner', profile_photo: null } }))
vi.mock('@/features/auth/services/auth-store', () => ({
  useAuthStore: (sel?: (s: typeof auth) => unknown) => (sel ? sel(auth) : auth),
}))
vi.mock('recharts', async (orig) => {
  const mod = await orig<typeof import('recharts')>()
  return { ...mod, ResponsiveContainer: ({ children }: { children: React.ReactElement }) => <div style={{ width: 600, height: 300 }}>{children}</div> }
})

import RestaurantOwnerDashboard from '@/features/business-owner/pages/Dashboard/RestaurantOwnerDashboard'

const data = {
  business: { name: 'Ekslusibo Grill', category: 'Restaurant' },
  stats: { total_orders: 0, total_revenue: 0, pending_orders: 0, active_promotions: 0, total_menu_items: 0 },
  recent_orders: [],
}

function renderWithSales(sales: unknown) {
  api.get.mockImplementation((u?: string) => { const url = String(u ?? ''); return Promise.resolve(
    url.includes('/reports/sales') ? sales
      : url.includes('/expenses/summary') ? { total_expenses: 0, by_category: {} }
        : url.includes('/staff') ? { staff: [] }
          : url.includes('/businesses') ? [{ id: 7, business_name: 'Ekslusibo Grill', cover_photo: null }]
            : {},
  ) })
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={['/business-owner/dashboard']}><RestaurantOwnerDashboard data={data} businessId={7} /></MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => api.get.mockReset())

describe('Restaurant dashboard with an incomplete sales report', () => {
  it.each([
    ['no summary', { sales_data: [] }],
    ['no sales list', { summary: { total_revenue: '0', total_orders: 0 } }],
    ['an empty object', {}],
    ['a sales list that is not a list', { sales_data: null, summary: null }],
  ])('shows zero instead of crashing when the report has %s', async (_label, sales) => {
    const errors: unknown[] = []
    const onError = (e: ErrorEvent) => errors.push(e.error)
    window.addEventListener('error', onError)
    renderWithSales(sales)

    expect(await screen.findByRole('heading', { name: 'Welcome back, Ana!' })).toBeInTheDocument()
    await waitFor(() => expect(api.get).toHaveBeenCalledWith('/business-owner/reports/sales?business_id=7&period=monthly'))
    await waitFor(() => expect(screen.getByTestId('kpi-Revenue this month')).toHaveTextContent('₱0.00'))
    expect(screen.getByTestId('kpi-Orders this month')).toHaveTextContent('0')
    window.removeEventListener('error', onError)
    expect(errors).toEqual([])
  })
})
