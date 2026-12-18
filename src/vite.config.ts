import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Build a single IIFE bundle plus one CSS file, with stable, unhashed names so
// the WordPress plugin can enqueue them directly. Output goes to ../assets/app
// so the shipped plugin serves the built bundle.
//
// React is NOT bundled: it comes from WordPress's `wp-element` script, which
// the admin lists as a dependency. Plugin Check reports an inlined react-dom as
// an error (`inlined_react_dom`), and a private copy of React breaks when core
// moves to a new major. `react` maps to `window.React`, and `react-dom/client`
// to `wp.element`, which has had `createRoot` since WordPress 6.2 (React 18),
// our floor. JSX goes through a local runtime built on that same React, since
// WordPress only ships `react-jsx-runtime` from 6.6.
export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      'react/jsx-runtime': fileURLToPath(new URL('./src/wp-jsx-runtime.ts', import.meta.url)),
      'react/jsx-dev-runtime': fileURLToPath(new URL('./src/wp-jsx-runtime.ts', import.meta.url)),
    },
  },
  // Library mode doesn't set NODE_ENV. Nothing bundled reads it now that React
  // is external, but keep it pinned so a future dependency cannot ship its dev
  // build or reference `process` (undefined in the browser).
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    outDir: '../plugin/assets/app',
    emptyOutDir: true,
    lib: {
      entry: 'src/main.tsx',
      formats: ['iife'],
      name: 'WpzPisApp',
      fileName: () => 'wpz-pis.js',
    },
    rollupOptions: {
      external: ['react', 'react-dom', 'react-dom/client'],
      output: {
        assetFileNames: 'wpz-pis.[ext]',
        globals: {
          react: 'React',
          'react-dom': 'ReactDOM',
          'react-dom/client': 'wp.element',
        },
      },
    },
  },
})
