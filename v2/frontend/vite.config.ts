import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [vue()],
  // En dev, l'API PHP tourne sur :8080 (php -S dans WSL). Si localhost n'est pas relayé vers WSL,
  // définir API_TARGET (ex. http://<ip WSL>:8080).
  server: { proxy: { '/api': process.env.API_TARGET ?? 'http://localhost:8080' } },
})
