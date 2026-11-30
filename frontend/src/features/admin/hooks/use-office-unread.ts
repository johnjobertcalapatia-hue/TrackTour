import { useQuery } from '@tanstack/react-query'
import { get } from '@/shared/services/api'
import type { OfficePortal } from '@/features/admin/office-portal'

/**
 * Unread notifications in the signed-in officer's own inbox (GET
 * {portal}/notifications/unread-count). The key starts with
 * 'admin-notifications', so marking one or all read refreshes it with the list.
 */
export function useOfficeUnreadCount(portal: OfficePortal) {
  return useQuery({
    queryKey: ['admin-notifications', 'unread-count', portal.api],
    queryFn: () => get<{ count: number }>(`${portal.api}/notifications/unread-count`),
    staleTime: 60_000,
    select: (d) => d.count,
  })
}
