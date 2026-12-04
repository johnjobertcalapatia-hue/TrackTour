import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ACTIVE_RIDE_KEY } from '@/features/tourist/services/active-ride'
import { useNavigate } from 'react-router-dom'
import { get, post } from '@/shared/services/api'
import { formatCurrency, cn } from '@/shared/utils'
import { useOnlinePaymentsEnabled } from '@/shared/hooks/use-online-payments'
import { MapContainer, TileLayer, Marker, Popup, Polyline, useMap, useMapEvents } from 'react-leaflet'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { rideVehicleIcon, type VehicleIcon } from '@/features/tourist/components/ride/vehicleIcon'
import { OwedFeeLines, useOwedCancellationFees } from '@/features/tourist/components/ride/CancellationFeeBanner'
import {
  ArrowLeft, MapPin, Loader2, CheckCircle2, ChevronLeft,
  Navigation, Crosshair, Search, RotateCcw, ArrowRight,
} from 'lucide-react'

interface RideSheetProps {
  /** Default true: the Book a Ride page always shows the flow. */
  isOpen?: boolean
  /** Leaves the booking (the page's Back arrow). */
  onClose: () => void
  destination?: string
  destinationCoords?: { lat: number; lng: number }
  /** Shown under the destination name (e.g. "Bansud, Oriental Mindoro"). */
  destinationAddress?: string
  initialQuery?: string
  /** Vehicle already chosen (e.g. on the map's route card). */
  initialVehicle?: string
  /**
   * Pickup confirmed on the Ride Hailing page. With a destination that has
   * coordinates the sheet opens at the trip summary, and the points are
   * locked: they are changed only on the page's Pickup / Drop-off cards.
   */
  pickupPoint?: { name: string; lat: number; lng: number }
  /** Called once the ride is booked (before going to the tracking page). */
  onBooked?: () => void
}

interface LocationResult {
  id: number | null
  type: 'attraction' | 'stay' | 'restaurant' | 'municipality' | 'barangay' | 'custom'
  name: string
  address: string
  lat: number
  lng: number
}

interface RecentLocation {
  name: string
  address: string
  lat: number
  lng: number
}

interface VehicleFare {
  base_fare: number
  distance_fare: number
  fare: number
  total_fare: number
  fare_text: string
  /** Estimated trip minutes (TransportationService::estimateFare). */
  duration_min?: number
}

interface VehicleAvailability {
  slug: string
  name: string
  available: boolean
  riders_registered: number
  riders_online: number
}

interface EstimateResult {
  distance_km: number
  distance_text: string
  duration_min: number
  duration_text: string
  service_fee: number
  fares: Record<string, VehicleFare>
  /** Ride vehicle types from riders' registered vehicles (TransportController::estimate). */
  vehicle_types?: VehicleAvailability[]
}

interface RouteResult {
  polyline: [number, number][]
  distance_km: number
  duration_min: number
  source: 'osrm' | 'straight_line'
}

interface BookResponse {
  order_id: number
  redirect: string
}

type Step = 'destination' | 'pickup' | 'summary'

/** Same vehicles and passenger limits as TransportationService::getVehicleTypes(). */
const VEHICLES: { type: string; name: string; icon: VehicleIcon; pax: number }[] = [
  { type: 'motorcycle', name: 'Motorcycle', icon: rideVehicleIcon('motorcycle'), pax: 1 },
  { type: 'tricycle', name: 'Tricycle', icon: rideVehicleIcon('tricycle'), pax: 3 },
  { type: 'car', name: 'Car', icon: rideVehicleIcon('car'), pax: 4 },
  { type: 'van', name: 'Van', icon: rideVehicleIcon('van'), pax: 8 },
]

/** Rides: cash to the driver, or online on PayMongo: GCash or QR Ph (2026-11-18). Server: BookTransportRequest. */
const PAYMENT_METHODS = ['cash', 'gcash']
const PAYMENT_LABELS: Record<string, string> = { cash: 'Cash', gcash: 'GCash or QR Ph (online)' }
const PAYMENT_HINTS: Record<string, string> = {
  cash: 'Pay your driver in cash at drop-off.',
  gcash: 'Pay online through PayMongo when the ride ends: GCash, or scan a QR Ph code with Maya or your bank app.',
}

const RECENT_KEY = 'tracktour_recent_locations'
const FALLBACK_CENTER: [number, number] = [12.5, 121.3]

function loadRecent(): RecentLocation[] {
  try {
    const raw = localStorage.getItem(RECENT_KEY)
    const parsed = raw ? JSON.parse(raw) : []
    return Array.isArray(parsed) ? parsed.slice(0, 4) : []
  } catch {
    return []
  }
}

function createMarkerIcon(color: string): L.DivIcon {
  return L.divIcon({
    className: 'custom-marker',
    html: `<div style="
      width: 26px; height: 26px;
      background: ${color};
      border: 3px solid #fff;
      border-radius: 50%;
      box-shadow: 0 4px 12px rgba(0,0,0,0.3);
    "></div>`,
    iconSize: [26, 26],
    iconAnchor: [13, 13],
  })
}

