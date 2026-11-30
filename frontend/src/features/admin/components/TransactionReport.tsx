import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { AlertTriangle, ChevronLeft, ChevronRight, FileSpreadsheet, FileText, Info, Loader2 } from 'lucide-react'
import api, { apiErrorMessage, get } from '@/shared/services/api'
import { Alert } from '@/shared/components/Alert'
import { formatCurrency } from '@/shared/utils'
import { useOfficePortal } from '@/features/admin/office-portal'

/**
 * Municipality Transaction Reports (docs/municipality-reports-plan.md §7).
 * Shared by the Bansud Reports page (all towns, municipality filter) and the
 * municipal Reports page (own town only; the server enforces it). Filters
 * live in the page URL, so paging, reloading and Back keep them; every
 * change asks the server again without reloading the page.
 */

export interface TransactionRow {
  key: string
  type: string
  reference: string
  date: string
  municipality: string
  municipality_inferred: boolean
  party: string | null
  payment_method: string | null
  status: string
  counted: boolean
  gross: number | null
  paid_amount: number | null
  business_amount: number | null
  rider_amount: number | null
  office_recorded: number | null
  office_review: number | null
  office_calculated: number | null
  owed_by_driver: number | null
  fees: number | null
  fast_fee: number | null
  deductions: number | null
  refunds_amount: number | null
  tracktour_earnings: null
  notes: string[]
}

export interface TransactionTotals {
  total_transactions: number
  completed_transactions: number
  needs_review: number
  total_value: number
  office_recorded: number
  office_review: number
  office_calculated: number
  owed_by_driver: number
  business_earnings: number
  rider_earnings: number
  cashouts_paid: number
  refunds: number
}

export interface TransactionReportData {
  filters: { from: string; to: string; municipality_id: number | null; type: string | null; status: string | null; payment_method: string | null }
  municipalities: { id: number; name: string }[]
  summary: {
    totals: TransactionTotals
    municipalities: (TransactionTotals & { municipality_id: number; municipality: string })[]
    tracktour_earnings: null
  }
  rows: TransactionRow[]
  notes: Record<string, string>
}

interface ReportResponse {
  data: TransactionReportData
  meta: { current_page: number; last_page: number; per_page: number; total: number }
}

export const TYPE_LABELS: Record<string, string> = {
  food: 'Food order',
  fast_delivery: 'Fast Delivery',
  ride: 'Ride',
  reservation: 'Reservation',
  cashout: 'Cashout',
  refund: 'Refund',
  adjustment: 'Cancellation fee',
}

export const STATUS_LABELS: Record<string, string> = {
  completed: 'Completed',
  unverified: 'Payment not verified',
  pending: 'Pending',
  failed: 'Failed',
  cancelled: 'Cancelled',
}

const METHOD_LABELS: Record<string, string> = { cash: 'Cash', gcash: 'GCash', pay_at_resort: 'Pay at resort' }

const NOTE_LABELS: Record<string, string> = {
  inferred_town: 'Town inferred',
  calculated: 'Calculated',
  owed: 'Owed, not verified',
  needs_review: 'Needs review',
  no_settlement: 'No settlement',
  reservation_commission: 'No commission yet',
  refund_not_counted: 'Not counted',
}

const STATUS_STYLES: Record<string, string> = {
  completed: 'bg-[#EAF6ED] text-[#126B32]',
  unverified: 'bg-[#FFF7D6] text-[#92400E]',
  pending: 'bg-[#EEF2FF] text-[#3730A3]',
  failed: 'bg-[#FDECEC] text-[#B42318]',
  cancelled: 'bg-[#F3F4F6] text-[#4B5563]',
}

const manilaToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(new Date())
const daysBefore = (date: string, n: number) => {
  const d = new Date(`${date}T00:00:00`)
  d.setDate(d.getDate() - n)
  return d.toLocaleDateString('en-CA')
}

const money = (value: number | null | undefined) => (value === null || value === undefined ? '—' : formatCurrency(value))

