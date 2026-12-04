// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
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
  api.get.mockImplementation(async (url) => ({
    data: url.endsWith('/activity') ? [] : {},
  }))
  const { unmount } = render(<DashboardPage />)

  await waitFor(() => expect(api.get.mock.calls.map(([url]) => url)).toEqual([
    '/api/app/whatsapp/account-information',
    '/api/app/dashboard/overview',
    '/api/app/dashboard/activity',
  ]))

  fireEvent.click(screen.getByRole('button', { name: '30 Days' }))
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith(
    '/api/app/dashboard/overview',
    expect.objectContaining({ params: { days: 30 } }),
  ))
  expect(api.get).toHaveBeenCalledTimes(4)
  expect(getCachedApiResponse.mock.calls.map(([url]) => url)).not.toContain('/api/app/dashboard/campaigns')
  expect(screen.queryByText('Campaigns and automations')).toBeNull()
  expect(screen.queryByText('Broadcast read rate')).toBeNull()
  expect(screen.queryByText('Resolved conversations')).toBeNull()
  unmount()
})
