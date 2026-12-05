export default function DataTable({
  columns,
  rows = [],
  rowKey = (row) => row.id,
  loading = false,
  error = null,
  emptyTitle = 'Nothing to show',
  emptyMessage = 'No records match the current filters.',
  onRowClick,
  caption,
}) {
  if (error) {
    return (
      <div className="sa-table-state sa-table-state--error" role="alert">
        <strong>Could not load data</strong>
        <span>{error}</span>
      </div>
    )
  }

  if (loading) {
    return (
      <div className="sa-table-state" role="status" aria-live="polite">
        <span className="sa-spinner" aria-hidden="true" />
        <span>Loading records…</span>
      </div>
    )
  }

  if (!rows.length) {
    return (
      <div className="sa-table-state sa-table-state--empty">
        <strong>{emptyTitle}</strong>
        <span>{emptyMessage}</span>
      </div>
    )
  }

  return (
    <div className="sa-table-wrap">
      <table className="sa-table">
        {caption ? <caption className="sa-visually-hidden">{caption}</caption> : null}
        <thead>
          <tr>
            {columns.map((column) => (
              <th
                key={column.key}
                scope="col"
                className={column.align ? `is-${column.align}` : undefined}
                style={column.width ? { width: column.width } : undefined}
              >
                {column.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr
              key={rowKey(row)}
              className={onRowClick ? 'is-clickable' : undefined}
              tabIndex={onRowClick ? 0 : undefined}
              onClick={onRowClick ? () => onRowClick(row) : undefined}
              onKeyDown={onRowClick ? (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                  event.preventDefault()
                  onRowClick(row)
                }
              } : undefined}
            >
              {columns.map((column) => (
                <td key={column.key} className={column.align ? `is-${column.align}` : undefined}>
                  {column.render ? column.render(row) : row[column.key] ?? '—'}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
