<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    ArcElement,
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    DoughnutController,
    Legend,
    LinearScale,
    Tooltip,
} from 'chart.js';
import { useUiStore } from '@/stores/ui';

Chart.register(BarController, BarElement, DoughnutController, ArcElement, CategoryScale, LinearScale, Tooltip, Legend);

const props = defineProps({
    type: { type: String, default: 'bar' },
    labels: { type: Array, default: () => [] },
    datasets: { type: Array, default: () => [] },
    unit: { type: String, default: '' },
    heightClass: { type: String, default: 'h-64' },
});

const canvasRef = ref(null);
const ui = useUiStore();
let chartInstance = null;

function renderChart() {
    if (!canvasRef.value) return;
    if (chartInstance) chartInstance.destroy();

    const dark = ui.darkMode;
    const gridColor = dark ? 'rgba(148, 163, 184, 0.15)' : 'rgba(148, 163, 184, 0.25)';
    const textColor = dark ? '#cbd5e1' : '#475569';

    chartInstance = new Chart(canvasRef.value, {
        type: props.type,
        data: {
            labels: props.labels,
            datasets: props.datasets,
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: props.type === 'doughnut' ? 'right' : 'top',
                    labels: { color: textColor, boxWidth: 12 },
                },
                tooltip: {
                    callbacks: {
                        label: (ctx) => {
                            const val = typeof ctx.parsed === 'object' ? ctx.parsed.y : ctx.parsed;
                            return `${ctx.dataset.label || ctx.label}: ${val}${props.unit ? ` ${props.unit}` : ''}`;
                        },
                    },
                },
            },
            scales:
                props.type === 'doughnut'
                    ? {}
                    : {
                          x: { grid: { display: false }, ticks: { color: textColor } },
                          y: { beginAtZero: true, grid: { color: gridColor }, ticks: { color: textColor } },
                      },
        },
    });
}

onMounted(renderChart);
watch(() => [props.labels, props.datasets, props.type, ui.darkMode], renderChart, { deep: true });
onBeforeUnmount(() => chartInstance?.destroy());
</script>

<template>
    <div :class="['relative w-full', heightClass]">
        <canvas ref="canvasRef" />
    </div>
</template>
