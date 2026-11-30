import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BedDouble, DoorOpen, Pencil, Plus, Power, Trash2, Wrench, X } from 'lucide-react'
import { del, get, post, put } from '@/shared/services/api'
import { Alert } from '@/shared/components/Alert'
import { DashboardSkeleton } from '@/shared/components/Skeleton'
import { cn, formatDate } from '@/shared/utils'
import { splitRoomNumbers, useActiveHotel, type HotelRoomRow, type HotelRoomsPayload } from '@/features/business-owner/services/hotel-room-types'

const input = 'w-full rounded-xl border border-[#DDE5DF] bg-white px-3 py-2 text-sm text-[#17201A] placeholder-[#9CA3AF] focus:border-[#16803C] focus:outline-none focus:ring-2 focus:ring-[#16803C]/20'
const btn = 'inline-flex items-center gap-1 h-8 px-3 rounded-lg border border-[#E2E8E3] text-xs font-semibold text-[#17201A] hover:border-[#16803C] disabled:opacity-50'

/** First 422 message (field errors first), or the fallback. */
function apiMessage(e: unknown, fallback: string): string {
  const data = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data
  return Object.values(data?.errors ?? {})[0]?.[0] ?? data?.message ?? fallback
}

const STATE: Record<HotelRoomRow['state'], { label: string; tone: string }> = {
  available: { label: 'Available', tone: 'bg-[#DCFCE7] text-[#166534]' },
  maintenance: { label: 'Under maintenance', tone: 'bg-[#FEF3C7] text-[#92400E]' },
  inactive: { label: 'Inactive', tone: 'bg-[#F3F4F6] text-[#4B5563]' },
}

/**
 * Hotels Phase 2: the hotel's physical rooms, grouped by room type — add (one or
 * several), edit, activate / deactivate, move to another type, remove, and plan
 * maintenance / out-of-order nights. Only active rooms not under maintenance are
 * booked; the server refuses a change that would leave fewer rooms than are
 * already booked. Guests still book room types; rooms are assigned later.
 */
export default function BusinessOwnerHotelRooms() {
  const { businessId, business, isHotel } = useActiveHotel()
  const queryClient = useQueryClient()
  const key = ['bo-hotel-rooms', businessId]
  const base = `/business-owner/businesses/${businessId}/hotel-rooms`
  const [message, setMessage] = useState<{ type: 'success' | 'error'; text: string } | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: key,
    queryFn: () => get<HotelRoomsPayload>(base),
    enabled: Boolean(businessId && isHotel),
  })

  const refresh = (text: string) => {
    setMessage({ type: 'success', text })
    queryClient.invalidateQueries({ queryKey: key })
    queryClient.invalidateQueries({ queryKey: ['bo-resort-offerings', businessId] })
  }
  const failed = (e: unknown, fallback: string) => setMessage({ type: 'error', text: apiMessage(e, fallback) })

  if (!isHotel) {
    return <Alert type="info" message={`Rooms are for Hotel businesses${business ? `. "${business.name}" is a ${business.category}.` : '.'}`} />
  }
  if (isLoading || !data) return <DashboardSkeleton />

  const inService = data.room_types.reduce((n, t) => n + (t.rooms > 0 ? t.in_service_tonight : 0), 0)

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl lg:text-3xl font-bold text-[#126B32]">Rooms</h1>
        <p className="text-sm text-[#647067] mt-1">
          Every room of {business?.name}, by room type. Guests book a room type; only active rooms that are not under maintenance can be booked.
          {data.rooms.length > 0 && ` ${data.rooms.length} room${data.rooms.length === 1 ? '' : 's'} · ${inService} in service tonight.`}
        </p>
      </div>

      {message && <Alert type={message.type} message={message.text} onDismiss={() => setMessage(null)} />}

      {data.room_types.length === 0 ? (
        <div className="bg-white rounded-2xl border border-dashed border-[#C9D6CD] p-8 text-center">
          <BedDouble className="w-10 h-10 text-[#16803C]/40 mx-auto mb-3" aria-hidden="true" />
          <p className="font-semibold text-[#17201A]">Add a room type first</p>
          <p className="text-sm text-[#647067] mt-1">Rooms belong to a room type (its rate and how many guests a room sleeps).</p>
          <Link to="/business-owner/hotel/room-types/new" className="mt-4 inline-flex items-center gap-2 bg-[#16803C] text-white px-4 py-2.5 rounded-xl text-sm font-semibold">
            <Plus className="w-4 h-4" aria-hidden="true" /> Add room type
          </Link>
        </div>
      ) : (
        <>
          <AddRooms base={base} types={data.room_types} onDone={refresh} onError={failed} />
          {data.room_types.map((t) => (
            <section key={t.id} aria-label={`${t.name} rooms`} className="bg-white rounded-2xl border border-[#E2E8E3] p-4 sm:p-5">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-base font-bold text-[#17201A]">{t.name}</h2>
                <p className="text-xs text-[#647067]">
                  ₱{t.price.toLocaleString(undefined, { maximumFractionDigits: 2 })} / night{t.max_guests ? ` · sleeps ${t.max_guests}` : ''}
                  {t.rooms > 0 ? ` · ${t.active_rooms} of ${t.rooms} active · ${t.in_service_tonight} in service tonight` : ''}
                </p>
              </div>
              {t.rooms === 0 ? (
                <p className="mt-2 rounded-xl bg-[#F6F8F4] px-3 py-2 text-sm text-[#3F4A43]">
                  No rooms yet: guests book its set number ({t.inventory_quantity}). Once you add rooms, the active rooms set how many can be booked.
                </p>
              ) : (
                <ul className="mt-3 divide-y divide-[#EEF2EF]" aria-label={`${t.name} room list`}>
                  {data.rooms.filter((r) => r.resort_offering_id === t.id).map((r) => (
                    <RoomRow key={r.id} room={r} base={base} today={data.today} types={data.room_types} onDone={refresh} onError={failed} />
                  ))}
                </ul>
              )}
            </section>
          ))}
        </>
      )}
    </div>
  )
}

