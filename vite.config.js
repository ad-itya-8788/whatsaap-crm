import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import react from '@vitejs/plugin-react'

export default defineConfig({
  // Keep the previous manifest and hashed assets available while Laravel serves requests during a build.
  build: {
    emptyOutDir: false,
    rollupOptions: {
      output: {
        manualChunks: { 'react-runtime': ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/client'] },
      },
    },
  },
  plugins: [
    laravel({ input: ['resources/js/main.jsx', 'resources/js/admin-enquiry-form.jsx'], refresh: true }),
    react(),
  ],
})
