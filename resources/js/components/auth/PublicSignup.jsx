import { useRef, useState } from 'react'
import { Link } from '@inertiajs/react'
import { ArrowRight, Check, Eye, EyeOff, Users } from 'lucide-react'
import { useAuth } from '../../context/AuthContext.jsx'
import { errorMessage } from '../../lib/utils.js'
import PublicLayout, { PublicButton } from '../public/PublicLayout.jsx'
import { CRMPreview, FeatureCards, ProductArt } from '../public/PublicProduct.jsx'
import { PublicAuthCard } from './LoginExperience.jsx'

const steps = ['Welcome', 'Account', 'Workspace', 'WhatsApp', 'Complete']

export function SignupStepper({ step }) {
  return <ol className="public-stepper" aria-label="Setup progress">
    {steps.map((name, index) => <li key={name} className={index < step ? 'is-complete' : undefined}
      aria-current={index === step ? 'step' : undefined}>
      <span>{index < step ? <Check size={15} aria-label="Completed" /> : index + 1}</span><small>{name}</small>
    </li>)}
  </ol>
}

export function PublicPassword({ visible, toggle, toggleName = 'password', ...props }) {
  const Icon = visible ? EyeOff : Eye
  return <div className="public-password">
    <input className="input" {...props} type={visible ? 'text' : 'password'} />
    <button type="button" aria-label={`${visible ? 'Hide' : 'Show'} ${toggleName}`} onClick={toggle}><Icon size={19} /></button>
  </div>
}

export function RegisterPage() {
  const { register } = useAuth()
  const [step, setStep] = useState(0)
  const [values, setValues] = useState({ name: '', email: '', password: '', password_confirmation: '', business_name: '', terms: false })
  const [showPassword, setShowPassword] = useState(false)
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const pending = useRef(false)
  const heading = useRef(null)
  const goodPassword = [...values.password].length >= 8 && /\p{L}/u.test(values.password) && /\p{N}/u.test(values.password)
    && new TextEncoder().encode(values.password).length <= 72
  const mismatch = values.password_confirmation !== '' && values.password !== values.password_confirmation
  const strength = [values.password.length >= 8, /\p{L}/u.test(values.password), /\p{N}/u.test(values.password),
    values.password.length >= 12 && /[^\p{L}\p{N}]/u.test(values.password)].filter(Boolean).length

  const go = (next) => {
    setStep(next)
    heading.current?.focus()
  }

  const update = (event) => {
    const { name, value, type, checked } = event.target
    setValues((current) => ({ ...current, [name]: type === 'checkbox' ? checked : value }))
    setErrors((current) => ({ ...current, [name]: undefined }))
    setError('')
  }

  const fieldError = (name) => errors[name]?.[0]
  const field = (name, label, props) => <label className="field">
    <span className="field-label">{label}</span>
    <input className="input" name={name} value={values[name]} onChange={update} required
      aria-invalid={Boolean(fieldError(name))} aria-describedby={fieldError(name) ? `signup-${name}-error` : undefined} {...props} />
    {fieldError(name) && <small className="public-error" id={`signup-${name}-error`}>{fieldError(name)}</small>}
  </label>

  const submit = async (event) => {
    event.preventDefault()
    if (pending.current) return
    if (step === 1) {
      if (!values.name.trim() || !goodPassword || values.password !== values.password_confirmation) {
        setError('Enter your full name and a password that meets the requirements. Make sure both passwords match.')
        return
      }
      go(2)
      return
    }
    if (!values.business_name.trim()) {
      setError('Enter your business name.')
      return
    }
    pending.current = true
    setBusy(true)
    setError('')
    setErrors({})
    try {
      const registration = await register(values)
      window.location.replace(registration.verification_sent ? '/email/verify' : '/email/verify?delivery=failed')
    } catch (failure) {
      const validation = failure.response?.data?.errors || {}
      if (validation.name || validation.email || validation.password || validation.password_confirmation) go(1)
      setErrors(validation)
      setError(errorMessage(failure, 'Unable to create your account.'))
      pending.current = false
      setBusy(false)
    }
  }

  const titles = ['Welcome to Aayojan AI Ping 👋', 'Create your account', 'Set up your workspace']
  const subtitles = ['Let’s set up your workspace and bring your business conversations together.',
    'Use your email address to create your workspace owner account.',
    'Give your team a shared place for conversations, contacts and templates.']
  return <PublicLayout title="Get Started">
    <SignupStepper step={step} />
    <div className="public-auth-split public-signup">
      <aside key={step} className="public-auth-promo public-tour">
        {step === 0 && <><ProductArt priority /><FeatureCards compact /></>}
        {step === 1 && <><h2>See your shared inbox in action</h2><CRMPreview /></>}
        {step === 2 && <><span className="public-tour-icon"><Users size={58} /></span><h2>One workspace for your team</h2><FeatureCards compact /></>}
      </aside>
      <div ref={heading} tabIndex={-1}>
        <PublicAuthCard title={titles[step]} subtitle={subtitles[step]} footer={<>Already have an account? <Link href="/login">Sign In</Link></>}>
          {step === 0 ? <PublicButton type="button" onClick={() => go(1)}>Get Started <ArrowRight size={18} /></PublicButton> :
            <form className="public-form" key={step} onSubmit={submit}>
              {error && <p className="public-error" role="alert">{error}</p>}
              {step === 1 ? <>
                {field('name', 'Full name', { placeholder: 'e.g. Priya Sharma', autoComplete: 'name', maxLength: 120 })}
                {field('email', 'Email address', { placeholder: 'name@company.com', type: 'email', autoComplete: 'email', maxLength: 255 })}
                <div className="field">
                  <label className="field-label" htmlFor="signup-password">Password</label>
                  <PublicPassword id="signup-password" placeholder="Create a password" name="password" autoComplete="new-password" required minLength={8} maxLength={72}
                    value={values.password} onChange={update} visible={showPassword} toggle={() => setShowPassword(!showPassword)}
                    aria-describedby="signup-password-rule" />
                  <meter aria-label="Password strength" min={0} max={4} value={strength} />
                  <small id="signup-password-rule">Use at least 8 characters, including a letter and a number.</small>
                </div>
                {field('password_confirmation', 'Confirm password', { placeholder: 'Re-enter your password', type: showPassword ? 'text' : 'password',
                  autoComplete: 'new-password', minLength: 8, maxLength: 72, 'aria-invalid': mismatch || undefined,
                  'aria-describedby': mismatch ? 'signup-mismatch' : undefined })}
                {mismatch && <small id="signup-mismatch" className="public-error">Passwords do not match.</small>}
              </> : <>
                {field('business_name', 'Business name', { placeholder: 'e.g. Acme Studio', autoComplete: 'organization', maxLength: 120 })}
                <label className="public-check"><input type="checkbox" name="terms" required checked={values.terms} onChange={update} />
                  <span>I accept the <Link href="/terms-and-conditions" target="_blank" rel="noopener">Terms</Link> and <Link href="/privacy-policy" target="_blank" rel="noopener">Privacy Policy</Link>.</span>
                </label>
              </>}
              <div className="public-actions">
                <PublicButton type="button" className="public-button--soft" disabled={busy} onClick={() => { setError(''); go(step - 1) }}>Back</PublicButton>
                <PublicButton busy={busy} busyLabel="Creating account…" type="submit">{step === 1 ? 'Continue' : 'Create account'} <ArrowRight size={18} /></PublicButton>
              </div>
            </form>}
        </PublicAuthCard>
      </div>
    </div>
  </PublicLayout>
}
