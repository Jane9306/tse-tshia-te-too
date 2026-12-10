import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import 'maplibre-gl/dist/maplibre-gl.css';
import './styles.css';
import App from './App';

createRoot(document.getElementById('root') as HTMLElement).render(
  <StrictMode>
    <App />
  </StrictMode>,
);

// 正式版（npm run build）才註冊 service worker，讓 App 可以安裝、沒網路也能打開。
// 開發時不註冊，避免改了程式卻看到快取裡的舊版。
if (import.meta.env.PROD && 'serviceWorker' in navigator && window.isSecureContext) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => { /* 不能註冊也能用，只是不能離線 */ });
  });
}