/** The server's JSON error message, also when the response was requested as a file (Blob). */
async function exportErrorMessage(error: unknown): Promise<string> {
  const data = (error as { response?: { data?: unknown } })?.response?.data
  if (data instanceof Blob) {
    try {
      const parsed = JSON.parse(await data.text()) as { message?: string }
      if (parsed.message) return parsed.message
    } catch {
      // not JSON: fall through
    }
  }
  return apiErrorMessage(error, 'The export could not be created. Please try again.')
}

const FILTER_KEYS = ['from', 'to', 'municipality_id', 'type', 'status', 'payment_method'] as const
type FilterKey = (typeof FILTER_KEYS)[number]

/** The report filters as the server receives them (also used by the exports). */
export function useTransactionFilters() {
  const [params, setParams] = useSearchParams()
  const today = manilaToday()
  const to = params.get('to') || today
  const filters: Record<FilterKey, string> = {
    from: params.get('from') || daysBefore(to, 29),
    to,
    municipality_id: params.get('municipality_id') || '',
    type: params.get('type') || '',
    status: params.get('status') || '',
    payment_method: params.get('payment_method') || '',
  }
  const page = Math.max(1, Number(params.get('page')) || 1)

  const update = (changes: Partial<Record<FilterKey | 'page', string>>) => {
    setParams((current) => {
      const next = new URLSearchParams(current)
      for (const [key, value] of Object.entries(changes)) {
        if (value) next.set(key, value)
        else next.delete(key)
      }
      // A filter change starts again at page 1; a page change keeps the filters.
      if (!('page' in changes)) next.delete('page')
      return next
    })
  }

  const query: Record<string, string | number> = { page, per_page: 25 }
  for (const key of FILTER_KEYS) {
    if (filters[key]) query[key] = filters[key]
  }

  return { filters, page, update, query, today }
}

