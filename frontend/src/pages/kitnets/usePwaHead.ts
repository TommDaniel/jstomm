import { useEffect } from 'react'

/**
 * Liga o "app" das kitnets só nas telas /kitnets: manifesto, cor da barra e
 * ícone da tela inicial. O resto do site (álbum, rádios) continua um site comum.
 */
export function usePwaHead() {
  useEffect(() => {
    const added: Element[] = []
    const add = (tag: string, attrs: Record<string, string>) => {
      const el = document.createElement(tag)
      Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, v))
      document.head.appendChild(el)
      added.push(el)
    }
    add('link', { rel: 'manifest', href: '/pwa/manifest.webmanifest' })
    add('meta', { name: 'theme-color', content: '#1B2A24' })
    add('link', { rel: 'apple-touch-icon', href: '/pwa/apple-touch-icon.png' })
    add('meta', { name: 'apple-mobile-web-app-capable', content: 'yes' })
    add('meta', { name: 'mobile-web-app-capable', content: 'yes' })
    add('meta', { name: 'apple-mobile-web-app-title', content: 'Kitnets' })
    add('meta', { name: 'apple-mobile-web-app-status-bar-style', content: 'default' })

    const previousTitle = document.title
    document.title = 'Kitnets da Vó'

    return () => {
      added.forEach((el) => el.remove())
      document.title = previousTitle
    }
  }, [])
}
