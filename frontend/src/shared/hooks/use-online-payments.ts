import { useQuery } from '@tanstack/react-query'
import { get } from '@/shared/services/api'

/**
 * Is online payment (GCash / QR Ph through the gateway) available? The server
 * can switch it off (PAYMENTS_ONLINE_ENABLED=false, 2026-12-04); then the app
 * offers cash / pay-on-arrival only. Returns false only when the server says
 * so: while loading, or if the check fails, the choices stay as they were and
 * the server still refuses an online checkout.
 */
export function useOnlinePaymentsEnabled(): boolean {
  const { data } = useQuery({
    queryKey: ['payments', 'options'],
    queryFn: () => get<{ online_enabled: boolean }>('/payments/options'),
    staleTime: 5 * 60 * 1000,
    retry: 1,
  })
  return data?.online_enabled !== false
}