export default function TransactionReport() {
  const portal = useOfficePortal()
  const { filters, page, update, query, today } = useTransactionFilters()
  const endpoint = `${portal.api}/reports/transactions`
  const [exporting, setExporting] = useState<'xlsx' | 'pdf' | null>(null)
  const [exportError, setExportError] = useState<string | null>(null)

  // Exactly the filters on screen (the page number is irrelevant to an export).
  const download = async (format: 'xlsx' | 'pdf') => {
    setExporting(format)
    setExportError(null)
    try {
      const { page: _page, per_page: _perPage, ...filtersOnly } = query
      const response = await api.get<Blob>(`${endpoint}/export`, { params: { ...filtersOnly, format }, responseType: 'blob' })
      const disposition = String(response.headers?.['content-disposition'] ?? '')
      const name = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? `tracktour-transactions.${format}`
      const url = URL.createObjectURL(response.data)
      const link = document.createElement('a')
      link.href = url
      link.download = name
      link.click()
      URL.revokeObjectURL(url)
    } catch (e) {
      setExportError(await exportErrorMessage(e))
    } finally {
      setExporting(null)
    }
  }

  const { data, isLoading, isFetching, error } = useQuery({
    queryKey: ['transaction-report', portal.api, query],
    queryFn: ({ signal }) => get<ReportResponse>(endpoint, { params: query, signal }),
    placeholderData: keepPreviousData,
  })

  const report = data?.data
  const meta = data?.meta
  const totals = report?.summary.totals
  const showTown = portal.district && !filters.municipality_id
  const first = meta && meta.total > 0 ? (meta.current_page - 1) * meta.per_page + 1 : 0
  const last = meta ? Math.min(meta.total, meta.current_page * meta.per_page) : 0

  const select = 'mt-1 w-full bg-white border border-[#E2E8E3] rounded-xl text-sm text-[#17201A] px-3 py-2.5 focus:outline-none focus:ring-2 focus:ring-[#16803C]/40'

  return (
    <section aria-labelledby="transaction-report-title">
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <h2 id="transaction-report-title" className="text-xl font-bold text-[#17201A]">
          {portal.district ? 'Municipality Transaction Reports' : 'Transaction Report'}
        </h2>
        {isFetching && <Loader2 className="w-4 h-4 animate-spin text-[#16803C]" aria-label="Updating" />}
        <div className="ml-auto flex gap-2">
          <button type="button" onClick={() => download('xlsx')} disabled={exporting !== null || !report}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-semibold bg-[#16803C] text-white hover:bg-[#126B32] disabled:opacity-50">
            {exporting === 'xlsx' ? <Loader2 className="w-4 h-4 animate-spin" /> : <FileSpreadsheet className="w-4 h-4" />} Export Excel
          </button>
          <button type="button" onClick={() => download('pdf')} disabled={exporting !== null || !report}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-semibold border border-[#16803C] text-[#16803C] hover:bg-[#EAF6ED] disabled:opacity-50">
            {exporting === 'pdf' ? <Loader2 className="w-4 h-4 animate-spin" /> : <FileText className="w-4 h-4" />} Export PDF
          </button>
        </div>
      </div>
      {exportError && <div className="mb-4"><Alert type="error" message={exportError} /></div>}

      <div className="bg-white border border-[#E2E8E3] rounded-2xl shadow-tourism p-4 mb-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3">
        {portal.district ? (
          <label className="text-xs font-medium text-[#6B7280]">
            Municipality
            <select aria-label="Municipality" className={select} value={filters.municipality_id} onChange={(e) => update({ municipality_id: e.target.value })}>
              <option value="">All municipalities</option>
              {report?.municipalities.map((m) => (
                <option key={m.id} value={String(m.id)}>{m.name}</option>
              ))}
            </select>
          </label>
        ) : (
          <div className="text-xs font-medium text-[#6B7280]">
            Municipality
            <p className="mt-1 px-3 py-2.5 text-sm font-semibold text-[#17201A]">{report?.municipalities[0]?.name ?? '…'}</p>
          </div>
        )}
        <label className="text-xs font-medium text-[#6B7280]">
          Transaction type
          <select aria-label="Transaction type" className={select} value={filters.type} onChange={(e) => update({ type: e.target.value })}>
            <option value="">All transactions</option>
            {Object.entries(TYPE_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
        <label className="text-xs font-medium text-[#6B7280]">
          Start date
          <input aria-label="Start date" type="date" className={select} value={filters.from} max={filters.to} onChange={(e) => e.target.value && update({ from: e.target.value })} />
        </label>
        <label className="text-xs font-medium text-[#6B7280]">
          End date
          <input aria-label="End date" type="date" className={select} value={filters.to} min={filters.from} max={today} onChange={(e) => e.target.value && update({ to: e.target.value })} />
        </label>
        <label className="text-xs font-medium text-[#6B7280]">
          Payment method
          <select aria-label="Payment method" className={select} value={filters.payment_method} onChange={(e) => update({ payment_method: e.target.value })}>
            <option value="">All methods</option>
            {Object.entries(METHOD_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
        <label className="text-xs font-medium text-[#6B7280]">
          Transaction status
          <select aria-label="Transaction status" className={select} value={filters.status} onChange={(e) => update({ status: e.target.value })}>
            <option value="">All statuses</option>
            {Object.entries(STATUS_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
      </div>

      {error && <Alert type="error" message={apiErrorMessage(error, 'Could not load the transaction report.')} />}

      {isLoading && !report ? (
        <div className="py-16 text-center text-sm text-[#6B7280]"><Loader2 className="inline w-5 h-5 animate-spin mr-2" />Loading the report…</div>
      ) : report && totals ? (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-4">
            <Figure label="Total transactions" value={String(totals.total_transactions)} hint={`${totals.completed_transactions} completed and counted`} />
            <Figure label="Total transaction value" value={money(totals.total_value)} hint="Completed, payment verified, after refunds" />
            <Figure label="Tourism Office earnings (recorded)" value={money(totals.office_recorded)} hint="From settlement records. TrackTour's period share not yet deducted." tone="green" />
            <Figure label="TrackTour system earnings" value="—" hint="Not available: allocation records are not built yet." />
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-4">
            <Figure label="Business earnings" value={money(totals.business_earnings)} hint="Not office income" />
            <Figure label="Rider earnings" value={money(totals.rider_earnings)} hint="Not office income" />
            <Figure label="Cashouts paid" value={money(totals.cashouts_paid)} hint="Money paid out to riders, not revenue" />
            <Figure label="Refunds" value={money(totals.refunds)} hint="Refunds of counted transactions" />
          </div>
          {(totals.office_calculated > 0 || totals.owed_by_driver > 0 || totals.needs_review > 0) && (
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
              <Figure label="Calculated office share" value={money(totals.office_calculated)} hint="Calculated from historical records, not a recorded entry. Not counted as collected." tone="amber" />
              <Figure label="Owed by driver (not verified)" value={money(totals.owed_by_driver)} hint="Cash rides: no remittance recorded. Not counted as collected." tone="amber" />
              <Figure label="Needs review" value={`${totals.needs_review} · ${money(totals.office_review)}`} hint="Office share refunded after settlement. Not counted as collected." tone="amber" />
            </div>
          )}

          <p className="mb-5 flex items-start gap-2 text-xs text-[#6B7280]">
            <Info className="w-4 h-4 shrink-0 text-[#16803C]" />
            Only completed transactions with a verified payment count toward the totals. Pending, failed, cancelled and unverified transactions are listed but never counted, and calculated or owed amounts are never counted as money received.
          </p>

          {portal.district && !filters.municipality_id && report.summary.municipalities.length > 0 && (
            <div className="bg-white border border-[#E2E8E3] rounded-2xl shadow-tourism mb-5 overflow-x-auto">
              <table className="w-full text-sm">
                <caption className="text-left px-5 py-3 font-semibold text-[#17201A]">Subtotals by municipality</caption>
                <thead>
                  <tr className="bg-[#F6F8F4] text-xs uppercase tracking-wider text-[#6B7280]">
                    <th className="text-left px-5 py-2">Municipality</th>
                    <th className="text-right px-3 py-2">Transactions</th>
                    <th className="text-right px-3 py-2">Value</th>
                    <th className="text-right px-3 py-2">Office (recorded)</th>
                    <th className="text-right px-3 py-2">Business</th>
                    <th className="text-right px-3 py-2">Rider</th>
                    <th className="text-right px-5 py-2">Owed / calculated</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#E2E8E3]">
                  {report.summary.municipalities.map((m) => (
                    <tr key={m.municipality_id}>
                      <td className="px-5 py-2 font-medium text-[#17201A]">{m.municipality}</td>
                      <td className="px-3 py-2 text-right">{m.total_transactions}</td>
                      <td className="px-3 py-2 text-right">{money(m.total_value)}</td>
                      <td className="px-3 py-2 text-right font-semibold text-[#126B32]">{money(m.office_recorded)}</td>
                      <td className="px-3 py-2 text-right">{money(m.business_earnings)}</td>
                      <td className="px-3 py-2 text-right">{money(m.rider_earnings)}</td>
                      <td className="px-5 py-2 text-right text-[#92400E]">{money(m.owed_by_driver + m.office_calculated)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          <div className="bg-white border border-[#E2E8E3] rounded-2xl shadow-tourism overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-[#E2E8E3] bg-[#F6F8F4] text-xs uppercase tracking-wider text-[#6B7280]">
                    <th className="text-left px-4 py-3">Date</th>
                    <th className="text-left px-3 py-3">Reference</th>
                    <th className="text-left px-3 py-3">Type</th>
                    {showTown && <th className="text-left px-3 py-3">Municipality</th>}
                    <th className="text-left px-3 py-3">Business / rider</th>
                    <th className="text-left px-3 py-3">Method</th>
                    <th className="text-left px-3 py-3">Status</th>
                    <th className="text-right px-3 py-3">Gross</th>
                    <th className="text-right px-3 py-3">Business</th>
                    <th className="text-right px-3 py-3">Rider</th>
                    <th className="text-right px-3 py-3">Office (recorded)</th>
                    <th className="text-right px-3 py-3">Calculated / owed</th>
                    <th className="text-left px-4 py-3">Notes</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#E2E8E3]">
                  {report.rows.map((row) => {
                    const pending = (row.office_calculated ?? 0) + (row.owed_by_driver ?? 0) + (row.office_review ?? 0)
                    return (
                      <tr key={row.key} className={row.counted ? '' : 'text-[#6B7280]'}>
                        <td className="px-4 py-2 whitespace-nowrap">{row.date}</td>
                        <td className="px-3 py-2 whitespace-nowrap font-medium">{row.reference}</td>
                        <td className="px-3 py-2 whitespace-nowrap">{TYPE_LABELS[row.type] ?? row.type}</td>
                        {showTown && (
                          <td className="px-3 py-2 whitespace-nowrap">
                            {row.municipality}
                            {row.municipality_inferred && <span title={report.notes.inferred_town} className="ml-1 text-[#92400E]">*</span>}
                          </td>
                        )}
                        <td className="px-3 py-2 whitespace-nowrap">{row.party ?? '—'}</td>
                        <td className="px-3 py-2 whitespace-nowrap">{row.payment_method ? METHOD_LABELS[row.payment_method] ?? row.payment_method : '—'}</td>
                        <td className="px-3 py-2 whitespace-nowrap">
                          <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${STATUS_STYLES[row.status] ?? ''}`}>{STATUS_LABELS[row.status] ?? row.status}</span>
                        </td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">{money(row.gross)}</td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">{money(row.business_amount)}</td>
                        <td className="px-3 py-2 text-right whitespace-nowrap">{money(row.rider_amount)}</td>
                        <td className="px-3 py-2 text-right whitespace-nowrap font-semibold text-[#126B32]">{money(row.office_recorded)}</td>
                        <td className="px-3 py-2 text-right whitespace-nowrap text-[#92400E]">
                          {pending > 0 ? <span className="inline-flex items-center gap-1"><AlertTriangle className="w-3.5 h-3.5" aria-hidden />{money(pending)}</span> : '—'}
                        </td>
                        <td className="px-4 py-2">
                          <div className="flex flex-wrap gap-1">
                            {row.notes.map((note) => (
                              <span key={note} title={report.notes[note]} className="px-1.5 py-0.5 rounded bg-[#FFF7D6] text-[11px] font-medium text-[#92400E] whitespace-nowrap">
                                {NOTE_LABELS[note] ?? note}
                              </span>
                            ))}
                          </div>
                        </td>
                      </tr>
                    )
                  })}
                  {report.rows.length === 0 && (
                    <tr>
                      <td colSpan={showTown ? 13 : 12} className="px-6 py-12 text-center text-[#6B7280]">No transactions match these filters.</td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
            {meta && (
              <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-t border-[#E2E8E3] text-sm text-[#6B7280]">
                <span>{meta.total === 0 ? 'No results' : `Showing ${first}–${last} of ${meta.total}`}</span>
                <div className="flex items-center gap-2">
                  <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => update({ page: String(page - 1) })} className="p-2 rounded-lg border border-[#E2E8E3] disabled:opacity-40">
                    <ChevronLeft className="w-4 h-4" />
                  </button>
                  <span>Page {meta.current_page} of {meta.last_page}</span>
                  <button type="button" aria-label="Next page" disabled={page >= meta.last_page} onClick={() => update({ page: String(page + 1) })} className="p-2 rounded-lg border border-[#E2E8E3] disabled:opacity-40">
                    <ChevronRight className="w-4 h-4" />
                  </button>
                </div>
              </div>
            )}
          </div>
        </>
      ) : null}
    </section>
  )
}

function Figure({ label, value, hint, tone }: { label: string; value: string; hint: string; tone?: 'green' | 'amber' }) {
  const border = tone === 'amber' ? 'border-[#FDE68A] bg-[#FFFBEB]' : tone === 'green' ? 'border-[#BFE3C9] bg-white' : 'border-[#E2E8E3] bg-white'
  return (
    <div className={`border rounded-2xl shadow-tourism p-4 ${border}`}>
      <p className="text-xs font-semibold uppercase tracking-wider text-[#6B7280] flex items-center gap-1">
        {tone === 'amber' && <AlertTriangle className="w-3.5 h-3.5 text-[#B45309]" aria-hidden />}
        {label}
      </p>
      <p className="mt-2 text-xl font-bold text-[#17201A]">{value}</p>
      <p className="mt-1 text-xs text-[#6B7280]">{hint}</p>
    </div>
  )
}
