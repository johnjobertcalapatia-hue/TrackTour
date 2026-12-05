import { useNavigate } from 'react-router-dom'
import { useQuery, useQueries } from '@tanstack/react-query'
import { get } from '@/shared/services/api'
import { DashboardSkeleton } from '@/shared/components/Skeleton'
import { cn, formatDateTime, toAssetUrl } from '@/shared/utils'
import type { Business } from '@/shared/types'
import { Building2, Check, ClipboardList, FileText, Plus } from 'lucide-react'

/**
 * Pending Applications: the owner's businesses that are not approved yet.
 *
 *  - under_review  still registering (documents being uploaded, not submitted)
 *  - pending       submitted, waiting for the Tourism Office
 *  - rejected      returned by the Tourism Office; can be fixed and resubmitted
 *
 * Approved, suspended and archived businesses stay on My Businesses only.
 */

const APPLICATION_STATUSES = ['under_review', 'pending', 'rejected'] as const
type ApplicationStatus = (typeof APPLICATION_STATUSES)[number]

interface Verification {
  current_status: string
  remarks: string
  required_documents: { type: string; uploaded: boolean }[]
}

const STAGE: Record<ApplicationStatus, { label: string; badge: string; step: number; message: string; action: string }> = {
  under_review: {
    label: 'Registering',
    badge: 'bg-blue-50 text-blue-700 border-blue-200',
    step: 1,
    message: 'Upload the required documents, then submit your application for review.',
    action: 'Continue Registration',
  },
  pending: {
    label: 'In Review',
    badge: 'bg-amber-50 text-amber-700 border-amber-200',
    step: 2,
    message: 'Submitted. The Tourism Office is reviewing your application.',
    action: 'View Status',
  },
  rejected: {
    label: 'Needs Changes',
    badge: 'bg-red-50 text-red-700 border-red-200',
    step: 1,
    message: 'Returned by the Tourism Office. Fix what they asked for, then submit again.',
    action: 'Fix and Resubmit',
  },
}

const STEPS = ['Registration', 'Tourism Office Review', 'Approved']

function isApplication(status: string | undefined): status is ApplicationStatus {
  return APPLICATION_STATUSES.includes(status as ApplicationStatus)
}

function Progress({ step }: { step: number }) {
  return (
    <ol className="flex items-center gap-2" aria-label="Application progress">
      {STEPS.map((name, i) => {
        const n = i + 1
        const done = n < step
        const current = n === step
        return (
          <li key={name} className="flex flex-1 items-center gap-2" aria-current={current ? 'step' : undefined}>
            <span
              className={cn(
                'flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold',
                done ? 'bg-[#16803C] text-white' : current ? 'border-2 border-[#16803C] text-[#16803C]' : 'border border-[#D7E8DB] text-[#9AA59E]',
              )}
            >
              {done ? <Check className="h-3.5 w-3.5" aria-hidden="true" /> : n}
            </span>
            <span className={cn('text-xs', current ? 'font-semibold text-[#17201A]' : 'text-[#647067]')}>{name}</span>
            {n < STEPS.length && <span className={cn('h-px flex-1', done ? 'bg-[#16803C]' : 'bg-[#E2E8E3]')} aria-hidden="true" />}
          </li>
        )
      })}
    </ol>
  )
}

export default function BusinessOwnerPendingApplications() {
  const navigate = useNavigate()

  const { data: businesses, isLoading } = useQuery({
    queryKey: ['bo-businesses'],
    queryFn: () => get<Business[]>('/business-owner/businesses'),
  })

  const applications = (businesses ?? []).filter((b) => isApplication(b.status))

  const verifications = useQueries({
    queries: applications.map((b) => ({
      queryKey: ['bo-business-verification', b.id],
      queryFn: () => get<Verification>(`/business-owner/businesses/${b.id}/verification`),
    })),
  })

  if (isLoading) return <DashboardSkeleton />

  return (
    <div>
      <div className="mb-8 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="text-2xl font-bold text-[#126B32] lg:text-3xl">Pending Applications</h1>
          <p className="mt-1 text-sm text-[#647067]">Businesses you are registering or that are waiting for Tourism Office review</p>
        </div>
        <button
          type="button"
          onClick={() => navigate('/business-owner/businesses/create')}
          className="inline-flex items-center gap-2 rounded-xl bg-[#16803C] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#126B32]"
        >
          <Plus className="h-4 w-4" /> Register a Business
        </button>
      </div>

      {applications.length === 0 ? (
        <div className="rounded-2xl border border-[#E2E8E3] bg-white p-12 text-center shadow-[0_6px_18px_rgba(22,101,52,0.06)]">
          <ClipboardList className="mx-auto mb-4 h-12 w-12 text-[#647067]" aria-hidden="true" />
          <p className="font-semibold text-[#17201A]">No pending applications</p>
          <p className="mt-1 text-sm text-[#647067]">Every business you registered has been reviewed. Approved businesses are on My Businesses.</p>
        </div>
      ) : (
        <ul className="grid grid-cols-1 gap-4 md:grid-cols-2">
          {applications.map((biz, i) => {
            const stage = STAGE[biz.status as ApplicationStatus]
            const v = verifications[i]?.data
            const docs = v?.required_documents ?? []
            const uploaded = docs.filter((d) => d.uploaded).length
            return (
              <li
                key={biz.id}
                className="rounded-2xl border border-[#E2E8E3] bg-white p-6 shadow-[0_6px_18px_rgba(22,101,52,0.06)]"
              >
                <div className="mb-4 flex items-start justify-between gap-3">
                  <div className="flex min-w-0 items-center gap-3">
                    {biz.logo ? (
                      <img src={toAssetUrl(biz.logo)} alt="" className="h-12 w-12 rounded-xl object-cover" />
                    ) : (
                      <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-[#EAF6ED]">
                        <Building2 className="h-6 w-6 text-[#16803C]" aria-hidden="true" />
                      </div>
                    )}
                    <div className="min-w-0">
                      <h2 className="truncate font-semibold text-[#17201A]">{biz.name}</h2>
                      <p className="text-sm text-[#647067]">
                        {biz.category}{biz.municipality ? ` · ${biz.municipality}` : ''}
                      </p>
                    </div>
                  </div>
                  <span className={cn('inline-flex shrink-0 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium', stage.badge)}>
                    {stage.label}
                  </span>
                </div>

                <Progress step={stage.step} />

                <p className="mt-4 text-sm text-[#3F4A44]">{stage.message}</p>

                {v?.remarks && biz.status === 'rejected' && (
                  <p className="mt-3 rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <span className="font-semibold">Tourism Office: </span>{v.remarks}
                  </p>
                )}

                <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-[#647067]">
                  {docs.length > 0 && (
                    <span className="inline-flex items-center gap-1.5">
                      <FileText className="h-4 w-4" aria-hidden="true" />
                      Documents {uploaded} of {docs.length} uploaded
                    </span>
                  )}
                  <span>Registered {formatDateTime(biz.created_at)}</span>
                </div>

                <div className="mt-5 flex flex-wrap items-center justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => navigate(`/business-owner/businesses/${biz.id}/documents`)}
                    className="rounded-xl border border-[#D7E8DB] bg-white px-3 py-2 text-sm text-[#16803C] hover:bg-[#F3F8F4]"
                  >
                    Documents
                  </button>
                  <button
                    type="button"
                    onClick={() => navigate(`/business-owner/businesses/${biz.id}/verification`)}
                    className="rounded-xl bg-[#16803C] px-3 py-2 text-sm text-white hover:bg-[#126B32]"
                  >
                    {stage.action}
                  </button>
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}
