import { Link } from 'react-router-dom'
import { useToday, shortDate, doorDate, kitNumber, parseDay, groupUnits, unitTitle, capitalize, type Kit } from '@/lib/kitnets'



/** Texto curto na porta; o leitor de tela recebe a data completa. */
function doorDetail(k: Kit, fmt: (iso: string) => string = doorDate): string {
  if (k.status === 'ocupado') return k.until ? `até ${fmt(k.until)}` : 'sem data de saída'
  if (k.status === 'bloqueado') return 'no Airbnb'
  if (k.next_booking) return `entra ${fmt(k.next_booking.check_in)}`
  return k.vacant_since ? `desde ${fmt(k.vacant_since)}` : ''
}

const STATE_WORD = { ocupado: 'Ocupado', vago: 'Vago', bloqueado: 'Bloqueado' } as const

export default function HojePage() {
  const { data, isLoading, isError, refetch } = useToday()

  const today = data ? parseDay(data.date) : new Date()
  const weekday = today.toLocaleDateString('pt-BR', { weekday: 'long', day: 'numeric', month: 'long' })

  return (
    <main className="kn-main">
      <div className="kn-top">
        <span className="kn-brand">Kitnets da Vó</span>
      </div>
      <h1 className="kn-h1">{capitalize(weekday)}</h1>

      {isLoading && <p className="kn-muted">Carregando os kits…</p>}

      {isError && (
        <div className="kn-error" role="alert">
          Não foi possível carregar os kits. Confira a internet.
          <button type="button" className="kn-btn is-secondary" style={{ marginTop: 12 }} onClick={() => refetch()}>
            Tentar de novo
          </button>
        </div>
      )}

      {data && (
        <>
          <p className="kn-tally">
            <strong>{data.counts.ocupado}</strong> ocupados e{' '}
            <strong className="is-vago">{data.counts.vago}</strong> <span className="is-vago">vagos</span>
          </p>
          {data.counts.bloqueado > 0 && (
            <p className="kn-muted" style={{ margin: '2px 0 0' }}>
              {data.counts.bloqueado === 1 ? '1 bloqueado' : `${data.counts.bloqueado} bloqueados`} no Airbnb hoje.
            </p>
          )}

          {data.kits.length === 0 ? (
            <div className="kn-sheet" style={{ marginTop: 20 }}>
              <p>Nenhum imóvel cadastrado ainda.</p>
            </div>
          ) : (
            <div className="kn-board">
              {groupUnits(data.kits).map(([floor, kits]) => (
                <section key={floor} aria-label={floor}>
                  <h2 className="kn-floor-label">{floor}</h2>
                  <div className="kn-floor">
                    {kits.map((k) => (
                      <Link
                        key={k.id}
                        to={`/kitnets/kit/${k.id}`}
                        className={`kn-door is-${k.status}`}
                        aria-label={`${unitTitle(k)}: ${STATE_WORD[k.status]} ${doorDetail(k, shortDate)}`}
                      >
                        <span className={`kn-door-number${kitNumber(k).length > 4 ? ' is-long' : ''}`}>{kitNumber(k)}</span>
                        <span className="kn-door-foot">
                          <span className="kn-door-state">{STATE_WORD[k.status]}</span>
                          <span className="kn-door-detail">{doorDetail(k)}</span>
                        </span>
                      </Link>
                    ))}
                  </div>
                </section>
              ))}
            </div>
          )}

          <p className="kn-muted kn-small" style={{ marginTop: 20 }}>
            Toque num kit para ver os detalhes, receber pagamento ou marcar que vagou.
          </p>
        </>
      )}
    </main>
  )
}
