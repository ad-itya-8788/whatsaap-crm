import { ArrowLeft, ArrowRight } from 'lucide-react'

export default function Pagination({ paginator, onPage, label = 'records' }) {
  if (!paginator) return null
  const { current_page: current = 1, last_page: last = 1, from, to, total } = paginator
  if (!total) return null

  return (
    <div className="sa-pagination">
      <span className="sa-pagination__summary">
        Showing <strong>{from ?? 0}</strong>–<strong>{to ?? 0}</strong> of <strong>{total}</strong> {label}
      </span>
      <div className="sa-pagination__controls page-controls">
        <button
          type="button"
          className="sa-button sa-button--ghost"
          onClick={() => onPage(current - 1)}
          disabled={current <= 1}
        >
          <ArrowLeft size={15} aria-hidden="true" />
          Previous
        </button>
        <span className="sa-pagination__page">Page {current} of {last}</span>
        <button
          type="button"
          className="sa-button sa-button--ghost"
          onClick={() => onPage(current + 1)}
          disabled={current >= last}
        >
          Next
          <ArrowRight size={15} aria-hidden="true" />
        </button>
      </div>
    </div>
  )
}
