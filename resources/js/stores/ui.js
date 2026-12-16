import { defineStore } from 'pinia';
import { ref } from 'vue';

export const useUiStore = defineStore('ui', () => {
    const darkMode = ref(localStorage.getItem('netwatch:theme') === 'dark');
    const sidebarOpen = ref(false);
    const sidebarCollapsed = ref(localStorage.getItem('netwatch:sidebar-collapsed') === 'true');
    const autoRefreshEnabled = ref(true);
    const refreshIntervalSeconds = ref(Number(localStorage.getItem('netwatch:refresh')) || 15);

    function toggleDarkMode() {
        darkMode.value = !darkMode.value;
        document.documentElement.classList.toggle('dark', darkMode.value);
        localStorage.setItem('netwatch:theme', darkMode.value ? 'dark' : 'light');
    }

    function toggleSidebarCollapsed() {
        sidebarCollapsed.value = !sidebarCollapsed.value;
        localStorage.setItem('netwatch:sidebar-collapsed', sidebarCollapsed.value ? 'true' : 'false');
    }

    function setRefreshInterval(seconds) {
        refreshIntervalSeconds.value = seconds;
        localStorage.setItem('netwatch:refresh', String(seconds));
    }

    return {
        darkMode,
        sidebarOpen,
        sidebarCollapsed,
        autoRefreshEnabled,
        refreshIntervalSeconds,
        toggleDarkMode,
        toggleSidebarCollapsed,
        setRefreshInterval,
    };
});
