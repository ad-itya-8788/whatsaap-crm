// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react'
import { expect, test, vi } from 'vitest'
import ChatsPage from './ChatsPage.jsx'
import api from '../api/client.js'
import { conversationVisibleToUser } from '../lib/realtimeChat.js'

const { viewer, toast, params } = vi.hoisted(() => ({
  viewer: { id: 42, role: 'viewer', permissions: { inbox: ['view'] }, module_access: ['inbox'] },
  toast: { error: vi.fn(), success: vi.fn() },
  params: new URLSearchParams('c=17'),
}))
vi.mock('../context/AuthContext.jsx', () => ({ useAuth: () => ({ user: viewer }) }))
vi.mock('../components/common/ToastProvider.jsx', () => ({ useToast: () => toast }))
vi.mock('../lib/navigation.js', () => ({ useSearchParams: () => [params, vi.fn()] }))
vi.mock('../lib/realtime.js', () => ({ subscribeToRealtime: () => () => {} }))
vi.mock('../components/common/MemberPresence.jsx', () => ({
  useMemberPresence: () => ({}), PresenceDot: () => null, presenceStatus: () => '',
}))
vi.mock('../components/chat/ChatComposer.jsx', () => ({
  default: () => <form aria-label="Message composer"><input aria-label="Message text" /><button>Send</button></form>,
}))
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn() },
  apiCacheScopeForUser: () => 'viewer-permission-test',
  getCachedApiResponse: () => null,
}))

test('Inbox View shows the selected chat and hides mutation controls', async () => {
  const conversation = { id: 17, contact: { name: 'Visible customer', phone: '+14155552671' }, status: 'open', assigned_agent_id: null }
  api.get.mockImplementation(async (url) => {
    if (url === '/api/app/conversations') return { data: { data: [conversation], current_page: 1, last_page: 1, total: 1 } }
    if (url.endsWith('/conversations/17')) return { data: conversation }
    if (url.endsWith('/messages')) return { data: { data: [
      { id: 1, conversation_id: 17, sender_type: 'customer', content_type: 'text', content_text: 'Visible history' },
    ] } }
    return { data: [] }
  })

  render(<ChatsPage />)

  expect(await screen.findByText('Visible history')).toBeTruthy()
  const thread = screen.getByRole('region', { name: 'Conversation' })
  expect(within(thread).getByText('Visible customer')).toBeTruthy()
  expect(within(thread).queryByRole('form', { name: 'Message composer' })).toBeNull()
  expect(within(thread).queryByRole('button', { name: 'Send' })).toBeNull()
  expect(within(thread).queryByRole('button', { name: 'Assign conversation' })).toBeNull()
  expect(within(thread).queryByRole('button', { name: 'Change conversation status' })).toBeNull()
  expect(within(thread).queryByRole('button', { name: 'Manage tags' })).toBeNull()
  fireEvent.click(screen.getByLabelText('More conversation filters'))
  expect(screen.getByRole('combobox', { name: 'Status' })).toBeTruthy()
  expect(screen.queryByRole('combobox', { name: 'Assignee' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'Assigned' })).toBeNull()
  expect(api.get).not.toHaveBeenCalledWith('/api/app/agents', expect.anything())
  expect(api.post).not.toHaveBeenCalled()
})

test('Inbox View accepts unassigned realtime updates from the current organization only', () => {
  const reader = { ...viewer, account_owner_id: 3 }
  expect(conversationVisibleToUser({ id: 8, owner_id: 3, assigned_agent_id: null }, reader)).toBe(true)
  expect(conversationVisibleToUser({ id: 9, owner_id: 4, assigned_agent_id: null }, reader)).toBe(false)
})
