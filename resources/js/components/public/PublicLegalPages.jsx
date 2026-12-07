import { useEffect, useRef, useState } from 'react'
import PublicLayout from './PublicLayout.jsx'
import PublicOfficeAddress from './PublicOfficeAddress.jsx'
import legal from './legal-content.json'

function LegalParagraph({ children }) {
  if (children.trim() === 'Address:') {
    return <div className="public-legal-address"><p>{children}</p><PublicOfficeAddress /></div>
  }

  const email = children.match(/^(Email: )(\S+@\S+)$/i)
  return <p>{email ? <>{email[1]}<a href={`mailto:${email[2]}`}>{email[2]}</a></> : children}</p>
}

function PublicLegalPage({ document, label }) {
  const article = useRef(null)
  const [active, setActive] = useState(1)

  useEffect(() => {
    const sections = Array.from(article.current.querySelectorAll('section'))
    const update = () => {
      const visible = sections.filter((section) => section.getBoundingClientRect().top <= 180)
      setActive(Number((visible.at(-1) || sections[0]).dataset.number))
    }
    update()
    window.addEventListener('scroll', update, { passive: true })
    window.addEventListener('resize', update)
    return () => {
      window.removeEventListener('scroll', update)
      window.removeEventListener('resize', update)
    }
  }, [document])

  const navigate = (event, number) => {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
    const section = event.currentTarget.ownerDocument.getElementById(`section-${number}`)
    if (!section) return
    event.preventDefault()
    const hash = `#${section.id}`
    if (window.location.hash !== hash) window.history.pushState(window.history.state, '', hash)
    section.focus({ preventScroll: true })
    section.scrollIntoView({ behavior: 'smooth' })
  }

  return <PublicLayout title={label}>
    <header className="public-page-heading public-legal-heading">
      <p>{document.cover}</p><h1>{document.title}</h1>
      {document.introduction.map((paragraph) => <LegalParagraph key={paragraph}>{paragraph}</LegalParagraph>)}
    </header>
    <div className="public-legal-grid">
      <nav className="public-toc" aria-label="Table of contents">
        <strong>On this page</strong>
        <ol>{document.sections.map(({ number, title }) => <li key={number}>
          <a href={`#section-${number}`} onClick={(event) => navigate(event, number)} aria-current={active === number ? 'location' : undefined}>{title.trim()}</a>
        </li>)}</ol>
      </nav>
      <article ref={article} className="public-document" aria-label={label}>
        {document.sections.map(({ number, title, paragraphs }) => <section id={`section-${number}`} data-number={number} tabIndex={-1} key={number}>
          <h2><span className="public-section-number">{number}</span>{title}</h2>
          {paragraphs.map((paragraph, index) => <LegalParagraph key={index}>{paragraph}</LegalParagraph>)}
        </section>)}
      </article>
    </div>
  </PublicLayout>
}

export function PrivacyPolicyPage() {
  return <PublicLegalPage document={legal.privacy} label="Privacy Policy" />
}

export function TermsAndConditionsPage() {
  return <PublicLegalPage document={legal.terms} label="Terms and Conditions" />
}
