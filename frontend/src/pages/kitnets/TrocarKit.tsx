import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import { apiError } from '@/lib/kitnets'

interface FreeKit {
  id: number
  code: string | null
  label: string
}

/**
 * Troca uma reserva de kit (ex.: anúncio do 101, hóspede no 106).
 * Mostra só os kits livres durante todo o período da reserva.
 */
export default function TrocarKit({ bookingId, what, fromCode, onDone }: { bookingId: number; what: string; fromCode: string; onDone: (msg: string) => void }) {
  const queryClient = useQueryClient()
  const [open, setOpen] = useState(false)
  const [target, setTarget] = useState<FreeKit | null>(null)

  const { data: free = [], isLoading } = useQuery<FreeKit[]>({
    queryKey: ['kitnets', 'livres', bookingId],
    queryFn: () => api.get<FreeKit[]>(`/kitnets/reservas/${bookingId}/kits-livres`).then((r) => r.data),
    enabled: open,
  })

  const move = useMutation({
    mutationFn: () => api.post(`/kitnets/reservas/${bookingId}/trocar-kit`, { apartment_id: target!.id }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['kitnets'] })
      onDone(`Reserva passada do kit ${fromCode} para o kit ${target!.code ?? target!.label}.`)
      setOpen(false)
      setTarget(null)
    },
  })

  if (!open) {
    return (
      <button type="button" className="kn-btn is-secondary" onClick={() => setOpen(true)}>
        Trocar {what} de kit
      </button>
    )
  }

  return (
    <div className="kn-sheet">
      <p style={{ marginTop: 0, fontSize: 21, fontWeight: 700 }}>Para qual kit?</p>
      {isLoading && <p className="kn-muted">Procurando kits livres…</p>}
      {!isLoading && free.length === 0 && <p>Nenhum kit está livre durante todo esse período.</p>}
      <div className="kn-choice">
        {free.map((k) => (
          <button key={k.id} type="button" aria-pressed={target?.id === k.id} onClick={() => setTarget(k)}>
            {k.code ?? k.label}
          </button>
        ))}
      </div>
      {target && (
        <p className="kn-summary">
          Passar {what} do kit {fromCode} para o kit {target.code ?? target.label}.
        </p>
      )}
      {move.isError && <p className="kn-error" role="alert">{apiError(move.error)}</p>}
      <div className="kn-actions">
        <button type="button" className="kn-btn" disabled={!target || move.isPending} onClick={() => move.mutate()}>
          {move.isPending ? 'Salvando…' : 'Confirmar troca'}
        </button>
        <button type="button" className="kn-btn is-secondary" onClick={() => { setOpen(false); setTarget(null) }}>
          Cancelar
        </button>
      </div>
    </div>
  )
}
