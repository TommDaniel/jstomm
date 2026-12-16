import { Fragment, useState } from 'react'
import { api } from '@/lib/api'
import { amount, apiError, capitalize, currentMonth, KITNETS, money, monthName, pct, shiftMonth, unitShort, useFinance } from '@/lib/kitnets'
import MonthlyChart from './MonthlyChart'

const cls = (v: number) => (v < 0 ? 'num neg' : 'num')

type Download = 'pdf' | 'excel' | 'ano'

const DOWNLOADS: Record<Download, { path: string; params: (m: string) => object; file: (m: string) => string }> = {
  pdf: { path: '/kitnets/relatorio-pdf', params: (month) => ({ month }), file: (m) => `alugueis-${m}.pdf` },
  excel: { path: '/kitnets/planilha', params: (month) => ({ month }), file: (m) => `relacao-${m}.xlsx` },
  ano: { path: '/kitnets/planilha-ano', params: (m) => ({ year: m.slice(0, 4) }), file: (m) => `alugueis-${m.slice(0, 4)}.xlsx` },
}

export default function NumerosPage() {
  const [month, setMonth] = useState(currentMonth())
  const { data, isLoading, isError } = useFinance(month)
  const [downloading, setDownloading] = useState<Download | null>(null)
  const [downloadError, setDownloadError] = useState<string | null>(null)
  const isCurrent = month >= currentMonth()

  async function download(kind: Download) {
    const d = DOWNLOADS[kind]
    setDownloading(kind)
    setDownloadError(null)
    try {
      const res = await api.get(d.path, { params: d.params(month), responseType: 'blob' })
      const url = URL.createObjectURL(res.data as Blob)
      const a = document.createElement('a')
      a.href = url
      a.download = d.file(month)
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (e) {
      setDownloadError(apiError(e, 'Não foi possível gerar o arquivo. Tente de novo.'))
    } finally {
      setDownloading(null)
    }
  }

  const t = data?.totals

  return (
    <main className="kn-main">
      <div className="kn-monthbar">
        <button type="button" onClick={() => setMonth(shiftMonth(month, -1))} aria-label="Mês anterior">‹</button>
        <h1>{capitalize(monthName(month).replace(' de ', ' '))}</h1>
        <button type="button" onClick={() => setMonth(shiftMonth(month, 1))} disabled={isCurrent} aria-label="Próximo mês">›</button>
      </div>

      {isLoading && <p className="kn-muted">Calculando…</p>}
      {isError && <p className="kn-error" role="alert">Não foi possível carregar os números. Confira a internet.</p>}

      {t && data && (
        <>
          <div className="kn-sheet" style={{ marginTop: 16 }}>
            <table className="kn-headline">
              <tbody>
                <tr>
                  <td>Previsto<br /><span className="kn-muted kn-small">contratado, pelos dias ocupados</span></td>
                  <td className="num">{money(t.expected)}</td>
                </tr>
                <tr>
                  <td>Aluguel recebido<br /><span className="kn-muted kn-small">pagamentos lançados no mês</span></td>
                  <td className="num">{money(t.received_rent)}</td>
                </tr>
                <tr className="is-total">
                  <td>Diferença<br /><span className="kn-muted kn-small">aluguel recebido menos previsto</span></td>
                  <td className={cls(t.balance)}>{money(t.balance)}</td>
                </tr>
                <tr>
                  <td>Extras<br /><span className="kn-muted kn-small">limpeza, água, luz…</span></td>
                  <td className="num">{money(t.received_extras)}</td>
                </tr>
                <tr>
                  <td>Total que entrou</td>
                  <td className="num">{money(t.received)}</td>
                </tr>
                <tr>
                  <td>Ocupação<br /><span className="kn-muted kn-small">{t.occupied_days} de {t.available_days} diárias</span></td>
                  <td className="num">{pct(t.occupancy_rate)}</td>
                </tr>
              </tbody>
            </table>
            {t.bookings_without_value > 0 && (
              <p className="kn-muted kn-small" style={{ marginBottom: 0 }}>
                {t.bookings_without_value} locação(ões) do mês estão sem valor e não entram no previsto. As do Airbnb
                chegam sem valor; dá para completar na tela de cada kit.
              </p>
            )}
          </div>

          <h2 className="kn-h2">Baixar</h2>
          <div className="kn-actions kn-downloads">
            <button type="button" className="kn-btn" onClick={() => download('pdf')} disabled={!!downloading}>
              {downloading === 'pdf' ? 'Gerando PDF…' : `Relação de ${monthName(month).split(' ')[0]} em PDF`}
            </button>
            <button type="button" className="kn-btn is-secondary" onClick={() => download('excel')} disabled={!!downloading}>
              {downloading === 'excel' ? 'Gerando planilha…' : `Relação de ${monthName(month).split(' ')[0]} em Excel`}
            </button>
            <button type="button" className="kn-btn is-secondary" onClick={() => download('ano')} disabled={!!downloading}>
              {downloading === 'ano' ? 'Gerando planilha…' : `Planilha de ${month.slice(0, 4)}, no seu formato`}
            </button>
            {downloadError && <p className="kn-error" role="alert">{downloadError}</p>}
          </div>

          <h2 className="kn-h2">Por imóvel</h2>
          <p className="kn-muted kn-small" style={{ marginTop: -6 }}>Valores em reais.</p>
          <div className="kn-ledger-wrap">
            <table className="kn-ledger">
              <thead>
                <tr>
                  <th>Imóvel</th>
                  <th className="num">Ocup.</th>
                  <th className="num">Previsto</th>
                  <th className="num">Aluguel</th>
                  <th className="num">Diferença</th>
                </tr>
              </thead>
              <tbody>
                {data.apartments.map((a, i) => (
                  <Fragment key={a.id}>
                    {a.property !== KITNETS && a.property !== data.apartments[i - 1]?.property && (
                      <tr className="kn-group"><td colSpan={5}>{a.property}</td></tr>
                    )}
                    <tr>
                      <td>{a.property === KITNETS ? unitShort(a) : (a.code ?? a.label)}</td>
                      <td className="num">{pct(a.occupancy_rate)}</td>
                      <td className="num">{amount(a.expected)}</td>
                      <td className="num">{amount(a.received_rent)}</td>
                      <td className={cls(a.balance)}>{amount(a.balance)}</td>
                    </tr>
                  </Fragment>
                ))}
              </tbody>
              <tfoot>
                <tr>
                  <td>Total</td>
                  <td className="num">{pct(t.occupancy_rate)}</td>
                  <td className="num">{amount(t.expected)}</td>
                  <td className="num">{amount(t.received_rent)}</td>
                  <td className={cls(t.balance)}>{amount(t.balance)}</td>
                </tr>
              </tfoot>
            </table>
          </div>

          <h2 className="kn-h2">Últimos 12 meses</h2>
          <div className="kn-sheet">
            <MonthlyChart series={data.series} selected={month} onSelect={setMonth} />
          </div>
          <details style={{ marginTop: 12 }}>
            <summary style={{ cursor: 'pointer', minHeight: 48, display: 'flex', alignItems: 'center', fontWeight: 700 }}>
              Ver os 12 meses em tabela
            </summary>
            <div className="kn-ledger-wrap" style={{ marginTop: 8 }}>
              <table className="kn-ledger">
                <thead>
                  <tr>
                    <th>Mês</th>
                    <th className="num">Previsto</th>
                    <th className="num">Recebido</th>
                    <th className="num">Diferença</th>
                    <th className="num">Ocupação</th>
                  </tr>
                </thead>
                <tbody>
                  {[...data.series].reverse().map((m) => (
                    <tr key={m.month}>
                      <td>{capitalize(monthName(m.month, { month: 'short', year: '2-digit' }).replace('. de ', '/').replace(' de ', '/'))}</td>
                      <td className="num">{amount(m.expected)}</td>
                      <td className="num">{amount(m.received)}</td>
                      <td className={cls(m.balance)}>{amount(m.balance)}</td>
                      <td className="num">{pct(m.occupancy_rate)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </details>
        </>
      )}
    </main>
  )
}
