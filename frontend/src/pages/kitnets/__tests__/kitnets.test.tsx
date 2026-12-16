import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import HojePage from '../HojePage'
import LancarPage from '../LancarPage'
import KitPage from '../KitPage'
import { groupUnits, unitTitle, niceMax, parseMoney, rentalSentence, type Kit } from '@/lib/kitnets'

vi.mock('@/lib/api', () => ({
  api: { get: vi.fn(), post: vi.fn() },
}))

import { api } from '@/lib/api'
const mockedApi = api as unknown as { get: ReturnType<typeof vi.fn>; post: ReturnType<typeof vi.fn> }

function kit(code: string, status: Kit['status'], extra: Partial<Kit> = {}): Kit {
  return {
    id: Number(code),
    property: 'Kitnets',
    code,
    name: 'kitnet',
    label: `Kit ${code}`,
    floor: Math.floor(Number(code) / 100),
    reference_rent: null,
    is_airbnb: false,
    status,
    booking: null,
    until: null,
    vacant_since: null,
    next_booking: null,
    ...extra,
  }
}

const today = {
  date: '2026-12-16',
  counts: { ocupado: 1, vago: 2, bloqueado: 0, total: 3 },
  kits: [
    kit('101', 'vago', { vacant_since: '2026-12-11' }),
    kit('102', 'vago'),
    kit('202', 'ocupado', {
      until: '2027-01-20',
      booking: { id: 9, tenant_name: 'Ana', check_in: '2026-12-01', check_out: '2027-01-20', rental_type: 'mensal', platform: 'direto', price_per_period: 900 },
    }),
  ],
}

function renderAt(path: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/kitnets" element={<HojePage />} />
          <Route path="/kitnets/lancar" element={<LancarPage />} />
          <Route path="/kitnets/kit/:id" element={<KitPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('regras do painel', () => {
  it('lê valores do jeito brasileiro', () => {
    expect(parseMoney('900')).toBe(900)
    expect(parseMoney('1.234,56')).toBe(1234.56)
    expect(parseMoney('R$ 950,5')).toBe(950.5)
    expect(parseMoney('1234.5')).toBe(1234.5)
    expect(parseMoney('')).toBeNull()
  })

  it('ordena os andares de cima para baixo', () => {
    const groups = groupUnits([
      kit('101', 'vago'),
      { ...kit('102', 'vago'), property: 'Andradas 853', floor: null },
      kit('303', 'vago'),
      kit('201', 'vago'),
      { ...kit('116', 'vago'), property: 'Tamandaré', floor: null },
    ])
    expect(groups.map(([name]) => name)).toEqual(['3º andar', '2º andar', '1º andar', 'Andradas 853', 'Tamandaré'])
  })

  it('dá nome aos imóveis fora do prédio dos kits', () => {
    expect(unitTitle(kit('202', 'vago'))).toBe('Kit 202')
    expect(unitTitle({ ...kit('102', 'vago'), property: 'Andradas 853' })).toBe('Andradas 853 · 102')
  })

  it('monta a frase de confirmação', () => {
    expect(rentalSentence(kit('202', 'vago'), '2026-12-16', '2027-01-20', 900, 'mensal')?.replace(/\u00a0/g, ' ')).toBe(
      'Kit 202 alugado de 16/12 até 20/01/2027, por R$ 900,00 por mês.',
    )
  })

  it('arredonda o topo do eixo', () => {
    expect(niceMax(0)).toBe(1000)
    expect(niceMax(8300)).toBe(10000)
    expect(niceMax(2100)).toBe(2500)
  })
})

describe('telas', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockedApi.get.mockResolvedValue({ data: today })
  })

  it('Hoje mostra o placar e cada kit com a situação escrita', async () => {
    renderAt('/kitnets')
    expect(await screen.findByRole('link', { name: /Kit 202: Ocupado até 20\/01\/2027/ })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Kit 101: Vago desde 11\/12/ })).toBeInTheDocument()
    expect(screen.getByText('2º andar')).toBeInTheDocument()
  })

  it('Lançar envia a locação e mostra a confirmação', async () => {
    mockedApi.post.mockResolvedValue({ data: {} })
    renderAt('/kitnets/lancar?kit=102')
    await screen.findByRole('button', { name: '102' })
    fireEvent.change(screen.getByLabelText('Saída'), { target: { value: '2027-01-20' } })
    fireEvent.change(screen.getByLabelText('Valor (R$)'), { target: { value: '900,00' } })
    fireEvent.click(screen.getByRole('button', { name: 'Salvar locação' }))

    await waitFor(() => expect(mockedApi.post).toHaveBeenCalledWith('/kitnets/102/alugar', expect.objectContaining({
      check_out: '2027-01-20', value: 900, value_kind: 'mensal',
    })))
    expect(await screen.findByText('Locação salva')).toBeInTheDocument()
  })
})

describe('trocar de kit', () => {
  it('mostra só os kits livres e envia a troca', async () => {
    mockedApi.get.mockImplementation((url: string) => {
      if (url === '/kitnets/hoje') return Promise.resolve({ data: today })
      if (url.endsWith('/kits-livres')) return Promise.resolve({ data: [{ id: 102, code: '102', label: 'Kit 102' }] })
      return Promise.resolve({ data: [] })
    })
    mockedApi.post.mockResolvedValue({ data: {} })
    renderAt('/kitnets/kit/202')

    fireEvent.click(await screen.findByRole('button', { name: 'Trocar o inquilino de kit' }))
    fireEvent.click(await screen.findByRole('button', { name: '102' }))
    expect(screen.getByText('Passar o inquilino do kit 202 para o kit 102.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar troca' }))

    await waitFor(() => expect(mockedApi.post).toHaveBeenCalledWith('/kitnets/reservas/9/trocar-kit', { apartment_id: 102 }))
    expect(await screen.findByText('Reserva passada do kit 202 para o kit 102.')).toBeInTheDocument()
  })
})