const pickupIcon = createMarkerIcon('#087F3F')
const destinationIcon = createMarkerIcon('#F4B400')

function PinMap({
  center,
  marker,
  onPick,
}: {
  center: [number, number]
  marker: [number, number] | null
  onPick: (point: [number, number]) => void
}) {
  function ClickHandler() {
    useMapEvents({
      click(event) {
        onPick([event.latlng.lat, event.latlng.lng])
      },
    })
    return null
  }

  function RecenterView({ center }: { center: [number, number] }) {
    const map = useMapEvents({})
    useEffect(() => {
      map.setView(center, map.getZoom() >= 13 ? map.getZoom() : 13)
    }, [map, center[0], center[1]])
    return null
  }

  return (
    <MapContainer center={center} zoom={13} className="w-full h-64 rounded-xl z-0" scrollWheelZoom>
      <ClickHandler />
      <RecenterView center={center} />
      <TileLayer
        url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
        attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
      />
      {marker && (
        <Marker position={marker}>
          <Popup>Pinned location</Popup>
        </Marker>
      )}
    </MapContainer>
  )
}

function FitRoute({ points }: { points: [number, number][] }) {
  const map = useMap()

  useEffect(() => {
    if (points.length >= 2) {
      map.fitBounds(points, { padding: [24, 24] })
    } else if (points[0]) {
      map.setView(points[0], 14)
    }
  }, [map, points])

  return null
}

function RoutePreview({
  route,
  pickup,
  destination,
}: {
  route: RouteResult
  pickup: { lat: number; lng: number }
  destination: { lat: number; lng: number }
}) {
  const points: [number, number][] = route.polyline.length >= 2 ? route.polyline : [
    [pickup.lat, pickup.lng],
    [destination.lat, destination.lng],
  ]

  return (
    <MapContainer center={[pickup.lat, pickup.lng]} zoom={12} className="w-full h-52 rounded-xl z-0" scrollWheelZoom>
      <FitRoute points={points} />
      <TileLayer
        url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
        attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
      />
      <Marker position={[pickup.lat, pickup.lng]} icon={pickupIcon} />
      <Marker position={[destination.lat, destination.lng]} icon={destinationIcon} />
      <Polyline
        positions={points}
        pathOptions={{
          color: route.source === 'osrm' ? '#087F3F' : '#9CA3AF',
          weight: 4,
          opacity: 0.9,
          dashArray: route.source === 'osrm' ? undefined : '6 6',
        }}
      />
    </MapContainer>
  )
}