function AddRooms({ base, types, onDone, onError }: { base: string; types: HotelRoomsPayload['room_types']; onDone: (t: string) => void; onError: (e: unknown, f: string) => void }) {
  const [typeId, setTypeId] = useState(String(types[0]?.id ?? ''))
  const [numbers, setNumbers] = useState('')
  const [floor, setFloor] = useState('')
  const list = splitRoomNumbers(numbers)
  const add = useMutation({
    mutationFn: () => post<unknown>(base, { resort_offering_id: Number(typeId), identifiers: list, floor: floor.trim() || null }),
    onSuccess: () => { onDone(list.length === 1 ? `Room ${list[0]} added.` : `${list.length} rooms added.`); setNumbers(''); setFloor('') },
    onError: (e) => onError(e, 'Could not add the rooms.'),
  })
  const submit = (e: FormEvent) => { e.preventDefault(); if (list.length) add.mutate() }

  return (
    <form onSubmit={submit} aria-label="Add rooms" className="bg-white rounded-2xl border border-[#E2E8E3] p-4 sm:p-5">
      <h2 className="text-base font-bold text-[#17201A]">Add rooms</h2>
      <div className="mt-3 grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)_minmax(0,120px)_auto] sm:items-end">
        <label className="text-xs font-semibold text-[#3F4A43]">Room type
          <select value={typeId} onChange={(e) => setTypeId(e.target.value)} className={cn(input, 'mt-1')}>
            {types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
        </label>
        <label className="text-xs font-semibold text-[#3F4A43]">Room numbers <span className="font-normal text-[#7A857E]">(separate with commas)</span>
          <input value={numbers} onChange={(e) => setNumbers(e.target.value)} placeholder="e.g. 101, 102, 103" className={cn(input, 'mt-1')} />
        </label>
        <label className="text-xs font-semibold text-[#3F4A43]">Floor <span className="font-normal text-[#7A857E]">(optional)</span>
          <input value={floor} onChange={(e) => setFloor(e.target.value)} maxLength={20} placeholder="1" className={cn(input, 'mt-1')} />
        </label>
        <button type="submit" disabled={!list.length || add.isPending} className="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-[#16803C] px-4 text-sm font-semibold text-white hover:bg-[#126B32] disabled:opacity-50">
          <Plus className="h-4 w-4" aria-hidden="true" /> {add.isPending ? 'Adding…' : list.length > 1 ? `Add ${list.length} rooms` : 'Add room'}
        </button>
      </div>
    </form>
  )
}

function RoomRow({ room: r, base, today, types, onDone, onError }: {
  room: HotelRoomRow; base: string; today: string; types: HotelRoomsPayload['room_types']; onDone: (t: string) => void; onError: (e: unknown, f: string) => void
}) {
  const [panel, setPanel] = useState<'edit' | 'maintenance' | null>(null)
  const state = STATE[r.state]
  const run = (fn: () => Promise<unknown>, done: string, fallback: string) => fn().then(() => { onDone(done); setPanel(null) }, (e) => onError(e, fallback))
  const toggle = useMutation({
    mutationFn: () => run(() => put(`${base}/${r.id}`, { status: r.status === 'active' ? 'inactive' : 'active' }),
      r.status === 'active' ? `Room ${r.identifier} is inactive: it is no longer booked.` : `Room ${r.identifier} is active again.`, 'Could not change the room.'),
  })
  const remove = useMutation({
    mutationFn: () => run(() => del(`${base}/${r.id}`), `Room ${r.identifier} removed.`, 'Could not remove the room.'),
  })

  return (
    <li className="py-3" data-testid={`room-${r.identifier}`}>
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <DoorOpen className="h-4 w-4 text-[#16803C]" aria-hidden="true" />
        <span className="text-sm font-bold text-[#17201A]">Room {r.identifier}</span>
        {r.floor && <span className="text-xs text-[#647067]">Floor {r.floor}</span>}
        <span className={cn('h-5 px-2 rounded-full text-[11px] font-bold leading-5', state.tone)}>{state.label}</span>
        {r.details && <span className="min-w-0 truncate text-xs text-[#647067]">{r.details}</span>}
        <div className="ml-auto flex flex-wrap gap-2" role="group" aria-label={`Actions for room ${r.identifier}`}>
          <button type="button" className={btn} onClick={() => setPanel(panel === 'edit' ? null : 'edit')}><Pencil className="h-3.5 w-3.5" aria-hidden="true" /> Edit</button>
          <button type="button" className={btn} onClick={() => setPanel(panel === 'maintenance' ? null : 'maintenance')}><Wrench className="h-3.5 w-3.5" aria-hidden="true" /> Maintenance</button>
          <button type="button" className={btn} disabled={toggle.isPending} onClick={() => toggle.mutate()}>
            <Power className="h-3.5 w-3.5" aria-hidden="true" /> {r.status === 'active' ? 'Deactivate' : 'Activate'}
          </button>
          <button type="button" className={cn(btn, 'text-[#B91C1C] hover:bg-[#FEF2F2]')} disabled={remove.isPending}
            onClick={() => { if (window.confirm(`Remove room ${r.identifier}? Its maintenance dates go with it.`)) remove.mutate() }}>
            <Trash2 className="h-3.5 w-3.5" aria-hidden="true" /> Remove
          </button>
        </div>
      </div>

      {r.maintenance.length > 0 && (
        <ul className="mt-2 space-y-1 pl-7" aria-label={`Room ${r.identifier} maintenance`}>
          {r.maintenance.map((m) => (
            <li key={m.id} className="flex flex-wrap items-center gap-2 text-xs text-[#92400E]">
              <Wrench className="h-3 w-3" aria-hidden="true" />
              {m.current ? 'Out of service now' : 'Out of service'} · {formatDate(m.start_date)}{m.end_date !== m.start_date ? ` – ${formatDate(m.end_date)}` : ''} · {m.reason}
              <span className="text-[#647067]">· back {formatDate(m.back_in_service)}</span>
              <button type="button" className="font-semibold text-[#16803C] hover:underline"
                onClick={() => run(() => del(`${base.replace('/hotel-rooms', '/hotel-room-maintenance')}/${m.id}`), `Room ${r.identifier} is back in service for those nights.`, 'Could not end the maintenance.')}>
                End
              </button>
            </li>
          ))}
        </ul>
      )}

      {panel === 'edit' && <EditRoom room={r} types={types} onCancel={() => setPanel(null)}
        onSave={(body) => run(() => put(`${base}/${r.id}`, body), `Room ${r.identifier} updated.`, 'Could not save the room.')} />}
      {panel === 'maintenance' && <MaintenanceForm room={r} today={today} onCancel={() => setPanel(null)}
        onSave={(body) => run(() => post(`${base}/${r.id}/maintenance`, body), `Room ${r.identifier} is out of service for those nights.`, 'Could not plan the maintenance.')} />}
    </li>
  )
}

function EditRoom({ room: r, types, onSave, onCancel }: { room: HotelRoomRow; types: HotelRoomsPayload['room_types']; onSave: (b: Record<string, unknown>) => void; onCancel: () => void }) {
  const [identifier, setIdentifier] = useState(r.identifier)
  const [floor, setFloor] = useState(r.floor ?? '')
  const [details, setDetails] = useState(r.details ?? '')
  const [typeId, setTypeId] = useState(String(r.resort_offering_id))
  return (
    <form aria-label={`Edit room ${r.identifier}`} className="mt-3 grid gap-3 rounded-xl bg-[#F6F8F4] p-3 sm:grid-cols-4"
      onSubmit={(e) => { e.preventDefault(); onSave({ identifier: identifier.trim(), floor, details, resort_offering_id: Number(typeId) }) }}>
      <label className="text-xs font-semibold text-[#3F4A43]">Room number<input value={identifier} maxLength={30} onChange={(e) => setIdentifier(e.target.value)} className={cn(input, 'mt-1')} /></label>
      <label className="text-xs font-semibold text-[#3F4A43]">Floor<input value={floor} maxLength={20} onChange={(e) => setFloor(e.target.value)} className={cn(input, 'mt-1')} /></label>
      <label className="text-xs font-semibold text-[#3F4A43]">Room type
        <select value={typeId} onChange={(e) => setTypeId(e.target.value)} className={cn(input, 'mt-1')}>{types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select>
      </label>
      <label className="text-xs font-semibold text-[#3F4A43]">Details <span className="font-normal text-[#7A857E]">(optional)</span><input value={details} maxLength={500} onChange={(e) => setDetails(e.target.value)} placeholder="e.g. Sea view, near stairs" className={cn(input, 'mt-1')} /></label>
      <div className="flex gap-2 sm:col-span-4 sm:justify-end">
        <button type="button" onClick={onCancel} className={btn}><X className="h-3.5 w-3.5" aria-hidden="true" /> Cancel</button>
        <button type="submit" disabled={!identifier.trim()} className="h-8 rounded-lg bg-[#16803C] px-3 text-xs font-semibold text-white disabled:opacity-50">Save room</button>
      </div>
    </form>
  )
}

function MaintenanceForm({ room: r, today, onSave, onCancel }: { room: HotelRoomRow; today: string; onSave: (b: Record<string, unknown>) => void; onCancel: () => void }) {
  const [start, setStart] = useState(today)
  const [end, setEnd] = useState(today)
  const [reason, setReason] = useState('')
  return (
    <form aria-label={`Maintenance for room ${r.identifier}`} className="mt-3 grid gap-3 rounded-xl bg-[#FFFBEB] p-3 sm:grid-cols-4"
      onSubmit={(e) => { e.preventDefault(); onSave({ start_date: start, end_date: end, reason: reason.trim() }) }}>
      <label className="text-xs font-semibold text-[#3F4A43]">First night out<input type="date" min={today} value={start} onChange={(e) => { setStart(e.target.value); if (end < e.target.value) setEnd(e.target.value) }} className={cn(input, 'mt-1')} /></label>
      <label className="text-xs font-semibold text-[#3F4A43]">Last night out<input type="date" min={start} value={end} onChange={(e) => setEnd(e.target.value)} className={cn(input, 'mt-1')} /></label>
      <label className="text-xs font-semibold text-[#3F4A43] sm:col-span-2">Reason<input value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Aircon repair" className={cn(input, 'mt-1')} /></label>
      <p className="text-xs text-[#647067] sm:col-span-2">Not booked for those nights; back in service the night after the last one.</p>
      <div className="flex gap-2 sm:col-span-2 sm:justify-end">
        <button type="button" onClick={onCancel} className={btn}><X className="h-3.5 w-3.5" aria-hidden="true" /> Cancel</button>
        <button type="submit" disabled={!reason.trim()} className="h-8 rounded-lg bg-[#B45309] px-3 text-xs font-semibold text-white disabled:opacity-50">Take out of service</button>
      </div>
    </form>
  )
}
