const TONES = {
  good: ['active', 'connected', 'verified', 'ok', 'enabled', 'online', 'owner', 'open'],
  danger: ['suspended', 'inactive', 'error', 'failed', 'blocked', 'disabled', 'closed'],
  warning: ['pending', 'connecting', 'warning', 'degraded', 'attention'],
}

function toneFor(status) {
  const normalized = String(status || '').toLowerCase()
  if (TONES.good.includes(normalized)) return 'good'
  if (TONES.danger.includes(normalized)) return 'danger'
  if (TONES.warning.includes(normalized)) return 'warning'
  return 'neutral'
}

export default function StatusBadge({ status, label, tone }) {
  const resolvedTone = tone || toneFor(status)
  return (
    <span className={`sa-badge sa-badge--${resolvedTone}`}>
      <span className="sa-badge__dot" aria-hidden="true" />
      {label || status || 'Unknown'}
    </span>
  )
}
