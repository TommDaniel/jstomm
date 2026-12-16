import { useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import {
  apiError,
  kitNumber,
  groupUnits,
  parseDay,
  parseMoney,
  rentalSentence,
  shortDate,
  toIsoDay,
  useToday,
  type Kit,
  type ValueKind,
} from '@/lib/kitnets'




export default function LancarPage() {
  const [params] = useSearchParams()
  const queryClient = useQueryClient()
  const { data } = useToday()
  const kits = data?.kits ?? []

  const [kitId, setKitId] = useState<number | null>(params.get('kit') ? Number(params.get('kit')) : null)
  const [tenant, setTenant] = useState('')
  const [checkIn, setCheckIn] = useState(toIsoDay(new Date()))
  const [checkOut, setCheckOut] = useState('')
  const [valueText, setValueText] = useState('')
  const [kind, setKind] = useState<ValueKind>('mensal')
  const [saved, setSaved] = useState<string | null>(null)

  const kit = kits.find((k) => k.id === kitId)
  const value = parseMoney(valueText)
  const sentence = useMemo(() => rentalSentence(kit, checkIn, checkOut, value, kind), [kit, checkIn, checkOut, value, kind])

  const dateError =
    checkIn && checkOut && parseDay(checkOut) < parseDay(checkIn) ? 'A saída está antes da entrada.' : null

  const mutation = useMutation({
    mutationFn: () =>
      api.post(`/kitnets/${kitId}/alugar`, {
        tenant_name: tenant || null,
        check_in: checkIn,
        check_out: checkOut || null,
        value,
        value_kind: kind,
      }),
    onSuccess: () => {
      setSaved(sentence)
      queryClient.invalidateQueries({ queryKey: ['kitnets'] })
    },
  })

  function chooseKit(k: Kit) {
    setKitId(k.id)
    if (!valueText && k.reference_rent) setValueText(String(k.reference_rent).replace('.', ','))
  }

  function reset() {
    setSaved(null)
    setKitId(null)
    setTenant('')
    setCheckIn(toIsoDay(new Date()))
    setCheckOut('')
    setValueText('')
    setKind('mensal')
    mutation.reset()
  }

  if (saved) {
    return (
      <main className="kn-main">
        <h1 className="kn-h1">Locação salva</h1>
        <p className="kn-ok" role="status">{saved}</p>
        <div className="kn-actions">
          <Link to="/kitnets" className="kn-btn">Ver os kits</Link>
          <button type="button" className="kn-btn is-secondary" onClick={reset}>
            Lançar outra locação
          </button>
        </div>
      </main>
    )
  }

  return (
    <main className="kn-main">
      <h1 className="kn-h1">Lançar locação</h1>

      <form
        onSubmit={(e) => {
          e.preventDefault()
          if (kitId && checkIn && !dateError) mutation.mutate()
        }}
      >
        <fieldset className="kn-field" style={{ border: 0, padding: 0, margin: '18px 0 0' }}>
          <legend className="kn-label">Qual imóvel?</legend>
          {groupUnits(kits).map(([group, list]) => (
            <div key={group} className="kn-choice-group">
              <span className="kn-choice-title">{group}</span>
              <div className="kn-choice">
                {list.map((k) => (
                  <button
                    key={k.id}
                    type="button"
                    aria-pressed={k.id === kitId}
                    className={k.status === 'ocupado' ? 'is-ocupado' : undefined}
                    onClick={() => chooseKit(k)}
                  >
                    {kitNumber(k)}
                  </button>
                ))}
              </div>
            </div>
          ))}
          {kit?.status === 'ocupado' && (
            <span className="kn-hint">
              Está ocupado {kit.until ? `até ${shortDate(kit.until)}` : 'sem data de saída'}. Se a pessoa já
              saiu, marque como vago antes, na tela do kit.
            </span>
          )}
          {!kit && <span className="kn-hint">Os de borda tracejada estão ocupados hoje.</span>}
        </fieldset>

        <div className="kn-field">
          <label className="kn-label" htmlFor="kn-tenant">Nome do inquilino</label>
          <input id="kn-tenant" className="kn-input" value={tenant} onChange={(e) => setTenant(e.target.value)} autoComplete="off" aria-describedby="kn-tenant-hint" />
          <span id="kn-tenant-hint" className="kn-hint">Pode deixar em branco.</span>
        </div>

        <label className="kn-field">
          <span className="kn-label">Entrada</span>
          <input className="kn-input" type="date" value={checkIn} onChange={(e) => setCheckIn(e.target.value)} required />
        </label>

        <div className="kn-field">
          <label className="kn-label" htmlFor="kn-checkout">Saída</label>
          <input id="kn-checkout" className="kn-input" type="date" value={checkOut} min={checkIn} onChange={(e) => setCheckOut(e.target.value)} aria-describedby="kn-checkout-hint" />
          <span id="kn-checkout-hint" className="kn-hint">Último dia no kit. Em branco se ainda não tem data.</span>
        </div>

        <label className="kn-field">
          <span className="kn-label">Valor (R$)</span>
          <input
            className="kn-input"
            inputMode="decimal"
            placeholder="900,00"
            value={valueText}
            onChange={(e) => setValueText(e.target.value)}
          />
        </label>
        <div className="kn-segment" role="group" aria-label="O valor é" style={{ marginTop: 8 }}>
          <button type="button" aria-pressed={kind === 'mensal'} onClick={() => setKind('mensal')}>
            Por mês
          </button>
          <button type="button" aria-pressed={kind === 'total'} onClick={() => setKind('total')}>
            Total do período
          </button>
        </div>

        {sentence && <p className="kn-summary" aria-live="polite">{sentence}</p>}
        {dateError && <p className="kn-error" role="alert">{dateError}</p>}
        {mutation.isError && <p className="kn-error" role="alert">{apiError(mutation.error)}</p>}

        <div className="kn-actions">
          <button type="submit" className="kn-btn" disabled={!kitId || !checkIn || !!dateError || mutation.isPending}>
            {mutation.isPending ? 'Salvando…' : 'Salvar locação'}
          </button>
        </div>
      </form>
    </main>
  )
}
