import { useCallback, useState } from 'react'
import api from '../../api/client.js'
import { usePoll } from '../../lib/usePoll.js'

const descriptions = {
  handover: 'Bot paused for agent',
  sending: 'Bot responding',
  waiting: 'Bot waiting for reply',
  delayed: 'Bot response scheduled',
  active: 'Bot active',
}

export default function AutomationChatStatus({ conversationId }) {
  const [status, setStatus] = useState(null)
  const read = useCallback(async signal => {
    const response = await api.get('/api/app/conversations/' + conversationId + '/automation', { signal, cache: false })
    if (!signal.aborted) setStatus(response.data.status)
  }, [conversationId])
  usePoll(read, 25000, { enabled: Boolean(conversationId) })

  return descriptions[status] ? <span className="inbox-presence" role="status">{descriptions[status]}</span> : null
}
