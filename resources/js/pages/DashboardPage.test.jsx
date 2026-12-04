// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { expect, it, vi } from 'vitest'
import api, { getCachedApiResponse } from '../api/client.js'
import DashboardPage from './DashboardPage.jsx'

vi.mock('../api/client.js', () => ({
  default: { get: vi.fn() },
  getCachedApiResponse: vi.fn(),
}))
vi.mock('../context/AuthContext.jsx', () => ({
  useAuth: () => ({ user: { id: 1, name: 'Workspace Owner', role: 'owner' } }),
}))
vi.mock('@inertiajs/react', () => ({
  Link: ({ href, children }) => <a href={href}>{children}</a>,
}))
vi.mock('../lib/navigation.js', async () => {
  const { useState } = await import('react')
  return { useSearchParams: () => useState(new URLSearchParams()) }
})
vi.mock('recharts', async (importOriginal) => ({
  ...await importOriginal(),
  ResponsiveContainer: () => null,
}))

it('loads only the remaining dashboard widgets on mount and range changes', async () => {
  const responses = {
    '/api/app/whatsapp/account-information': { messaging_limit: { value: 2000 } },
    '/api/app/dashboard/overview': {
      queue: [{ conversationId: 1 }],
      replies: { team: [{ id: 1, name: 'Example Agent' }] },
      attention: { waiting: 3, unassigned: 2, failed: 1 },
      volume: { series: [{ date: '2026-01-01', inbound: 9, outbound: 12, failed: 1 }] },
    },
  }
  api.get.mockImplementation(async (url) => ({ data: responses[url] }))
  const { unmount } = render(<DashboardPage />)

  await waitFor(() => expect(api.get.mock.calls.map(([url]) => url)).toEqual([
    '/api/app/whatsapp/account-information',
    '/api/app/dashboard/overview',
  ]))

  fireEvent.click(screen.getByRole('button', { name: '30 Days' }))
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith(
    '/api/app/dashboard/overview',
    expect.objectContaining({ params: { days: 30 } }),
  ))
  expect(api.get).toHaveBeenCalledTimes(3)
  expect(getCachedApiResponse.mock.calls.map(([url]) => url)).not.toContain('/api/app/dashboard/campaigns')
  expect(screen.queryByRole('heading', { name: 'Recent activity' })).toBeNull()
  expect(screen.queryByText('Campaigns and automations')).toBeNull()
  expect(screen.queryByText('Broadcast read rate')).toBeNull()
  expect(screen.queryByText('Resolved conversations')).toBeNull()
  expect(screen.queryByRole('heading', { name: 'Team' })).toBeNull()
  expect(screen.queryByRole('heading', { name: 'Reply queue' })).toBeNull()
  expect(screen.queryByRole('heading', { name: 'WhatsApp messaging limit' })).toBeNull()
  const summary = screen.getByRole('region', { name: 'Dashboard summary' })
  expect(summary.children).toHaveLength(4)
  expect(within(summary).getByRole('link', { name: /3 waiting/i })).toBeTruthy()
  expect(within(summary).getByRole('link', { name: /2 unassigned/i })).toBeTruthy()
  expect(within(summary).getByRole('button', { name: /1 failed messages/i })).toBeTruthy()
  expect(summary.textContent).toContain('12 messages sent')
  expect(screen.getAllByText(/failed messages/i)).toHaveLength(1)
  const account = screen.getByRole('region', { name: 'Account Overview' })
  expect(within(account).getByText(new Intl.NumberFormat().format(2000))).toBeTruthy()
  unmount()
})
