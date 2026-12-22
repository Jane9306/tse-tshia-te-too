// Vite：開發時提供網頁（http://localhost:5173），/api 轉給後端；npm run build 產生 dist/ 給正式版使用
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

const API_URL = process.env.API_URL || 'http://localhost:8000';

export default defineConfig({
  plugins: [react()],
  server: {
    host: true,
    port: 5173,
    allowedHosts: true, // 讓手機透過 Cloudflare 通道的網址也能連
    // Windows 的 Docker 掛載資料夾收不到檔案變更通知，改用輪詢才會自動重新整理
    watch: process.env.CHOKIDAR_USEPOLLING ? { usePolling: true, interval: 500 } : undefined,
    proxy: { '/api': { target: API_URL, changeOrigin: true } },
  },
  build: { outDir: 'dist', chunkSizeWarningLimit: 1600 },
});
