export default function StatCard({ label, value, hint, icon: Icon, tone = 'neutral', footer }) {
  return (
    <div className={`sa-stat sa-stat--${tone}`}>
      <div className="sa-stat__head">
        <span className="sa-stat__label">{label}</span>
        {Icon ? (
          <span className="sa-stat__icon" aria-hidden="true">
            <Icon size={18} />
          </span>
        ) : null}
      </div>
      <div className="sa-stat__value">{value}</div>
      {hint ? <div className="sa-stat__hint">{hint}</div> : null}
      {footer ? <div className="sa-stat__footer">{footer}</div> : null}
    </div>
  )
}
