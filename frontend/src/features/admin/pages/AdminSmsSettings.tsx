import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, Coins, Info, Lock, MessageSquareText, RefreshCw, Send } from 'lucide-react'
import { get, post } from '@/shared/services/api'
import { TableSkeleton } from '@/shared/components/Skeleton'
import { isPhMobile, normalizePhMobile } from '@/features/auth/services/registration-rules'

/**
 * System Settings → SMS (2026-12-05): credits left on the iProgSMS account,
 * whether texts go out, how many were sent and what they cost against the
 * monthly budget, the latest attempts, and a test text. The API token stays
 * on the server and is never shown or changed here.
 */
export interface SmsDashboard {
  provider: string
  provider_label: string
  configured: boolean
  sending: boolean
  credits: number | null
  credits_checked_at: string | null
  networks_note: string | null
  today: { sent: number; failed: number; blocked: number }
  month: { sent: number; failed: number; blocked: number; spent_php: number }
  limits: {
    monthly_budget_php: number
    cost_per_sms_php: number
    budget_left_php: number
    sms_left_in_budget: number | null
    hourly_cap: number
    used_this_hour: number
  }
  recent: {
    id: number
    purpose: string
    status: string
    provider: string
    provider_message_id: string | null
    cost_php: number
    error: string | null
    created_at: string | null
  }[]
}

const API = '/admin/system/sms'

const PURPOSES: Record<string, string> = {
  registration_mobile_code: 'Sign-up code',
  admin_test: 'Test message',
}

const STATUSES: Record<string, { label: string; tone: string }> = {
  sent: { label: 'Sent', tone: 'bg-[#EAF6ED] text-[#16803C]' },
  failed: { label: 'Failed', tone: 'bg-red-50 text-red-700' },
  blocked_budget: { label: 'Blocked: budget', tone: 'bg-[#FFF7D6] text-[#92400E]' },
  blocked_hourly: { label: 'Blocked: hourly limit', tone: 'bg-[#FFF7D6] text-[#92400E]' },
}

