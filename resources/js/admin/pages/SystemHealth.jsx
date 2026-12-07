import { router } from '@inertiajs/react'
import { formatDate } from '../utils/format.js'

export default function SystemHealth({ database, queue, pending, failed, checkedAt }) {
  const checks = [
    ['Application', 'Responding'],
    ['Database', database ? 'Connected' : 'Unavailable'],
    ['Queue driver', queue],
    ['Pending database jobs', pending ?? 'Unavailable for this driver'],
    ['Failed job records', failed ?? 'Unavailable'],
    ['Queue worker heartbeat', 'No heartbeat configured'],
    ['Scheduler heartbeat', 'No heartbeat configured'],
  ]

  return <section className="sa-panel">
    <header className="sa-panel__header">
      <div>
        <h2 className="sa-panel__title">System checks</h2>
        <p className="sa-panel__subtitle">Checked {formatDate(checkedAt, { withTime: true })}</p>
      </div>
      <button className="sa-button sa-button--ghost" type="button" onClick={() => router.reload()}>Refresh</button>
    </header>
    <dl className="sa-panel__body sa-kv">
      {checks.map(([label, value]) => <div className="sa-kv__item" key={label}>
        <dt className="sa-kv__label">{label}</dt><dd className="sa-kv__value">{value}</dd>
      </div>)}
    </dl>
  </section>
}
