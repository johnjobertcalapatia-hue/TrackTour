import { useSearchParams } from 'react-router-dom'

export type ReportTab = 'overview' | 'transactions'

/** The selected Reports tab, kept in the URL (?tab=transactions). */
export function useReportTab(): ReportTab {
  const [params] = useSearchParams()
  return params.get('tab') === 'transactions' ? 'transactions' : 'overview'
}

/** Overview | Transactions switch shared by the Bansud and municipal Reports pages. */
export function ReportTabs() {
  const [, setParams] = useSearchParams()
  const active = useReportTab()

  const choose = (tab: ReportTab) =>
    setParams((current) => {
      const next = new URLSearchParams(current)
      if (tab === 'overview') next.delete('tab')
      else next.set('tab', tab)
      return next
    })

  const tabs: { id: ReportTab; label: string }[] = [
    { id: 'overview', label: 'Overview' },
    { id: 'transactions', label: 'Transactions' },
  ]

  return (
    <div role="tablist" aria-label="Report sections" className="mb-6 inline-flex rounded-xl border border-[#E2E8E3] bg-white p-1">
      {tabs.map((tab) => (
        <button
          key={tab.id}
          type="button"
          role="tab"
          aria-selected={active === tab.id}
          onClick={() => choose(tab.id)}
          className={`px-4 py-2 rounded-lg text-sm font-semibold transition ${active === tab.id ? 'bg-[#16803C] text-white' : 'text-[#4B5563] hover:bg-[#F6F8F4]'}`}
        >
          {tab.label}
        </button>
      ))}
    </div>
  )
}
