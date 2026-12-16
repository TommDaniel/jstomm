import { useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import { usePwaHead } from './usePwaHead'
import './kitnets.css'

/** Login do app das kitnets. Depois de entrar uma vez, o celular fica conectado. */
export default function EntrarPage() {
  usePwaHead()
  const { user, isLoading, login } = useAuth()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [show, setShow] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [sending, setSending] = useState(false)

  if (!isLoading && user) return <Navigate to="/kitnets" replace />

  async function submit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    setSending(true)
    try {
      await login(email.trim(), password)
      navigate('/kitnets', { replace: true })
    } catch {
      setError('E-mail ou senha não conferem. Confira e tente de novo.')
    } finally {
      setSending(false)
    }
  }

  return (
    <div className="kn" style={{ paddingBottom: 32 }}>
      <main className="kn-main" style={{ maxWidth: 480 }}>
        <img src="/pwa/icon-192.png" alt="" width={72} height={72} style={{ borderRadius: 16, marginTop: 24 }} />
        <h1 className="kn-h1" style={{ marginTop: 16 }}>Kitnets da Vó</h1>
        <p className="kn-muted" style={{ marginTop: 6 }}>Entre uma vez e o celular fica conectado.</p>

        <form onSubmit={submit}>
          <div className="kn-field">
            <label className="kn-label" htmlFor="kn-email">E-mail</label>
            <input
              id="kn-email"
              className="kn-input"
              type="email"
              inputMode="email"
              autoComplete="username"
              autoCapitalize="none"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
            />
          </div>
          <div className="kn-field">
            <label className="kn-label" htmlFor="kn-senha">Senha</label>
            <input
              id="kn-senha"
              className="kn-input"
              type={show ? 'text' : 'password'}
              autoComplete="current-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              required
            />
          </div>
          <button type="button" className="kn-btn is-secondary" style={{ marginTop: 10, minHeight: 52, fontSize: 18 }} onClick={() => setShow((v) => !v)}>
            {show ? 'Esconder a senha' : 'Mostrar a senha'}
          </button>

          {error && <p className="kn-error" role="alert">{error}</p>}

          <div className="kn-actions">
            <button type="submit" className="kn-btn" disabled={sending}>
              {sending ? 'Entrando…' : 'Entrar'}
            </button>
          </div>
        </form>
      </main>
    </div>
  )
}
