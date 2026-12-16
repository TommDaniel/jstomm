import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Booking } from '@/types/rental'
import { apiError, kitNumber, longDate, money, parseMoney, shortDate, toIsoDay, unitTitle, useToday } from '@/lib/kitnets'

import TrocarKit from './TrocarKit'

const BLOCK_NAME = 'Bloqueado (calendário)'

export default function KitPage() {
  const { id } = useParams<{ id: string }>()
  const queryClient = useQueryClient()
  const { data } = useToday()
  const kit = data?.kits.find((k) => String(k.id) === id)

  const { data: history = [] } = useQuery<Booking[]>({
    queryKey: ['kitnets', 'historico', id],
    queryFn: () => api.get<Booking[]>(`/apartments/${id}/bookings`).then((r) => r.data),
    enabled: !!id,
  })
  const recent = history.filter((b) => b.tenant_name !== BLOCK_NAME).slice(0, 6)

  const [paying, setPaying] = useState(false)
  const [amountText, setAmountText] = useState('')
  const [extrasText, setExtrasText] = useState('')
  const payTotal = (parseMoney(amountText) ?? 0) + (parseMoney(extrasText) ?? 0)
  const [paidAt, setPaidAt] = useState(toIsoDay(new Date()))
  const [confirmVacate, setConfirmVacate] = useState(false)
  const [message, setMessage] = useState<string | null>(null)

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['kitnets'] })

  const pay = useMutation({
    mutationFn: () =>
      api.post(`/kitnets/${id}/receber`, { amount: parseMoney(amountText) ?? 0, extras: parseMoney(extrasText) ?? 0, paid_at: paidAt }),
    onSuccess: () => {
      const extras = parseMoney(extrasText)
      setMessage(
        `Recebimento de ${money(payTotal)} registrado em ${shortDate(paidAt)}` +
          (extras ? ` (${money(parseMoney(amountText) ?? 0)} de aluguel e ${money(extras)} de extras).` : '.'),
      )
      setPaying(false)
      setAmountText('')
      setExtrasText('')
      refresh()
    },
  })

  const vacate = useMutation({
    mutationFn: () => api.post(`/kitnets/${id}/vagar`),
    onSuccess: () => {
      setMessage(`${kit ? unitTitle(kit) : 'Imóvel'} marcado como vago.`)
      setConfirmVacate(false)
      refresh()
    },
  })

  if (!kit) {
    return (
      <main className="kn-main">
        <p className="kn-muted">{data ? 'Kit não encontrado.' : 'Carregando…'}</p>
        <Link to="/kitnets" className="kn-btn is-secondary">Voltar para os kits</Link>
      </main>
    )
  }

  const b = kit.booking
  const stateText =
    kit.status === 'ocupado'
      ? kit.until
        ? `Ocupado até ${longDate(kit.until)}`
        : 'Ocupado, sem data de saída'
      : kit.status === 'bloqueado'
        ? 'Bloqueado no Airbnb hoje'
        : kit.vacant_since
          ? `Vago desde ${longDate(kit.vacant_since)}`
          : 'Vago'

  return (
    <main className="kn-main">
      <Link to="/kitnets" className="kn-muted kn-small">‹ Todos os kits</Link>
      <h1 className="kn-h1" style={{ marginTop: 8 }}>{unitTitle(kit)}</h1>
      <p
        style={{ fontSize: 24, fontWeight: 700, margin: '4px 0 0', color: kit.status === 'vago' ? 'var(--vago)' : 'var(--ink)' }}
      >
        {stateText}
      </p>

      {message && <p className="kn-ok" role="status">{message}</p>}

      {b && (
        <div className="kn-sheet" style={{ marginTop: 18 }}>
          <table className="kn-headline">
            <tbody>
              <tr><td>Inquilino</td><td className="num is-text">{b.tenant_name}</td></tr>
              <tr><td>Entrada</td><td className="num">{shortDate(b.check_in)}</td></tr>
              <tr><td>Saída</td><td className="num">{b.check_out ? shortDate(b.check_out) : 'sem data'}</td></tr>
              <tr>
                <td>Valor</td>
                <td className="num">
                  {b.price_per_period != null
                    ? `${money(b.price_per_period)}${b.rental_type === 'mensal' ? ' por mês' : b.rental_type === 'diaria' ? ' por dia' : ''}`
                    : 'não informado'}
                </td>
              </tr>
              <tr>
                <td>Origem</td>
                <td className="num">
                  {b.platform === 'airbnb' ? 'Airbnb' : 'Direto'}
                  {b.listing && <><br /><span className="kn-small">anúncio do {b.listing}</span></>}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      )}

      {kit.status === 'vago' && kit.next_booking && (
        <p className="kn-sheet" style={{ marginTop: 18 }}>
          Próxima entrada em {longDate(kit.next_booking.check_in)} ({kit.next_booking.tenant_name}).
        </p>
      )}

      <div className="kn-actions">
        {kit.status !== 'ocupado' && (
          <Link to={`/kitnets/lancar?kit=${kit.id}`} className="kn-btn is-vago">Alugar este kit</Link>
        )}

        {kit.status === 'ocupado' && !paying && (
          <button
            type="button"
            className="kn-btn"
            onClick={() => {
              setPaying(true)
              setMessage(null)
              if (b?.price_per_period && b.rental_type === 'mensal') setAmountText(String(b.price_per_period).replace('.', ','))
            }}
          >
            Registrar pagamento
          </button>
        )}

        {paying && (
          <form
            className="kn-sheet"
            onSubmit={(e) => {
              e.preventDefault()
              if (payTotal > 0) pay.mutate()
            }}
          >
            <label className="kn-field" style={{ marginTop: 0 }}>
              <span className="kn-label">Aluguel recebido (R$)</span>
              <input className="kn-input" inputMode="decimal" value={amountText} onChange={(e) => setAmountText(e.target.value)} autoFocus />
            </label>
            <div className="kn-field">
              <label className="kn-label" htmlFor="kn-extras">Extras (R$)</label>
              <input id="kn-extras" className="kn-input" inputMode="decimal" value={extrasText} onChange={(e) => setExtrasText(e.target.value)} aria-describedby="kn-extras-hint" />
              <span id="kn-extras-hint" className="kn-hint">Limpeza, água, luz… Pode deixar em branco.</span>
            </div>
            <label className="kn-field">
              <span className="kn-label">Data do pagamento</span>
              <input className="kn-input" type="date" value={paidAt} onChange={(e) => setPaidAt(e.target.value)} />
            </label>
            {pay.isError && <p className="kn-error" role="alert">{apiError(pay.error)}</p>}
            <div className="kn-actions">
              <button type="submit" className="kn-btn" disabled={payTotal <= 0 || pay.isPending}>
                {pay.isPending ? 'Salvando…' : payTotal > 0 ? `Salvar ${money(payTotal)}` : 'Salvar pagamento'}
              </button>
              <button type="button" className="kn-btn is-secondary" onClick={() => setPaying(false)}>Cancelar</button>
            </div>
          </form>
        )}

        {b && (
          <TrocarKit
            bookingId={b.id}
            what={b.platform === 'airbnb' ? 'o hóspede' : 'o inquilino'}
            fromCode={kitNumber(kit)}
            onDone={setMessage}
          />
        )}

        {!b && kit.next_booking && (
          <TrocarKit
            bookingId={kit.next_booking.id}
            what="a próxima reserva"
            fromCode={kitNumber(kit)}
            onDone={setMessage}
          />
        )}

        {kit.status === 'ocupado' && !confirmVacate && (
          <button type="button" className="kn-btn is-secondary" onClick={() => { setConfirmVacate(true); setMessage(null) }}>
            O inquilino saiu
          </button>
        )}

        {confirmVacate && (
          <div className="kn-sheet">
            <p style={{ marginTop: 0, fontSize: 21 }}>
              Marcar {unitTitle(kit)} como vago a partir de hoje? O último dia ocupado fica sendo ontem.
            </p>
            {vacate.isError && <p className="kn-error" role="alert">{apiError(vacate.error)}</p>}
            <div className="kn-actions">
              <button type="button" className="kn-btn is-danger" onClick={() => vacate.mutate()} disabled={vacate.isPending}>
                {vacate.isPending ? 'Salvando…' : 'Sim, marcar como vago'}
              </button>
              <button type="button" className="kn-btn is-secondary" onClick={() => setConfirmVacate(false)}>Não, voltar</button>
            </div>
          </div>
        )}
      </div>

      {recent.length > 0 && (
        <>
          <h2 className="kn-h2">Últimas locações</h2>
          <div className="kn-ledger-wrap">
            <table className="kn-ledger">
              <thead>
                <tr><th>Inquilino</th><th>Período</th><th className="num">Recebido</th></tr>
              </thead>
              <tbody>
                {recent.map((r) => (
                  <tr key={r.id}>
                    <td>{r.tenant_name}</td>
                    <td>{shortDate(r.check_in)} a {r.check_out ? shortDate(r.check_out) : 'hoje'}</td>
                    <td className="num">{money((r.payments ?? []).reduce((s, p) => s + Number(p.amount), 0))}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}

      <p style={{ marginTop: 24 }}>
        <Link to={`/area-pessoal/locacoes/${kit.id}`} className="kn-muted kn-small">
          Corrigir datas, valores ou apagar lançamentos
        </Link>
      </p>
    </main>
  )
}
