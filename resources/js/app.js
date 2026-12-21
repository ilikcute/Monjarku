import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { createPinia } from 'pinia';
import '../css/app.css';

const pages = import.meta.glob('./Pages/**/*.vue');

function recoverStaleChunk(targetUrl) {
    try {
        const key = 'netwatch:chunk-reload-at';
        const last = Number(sessionStorage.getItem(key) || 0);
        if (Date.now() - last > 10_000) {
            sessionStorage.setItem(key, String(Date.now()));
            window.location.assign(targetUrl || window.location.href);
        }
    } catch {
        window.location.assign(targetUrl || window.location.href);
    }
}

window.addEventListener('vite:preloadError', () => {
    recoverStaleChunk(window.location.href);
});

createInertiaApp({
    title: (title) => (title ? `${title} — NetWatch` : 'NetWatch — Monitoring Jaringan'),
    http: {
        xsrfCookieName: 'MONJARKU-XSRF-TOKEN',
    },
    resolve: (name, page) => {
        const loader = pages[`./Pages/${name}.vue`];
        if (!loader) {
            throw new Error(`Halaman "${name}" tidak ditemukan.`);
        }

        return loader().catch((err) => {
            recoverStaleChunk(page?.url);
            throw err;
        });
    },
    setup({ el, App, props, plugin }) {
        const pinia = createPinia();

        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(pinia)
            .mount(el);
    },
    progress: {
        color: '#2563eb',
    },
});
