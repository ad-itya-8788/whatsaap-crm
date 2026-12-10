export default function PageControls({ label, page, lastPage, busy, onPrevious, onNext }) {
  return (
    <nav className="page-controls" aria-label={label}>
      <button type="button" className="button button-sm button-secondary" disabled={busy || !onPrevious} onClick={onPrevious}>Previous</button>
      <span aria-live="polite">Page {page}{lastPage ? ` of ${lastPage}` : ''}</span>
      <button type="button" className="button button-sm button-secondary" disabled={busy || !onNext} onClick={onNext}>Next</button>
    </nav>
  )
}
