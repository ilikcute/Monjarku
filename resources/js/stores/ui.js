import { defineStore } from 'pinia';
import { ref } from 'vue';

export const useUiStore = defineStore('ui', () => {
    const darkMode = ref(localStorage.getItem('netwatch:theme') === 'dark');
    const sidebarOpen = ref(false);
    const autoRefreshEnabled = ref(true);
    const refreshIntervalSeconds = ref(Number(localStorage.getItem('netwatch:refresh')) || 15);

    function toggleDarkMode() {
        darkMode.value = !darkMode.value;
        document.documentElement.classList.toggle('dark', darkMode.value);
        localStorage.setItem('netwatch:theme', darkMode.value ? 'dark' : 'light');
    }

    function setRefreshInterval(seconds) {
        refreshIntervalSeconds.value = seconds;
        localStorage.setItem('netwatch:refresh', String(seconds));
    }

    return {
        darkMode,
        sidebarOpen,
        autoRefreshEnabled,
        refreshIntervalSeconds,
        toggleDarkMode,
        setRefreshInterval,
    };
});
