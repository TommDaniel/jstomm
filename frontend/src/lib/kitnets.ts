import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'

export type KitStatus = 'ocupado' | 'vago' | 'bloqueado'

export interface KitBooking {
  id: number
  tenant_name: string
  check_in: string
  check_out: string | null
  rental_type: 'diaria' | 'semanal' | 'mensal' | 'anual'
  platform: 'direto' | 'airbnb'
  price_per_period: number | null
  /** Anúncio do Airbnb de origem, quando o hóspede está em outro kit. */
  listing?: string | null
}

export interface Kit {
  id: number
  /** Endereço/prédio: "Kitnets" é o prédio dos kits; os outros têm nome próprio. */
  property: string
  code: string | null
  name: string
  label: string
  floor: number | null
  reference_rent: number | null
  is_airbnb: boolean
  status: KitStatus
  booking: KitBooking | null
  until: string | null
  vacant_since: string | null
  next_booking: KitBooking | null
}

export interface TodayResponse {
  date: string
  counts: { ocupado: number; vago: number; bloqueado: number; total: number }
  kits: Kit[]
}

export interface FinanceTotals {
  units: number
  expected: number
  received: number
  received_rent: number
  received_extras: number
  balance: number
  occupied_days: number
  available_days: number
  occupancy_rate: number
  bookings_without_value: number
}

export interface FinanceRow {
  id: number
  property: string
  code: string | null
  label: string
  occupied_days: number
  blocked_days: number
  occupancy_rate: number
  expected: number
  received: number
  received_rent: number
  received_extras: number
  balance: number
  bookings_without_value: number
}

export interface FinanceResponse {
  month: string
  days_in_month: number
  totals: FinanceTotals
  apartments: FinanceRow[]
  series: (FinanceTotals & { month: string })[]
}

export function useToday() {
  return useQuery<TodayResponse>({
    queryKey: ['kitnets', 'hoje'],
    queryFn: () => api.get<TodayResponse>('/kitnets/hoje').then((r) => r.data),
    refetchOnWindowFocus: true,
    refetchInterval: 5 * 60_000,
  })
}

export function useFinance(month: string) {
  return useQuery<FinanceResponse>({
    queryKey: ['kitnets', 'numeros', month],
    queryFn: () =>
      api.get<FinanceResponse>('/kitnets/numeros', { params: { month } }).then((r) => r.data),
  })
}

// ── formatação ────────────────────────────────────────────────────────────

const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' })
const pctFmt = new Intl.NumberFormat('pt-BR', { style: 'percent', maximumFractionDigits: 0 })

export const money = (v: number | null | undefined) => (v == null ? '—' : brl.format(v))
export const pct = (v: number) => pctFmt.format(v)

const plainFmt = new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
/** Valor sem "R$", para tabelas cujo cabeçalho já diz a moeda (como num razão). */
export const amount = (v: number) => plainFmt.format(v)

export const capitalize = (s: string) => s.charAt(0).toUpperCase() + s.slice(1)

/** Data curta para as portas: "22/01", com ano só se for longe (mais de 10 meses). */
export function doorDate(iso: string): string {
  const d = parseDay(iso)
  const far = Math.abs(d.getTime() - Date.now()) > 300 * 86_400_000
  return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', ...(far ? { year: '2-digit' } : {}) })
}

/** "2026-12-20" → Date local, sem pular um dia por causa do fuso. */
export function parseDay(iso: string): Date {
  const [y, m, d] = iso.slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d)
}

export function toIsoDay(d: Date): string {
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}

export function shortDate(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = parseDay(iso)
  const sameYear = d.getFullYear() === new Date().getFullYear()
  return d.toLocaleDateString('pt-BR', {
    day: '2-digit',
    month: '2-digit',
    ...(sameYear ? {} : { year: 'numeric' }),
  })
}

export function longDate(iso: string): string {
  const d = parseDay(iso)
  const sameYear = d.getFullYear() === new Date().getFullYear()
  return d.toLocaleDateString('pt-BR', {
    day: 'numeric',
    month: 'long',
    ...(sameYear ? {} : { year: 'numeric' }),
  })
}