export default function BookRideSheet({ isOpen = true, onClose, destination, destinationCoords, destinationAddress, initialQuery, initialVehicle, pickupPoint, onBooked }: RideSheetProps) {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [step, setStep] = useState<Step>('destination')
  const [dest, setDest] = useState<{ name: string; address: string; lat: number | null; lng: number | null }>()
  const [pickup, setPickup] = useState<{ name: string; lat: number | null; lng: number | null }>()
  const [recent, setRecent] = useState<RecentLocation[]>([])
  const [searchQuery, setSearchQuery] = useState('')
  const [manualText, setManualText] = useState('')
  const [mapMode, setMapMode] = useState(false)
  const [mapPin, setMapPin] = useState<[number, number] | null>(null)
  const [pinLabel, setPinLabel] = useState<{ name: string; address: string } | null>(null)
  const [vehicleType, setVehicleType] = useState('motorcycle')
  const [paymentMethod, setPaymentMethod] = useState('cash')
  // 2026-12-04: online payment can be switched off on the server: cash only then.
  const onlinePayments = useOnlinePaymentsEnabled()
  const paymentMethods = onlinePayments ? PAYMENT_METHODS : PAYMENT_METHODS.filter((m) => m === 'cash')
  useEffect(() => {
    if (!onlinePayments && paymentMethod !== 'cash') setPaymentMethod('cash')
  }, [onlinePayments, paymentMethod])
  // 2026-11-23: an owed cancellation fee is added to this ride's payment.
  const owedFees = useOwedCancellationFees()
  const [estimate, setEstimate] = useState<EstimateResult | null>(null)
  /** Set when the server refused the booking because a ride is unfinished. */
  const [activeRideUrl, setActiveRideUrl] = useState<string | null>(null)
  const seededRef = useRef(false)

  useEffect(() => {
    setRecent(loadRecent())
  }, [])

  useEffect(() => {
    const types = estimate?.vehicle_types
    if (!types) return
    const bookable = VEHICLES.filter((v) => types.some((a) => a.slug === v.type && a.available))
    if (bookable.length && !bookable.some((v) => v.type === vehicleType)) setVehicleType(bookable[0]!.type)
  }, [estimate, vehicleType])

  useEffect(() => {
    if (isOpen && !seededRef.current) {
      seededRef.current = true
      if (initialVehicle && VEHICLES.some((v) => v.type === initialVehicle)) setVehicleType(initialVehicle)
      if (destination) {
        setDest({
          name: destination,
          address: destinationAddress ?? '',
          lat: destinationCoords?.lat ?? null,
          lng: destinationCoords?.lng ?? null,
        })
        if (pickupPoint && destinationCoords) {
          setPickup({ name: pickupPoint.name, lat: pickupPoint.lat, lng: pickupPoint.lng })
          setStep('summary')
        } else {
          setStep('pickup')
        }
      } else if (initialQuery) {
        setSearchQuery(initialQuery)
        setStep('destination')
      }
    }
    if (!isOpen) {
      seededRef.current = false
    }
  }, [isOpen, destination, destinationCoords, destinationAddress, initialQuery, initialVehicle, pickupPoint])

  const saveRecent = (entry: RecentLocation) => {
    setRecent((prev) => {
      const deduped = [entry, ...prev.filter((r) => r.name !== entry.name)].slice(0, 4)
      try {
        localStorage.setItem(RECENT_KEY, JSON.stringify(deduped))
      } catch { /* ignore */ }
      return deduped
    })
  }

  const locations = useQuery({
    queryKey: ['transport-locations', step, searchQuery],
    queryFn: () =>
      get<LocationResult[]>(`/tourist/transport/locations/search?q=${encodeURIComponent(searchQuery.trim())}`),
    enabled: isOpen && !mapMode && searchQuery.trim().length > 0,
  })

  const reverseMut = useMutation({
    mutationFn: ({ lat, lng }: { lat: number; lng: number }) =>
      get<LocationResult>('/tourist/transport/locations/reverse-geocode', { params: { lat, lng } }),
  })

  const estimateMut = useMutation({
    mutationFn: ({ from, to }: { from: { lat: number; lng: number }; to: { lat: number; lng: number } }) =>
      post<EstimateResult>('/tourist/transport/estimate', {
        pickup_lat: from.lat,
        pickup_lng: from.lng,
        destination_lat: to.lat,
        destination_lng: to.lng,
      }),
    onSuccess: (data) => setEstimate(data),
  })

  useEffect(() => {
    if (pickup?.lat != null && pickup.lng != null && dest?.lat != null && dest.lng != null) {
      estimateMut.mutate({ from: { lat: pickup.lat, lng: pickup.lng }, to: { lat: dest.lat, lng: dest.lng } })
    }
  }, [pickup?.lat, pickup?.lng, dest?.lat, dest?.lng])

  const routeQuery = useQuery({
    queryKey: ['transport-route', pickup?.lat, pickup?.lng, dest?.lat, dest?.lng],
    queryFn: () =>
      post<RouteResult>('/tourist/transport/route', {
        pickup_lat: pickup?.lat,
        pickup_lng: pickup?.lng,
        destination_lat: dest?.lat,
        destination_lng: dest?.lng,
      }),
    enabled: Boolean(
      pickup?.lat != null && pickup?.lng != null && dest?.lat != null && dest.lng != null
    ),
  })

  // Stage 4: the server books only the fare the tourist saw. If rates or the
  // route changed, it refuses (409) with the new fare: re-quote and say so.
  const [bookingNotice, setBookingNotice] = useState<string | null>(null)
  const requestRideMutation = useMutation({
    mutationFn: () => {
      const fare = estimate?.fares?.[vehicleType]?.fare ?? 0
      return post<BookResponse>('/tourist/transport/book', {
        pickup_address: pickup?.name ?? '',
        pickup_lat: pickup?.lat,
        pickup_lng: pickup?.lng,
        destination_address: dest?.address || dest?.name || '',
        destination_lat: dest?.lat,
        destination_lng: dest?.lng,
        vehicle_type: vehicleType,
        passenger_count: 1,
        fare,
        distance_km: estimate?.distance_km ?? 0,
        duration_min: estimate?.duration_min ?? 1,
        payment_method: paymentMethod,
        booking_notes: '',
      })
    },
    onError: (error: unknown) => {
      const response = (error as { response?: { status?: number; data?: { message?: string; data?: { code?: string; redirect?: string } } } })?.response
      if (response?.status === 409 && response.data?.data?.code === 'active_ride') {
        // One ride at a time: show the ride the tourist already has.
        setBookingNotice(response.data.message ?? 'You already have a ride in progress.')
        setActiveRideUrl(response.data.data.redirect ?? null)
      } else if (response?.status === 409) {
        setBookingNotice(response.data?.message ?? 'The fare changed. Please review it and book again.')
        if (pickup?.lat != null && pickup.lng != null && dest?.lat != null && dest.lng != null) {
          estimateMut.mutate({ from: { lat: pickup.lat, lng: pickup.lng }, to: { lat: dest.lat, lng: dest.lng } })
        }
      } else {
        setBookingNotice('Could not book the ride. Please try again.')
      }
      requestRideMutation.reset()
    },
    onSuccess: (data) => {
      setBookingNotice(null)
      // Booked: this is now the tourist's one ride in progress.
      queryClient.invalidateQueries({ queryKey: ACTIVE_RIDE_KEY })
      if (dest?.lat != null && dest.lng != null) {
        saveRecent({ name: dest.name, address: dest.address, lat: dest.lat, lng: dest.lng })
      }
      onBooked?.()
      if (data?.redirect) {
        // Replace the booking page: Back from tracking must not offer to book again.
        navigate(data.redirect, { replace: true })
      } else {
        onClose()
      }
    },
  })

  if (!isOpen) return null

  /** Points confirmed on the Ride Hailing page cards: no going back to change them here. */
  const pointsLocked = Boolean(pickupPoint && destinationCoords)
  const hasDest = Boolean(dest?.name && dest.lat != null && dest.lng != null)
  const hasPickup = Boolean(pickup?.name && pickup.lat != null && pickup.lng != null)
  // Only vehicle types that a registered ride-hailing rider has can be booked.
  const availability = estimate?.vehicle_types
  const bookableVehicles = availability ? VEHICLES.filter((v) => availability.some((a) => a.slug === v.type && a.available)) : VEHICLES
  const vehicleInfo = (type: string) => availability?.find((a) => a.slug === type)
  const canBook = hasDest && hasPickup && estimate != null && requestRideMutation.isIdle && bookableVehicles.some((v) => v.type === vehicleType)
  const currentFare = estimate?.fares?.[vehicleType]
  const SelectedVehicleIcon = rideVehicleIcon(vehicleType)

  const chooseResult = (result: LocationResult) => {
    if (step === 'destination') {
      setDest({ name: result.name, address: result.address, lat: result.lat, lng: result.lng })
      setSearchQuery('')
      setManualText('')
      setStep('pickup')
    } else {
      setPickup({ name: result.address ? `${result.name}, ${result.address}` : result.name, lat: result.lat, lng: result.lng })
      setSearchQuery('')
      setManualText('')
      setStep('summary')
    }
  }

  const openMap = () => {
    const anchor: [number, number] =
      (step === 'destination'
        ? dest?.lat != null && dest.lng != null
          ? [dest.lat, dest.lng]
          : null
        : pickup?.lat != null && pickup.lng != null
          ? [pickup.lat, pickup.lng]
          : null) ?? FALLBACK_CENTER
    setMapPin(anchor)
    setMapMode(true)
  }

  const onMapPick = (point: [number, number]) => {
    setMapPin(point)
    reverseMut.mutate(
      { lat: point[0], lng: point[1] },
      {
        onSuccess: (label) => setPinLabel({ name: label.name, address: label.address }),
      }
    )
  }

  const confirmPinned = () => {
    if (!mapPin) return
    const label = pinLabel?.name === 'Picked location'
      ? { name: 'Picked location', address: pinLabel?.address ?? '' }
      : { name: pinLabel?.name ?? 'Picked location', address: pinLabel?.address ?? '' }
    if (step === 'destination') {
      setDest({ ...label, lat: mapPin[0], lng: mapPin[1] })
      setStep('pickup')
    } else {
      setPickup({ name: label.address ? `${label.name}, ${label.address}` : label.name, lat: mapPin[0], lng: mapPin[1] })
      setStep('summary')
    }
    setMapMode(false)
    setMapPin(null)
    setPinLabel(null)
  }

  const useMyLocation = () => {
    if (!navigator.geolocation) return
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        const { latitude, longitude } = pos.coords
        setPickup({ name: 'Current location', lat: latitude, lng: longitude })
        reverseMut.mutate(
          { lat: latitude, lng: longitude },
          {
            onSuccess: (label) => {
              if (label.name !== 'Picked location') {
                setPickup({ name: label.name, lat: latitude, lng: longitude })
              }
            },
          }
        )
        setStep('summary')
      },
      () => { /* permission denied — leave the user on manual entry */ }
    )
  }

  const commitManual = () => {
    const text = manualText.trim()
    if (!text) return
    if (step === 'destination') {
      setDest({ name: text, address: '', lat: null, lng: null })
      setStep('pickup')
    } else {
      setPickup({ name: text, lat: null, lng: null })
      setStep('summary')
    }
    setManualText('')
  }

  const stepTitles: Record<Step, string> = {
    destination: 'Where to?',
    pickup: 'Pickup location',
    summary: 'Trip summary',
  }

  const activeStepIndex = step === 'destination' ? 0 : step === 'pickup' ? 1 : 2

  return (
    // A normal page (not a pop-up): it scrolls with the layout, whose bottom
    // padding already clears the bottom navigation bar, so "Book Ride Now" is
    // never covered.
    <div data-testid="book-ride-page" className="mx-auto lg:mx-0 w-full max-w-3xl">
      <div className="mb-4 flex items-center gap-3">
        <button
          type="button"
          onClick={onClose}
          aria-label="Close"
          className="shrink-0 rounded-full border border-[#E5E9E7] bg-white p-2.5 text-[#17201B] transition hover:border-[#087F3F]/40 hover:text-[#087F3F]"
        >
          <ArrowLeft className="h-5 w-5" aria-hidden="true" />
        </button>
        <div className="min-w-0">
          <h1 className="text-2xl lg:text-3xl font-bold text-[#17201B]">Book a Ride</h1>
          <p className="text-sm text-[#56615B]">Where to, where from, then your vehicle and payment.</p>
        </div>
      </div>

      <section aria-label={stepTitles[step]} className="bg-white rounded-2xl border border-[#E5E9E7] pt-4">
        {/* Header */}
        <div className="flex items-center justify-between px-5 pb-2">
          <div className="flex items-center gap-2">
            {step !== 'destination' && !pointsLocked && (
              <button
                onClick={() => {
                  setStep(step === 'pickup' ? 'destination' : 'pickup')
                  setMapMode(false)
                  setMapPin(null)
                }}
                aria-label="Back"
                className="p-2 -ml-1 rounded-full hover:bg-[#E9F7EF] transition"
              >
                <ChevronLeft className="w-5 h-5 text-[#68736D]" aria-hidden="true" />
              </button>
            )}
            <div className="w-8 h-8 rounded-full bg-[#E9F7EF] flex items-center justify-center">
              <SelectedVehicleIcon className="w-4 h-4 text-[#087F3F]" aria-hidden="true" />
            </div>
            <h2 className="font-semibold text-[#17201B]">{stepTitles[step]}</h2>
          </div>
        </div>

        {/* Step indicator */}
        <div className="px-5 pb-3 flex items-center gap-2">
          {['Destination', 'Pickup', 'Trip'].map((label, i) => (
            <div key={label} className="flex items-center gap-2">
              <span
                className={cn(
                  'w-5 h-5 rounded-full text-[10px] font-semibold flex items-center justify-center transition',
                  i < activeStepIndex
                    ? 'bg-[#087F3F] text-white'
                    : i === activeStepIndex
                      ? 'bg-[#087F3F] text-white'
                      : 'bg-[#E5E9E7] text-[#9CA3AF]'
                )}
              >
                {i < activeStepIndex ? <CheckCircle2 className="w-3 h-3" /> : i + 1}
              </span>
              <span className={cn('text-[11px]', i === activeStepIndex ? 'text-[#087F3F] font-medium' : 'text-[#9CA3AF]')}>{label}</span>
              {i < 2 && <span className="w-4 h-px bg-[#E5E9E7]" />}
            </div>
          ))}
        </div>

        <div className="px-5 pb-6 space-y-4">
          {/* ─────────── Destination / Pickup selection step ─────────── */}
          {step !== 'summary' && !mapMode && (
            <>
              {/* Search box */}
              <div className="relative">
                <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[#9CA3AF]" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder={step === 'destination' ? 'Search destination, hotel, resort, barangay…' : 'Search pickup point…'}
                  className="w-full pl-10 pr-4 py-3 bg-white border border-[#E5E9E7] rounded-xl text-sm text-[#17201B] placeholder-[#9CA3AF] focus:ring-2 focus:ring-[#087F3F]/20 focus:border-[#087F3F] outline-none transition"
                />
              </div>

              {/* Current suggested destination (from place page) */}
              {step === 'destination' && dest?.name && (
                <button
                  onClick={() => chooseResult({ id: null, type: 'custom', name: dest.name, address: dest.address, lat: dest.lat ?? 0, lng: dest.lng ?? 0 })}
                  className="w-full flex items-center gap-3 px-4 py-3 bg-[#E9F7EF] border border-[#087F3F]/30 rounded-xl text-sm text-left hover:border-[#087F3F] transition"
                >
                  <MapPin className="w-4 h-4 text-[#087F3F] shrink-0" />
                  <span className="text-[#17201B] flex-1">{dest.name}</span>
                  <ArrowRight className="w-4 h-4 text-[#087F3F]" />
                </button>
              )}

              {/* Recent destinations */}
              {step === 'destination' && recent.length > 0 && !searchQuery.trim() && (
                <div>
                  <p className="text-xs text-[#68736D] mb-1.5">Recent destinations</p>
                  <div className="space-y-1.5">
                    {recent.map((r) => (
                      <button
                        key={r.name}
                        onClick={() => chooseResult({ id: null, type: 'custom', name: r.name, address: r.address, lat: r.lat, lng: r.lng })}
                        className="w-full flex items-center gap-3 px-4 py-2.5 bg-white border border-[#E5E9E7] rounded-xl text-sm text-left hover:border-[#087F3F]/40 transition"
                      >
                        <RotateCcw className="w-3.5 h-3.5 text-[#9CA3AF] shrink-0" />
                        <span className="text-[#17201B] flex-1 truncate">{r.name}</span>
                        {r.address && <span className="text-[11px] text-[#9CA3AF] truncate max-w-[40%]">{r.address}</span>}
                      </button>
                    ))}
                  </div>
                </div>
              )}

              {/* Search results */}
              {searchQuery.trim() && (
                <div>
                  {locations.isLoading ? (
                    <div className="flex items-center gap-2 text-sm text-[#9CA3AF] py-3">
                      <Loader2 className="w-4 h-4 animate-spin" /> Searching…
                    </div>
                  ) : locations.data?.length ? (
                    <div className="space-y-1.5">
                      {locations.data.map((result, i) => (
                        <button
                          key={`${result.type}-${result.id}-${result.name}-${i}`}
                          onClick={() => chooseResult(result)}
                          className="w-full flex items-center gap-3 px-4 py-2.5 bg-white border border-[#E5E9E7] rounded-xl text-sm text-left hover:border-[#087F3F]/40 transition"
                        >
                          <MapPin className="w-4 h-4 text-[#087F3F] shrink-0" />
                          <span className="flex-1 min-w-0">
                            <span className="block text-[#17201B] truncate">{result.name}</span>
                            {result.address && <span className="block text-[11px] text-[#9CA3AF] truncate">{result.address}</span>}
                          </span>
                          <span className="text-[10px] uppercase tracking-wide text-[#9CA3AF] border border-[#E5E9E7] rounded px-1.5 py-0.5">
                            {result.type}
                          </span>
                        </button>
                      ))}
                    </div>
                  ) : (
                    !locations.isLoading && (
                      <p className="text-sm text-[#9CA3AF] py-3">No matches found. Use the map or enter it manually below.</p>
                    )
                  )}
                </div>
              )}

              {/* Manual entry */}
              {!searchQuery.trim() || !locations.data?.length ? (
                <div className="pt-2 border-t border-[#E5E9E7]">
                  <p className="text-xs text-[#68736D] mb-1.5">Or enter an address</p>
                  <div className="relative">
                    <MapPin className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[#9CA3AF]" />
                    <input
                      type="text"
                      value={manualText}
                      onChange={(e) => setManualText(e.target.value)}
                      placeholder="Type an address…"
                      className="w-full pl-10 pr-4 py-3 bg-white border border-[#E5E9E7] rounded-xl text-sm text-[#17201B] placeholder-[#9CA3AF] focus:ring-2 focus:ring-[#087F3F]/20 focus:border-[#087F3F] outline-none transition"
                    />
                  </div>
                  <button
                    onClick={commitManual}
                    disabled={!manualText.trim()}
                    className="mt-2 w-full py-2 text-xs font-medium text-[#087F3F] hover:text-[#056B35] transition disabled:text-[#9CA3AF] disabled:cursor-not-allowed text-center"
                  >
                    Use this address
                  </button>
                </div>
              ) : null}

              {/* Map pin + (pickup only) current location */}
              <div className="flex flex-col gap-2 pt-1">
                <button
                  onClick={openMap}
                  className="w-full flex items-center justify-center gap-2 py-2.5 bg-white border border-[#E5E9E7] rounded-xl text-sm font-medium text-[#17201B] hover:border-[#087F3F]/50 transition"
                >
                  <Navigation className="w-4 h-4 text-[#087F3F]" /> Pick on map
                </button>
                {step === 'pickup' && (
                  <button
                    onClick={useMyLocation}
                    className="w-full flex items-center justify-center gap-2 py-2.5 bg-white border border-[#E5E9E7] rounded-xl text-sm font-medium text-[#17201B] hover:border-[#087F3F]/50 transition"
                  >
                    <Crosshair className="w-4 h-4 text-[#087F3F]" /> Use current location
                  </button>
                )}
              </div>
            </>
          )}

          {/* ─────────── Map pin mode ─────────── */}
          {step !== 'summary' && mapMode && (
            <>
              <PinMap center={mapPin ?? FALLBACK_CENTER} marker={mapPin} onPick={onMapPick} />
              <div className="bg-[#E9F7EF] border border-[#087F3F]/20 rounded-xl p-3">
                <p className="text-xs text-[#68736D] mb-0.5">Selected location</p>
                <p className="text-sm font-medium text-[#17201B]">
                  {reverseMut.isPending ? 'Resolving…' : pinLabel?.name ?? 'Tap the map to pin a location'}
                </p>
                {reverseMut.isPending ? null : pinLabel?.name === 'Picked location' ? (
                  <p className="text-[11px] text-[#68736D] mt-0.5">This point is not near a registered place.</p>
                ) : (
                  pinLabel?.address && <p className="text-[11px] text-[#68736D] mt-0.5">{pinLabel.address}</p>
                )}
              </div>
              <button
                onClick={confirmPinned}
                disabled={!mapPin}
                className="w-full flex items-center justify-center gap-2 py-3 rounded-xl font-semibold text-sm transition disabled:bg-[#E5E9E7] disabled:text-[#9CA3AF] disabled:cursor-not-allowed bg-[#087F3F] text-white hover:bg-[#056B35]"
              >
                Confirm location
              </button>
              <button
                onClick={() => setMapMode(false)}
                className="w-full py-2 text-xs font-medium text-[#68736D] hover:text-[#17201B] transition text-center"
              >
                Cancel
              </button>
            </>
          )}

          {/* ─────────── Summary step ─────────── */}
          {step === 'summary' && (
            <>
              {/* Route summary */}
              <div className="flex items-center gap-3 bg-white border border-[#E5E9E7] rounded-xl p-4">
                <div className="flex flex-col items-center gap-1">
                  <div className="w-3 h-3 bg-[#087F3F] rounded-full" />
                  <div className="w-0.5 h-6 bg-[#E5E9E7]" />
                  <div className="w-3 h-3 bg-[#F4B400] rounded-full" />
                </div>
                <div className="flex-1 space-y-3">
                  <div>
                    <p className="text-xs text-[#68736D] uppercase tracking-wider">Pickup</p>
                    <p className="text-sm text-[#17201B]">{pickup?.name || '—'}</p>
                  </div>
                  <div>
                    <p className="text-xs text-[#68736D] uppercase tracking-wider">Destination</p>
                    <p className="text-sm text-[#17201B]">{dest?.name}{dest?.address ? ` · ${dest.address}` : ''}</p>
                  </div>
                </div>
              </div>

              {/* Missing coordinate hint */}
              {!hasDest || !hasPickup ? (
                <p className="text-[11px] text-red-500">
                  {!hasDest ? 'Destination needs a map pin' : ''}
                  {!hasDest && !hasPickup ? ' and ' : ''}
                  {!hasPickup ? 'pickup needs a map pin or your current location' : ''} — go back and pick it on the map.
                </p>
              ) : null}

              {/* Route preview */}
              {hasDest && hasPickup && routeQuery.data && (
                <div className="overflow-hidden bg-white border border-[#E5E9E7] rounded-xl">
                  <RoutePreview
                    route={routeQuery.data}
                    pickup={{ lat: pickup?.lat ?? 0, lng: pickup?.lng ?? 0 }}
                    destination={{ lat: dest?.lat ?? 0, lng: dest?.lng ?? 0 }}
                  />
                  <div className="flex items-center justify-between px-3 py-2 border-t border-[#E5E9E7]">
                    <span className="text-[11px] text-[#68736D]">
                      {routeQuery.data.source === 'osrm' ? 'Street route' : 'Approximate route'}
                    </span>
                    <span className="text-xs font-medium text-[#17201B]">
                      {routeQuery.data.distance_km.toFixed(1)} km • {routeQuery.data.duration_min} min
                    </span>
                  </div>
                </div>
              )}

              {/* Vehicle selection */}
              <div>
                <p className="text-sm font-bold text-[#17201B] mb-2">Choose a ride</p>
                {availability && bookableVehicles.length === 0 && (
                  <p className="rounded-2xl bg-[#FFF8E6] px-3 py-3 text-sm text-[#7C4A03]" role="status">
                    No ride-hailing vehicles are registered yet. Please try again later.
                  </p>
                )}
                <div className="space-y-2" role="radiogroup" aria-label="Vehicle">
                  {bookableVehicles.map((v) => {
                    const Icon = v.icon
                    const fare = estimate?.fares?.[v.type]
                    const selected = vehicleType === v.type
                    return (
                      <button
                        key={v.type}
                        type="button"
                        role="radio"
                        aria-checked={selected}
                        aria-label={v.name}
                        onClick={() => setVehicleType(v.type)}
                        className={cn(
                          'relative flex w-full items-center gap-3 rounded-2xl border-2 px-3 py-3 text-left transition',
                          selected ? 'border-[#087F3F] bg-[#F3FAF6]' : 'border-[#E5E9E7] bg-[#fff] hover:border-[#087F3F]/40',
                        )}
                      >
                        <span className={cn('flex h-12 w-14 shrink-0 items-center justify-center rounded-xl', selected ? 'bg-[#087F3F] text-white' : 'bg-[#E9F7EF] text-[#087F3F]')}>
                          <Icon className="h-6 w-6" aria-hidden="true" />
                        </span>
                        <span className="min-w-0 flex-1">
                          <span className="block text-sm font-bold text-[#17201B]">{v.name}</span>
                          <span className="block text-xs text-[#56615B]">
                            {fare?.duration_min ? `${fare.duration_min} min • ` : ''}{v.pax} {v.pax === 1 ? 'passenger' : 'pax'}
                            {vehicleInfo(v.type) && ` • ${vehicleInfo(v.type)!.riders_online ? `${vehicleInfo(v.type)!.riders_online} online` : 'none online now'}`}
                          </span>
                        </span>
                        <span className="shrink-0 text-base font-extrabold text-[#17201B]">{fare ? formatCurrency(fare.fare) : '—'}</span>
                        {selected && (
                          <span className="absolute -right-1.5 -top-1.5 flex h-6 w-6 items-center justify-center rounded-full bg-[#087F3F] text-white ring-2 ring-white">
                            <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                          </span>
                        )}
                      </button>
                    )
                  })}
                </div>
              </div>

              {/* Payment method */}
              <div className="rounded-2xl border border-[#E5E9E7] p-3">
                <p className="text-xs font-semibold text-[#56615B] mb-2">Pay with</p>
                <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Payment method">
                  {paymentMethods.map((m) => (
                    <button
                      key={m}
                      type="button"
                      role="radio"
                      aria-checked={paymentMethod === m}
                      onClick={() => setPaymentMethod(m)}
                      className={cn(
                        'h-9 px-4 rounded-full border text-xs font-semibold transition',
                        paymentMethod === m
                          ? 'border-[#087F3F] bg-[#087F3F] text-white'
                          : 'border-[#E5E9E7] bg-[#fff] text-[#56615B] hover:border-[#087F3F]/40'
                      )}
                    >
                      {PAYMENT_LABELS[m] ?? m}
                    </button>
                  ))}
                </div>
                <p className="mt-2 text-xs text-[#56615B]">{PAYMENT_HINTS[paymentMethod] ?? ''}</p>
              </div>

              {/* Fare breakdown */}
              {estimate && currentFare ? (
                <div className="bg-white border border-[#E5E9E7] rounded-xl p-4 space-y-1.5">
                  <div className="flex justify-between text-xs text-[#68736D]">
                    <span>Base fare</span>
                    <span>{formatCurrency(currentFare.base_fare)}</span>
                  </div>
                  <div className="flex justify-between text-xs text-[#68736D]">
                    <span>Distance ({estimate.distance_text})</span>
                    <span>{formatCurrency(currentFare.distance_fare)}</span>
                  </div>
                  {estimate.service_fee > 0 && (
                    <div className="flex justify-between text-xs text-[#68736D]">
                      <span>Service fee</span>
                      <span>{formatCurrency(estimate.service_fee)}</span>
                    </div>
                  )}
                  <div className="h-px bg-[#E5E9E7]" />
                  <div className="flex justify-between items-center">
                    <span className="text-xs font-medium text-[#68736D]">Total fare</span>
                    <span className={owedFees.total > 0 ? 'text-sm font-semibold text-[#17201B]' : 'text-lg font-bold text-[#17201B]'}>{formatCurrency(currentFare.total_fare)}</span>
                  </div>
                  {/* 2026-11-23: an owed cancellation fee is added to this ride's payment. */}
                  {owedFees.total > 0 && (
                    <>
                      <OwedFeeLines fees={owedFees.fees} />
                      <div className="flex justify-between items-center" data-testid="ride-total-to-pay">
                        <span className="text-xs font-medium text-[#68736D]">Total to pay</span>
                        <span className="text-lg font-bold text-[#17201B]">{formatCurrency(Number(currentFare.total_fare) + owedFees.total)}</span>
                      </div>
                      <p className="text-[11px] text-[#8A5A00]">
                        {paymentMethod === 'cash' ? 'Give the fee to your driver in cash with the fare.' : 'The fee is included when you pay online at the drop-off.'} It goes to the driver who accepted your cancelled ride.
                      </p>
                    </>
                  )}
                  <div className="flex items-center justify-between text-xs text-[#9CA3AF]">
                    <span>{estimate.distance_text} • {estimate.duration_text}</span>
                    {estimate.service_fee > 0 && <span>Service fee not included in billed total</span>}
                  </div>
                </div>
              ) : !hasDest || !hasPickup ? null : (
                <div className="flex items-center gap-2 text-sm text-[#9CA3AF] py-2">
                  <Loader2 className="w-4 h-4 animate-spin" /> Estimating fare…
                </div>
              )}

              {bookingNotice && (
                <p role="alert" className="rounded-xl bg-[#FFF7E6] px-3 py-2 text-sm text-[#8A5A00]">
                  {bookingNotice}
                  {activeRideUrl && (
                    <button
                      type="button"
                      onClick={() => navigate(activeRideUrl, { replace: true })}
                      className="ml-1 font-semibold text-[#087F3F] underline"
                    >
                      View your ride
                    </button>
                  )}
                </p>
              )}
              <button
                onClick={() => { setBookingNotice(null); requestRideMutation.mutate() }}
                disabled={!canBook || activeRideUrl != null}
                className={cn(
                  'w-full h-14 rounded-full font-bold text-base transition flex items-center justify-center gap-2 shadow-md',
                  canBook
                    ? 'bg-[#087F3F] text-white hover:bg-[#056B35]'
                    : 'bg-[#E5E9E7] text-[#9CA3AF] cursor-not-allowed shadow-none'
                )}
              >
                {requestRideMutation.isPending ? (
                  <><Loader2 className="w-5 h-5 animate-spin" /> Booking…</>
                ) : (
                  <>Book Ride Now{currentFare ? ` · ${formatCurrency(Number(currentFare.total_fare) + owedFees.total)}` : ''}</>
                )}
              </button>
              <p className="text-xs text-[#9CA3AF] text-center">Ride managed by Tourism Office transportation</p>
            </>
          )}
        </div>
      </section>
    </div>
  )
}
