import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Build a single self-contained IIFE bundle (React inlined) plus one CSS file,
// with stable, unhashed names so the WordPress plugin can enqueue them directly.
// Output goes to ../assets/app so the shipped plugin serves the built bundle.
export default defineConfig({
  plugins: [react()],
  // Library mode doesn't set NODE_ENV, so React would ship its dev build and
  // reference `process` (undefined in the browser). Pin it to production.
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
      output: { assetFileNames: 'wpz-pis.[ext]' },
    },
  },
})
