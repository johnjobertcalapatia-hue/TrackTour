import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/services/api', () => ({ ...api, apiErrorMessage: (_e: unknown, f: string) => f }))

import AdminSmsSettings, { type SmsDashboard } from '@/features/admin/pages/AdminSmsSettings'
import { SETTINGS_TABS } from '@/features/admin/sectionTabs'

const dashboard = (extra: Partial<SmsDashboard> = {}): SmsDashboard => ({
  provider: 'iprogsms',
  provider_label: 'iProgSMS',
  configured: true,
  sending: true,
  credits: 204,
  credits_checked_at: '2026-12-05T03:10:00Z',
  networks_note: 'The shared sender name reaches Globe, TM, DITO and GOMO. Smart, TNT and Sun need a custom sender name from iProgSMS.',
  today: { sent: 1, failed: 0, blocked: 0 },
  month: { sent: 1, failed: 0, blocked: 0, spent_php: 1 },
  limits: { monthly_budget_php: 300, cost_per_sms_php: 1, budget_left_php: 299, sms_left_in_budget: 299, hourly_cap: 30, used_this_hour: 1 },
  recent: [{ id: 1, purpose: 'registration_mobile_code', status: 'sent', provider: 'iprogsms', provider_message_id: 'iSms-XfSK7U', cost_php: 1, error: null, created_at: '2026-12-05T03:06:06Z' }],
  ...extra,
})

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter><AdminSmsSettings /></MemoryRouter>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  vi.clearAllMocks()
  api.get.mockResolvedValue(dashboard())
})

describe('Admin SMS settings', () => {
  it('is listed in System Settings', () => {
    expect(SETTINGS_TABS.map((t) => t.to)).toContain('/admin/settings/sms')
  })

  it('shows credits, status, the numbers and the latest texts', async () => {
    renderPage()
    expect(await screen.findByTestId('sms-credits')).toHaveTextContent('204')
    expect(screen.getByText('credits left in the iProgSMS account')).toBeInTheDocument()
    expect(screen.getByText('SENDING')).toBeInTheDocument()
    expect(screen.getByText(/Smart, TNT and Sun need a custom sender name/)).toBeInTheDocument()

    const numbers = screen.getByRole('region', { name: 'Numbers' })
    expect(within(numbers).getByText('Sent today').nextSibling).toHaveTextContent('1')
    expect(within(numbers).getByText('₱1.00 of ₱300.00')).toBeInTheDocument()
    expect(within(numbers).getByText(/₱299.00 left, about 299 texts/)).toBeInTheDocument()

    const table = screen.getByRole('table', { name: 'Recent texts' })
    expect(within(table).getByText('Sign-up code')).toBeInTheDocument()
    expect(within(table).getByText('iSms-XfSK7U')).toBeInTheDocument()
    expect(screen.queryByText(/api token:/i)).not.toBeInTheDocument()
  })

  it('warns when credits are low or cannot be read', async () => {
    api.get.mockResolvedValue(dashboard({ credits: 12 }))
    const first = renderPage()
    expect(await screen.findByText(/Credits are running low/)).toBeInTheDocument()
    first.unmount()

    api.get.mockResolvedValue(dashboard({ credits: null }))
    renderPage()
    expect(await screen.findByText('The credit balance could not be read from iProgSMS right now.')).toBeInTheDocument()
  })

  it('sends a test text to a valid number only', async () => {
    api.post.mockResolvedValue({ mobile_number: '0917•••4567' })
    renderPage()
    const box = await screen.findByRole('region', { name: 'Test SMS' })

    fireEvent.change(within(box).getByLabelText('Mobile number'), { target: { value: '12345' } })
    fireEvent.click(within(box).getByRole('button', { name: /Send test/ }))
    expect(await within(box).findByText(/Enter a valid Philippine mobile number/)).toBeInTheDocument()
    expect(api.post).not.toHaveBeenCalled()

    fireEvent.change(within(box).getByLabelText('Mobile number'), { target: { value: '+63 917 123 4567' } })
    fireEvent.click(within(box).getByRole('button', { name: /Send test/ }))
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/admin/system/sms/test', { mobile_number: '09171234567' }))
    expect(await within(box).findByRole('status')).toHaveTextContent('Test SMS sent to 0917•••4567.')
  })

  it('shows why a test text failed', async () => {
    api.post.mockRejectedValue({ response: { status: 503, data: { message: 'The test SMS was not sent: iProgSMS: Invalid Token' } } })
    renderPage()
    const box = await screen.findByRole('region', { name: 'Test SMS' })
    fireEvent.change(within(box).getByLabelText('Mobile number'), { target: { value: '09171234567' } })
    fireEvent.click(within(box).getByRole('button', { name: /Send test/ }))
    expect(await within(box).findByRole('alert')).toHaveTextContent('iProgSMS: Invalid Token')
  })

  it('cannot send a test while texts are not going out', async () => {
    api.get.mockResolvedValue(dashboard({ configured: false, sending: false, credits: null }))
    renderPage()
    expect(await screen.findByText('NOT SENDING')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Send test/ })).toBeDisabled()
  })
})