const peso = (n: number) => `₱${n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium', timeStyle: 'short' }) : '—')

function Stat({ label, value, hint }: { label: string; value: string | number; hint?: string }) {
  return (
    <div className="rounded-xl border border-[#E2E8E3] bg-[#F7FAF8] p-4">
      <p className="text-xs font-medium uppercase tracking-wide text-[#6B7280]">{label}</p>
      <p className="mt-1 text-2xl font-bold text-[#17201A]">{value}</p>
      {hint && <p className="mt-0.5 text-xs text-[#6B7280]">{hint}</p>}
    </div>
  )
}

function Card({ title, icon, children, labelledBy, right }: { title: string; icon: React.ReactNode; children: React.ReactNode; labelledBy: string; right?: React.ReactNode }) {
  return (
    <section aria-labelledby={labelledBy} className="rounded-2xl border border-[#E2E8E3] bg-white shadow-tourism">
      <div className="flex items-center gap-3 border-b border-[#E2E8E3] px-6 py-4">
        <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-[#EAF6ED]">{icon}</div>
        <h2 id={labelledBy} className="flex-1 text-lg font-semibold text-[#17201A]">{title}</h2>
        {right}
      </div>
      <div className="p-6">{children}</div>
    </section>
  )
}

export default function AdminSmsSettings() {
  const queryClient = useQueryClient()
  const [mobile, setMobile] = useState('')
  const [mobileError, setMobileError] = useState('')

  const { data, isLoading, isError, isFetching, refetch } = useQuery({
    queryKey: ['admin-sms'],
    queryFn: () => get<SmsDashboard>(API),
  })

  const refresh = async () => {
    const fresh = await get<SmsDashboard>(`${API}?refresh=1`)
    queryClient.setQueryData(['admin-sms'], fresh)
  }

  const test = useMutation({
    mutationFn: (number: string) => post<{ mobile_number: string }>(`${API}/test`, { mobile_number: number }),
    onSuccess: () => {
      setMobile('')
      void refetch()
    },
    onError: () => void refetch(),
  })
  const testError = (test.error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } } | null)?.response?.data
  const testErrorMessage = testError?.errors?.mobile_number?.[0] ?? testError?.message ?? (test.isError ? 'The test SMS was not sent.' : '')

  const sendTest = (event: React.FormEvent) => {
    event.preventDefault()
    test.reset()
    if (!isPhMobile(mobile)) {
      setMobileError('Enter a valid Philippine mobile number (09XXXXXXXXX).')
      return
    }
    setMobileError('')
    test.mutate(normalizePhMobile(mobile))
  }

  if (isLoading) return <TableSkeleton rows={3} cols={2} />
  if (isError || !data) return <div className="py-20 text-center text-[#6B7280]">Unable to load the SMS settings.</div>

  const { today, month, limits } = data
  const budgetUsed = limits.monthly_budget_php > 0 ? Math.min(100, Math.round((month.spent_php / limits.monthly_budget_php) * 100)) : 0

  return (
    <div>
      <div className="mb-8">
        <h1 className="text-2xl font-bold text-[#17201A] lg:text-3xl">SMS</h1>
        <p className="mt-1 text-sm text-[#6B7280] lg:text-base">
          Text messages for sign-up codes, sent through {data.provider_label}. Credits, how many texts went out and what they cost.
        </p>
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card
            title={`SMS (${data.provider_label})`}
            labelledBy="sms-status-heading"
            icon={<MessageSquareText className="h-5 w-5 text-[#16803C]" />}
            right={
              <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${data.sending ? 'bg-[#EAF6ED] text-[#16803C]' : 'bg-[#F1F3F2] text-[#4B5563]'}`}>
                {data.sending ? 'SENDING' : 'NOT SENDING'}
              </span>
            }
          >
            <p className="text-sm text-[#4B5563]">
              {data.sending
                ? 'Sign-up codes are texted to applicants. Each text uses one credit.'
                : data.configured
                  ? 'Texts are paused: the hourly limit is set to 0.'
                  : 'Texts are not going out: the SMS provider is not set up on this server.'}
            </p>
            {data.networks_note && (
              <p className="mt-3 flex items-start gap-2 rounded-xl border border-[#E2E8E3] bg-[#F7FAF8] p-3 text-sm text-[#4B5563]">
                <Info className="mt-0.5 h-4 w-4 shrink-0 text-[#16803C]" /> {data.networks_note}
              </p>
            )}
            <p className="mt-3 flex items-start gap-2 text-xs text-[#6B7280]">
              <Lock className="mt-0.5 h-3.5 w-3.5 shrink-0" /> The API token is kept in the server settings. It is never shown here and can only be changed on the server.
            </p>
          </Card>

          <Card title="Numbers" labelledBy="sms-numbers-heading" icon={<CheckCircle2 className="h-5 w-5 text-[#16803C]" />}>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <Stat label="Sent today" value={today.sent} hint={today.failed || today.blocked ? `${today.failed} failed · ${today.blocked} blocked` : undefined} />
              <Stat label="Sent this month" value={month.sent} hint={month.failed || month.blocked ? `${month.failed} failed · ${month.blocked} blocked` : undefined} />
              <Stat label="Spent this month" value={peso(month.spent_php)} hint={`1 text = 1 credit = ${peso(limits.cost_per_sms_php)}`} />
              <Stat label="This hour" value={`${limits.used_this_hour} / ${limits.hourly_cap}`} hint="Hourly limit" />
            </div>
            <div className="mt-5">
              <div className="flex items-baseline justify-between text-sm">
                <span className="font-medium text-[#17201A]">Monthly budget</span>
                <span className="text-[#4B5563]">{peso(month.spent_php)} of {peso(limits.monthly_budget_php)}</span>
              </div>
              <div className="mt-2 h-2 rounded-full bg-[#E2E8E3]" role="progressbar" aria-label="Monthly SMS budget used" aria-valuenow={budgetUsed} aria-valuemin={0} aria-valuemax={100}>
                <div className={`h-2 rounded-full ${budgetUsed >= 90 ? 'bg-red-500' : budgetUsed >= 70 ? 'bg-[#F59E0B]' : 'bg-[#078B43]'}`} style={{ width: `${budgetUsed}%` }} />
              </div>
              <p className="mt-1.5 text-xs text-[#6B7280]">
                {peso(limits.budget_left_php)} left{limits.sms_left_in_budget !== null ? `, about ${limits.sms_left_in_budget} texts` : ''}. Texts stop for the month when the budget runs out.
              </p>
            </div>
          </Card>

          <Card title="Recent texts" labelledBy="sms-recent-heading" icon={<MessageSquareText className="h-5 w-5 text-[#16803C]" />}>
            {data.recent.length === 0 ? (
              <p className="text-sm text-[#6B7280]">No texts sent yet.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-sm" aria-label="Recent texts">
                  <thead>
                    <tr className="border-b border-[#E2E8E3] text-xs uppercase tracking-wide text-[#6B7280]">
                      <th className="py-2 pr-4 font-medium">When</th>
                      <th className="py-2 pr-4 font-medium">For</th>
                      <th className="py-2 pr-4 font-medium">Result</th>
                      <th className="py-2 pr-4 font-medium">Cost</th>
                      <th className="py-2 font-medium">Reference</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.recent.map((m) => {
                      const status = STATUSES[m.status] ?? { label: m.status, tone: 'bg-[#F1F3F2] text-[#4B5563]' }
                      return (
                        <tr key={m.id} className="border-b border-[#F1F3F2] align-top last:border-0">
                          <td className="whitespace-nowrap py-2.5 pr-4 text-[#17201A]">{when(m.created_at)}</td>
                          <td className="py-2.5 pr-4 text-[#4B5563]">{PURPOSES[m.purpose] ?? m.purpose}</td>
                          <td className="py-2.5 pr-4">
                            <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${status.tone}`}>{status.label}</span>
                            {m.error && <p className="mt-1 text-xs text-[#6B7280]">{m.error}</p>}
                          </td>
                          <td className="whitespace-nowrap py-2.5 pr-4 text-[#4B5563]">{peso(m.cost_php)}</td>
                          <td className="py-2.5 font-mono text-xs text-[#6B7280]">{m.provider_message_id ?? '—'}</td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
                <p className="mt-3 text-xs text-[#6B7280]">Phone numbers are not stored, so the list shows when and why a text was sent, not to whom.</p>
              </div>
            )}
          </Card>
        </div>

        <div className="space-y-6">
          <Card
            title="Credits"
            labelledBy="sms-credits-heading"
            icon={<Coins className="h-5 w-5 text-[#16803C]" />}
            right={
              <button type="button" onClick={() => void refresh()} disabled={isFetching} aria-label="Refresh credits" className="rounded-lg p-1.5 text-[#4B5563] hover:bg-[#F7FAF8] disabled:opacity-50">
                <RefreshCw className={`h-4 w-4 ${isFetching ? 'animate-spin' : ''}`} />
              </button>
            }
          >
            {data.credits !== null ? (
              <>
                <p className="text-4xl font-bold text-[#17201A]" data-testid="sms-credits">{data.credits.toLocaleString('en-PH')}</p>
                <p className="mt-1 text-sm text-[#4B5563]">credits left in the {data.provider_label} account</p>
                {data.credits < 20 && (
                  <p className="mt-3 flex items-start gap-2 rounded-xl border border-[#F59E0B]/20 bg-[#FFF7D6] p-3 text-sm text-[#92400E]">
                    <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" /> Credits are running low. Top up in the {data.provider_label} dashboard.
                  </p>
                )}
              </>
            ) : (
              <p className="text-sm text-[#4B5563]">
                {data.provider === 'iprogsms' ? 'The credit balance could not be read from iProgSMS right now.' : `Credits are not available for ${data.provider_label}.`}
              </p>
            )}
            <p className="mt-3 text-sm text-[#4B5563]">
              Status:{' '}
              <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${data.sending ? 'bg-[#EAF6ED] text-[#16803C]' : 'bg-[#F1F3F2] text-[#4B5563]'}`}>
                {data.sending ? 'On' : 'Off'}
              </span>
            </p>
          </Card>

          <Card title="Test SMS" labelledBy="sms-test-heading" icon={<Send className="h-5 w-5 text-[#16803C]" />}>
            <form onSubmit={sendTest} noValidate>
              <label htmlFor="sms-test-number" className="text-sm font-medium text-[#17201A]">Mobile number</label>
              <input
                id="sms-test-number"
                type="tel"
                inputMode="tel"
                value={mobile}
                onChange={(e) => { setMobile(e.target.value); setMobileError('') }}
                placeholder="09171234567"
                aria-invalid={mobileError ? true : undefined}
                className="mt-1.5 w-full rounded-xl border border-[#D7E8DB] px-3 py-2.5 text-sm focus:border-[#078B43] focus:outline-none focus:ring-2 focus:ring-[#078B43]/20"
              />
              {mobileError && <p className="mt-1.5 text-xs text-red-600">{mobileError}</p>}
              <button
                type="submit"
                disabled={test.isPending || !data.sending}
                className="mt-3 inline-flex w-full items-center justify-center gap-2 rounded-xl border border-[#D7E8DB] bg-white px-4 py-2.5 text-sm font-semibold text-[#17201A] hover:bg-[#F7FAF8] disabled:opacity-50"
              >
                <Send className="h-4 w-4" /> {test.isPending ? 'Sending…' : 'Send test'}
              </button>
              <p className="mt-2 text-xs text-[#6B7280]">Uses one credit. At most 3 tests a minute.</p>
              {test.isSuccess && <p role="status" className="mt-3 rounded-xl bg-[#EAF6ED] p-3 text-sm text-[#16803C]">Test SMS sent to {test.data.mobile_number}.</p>}
              {testErrorMessage && <p role="alert" className="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{testErrorMessage}</p>}
            </form>
          </Card>
        </div>
      </div>
    </div>
  )
}
