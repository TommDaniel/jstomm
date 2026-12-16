import { useEffect, useRef, useState } from 'react'
import { money, monthName, niceMax, pct, type FinanceResponse } from '@/lib/kitnets'

type Point = FinanceResponse['series'][number]

const H = 240
const PAD = { top: 14, right: 4, bottom: 32, left: 76 }


function axisMoney(v: number): string {
  if (v >= 1000) return `R$ ${(v / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil`
  return `R$ ${v}`
}

/** Barra com topo arredondado (4px) e base reta no eixo. */
function bar(x: number, y: number, w: number, h: number): string {
  if (h <= 0) return ''
  const r = Math.min(4, w / 2, h)
  return `M${x},${y + h}V${y + r}Q${x},${y} ${x + r},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h}Z`
}

/**
 * Previsto x recebido nos últimos 12 meses. Uma escala só (R$); a ocupação
 * fica na tabela, não num segundo eixo. Toque/passe o dedo num mês para ver os valores.
 */
export default function MonthlyChart({ series, selected, onSelect }: { series: Point[]; selected: string; onSelect: (m: string) => void }) {
  const [hover, setHover] = useState<number | null>(null)
  // Desenha no tamanho real da tela: texto de 15px continua 15px no celular.
  const ref = useRef<HTMLDivElement>(null)
  const [W, setW] = useState(640)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    const update = () => setW(Math.max(300, Math.round(el.clientWidth)))
    update()
    const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(update) : null
    ro?.observe(el)
    return () => ro?.disconnect()
  }, [])
  const narrow = W < 480
  const max = niceMax(Math.max(...series.flatMap((p) => [p.expected, p.received])))
  const plotW = W - PAD.left - PAD.right
  const plotH = H - PAD.top - PAD.bottom
  const col = plotW / series.length
  const barW = Math.max(4, (col - (narrow ? 6 : 10)) / 2 - 1)
  const y = (v: number) => PAD.top + plotH - (v / max) * plotH
  const ticks = [0, 0.25, 0.5, 0.75, 1].map((t) => t * max)
  const active = hover != null ? series[hover] : null

  return (
    <div className="kn-chart" ref={ref}>
      <div className="kn-legend">
        <span style={{ '--swatch': 'var(--series-expected)' } as React.CSSProperties}>Previsto</span>
        <span style={{ '--swatch': 'var(--series-received)' } as React.CSSProperties}>Recebido</span>
      </div>

      {active && hover != null && (
        <div className="kn-tooltip" style={{ left: `${Math.min(78, Math.max(22, ((PAD.left + col * hover + col / 2) / W) * 100))}%` }}>
          <strong style={{ textTransform: 'capitalize' }}>{monthName(active.month)}</strong>
          <br />
          Previsto {money(active.expected)}
          <br />
          Recebido {money(active.received)}
          <br />
          Ocupação {pct(active.occupancy_rate)}
        </div>
      )}

      <svg viewBox={`0 0 ${W} ${H}`} width={W} height={H} role="img" aria-label="Previsto e recebido por mês, últimos 12 meses. Os valores estão na tabela abaixo.">
        {ticks.map((t) => (
          <g key={t}>
            <line x1={PAD.left} x2={W - PAD.right} y1={y(t)} y2={y(t)} stroke={t === 0 ? '#1b2a24' : '#dde3df'} strokeWidth={t === 0 ? 1.5 : 1} />
            <text x={PAD.left - 8} y={y(t) + 5} textAnchor="end" fontSize="15" fill="#4a5a52">
              {axisMoney(t)}
            </text>
          </g>
        ))}

        {series.map((p, i) => {
          const x0 = PAD.left + col * i + (col - (barW * 2 + 2)) / 2
          const isSel = p.month === selected
          return (
            <g key={p.month}>
              {isSel && <rect x={PAD.left + col * i + 1} y={PAD.top} width={col - 2} height={plotH} fill="#e9eee9" />}
              <path d={bar(x0, y(p.expected), barW, y(0) - y(p.expected))} fill="var(--series-expected)" />
              <path d={bar(x0 + barW + 2, y(p.received), barW, y(0) - y(p.received))} fill="var(--series-received)" />
              <text
                x={PAD.left + col * i + col / 2}
                y={H - 10}
                textAnchor="middle"
                fontSize="15"
                fontWeight={isSel ? 700 : 400}
                fill={isSel ? '#1b2a24' : '#4a5a52'}
              >
                {narrow
                  ? monthName(p.month, { month: 'narrow' }).toUpperCase()
                  : monthName(p.month, { month: 'short' }).replace('.', '')}
              </text>
              <rect
                x={PAD.left + col * i}
                y={0}
                width={col}
                height={H}
                fill="transparent"
                style={{ cursor: 'pointer' }}
                onMouseEnter={() => setHover(i)}
                onMouseLeave={() => setHover(null)}
                onClick={() => onSelect(p.month)}
                onTouchStart={() => setHover(i)}
              />
            </g>
          )
        })}
      </svg>
    </div>
  )
}
