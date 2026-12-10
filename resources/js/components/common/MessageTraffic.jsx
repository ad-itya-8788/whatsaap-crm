import { useEffect, useRef, useState } from 'react'
import Icon from './Icon.jsx'

const keyFor = (row) => `${row.kind}:${row.id}`
const visualLimit = 6
const terminal = (row) => ['failed', 'cancelled'].includes(row.bucket) || (row.bucket === 'sent' && Boolean(row.provider_id))
const labels = {
  processing: ['messages', 'Processing'],
  sent: ['check', 'API accepted'],
  failed: ['close', 'Failed'],
  cancelled: ['clock', 'Cancelled'],
}

function outcome(row) {
  if (row.bucket === 'sent') {
    return { delivered: 'Delivered', read: 'Read', replied: 'Replied' }[row.status] ?? labels.sent[1]
  }
  if (row.bucket === 'failed' && row.provider_id) return 'Delivery failed'
  if (row.bucket === 'failed' && row.status === 'pending') return 'API outcome unconfirmed'
  return labels[row.bucket]?.[1]
}

function reconcileFlights(previous, traffic, arrivals) {
  const known = new Map([...traffic.recent, ...traffic.processing, ...traffic.requested].map((row) => [keyFor(row), row]))
  const slots = previous.flatMap((flight) => {
    const next = known.get(flight.key)
    if (flight.row.bucket !== 'processing') {
      return next && !terminal(next) ? [] : [flight]
    }
    return next && (terminal(next) || next.bucket === 'processing') ? [{ ...flight, row: next }] : []
  })
  const add = (row) => {
    if (!row.phone || slots.length >= visualLimit) return
    const key = keyFor(row)
    if (slots.some((flight) => flight.key === key)) return
    let lane = 0
    while (slots.some((flight) => flight.lane === lane)) lane++
    slots.push({ key, row, lane, started: row.bucket === 'processing' })
  }
  traffic.processing.forEach(add)
  arrivals.forEach(add)
  return slots
}

export default function MessageTraffic({ data, onShowFailed }) {
  const traffic = data?.traffic
  const [flights, setFlights] = useState([])
  const [feed, setFeed] = useState([])
  const [failedLandings, setFailedLandings] = useState(0)
  const previous = useRef(new Map())
  const initialized = useRef(false)

  useEffect(() => {
    if (!traffic) return
    const rows = new Map([...traffic.recent, ...traffic.processing, ...traffic.requested].map((row) => [keyFor(row), row]))
    const arrivals = initialized.current ? [...rows.values()].filter((row) => {
      const old = previous.current.get(keyFor(row))
      return terminal(row) && (!old || old.bucket !== row.bucket || old.attempts !== row.attempts)
    }) : []
    initialized.current = true
    previous.current = rows
    setFlights((current) => reconcileFlights(current, traffic, arrivals))
    setFeed((current) => {
      const merged = new Map(current.map((row) => [keyFor(row), row]))
      for (const [key, row] of rows) {
        if (terminal(row)) merged.set(key, row)
        else merged.delete(key)
      }
      return [...merged.values()].sort((a, b) => String(b.activity_at).localeCompare(String(a.activity_at)) || b.id - a.id).slice(0, 24)
    })
  }, [traffic])

  const total = data?.summary.total ?? 0
  const accepted = traffic?.accepted ?? 0
  const percentage = total ? Math.round(100 * accepted / total) : 0
  const processing = data?.summary.processing ?? 0
  const counters = [
    ['Pending', data?.summary.pending],
    ['In flight', data?.summary.processing, 'processing'],
    ['Successful', traffic?.successful, 'sent'],
    ['Failed', data?.summary.failed, 'failed'],
    ['Cancelled', data?.summary.cancelled, 'cancelled'],
  ]
  const finish = (event, key, row) => {
    if (event.target !== event.currentTarget || !['mq-traffic-resolve', 'mq-traffic-drop-failed'].includes(event.animationName)) return
    if (row.bucket === 'failed') setFailedLandings((count) => count + 1)
    setFlights((current) => current.filter((flight) => flight.key !== key || flight.row.bucket === 'processing'))
  }

  return <section className="mq-panel mq-traffic" aria-labelledby="mq-traffic-title">
    <header className="mq-traffic-heading">
      <div><h2 id="mq-traffic-title">Live message traffic</h2><p>Recipient activity for the current queue filters</p></div>
      <span className={processing ? 'mq-traffic-live is-active' : 'mq-traffic-live'}>{!traffic ? 'Loading queue' : processing ? 'Processing messages' : 'Queue idle'}</span>
    </header>
    <dl className="mq-traffic-counts">{counters.map(([label, count, tone]) =>
      <div className={tone ? `mq-${tone}` : ''} key={label}>
        <dt>{label}</dt><dd><span key={count} className="mq-traffic-number">{count == null ? '—' : Number(count).toLocaleString()}</span></dd>
      </div>)}</dl>
    <div className="mq-traffic-stage">
      <div className="mq-traffic-node"><Icon name="messages" size={21} /> Queue</div>
      <div className="mq-traffic-lanes">
        {flights.map(({ key, row, lane, started }) => <div key={key} aria-hidden="true" data-tracking-id={key} className={`mq-traffic-flight mq-${row.bucket}`} style={{ '--lane': lane, '--arc': lane % 2 ? '6px' : '-8px', '--resolve-start': started ? '.7' : '0' }} onAnimationEnd={(event) => finish(event, key, row)}>
          <span className="mq-traffic-pill" title={row.error || outcome(row)}>
            <Icon name={labels[row.bucket][0]} size={14} /> <bdi>{row.phone}</bdi>
          </span>
          {row.bucket !== 'processing' && <small>{row.bucket === 'failed' ? row.error || outcome(row) : outcome(row)}</small>}
        </div>)}
        <button type="button" className="mq-traffic-failed-box" onClick={onShowFailed} aria-label="Filter queue to failed messages">
          <span key={failedLandings} className={failedLandings ? 'mq-traffic-failed-icon is-arriving' : 'mq-traffic-failed-icon'}><Icon name="close" size={16} /></span>
          <span>Failed messages</span><strong>{Number(data?.summary.failed ?? 0).toLocaleString()}</strong>
        </button>
        {!flights.length && <span className="mq-traffic-idle">{processing ? `${processing} processing` : 'Waiting for messages'}</span>}
      </div>
      <div className="mq-traffic-node"><Icon name="whatsapp" size={21} /> WhatsApp API</div>
    </div>
    <div className="mq-progress" role="progressbar" aria-label="Accepted by WhatsApp API" aria-valuenow={percentage}>
      <span style={{ width: `${percentage}%` }} />
    </div>
    <div className="mq-traffic-progress-copy"><span>{accepted.toLocaleString()} of {total.toLocaleString()} accepted by the API</span><strong>{percentage}%</strong></div>
    <div className="mq-traffic-feed" aria-label="Recent recipient activity">
      <h3>Recent recipient activity</h3>
      {!feed.length && <p>Accepted, failed, and cancelled messages will appear here.</p>}
      <ul>{feed.map((row) => <li key={keyFor(row)} data-tracking-id={keyFor(row)} className={`mq-${row.bucket}`}>
        <span className="mq-traffic-result"><Icon name={labels[row.bucket][0]} size={15} /></span>
        <div><strong>{row.recipient || 'Unnamed recipient'}</strong>{row.phone && <bdi>{row.phone}</bdi>}
          {row.error && row.bucket !== 'sent' && <small>{row.error}</small>}</div>
        <span className="mq-traffic-outcome">{outcome(row)}</span>
      </li>)}</ul>
    </div>
  </section>
}
