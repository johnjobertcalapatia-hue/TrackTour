import { useQuery } from '@tanstack/react-query'
import { MessageSquare } from 'lucide-react'
import { Link, useLocation } from 'react-router-dom'
import { useAuthStore } from '@/features/auth/services/auth-store'
import type { TouristConversationSummary } from '@/features/tourist/pages/TouristMessages'
import { get } from '@/shared/services/api'

export default function TouristChatFab() {
  const user = useAuthStore((state) => state.user)
  const { pathname } = useLocation()
  const onMessagesPage = pathname === '/tourist/messages' || pathname.startsWith('/tourist/messages/')
  const isTourist = user?.role === 'tourist'

  const { data: conversations } = useQuery({
    queryKey: ['tourist-chats'],
    queryFn: () => get<TouristConversationSummary[]>('/tourist/chats'),
    enabled: isTourist,
    refetchInterval: 20_000,
  })

  if (!isTourist || onMessagesPage) return null

  const unread = Array.isArray(conversations)
    ? conversations.reduce((total, conversation) => total + conversation.unread, 0)
    : 0

  return (
    <Link
      to="/tourist/messages"
      aria-label={unread > 0 ? `Messages, ${unread} unread` : 'Messages'}
      title="Messages"
      style={{ bottom: 'calc(var(--tourist-bottom-nav-space) + 1rem)' }}
      className="fixed right-4 z-[1999] flex h-14 w-14 items-center justify-center rounded-full bg-[#087F3F] text-white shadow-lg ring-1 ring-white/80 transition hover:bg-[#056B35] hover:shadow-xl focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F3F] lg:bottom-6"
    >
      <MessageSquare className="h-6 w-6" aria-hidden="true" />
      {unread > 0 && (
        <span
          aria-hidden="true"
          className="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-[#DC2626] px-1 text-[10px] font-bold text-white"
        >
          {unread > 99 ? '99+' : unread}
        </span>
      )}
    </Link>
  )
}
