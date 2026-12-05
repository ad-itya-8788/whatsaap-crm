export default function AdminForm({ title, form, fields, onSubmit, children, submitLabel = 'Save' }) {
  return (
    <form className="sa-panel" onSubmit={(event) => { event.preventDefault(); onSubmit() }}>
      <div className="sa-panel__header"><h2 className="sa-panel__title">{title}</h2></div>
      <div className="sa-panel__body sa-stack sa-editor">
        {fields.map(({ name, label, type = 'text', options, ...props }) => (
          <label className="sa-field" key={name}>
            <span className="sa-field__label">{label}</span>
            {options ? (
              <select className="sa-select" value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)} {...props}>
                {options.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
              </select>
            ) : type === 'textarea' ? (
              <textarea className="sa-input" rows={8} value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)} {...props} />
            ) : type === 'checkbox' ? (
              <input type="checkbox" checked={form.data[name]} onChange={(event) => form.setData(name, event.target.checked)} {...props} />
            ) : (
              <input className="sa-input" type={type} value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)} {...props} />
            )}
          </label>
        ))}
        {children}
        {Object.entries(form.errors).map(([field, error]) => <p key={field} role="alert">{error}</p>)}
        <div><button className="sa-button sa-button--primary" disabled={form.processing}>{submitLabel}</button></div>
      </div>
    </form>
  )
}
