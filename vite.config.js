import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import react from '@vitejs/plugin-react'

export default defineConfig({
  // Keep the previous manifest and hashed assets available while Laravel serves requests during a build.
  build: { emptyOutDir: false },
  plugins: [
    laravel({ input: ['resources/js/main.jsx', 'resources/js/enquiry-test.jsx'], refresh: true }),
    react(),
  ],
})
