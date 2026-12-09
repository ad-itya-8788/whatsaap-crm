import Icon from '../common/Icon.jsx'
import { formatTime, renderTemplate } from '../../lib/utils.js'

const mediaTypes = ['IMAGE', 'VIDEO', 'DOCUMENT']

export function previewValues(values) {
  if (Array.isArray(values)) {
    const samples = Array.isArray(values[0]) ? values[0] : values
    return samples.reduce((result, value, index) => {
      result[String(index + 1)] = value == null ? '' : String(value)
      return result
    }, {})
  }

  return values && typeof values === 'object' ? values : {}
}

function inlineFormat(line, lineKey) {
  return String(line)
    .split(/(\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~)/g)
    .filter(Boolean)
    .map((part, index) => {
      const key = `${lineKey}-${index}`
      if (part.length > 2 && part.startsWith('*') && part.endsWith('*')) {
        return <strong key={key}>{part.slice(1, -1)}</strong>
      }
      if (part.length > 2 && part.startsWith('_') && part.endsWith('_')) {
        return <em key={key}>{part.slice(1, -1)}</em>
      }
      if (part.length > 2 && part.startsWith('~') && part.endsWith('~')) {
        return <s key={key}>{part.slice(1, -1)}</s>
      }
      return <span key={key}>{part}</span>
    })
}

export function richText(value) {
  const lines = String(value || '').split('\n')

  return lines.flatMap((line, lineIndex) => {
    const nodes = inlineFormat(line, lineIndex)
    return lineIndex < lines.length - 1 ? [...nodes, <br key={`break-${lineIndex}`} />] : nodes
  })
}

function mediaLabel(name, url, type) {
  if (name) return name
  const last = String(url || '').split('?')[0].split('/').filter(Boolean).pop()
  if (last && last !== 'blob') {
    try {
      return decodeURIComponent(last)
    } catch {
      return last
    }
  }
  return `${type.toLowerCase()} header`
}

export function previewButtons(buttons) {
  const rows = Array.isArray(buttons)
    ? buttons
    : typeof buttons === 'string'
      ? buttons.split('\n')
      : []

  return rows.map((entry) => {
    if (typeof entry === 'string') {
      return { type: 'QUICK_REPLY', label: entry.trim(), detail: '' }
    }

    const type = String(entry?.type || entry?.button_type || 'QUICK_REPLY').toUpperCase()
    const label = String(entry?.text || entry?.title || entry?.label || '').trim()
    const detail = String(type === 'URL'
      ? entry?.url || ''
      : type === 'COPY_CODE'
        ? entry?.example || entry?.coupon_code || ''
        : type === 'PHONE_NUMBER' ? entry?.phone_number || '' : '').trim()

    return { type, label, detail }
  }).filter((button) => button.label || button.detail)
}

export default function TemplatePreview({
  template = {},
  compact = false,
  showChrome = !compact,
  values,
  name,
  category,
  language,
  body,
  header,
  footer,
  buttons,
  headerText,
  headerValues,
  mediaType,
  mediaUrl,
  mediaName,
  phone = false,
  showTimestamp = phone,
  businessName = 'Aayojan AI Ping',
  businessLogo = '',
  timestamp,
}) {
  const source = template || {}
  const sampleValues = previewValues(values ?? source.sample_values)
  const type = String(mediaType ?? source.header_type ?? '').toUpperCase()
  const headerValue = headerText ?? header ?? source.header_content ?? ''
  const bodyValue = body ?? source.body_text ?? ''
  const footerValue = footer ?? source.footer_text ?? ''
  const resolvedUrl = mediaUrl ?? source.header_preview_url ?? source.header_media_preview_url ?? source.header_media_url ?? ''
  const resolvedName = mediaName ?? source.header_media_name ?? ''
  const buttonItems = previewButtons(buttons ?? source.buttons)
  const previewTitle = [name ?? source.name, category ?? source.category, language ?? source.language].filter(Boolean).join(' · ')
  const timestampValue = timestamp || formatTime(source.updated_at) || formatTime(new Date())

  let headerBlock = null

  if (type === 'TEXT') {
    const text = renderTemplate(headerValue, previewValues(headerValues ?? source.sample_values?._header ?? sampleValues))
    if (text) headerBlock = <div className="preview-header">{richText(text)}</div>
  } else if (type === 'IMAGE' && resolvedUrl) {
    headerBlock = <img className="preview-media" src={resolvedUrl} alt="Template image header" loading="lazy" />
  } else if (type === 'VIDEO' && resolvedUrl) {
    headerBlock = <video className="preview-media" src={resolvedUrl} controls preload="metadata" />
  } else if (type === 'IMAGE') {
    headerBlock = (
      <div className="preview-document">
        <Icon name="image" size={18} />
        <span>Upload original image to preview</span>
      </div>
    )
  } else if (mediaTypes.includes(type)) {
    const icon = type === 'DOCUMENT' ? 'document' : type.toLowerCase()
    headerBlock = (
      <div className="preview-document">
        <Icon name={icon} size={18} />
        <span>{mediaLabel(resolvedName, resolvedUrl, type)}</span>
      </div>
    )
  } else if (type) {
    headerBlock = (
      <div className="preview-document">
        <Icon name="image" size={18} />
        <span>Carousel preview is not available</span>
      </div>
    )
  }

  return (
    <section className={`template-preview-card${compact ? ' is-compact' : ''}${phone ? ' is-phone' : ''}`} aria-label="WhatsApp template preview">
      {showChrome && (
        <div className="template-preview-title">
          <div>
            <h3>Live preview</h3>
            {previewTitle && <p>{previewTitle}</p>}
          </div>
          <span className="preview-live"><span /> Live</span>
        </div>
      )}
      <div className={`whatsapp-preview${phone ? ' is-phone' : ''}`}>
        {phone && <span className="wa-phone-notch" aria-hidden="true" />}
        <div className="preview-head">
          {phone && businessLogo
            ? <img className="preview-wa-logo" src={businessLogo} alt="" />
            : <span className="preview-whatsapp-icon"><Icon name="whatsapp" size={phone ? 18 : 16} /></span>}
          <div>
            <strong>{phone ? businessName : 'Business account'}</strong>
            {phone && <span className="wa-account-label">Business account</span>}
          </div>
          {phone && <span className="wa-phone-menu" aria-hidden="true"><Icon name="moreVertical" size={15} /></span>}
        </div>
        <div className="preview-body">
          {phone && <div className="wa-date"><span>TODAY</span></div>}
          <div className="preview-bubble">
            {headerBlock}
            {bodyValue ? (
              <p>{richText(renderTemplate(bodyValue, sampleValues))}</p>
            ) : (
              <p className="preview-placeholder">Message body appears here.</p>
            )}
            {footerValue && <div className="preview-footer-text">{richText(renderTemplate(footerValue, sampleValues))}</div>}
            {showTimestamp && (
              <span className="preview-timestamp">
                {timestampValue} <Icon name={phone ? 'checkCircle' : 'checks'} size={phone ? 11 : 13} />
              </span>
            )}
          </div>
          {!!buttonItems.length && (
            <div className="preview-buttons">
              {buttonItems.map((button, index) => (
                <div className="preview-action" key={`${button.type}-${button.label}-${index}`}>
                  {richText(renderTemplate(button.label || button.type, sampleValues))}
                </div>
              ))}
            </div>
          )}
        </div>
      </div>
    </section>
  )
}
