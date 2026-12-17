import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [vue()],
  // En dev, l'API PHP tourne sur :8080 (php -S dans WSL)
  server: { proxy: { '/api': 'http://localhost:8080' } },
})
