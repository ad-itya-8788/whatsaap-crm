// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import api from '../api/client.js'
import WorkspacePage from './WorkspacePage.jsx'

const { navigation, toast } = vi.hoisted(() => {
  const params = new URLSearchParams('tab=tags')
  const setSearchParams = vi.fn((next) => {
    Array.from(params.keys()).forEach((key) => params.delete(key))
    Object.entries(next).forEach(([key, value]) => params.set(key, value))
  })
  return {
    navigation: { params, setSearchParams },
    toast: { success: vi.fn(), error: vi.fn() },
  }
})

vi.mock('../lib/navigation.js', () => ({ useSearchParams: () => [navigation.params, navigation.setSearchParams] }))
vi.mock('../api/client.js', () => ({
  default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  getCachedApiResponse: vi.fn(() => null),
}))
vi.mock('../components/common/ToastProvider.jsx', () => ({ useToast: () => toast }))
vi.mock('../components/common/ConfirmDialog.jsx', () => ({
  default: ({ open, onConfirm, title }) => open ? <button type="button" onClick={onConfirm}>{title || 'Confirm delete'}</button> : null,
}))
vi.mock('../components/chat/InteractiveBuilder.jsx', () => ({ default: ({ open }) => open ? <div>Interactive builder</div> : null }))
vi.mock('../components/chat/InteractivePreview.jsx', () => ({ default: () => <div>Interactive preview</div> }))

const tags = [
  { id: 1, name: 'Student', color: '#3b82f6', contacts_count: 4, created_at: '2026-11-20T10:00:00Z' },
  { id: 2, name: 'Priority', color: '#ef4444', contacts_count: 2, created_at: '2026-11-22T10:00:00Z' },
]

const replies = [
  { id: 1, title: 'Admission enquiry', body: 'Tell me about admissions.', kind: 'text', is_global: true, created_at: '2026-11-18T10:00:00Z' },
  { id: 2, title: 'Fee menu', body: 'Choose a fee option', kind: 'interactive', is_global: false, interactive_payload: { body: 'Choose a fee option' }, created_at: '2026-11-23T10:00:00Z' },
]

const summary = { totalTags: 2, taggedContacts: 7, quickReplies: 2 }

beforeEach(() => {
  Array.from(navigation.params.keys()).forEach((key) => navigation.params.delete(key))
  navigation.params.set('tab', 'tags')
  api.get.mockImplementation((url) => {
    if (url === '/api/app/tags') return Promise.resolve({ data: tags })
    if (url === '/api/app/quick-replies') return Promise.resolve({ data: replies })
    if (url === '/api/app/workspace/summary') return Promise.resolve({ data: summary })
    return Promise.resolve({ data: [] })
  })
  api.post.mockResolvedValue({ data: {} })
  api.patch.mockResolvedValue({ data: {} })
  api.delete.mockResolvedValue({ data: {} })
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

it('renders real summary counts and filters tags with search', async () => {
  render(<WorkspacePage />)

  expect(await screen.findByRole('heading', { name: /Tags & Quick Replies/ })).toBeTruthy()
  expect(screen.getByText('Total Tags')).toBeTruthy()
  expect(screen.getByText('Tagged Contacts')).toBeTruthy()
  await waitFor(() => expect(api.get).toHaveBeenCalledWith(
    '/api/app/workspace/summary',
    expect.objectContaining({ signal: expect.any(AbortSignal) }),
  ))

  const summaryCard = screen.getByText('Tagged Contacts').closest('.wf-summary-card')
  expect(summaryCard.textContent).toContain('7')

  fireEvent.change(screen.getByLabelText('Search tags'), { target: { value: 'priority' } })
  expect(screen.queryByText('Student')).toBeNull()
  expect(screen.getByText('Priority')).toBeTruthy()
})

it('shows colored dot loaders in workspace count slots while data is pending', () => {
  api.get.mockReturnValue(new Promise(() => {}))
  const { container } = render(<WorkspacePage />)

  expect(container.querySelectorAll('.wf-summary-card')).toHaveLength(3)
  expect(container.querySelectorAll('.wf-summary-card .count-dots')).toHaveLength(3)
  expect(container.querySelector('.wf-summary-card .count-dots').classList.contains('tone-blue')).toBe(true)
})

it('creates a tag through a modal and only notifies once', async () => {
  render(<WorkspacePage />)
  await screen.findByText('Priority')

  fireEvent.click(screen.getAllByRole('button', { name: 'New Tag' })[0])
  fireEvent.change(screen.getByLabelText('Tag name'), { target: { value: 'Alumni' } })
  fireEvent.click(screen.getByRole('button', { name: 'Violet' }))
  fireEvent.click(screen.getByRole('button', { name: 'Create tag' }))

  await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/app/tags', { name: 'Alumni', color: '#8b5cf6' }))
  await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Tag created.'))
  expect(toast.success).toHaveBeenCalledTimes(1)
  expect(screen.queryByText('Tag created.')).toBeNull()
})

it('asks for confirmation before deleting a tag', async () => {
  render(<WorkspacePage />)
  await screen.findByText('Priority')

  fireEvent.click(screen.getByRole('button', { name: 'Delete Student' }))
  fireEvent.click(await screen.findByRole('button', { name: 'Delete tag?' }))

  await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/api/app/tags/1'))
  await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Tag deleted.'))
})

it('renders quick reply shortcuts', async () => {
  navigation.params.set('tab', 'quick-replies')
  render(<WorkspacePage />)

  expect(await screen.findByText('Admission enquiry')).toBeTruthy()
  expect(screen.getByText('Tell me about admissions.')).toBeTruthy()
  expect(screen.getByText('Shared')).toBeTruthy()
})
