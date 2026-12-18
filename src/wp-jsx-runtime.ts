/**
 * `react/jsx-runtime` built on WordPress's own React.
 *
 * React comes from WordPress (`wp-element`), not from this bundle: Plugin Check
 * rejects an inlined react-dom, and a second React copy breaks when core moves
 * to a new major. WordPress only ships a jsx-runtime script (`react-jsx-runtime`)
 * from 6.6, and this plugin supports 6.2, so the automatic JSX transform is
 * pointed here instead (see the alias in vite.config.ts).
 *
 * `createElement` reads `children` straight from the props object when no
 * child arguments are passed, and pulls `key` and `ref` out of it, which is
 * exactly what the automatic runtime's `jsx()` does.
 */
import { createElement, Fragment } from 'react'

type Props = Record<string, unknown>

export function jsx(type: Parameters<typeof createElement>[0], props: Props, key?: string) {
  return createElement(type, key === undefined ? props : { ...props, key })
}

export const jsxs = jsx

export { Fragment }
