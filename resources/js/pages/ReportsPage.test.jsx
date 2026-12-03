// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import api, { getCachedApiResponse } from '../api/client.js'
import ReportsPage, { comparisonLabel, csvValue, presetRange } from './ReportsPage.jsx'

vi.mock('../api/client.js', () => ({
  default: { get: vi.fn() },
  getCachedApiResponse: vi.fn(() => null),
}))

vi.mock('recharts', () => {
  const Box = ({ children }) => <div data-testid="chart">{children}</div>
  const Nothing = () => null
  return {
    Bar: Nothing,
    BarChart: Box,
    CartesianGrid: Nothing,
    Cell: Nothing,
    Legend: Nothing,
    Pie: Box,
    PieChart: Box,
    ResponsiveContainer: Box,
    Tooltip: Nothing,
    XAxis: Nothing,
    YAxis: Nothing,
  }
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

const report = {
  data: {
    range: { from: '2026-11-01', to: '2026-11-30' },
    summary: { conversations: 12, messages: 40, inbound: 18, outbound: 22 },
    comparisons: {
      conversations: { current: 12, previous: 10, percent: 20, direction: 'up' },
      messages: { current: 40, previous: 0, percent: null, direction: null },
      inbound: { current: 18, previous: 9, percent: 100, direction: 'up' },
      outbound: { current: 22, previous: 22, percent: 0, direction: 'flat' },
    },
    delivery: { rate: 75, failure_rate: 10, eligible: 20, delivered: 15, read: 2, failed: 2 },
    statuses: {
      sent: { count: 3, percent: 13.6 },
      delivered: { count: 15, percent: 68.2 },
      read: { count: 2, percent: 9.1 },
      failed: { count: 2, percent: 9.1 },
      pending: { count: 0, percent: 0 },
    },
    trend: [{ date: '2026-11-30', messages: 4, conversations: 2, failed: 1 }],
    agents: [{ user_id: 1, name: 'Asha Sharma', assigned: 5, active_conversations: 2, closed: 3, replies: 9 }],
    activity: [{
      id: 1,
      status: 'sent',
      recipient: 'Parent One',
      template_name: 'admission_enquiry',
      at: new Date().toISOString(),
    }],
  },
}

it('formats preset ranges and comparison data without inventing values', () => {
  const today = new Date(2026, 10, 30)
  expect(presetRange('yesterday', today)).toEqual({ from: '2026-11-29', to: '2026-11-29' })
  expect(presetRange('last7', today).from).toBe('2026-11-24')
  expect(presetRange('month', today).from).toBe('2026-11-01')
  expect(comparisonLabel({ percent: null, direction: null })).toBeNull()
  expect(comparisonLabel({ percent: 12.5, direction: 'up' })).toEqual({ direction: 'up', label: '12.5%' })
  expect(csvValue('Parent, One')).toBe('"Parent, One"')
})

it('renders real report data and applies preset date ranges', async () => {
  api.get.mockResolvedValue(report)

  render(<ReportsPage />)

  expect(await screen.findByText('Total Messages')).toBeTruthy()
  expect(screen.getByText('40')).toBeTruthy()
  expect(screen.getByText('75.0%')).toBeTruthy()
  expect(screen.getByText('10.0%')).toBeTruthy()
  expect(screen.getByText('Asha Sharma')).toBeTruthy()
  expect(screen.getByText(/admission_enquiry/)).toBeTruthy()
  expect(screen.getByText('68.2%')).toBeTruthy()
  expect(screen.getByText('20.0%')).toBeTruthy()

  await waitFor(() => expect(api.get).toHaveBeenCalledTimes(1))
  api.get.mockClear()

  fireEvent.click(screen.getByRole('button', { name: 'Last 7 Days' }))
  fireEvent.click(screen.getByRole('button', { name: 'Apply' }))

  await waitFor(() => expect(api.get).toHaveBeenCalledTimes(1))
  const params = api.get.mock.calls[0][1].params
  const from = new Date(`${params.from}T00:00:00`)
  const to = new Date(`${params.to}T00:00:00`)
  expect(Math.round((to - from) / 86400000)).toBe(6)
})

it('renders cached report data without a loading skeleton', () => {
  getCachedApiResponse.mockReturnValue({ data: report, isFresh: false })
  api.get.mockResolvedValue(report)

  render(<ReportsPage />)

  expect(screen.getByText('40')).toBeTruthy()
  expect(screen.queryByRole('status')).toBeNull()
})

it('keeps report metric cards visible and uses colored dot loaders while data is pending', () => {
  getCachedApiResponse.mockReturnValue(null)
  api.get.mockReturnValue(new Promise(() => {}))
  const { container } = render(<ReportsPage />)

  expect(container.querySelectorAll('.rp-summary-card')).toHaveLength(4)
  expect(container.querySelectorAll('.rp-performance-card')).toHaveLength(2)
  expect(screen.getAllByRole('status', { name: 'Loading count' })).toHaveLength(8)
  expect(container.querySelector('.rp-summary-card .count-dots').classList.contains('tone-green')).toBe(true)
  expect(container.querySelector('.rp-performance-card .count-dots').classList.contains('tone-success')).toBe(true)
})
