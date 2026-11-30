import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BedDouble, Eye, EyeOff, Pencil, Plus, Trash2, Users } from 'lucide-react'
import { del, get, put } from '@/shared/services/api'
import { Alert } from '@/shared/components/Alert'
import { DashboardSkeleton } from '@/shared/components/Skeleton'
import { cn, toAssetUrl } from '@/shared/utils'
import CancellationPolicyPanel from '@/features/business-owner/components/resort/CancellationPolicyPanel'
import { amenityList, toggleRoomTypePublished, useActiveHotel, type HotelRoomType } from '@/features/business-owner/services/hotel-room-types'

const apiMessage = (e: unknown, fallback: string) =>
  (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? fallback

/**
 * Hotels Phase 1: the hotel's room types (name, nightly rate, number of rooms,
 * guests per room, bed and amenities): publish/unpublish, edit, delete, and
 * the cancellation policy shared with resorts. Individual rooms come later.
 */
export default function BusinessOwnerHotelRoomTypes() {
  const { businessId, business, isHotel } = useActiveHotel()
  const queryClient = useQueryClient()
  const [message, setMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null)
  const key = ['bo-resort-offerings', businessId]

  const { data, isLoading } = useQuery({
    queryKey: key,
    queryFn: () => get<{ offerings: HotelRoomType[] }>(`/business-owner/businesses/${businessId}/resort-offerings`),
    enabled: Boolean(businessId && isHotel),
  })

  const togglePublish = useMutation({
    mutationFn: (o: HotelRoomType) => put(`/business-owner/businesses/${businessId}/resort-offerings/${o.id}`, toggleRoomTypePublished(o)),
    onSuccess: (_d, o) => {
      setMessage({ type: 'success', text: o.is_published ? `"${o.name}" is now hidden from tourists.` : `"${o.name}" is now visible to tourists.` })
      queryClient.invalidateQueries({ queryKey: key })
    },
    onError: (e) => setMessage({ type: 'error', text: apiMessage(e, 'Could not change visibility.') }),
  })

  const remove = useMutation({
    mutationFn: (o: HotelRoomType) => del(`/business-owner/businesses/${businessId}/resort-offerings/${o.id}`),
    onSuccess: (_d, o) => {
      setMessage({ type: 'success', text: `"${o.name}" was removed.` })
      queryClient.invalidateQueries({ queryKey: key })
    },
    onError: (e) => setMessage({ type: 'error', text: apiMessage(e, 'Could not remove this room type.') }),
  })

  if (!isHotel) {
    return <Alert type="info" message={`Room types are for Hotel businesses${business ? `. "${business.name}" is a ${business.category}.` : '.'}`} />
  }
  if (isLoading) return <DashboardSkeleton />

  // Only nightly room types are sold by a hotel; anything else is not shown here.
  const roomTypes = (data?.offerings ?? []).filter((o) => o.category === 'room' && o.booking_mode === 'overnight')
  const published = roomTypes.filter((o) => o.is_published)
  const rooms = published.reduce((n, o) => n + o.inventory_quantity, 0)

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl lg:text-3xl font-bold text-[#126B32]">Room Types</h1>
          <p className="text-sm text-[#647067] mt-1">
            The kinds of rooms tourists can book at {business?.name}, with one nightly rate each. Guests book a room type; you choose the actual room. Add each room on <Link to="/business-owner/hotel/rooms" className="font-semibold text-[#16803C] hover:underline">Rooms</Link>.
            {roomTypes.length > 0 && ` ${published.length} of ${roomTypes.length} published · ${rooms} bookable room${rooms === 1 ? '' : 's'}.`}
          </p>
        </div>
        <Link to="/business-owner/hotel/room-types/new" className="inline-flex items-center gap-2 bg-[#16803C] hover:bg-[#126B32] text-white px-4 py-2.5 rounded-xl text-sm font-semibold">
          <Plus className="w-4 h-4" aria-hidden="true" /> Add room type
        </Link>
      </div>

      {message && <Alert type={message.type} message={message.text} onDismiss={() => setMessage(null)} />}

      {roomTypes.length === 0 ? (
        <div className="bg-white rounded-2xl border border-dashed border-[#C9D6CD] p-10 text-center">
          <BedDouble className="w-10 h-10 text-[#16803C]/40 mx-auto mb-3" aria-hidden="true" />
          <p className="text-lg font-semibold text-[#17201A]">No room types yet</p>
          <p className="text-sm text-[#647067] mt-1">Add your room types (for example Standard Double or Family Suite) so tourists can book them.</p>
          <Link to="/business-owner/hotel/room-types/new" className="mt-4 inline-flex items-center gap-2 bg-[#16803C] text-white px-4 py-2.5 rounded-xl text-sm font-semibold">
            <Plus className="w-4 h-4" aria-hidden="true" /> Add your first room type
          </Link>
        </div>
      ) : (
        <ul className="grid gap-3 lg:grid-cols-2" aria-label="Room types">
          {roomTypes.map((o) => {
            const attrs = (o.attributes ?? {}) as { bed_configuration?: string; amenities?: string }
            const amenities = amenityList(attrs.amenities)
            return (
              <li key={o.id} className="bg-white rounded-2xl border border-[#E2E8E3] p-4 flex gap-4">
                <div className="w-20 h-20 shrink-0 rounded-xl overflow-hidden bg-[#F0FAF3] flex items-center justify-center">
                  {o.images[0] ? <img src={toAssetUrl(o.images[0].path)} alt="" className="w-full h-full object-cover" /> : <BedDouble className="w-7 h-7 text-[#16803C]/40" aria-hidden="true" />}
                </div>
                <div className="min-w-0 flex-1">
                  <span className={cn('inline-block h-5 px-2 rounded-full text-[11px] font-bold leading-5', o.is_published ? 'bg-[#DCFCE7] text-[#166534]' : 'bg-[#F3F4F6] text-[#4B5563]')}>
                    {o.is_published ? 'Published' : 'Draft'}
                  </span>
                  <h2 className="text-base font-semibold text-[#17201A] truncate">{o.name}</h2>
                  <p className="text-sm font-bold text-[#126B32]">₱{o.price.toLocaleString(undefined, { maximumFractionDigits: 2 })} / night</p>
                  <p className="text-xs text-[#647067]">
                    {o.physical_rooms && o.physical_rooms.total > 0
                      ? `${o.physical_rooms.active} of ${o.physical_rooms.total} rooms active`
                      : `${o.inventory_quantity} room${o.inventory_quantity === 1 ? '' : 's'}`}
                    {o.max_guests ? <> · <Users className="inline h-3 w-3" aria-hidden="true" /> sleeps {o.max_guests}</> : null}
                    {attrs.bed_configuration ? ` · ${attrs.bed_configuration}` : ''}
                  </p>
                  {amenities.length > 0 && <p className="mt-0.5 truncate text-xs text-[#647067]">{amenities.join(' · ')}</p>}
                  <div className="mt-2 flex flex-wrap gap-2" role="group" aria-label={`Actions for ${o.name}`}>
                    <button type="button" onClick={() => togglePublish.mutate(o)} disabled={togglePublish.isPending} className="inline-flex items-center gap-1 h-8 px-3 rounded-lg border border-[#E2E8E3] text-xs font-semibold text-[#17201A] hover:border-[#16803C]">
                      {o.is_published ? <><EyeOff className="w-3.5 h-3.5" aria-hidden="true" /> Unpublish</> : <><Eye className="w-3.5 h-3.5" aria-hidden="true" /> Publish</>}
                    </button>
                    <Link to={`/business-owner/hotel/room-types/${o.id}/edit`} className="inline-flex items-center gap-1 h-8 px-3 rounded-lg border border-[#E2E8E3] text-xs font-semibold text-[#17201A] hover:border-[#16803C]">
                      <Pencil className="w-3.5 h-3.5" aria-hidden="true" /> Edit
                    </Link>
                    <button
                      type="button"
                      onClick={() => { if (window.confirm(`Remove "${o.name}"? Tourists will no longer see it. Existing reservations keep their details.`)) remove.mutate(o) }}
                      disabled={remove.isPending}
                      className="inline-flex items-center gap-1 h-8 px-3 rounded-lg border border-[#E2E8E3] text-xs font-semibold text-[#B91C1C] hover:bg-[#FEF2F2]"
                    >
                      <Trash2 className="w-3.5 h-3.5" aria-hidden="true" /> Delete
                    </button>
                  </div>
                </div>
              </li>
            )
          })}
        </ul>
      )}

      {businessId != null && <CancellationPolicyPanel businessId={businessId} />}
    </div>
  )
}