export function monthName(ym: string, opts: Intl.DateTimeFormatOptions = { month: 'long', year: 'numeric' }): string {
  return parseDay(`${ym}-01`).toLocaleDateString('pt-BR', opts)
}

export function shiftMonth(ym: string, delta: number): string {
  const d = parseDay(`${ym}-01`)
  d.setMonth(d.getMonth() + delta)
  return toIsoDay(d).slice(0, 7)
}

export function currentMonth(): string {
  return toIsoDay(new Date()).slice(0, 7)
}

export function apiError(err: unknown, fallback = 'Não foi possível salvar. Confira a internet e tente de novo.'): string {
  const data = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })
    ?.response?.data
  const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
  return first ?? data?.message ?? fallback
}

export const KITNETS = 'Kitnets'

/** Como a Vó chama o kit: "202" quando há número. */
export const kitNumber = (k: Pick<Kit, 'code' | 'name'>) => k.code ?? k.name

const isKitnet = (k: { property?: string }) => (k.property ?? KITNETS) === KITNETS

/** Nome completo: "Kit 202" no prédio das kitnets, "Andradas 853 · 102" nos outros. */
export function unitTitle(k: { property?: string; code: string | null; name?: string; label?: string }): string {
  if (!k.code) return k.label ?? k.name ?? ''
  return isKitnet(k) ? `Kit ${k.code}` : `${k.property} · ${k.code}`
}

/** Curto para tabelas: "202" nas kitnets, "Andradas 853 · 102" nos outros. */
export const unitShort = (k: { property?: string; code: string | null; label?: string; name?: string }) =>
  isKitnet(k) ? (k.code ?? k.label ?? k.name ?? '') : unitTitle(k)

// ── regras de tela (testadas) ─────────────────────────────────────────

export type ValueKind = 'mensal' | 'total'

function floorName(floor: number | null): string {
  if (floor == null) return 'Kitnets'
  return `${floor}º andar`
}

/**
 * Kitnets por andar, do mais alto para o térreo (como se olha o prédio), e
 * depois cada um dos outros imóveis com o nome do endereço.
 */
export function groupUnits(kits: Kit[]): [string, Kit[]][] {
  const floors = new Map<number, Kit[]>()
  const others = new Map<string, Kit[]>()
  for (const k of kits) {
    if (isKitnet(k)) {
      const key = k.floor ?? -1
      floors.set(key, [...(floors.get(key) ?? []), k])
    } else {
      others.set(k.property, [...(others.get(k.property) ?? []), k])
    }
  }
  const kitGroups = [...floors.entries()]
    .sort(([a], [b]) => (a === -1 ? 1 : b === -1 ? -1 : b - a))
    .map(([floor, list]) => [floorName(floor === -1 ? null : floor), list] as [string, Kit[]])
  const otherGroups = [...others.entries()].sort(([a], [b]) => a.localeCompare(b, 'pt-BR'))
  return [...kitGroups, ...otherGroups]
}

/** "1.234,56" ou "1234.56" ou "900" → 1234.56 */
export function parseMoney(text: string): number | null {
  const clean = text.replace(/[^\d,.]/g, '')
  if (!clean) return null
  const normalized = clean.includes(',') ? clean.replace(/\./g, '').replace(',', '.') : clean
  const n = Number(normalized)
  return Number.isFinite(n) ? n : null
}

export function rentalSentence(kit: Kit | undefined, checkIn: string, checkOut: string, value: number | null, kind: ValueKind): string | null {
  if (!kit || !checkIn) return null
  const periodo = checkOut ? `de ${shortDate(checkIn)} até ${shortDate(checkOut)}` : `a partir de ${shortDate(checkIn)}, sem data de saída`
  const valor = value != null ? `, por ${money(value)} ${kind === 'mensal' ? 'por mês' : 'no total'}` : ', sem valor'
  return `${unitTitle(kit)} alugado ${periodo}${valor}.`
}

export function niceMax(v: number): number {
  if (v <= 0) return 1000
  const mag = 10 ** Math.floor(Math.log10(v))
  for (const step of [1, 2, 2.5, 5, 10]) {
    if (step * mag >= v) return step * mag
  }
  return 10 * mag
}
