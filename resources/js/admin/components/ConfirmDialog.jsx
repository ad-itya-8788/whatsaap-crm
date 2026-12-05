import { useEffect, useRef } from 'react'

export default function ConfirmDialog({
  open,
  title = 'Confirm action',
  message,
  confirmLabel = 'Confirm',
  cancelLabel = 'Cancel',
  tone = 'danger',
  busy = false,
  onConfirm,
  onCancel,
}) {
  const confirmRef = useRef(null)

  useEffect(() => {
    if (!open) return undefined
    const previous = document.activeElement
    confirmRef.current?.focus()
    const onKeyDown = (event) => {
      if (event.key === 'Escape') onCancel?.()
    }
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('keydown', onKeyDown)
      if (previous instanceof HTMLElement) previous.focus()
    }
  }, [open, onCancel])

  if (!open) return null

  return (
    <div className="sa-dialog-backdrop" role="presentation" onClick={onCancel}>
      <div
        className="sa-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="sa-dialog-title"
        onClick={(event) => event.stopPropagation()}
      >
        <h2 id="sa-dialog-title" className="sa-dialog__title">{title}</h2>
        <p className="sa-dialog__message">{message}</p>
        <div className="sa-dialog__actions">
          <button type="button" className="sa-button sa-button--ghost" onClick={onCancel} disabled={busy}>
            {cancelLabel}
          </button>
          <button
            ref={confirmRef}
            type="button"
            className={`sa-button sa-button--${tone}`}
            onClick={onConfirm}
            disabled={busy}
          >
            {busy ? 'Working…' : confirmLabel}
          </button>
        </div>
      </div>
    </div>
  )
}
