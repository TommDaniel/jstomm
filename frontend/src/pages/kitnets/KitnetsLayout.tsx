import { NavLink, Outlet } from 'react-router-dom'
import { usePwaHead } from './usePwaHead'
import './kitnets.css'

const NAV = [
  {
    to: '/kitnets',
    label: 'Hoje',
    end: true,
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" aria-hidden="true">
        <rect x="4" y="3" width="16" height="18" rx="1.5" />
        <path d="M8 7h2M14 7h2M8 11h2M14 11h2M10 21v-4h4v4" />
      </svg>
    ),
  },
  {
    to: '/kitnets/lancar',
    label: 'Lançar',
    end: false,
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" aria-hidden="true">
        <circle cx="12" cy="12" r="9" />
        <path d="M12 7.5v9M7.5 12h9" />
      </svg>
    ),
  },
  {
    to: '/kitnets/numeros',
    label: 'Números',
    end: false,
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" aria-hidden="true">
        <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />
      </svg>
    ),
  },
]

export default function KitnetsLayout() {
  usePwaHead()
  return (
    <div className="kn">
      <Outlet />
      <nav className="kn-nav" aria-label="Menu das kitnets">
        <ul>
          {NAV.map((item) => (
            <li key={item.to}>
              <NavLink to={item.to} end={item.end}>
                {item.icon}
                {item.label}
              </NavLink>
            </li>
          ))}
        </ul>
      </nav>
    </div>
  )
}
