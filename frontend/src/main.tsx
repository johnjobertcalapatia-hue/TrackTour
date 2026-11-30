import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import App from '@/app/App'
import { removeExpiredLocalDrafts, scrubSensitiveLocalDrafts } from '@/shared/services/draft-storage'
import './index.css'

// Drafts saved by older versions could hold passwords: clean them at startup.
scrubSensitiveLocalDrafts()
// Sign-up drafts live in localStorage: drop any older than a week.
removeExpiredLocalDrafts()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
