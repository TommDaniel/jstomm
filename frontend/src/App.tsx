import { BrowserRouter as Router, Routes, Route, useLocation } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { useLenis } from '@/lib/lenis'
import LandingPage from './pages/LandingPage'
import LoginPage from './pages/auth/LoginPage'
import AreaPessoalPage from './pages/AreaPessoalPage'
import AlbumListPage from './pages/gallery/AlbumListPage'
import AlbumDetailPage from './pages/gallery/AlbumDetailPage'
import RadiosPage from './pages/radio/RadiosPage'
import ApartamentosPage from './pages/rental/ApartamentosPage'
import ApartamentoDetailPage from './pages/rental/ApartamentoDetailPage'
import AgendaLocacoesPage from './pages/rental/AgendaLocacoesPage'
import ProtectedRoute from './components/ProtectedRoute'
import KitnetsLayout from './pages/kitnets/KitnetsLayout'
import EntrarPage from './pages/kitnets/EntrarPage'
import HojePage from './pages/kitnets/HojePage'
import KitPage from './pages/kitnets/KitPage'
import LancarPage from './pages/kitnets/LancarPage'
import NumerosPage from './pages/kitnets/NumerosPage'

const queryClient = new QueryClient()

function AppContent() {
  // Rolagem suave é enfeite do site da família; no painel das kitnets atrapalha.
  useLenis(!useLocation().pathname.startsWith('/kitnets'))

  return (
    <Routes>
      <Route path="/" element={<LandingPage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route path="/kitnets/entrar" element={<EntrarPage />} />
      <Route
        path="/kitnets"
        element={
          <ProtectedRoute>
            <KitnetsLayout />
          </ProtectedRoute>
        }
      >
        <Route index element={<HojePage />} />
        <Route path="kit/:id" element={<KitPage />} />
        <Route path="lancar" element={<LancarPage />} />
        <Route path="numeros" element={<NumerosPage />} />
      </Route>
      <Route
        path="/area-pessoal"
        element={
          <ProtectedRoute>
            <AreaPessoalPage />
          </ProtectedRoute>
        }
      >
        <Route path="albuns" element={<AlbumListPage />} />
        <Route path="albuns/:id" element={<AlbumDetailPage />} />
        <Route path="radios" element={<RadiosPage />} />
        <Route path="locacoes" element={<ApartamentosPage />} />
        <Route path="locacoes/agenda" element={<AgendaLocacoesPage />} />
        <Route path="locacoes/:id" element={<ApartamentoDetailPage />} />
      </Route>
    </Routes>
  )
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <Router>
          <AppContent />
        </Router>
      </AuthProvider>
    </QueryClientProvider>
  )
}
