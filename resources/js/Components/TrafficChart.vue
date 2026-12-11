<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    CategoryScale,
    Chart,
    Filler,
    Legend,
    LinearScale,
    LineController,
    LineElement,
    PointElement,
    Tooltip,
} from 'chart.js';
import { useUiStore } from '@/stores/ui';

Chart.register(LineController, LineElement, PointElement, LinearScale, CategoryScale, Filler, Tooltip, Legend);

const props = defineProps({
    labels: { type: Array, default: () => [] },
    rxBps: { type: Array, default: () => [] },
    txBps: { type: Array, default: () => [] },
    unit: { type: String, default: 'Mbps' },
    divisor: { type: Number, default: 1000000 },
    heightClass: { type: String, default: 'h-72' },
    compact: { type: Boolean, default: false },
});

const canvasRef = ref(null);
const ui = useUiStore();
let chartInstance = null;

function buildDataset() {
    const div = props.divisor || 1000000;
    const hidePoints = props.compact ? props.labels.length > 20 : props.labels.length > 40;

    return {
        labels: props.labels,
        datasets: [
            {
                label: `Download (${props.unit})`,
                data: props.rxBps.map((v) => Number((v / div).toFixed(2))),
                borderColor: '#2563eb',
                backgroundColor: 'rgba(37, 99, 235, 0.14)',
                borderWidth: 2,
                fill: true,
                tension: 0.3,
                pointRadius: hidePoints ? 0 : 2,
            },
            {
                label: `Upload (${props.unit})`,
                data: props.txBps.map((v) => Number((v / div).toFixed(2))),
                borderColor: '#10b981',
                backgroundColor: 'rgba(16, 185, 129, 0.10)',
                borderWidth: 2,
                fill: true,
                tension: 0.3,
                pointRadius: hidePoints ? 0 : 2,
            },
        ],
    };
}

function renderChart() {
    if (!canvasRef.value) return;
    if (chartInstance) {
        chartInstance.destroy();
    }

    const dark = ui.darkMode;
    const gridColor = dark ? 'rgba(148, 163, 184, 0.15)' : 'rgba(148, 163, 184, 0.25)';
    const textColor = dark ? '#cbd5e1' : '#475569';

    chartInstance = new Chart(canvasRef.value, {
        type: 'line',
        data: buildDataset(),
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    position: 'top',
                    labels: {
                        color: textColor,
                        boxWidth: props.compact ? 10 : 12,
                        font: { size: props.compact ? 11 : 12 },
                        usePointStyle: true,
                    },
                },
                tooltip: {
                    callbacks: {
                        label: (ctx) => `${ctx.dataset.label}: ${ctx.parsed.y} ${props.unit}`,
                    },
                },
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        color: textColor,
                        maxTicksLimit: props.compact ? 6 : 10,
                        font: { size: props.compact ? 10 : 11 },
                    },
                },
                y: {
                    beginAtZero: true,
                    grid: { color: gridColor },
                    ticks: {
                        color: textColor,
                        maxTicksLimit: props.compact ? 5 : 8,
                        font: { size: props.compact ? 10 : 11 },
                        callback: (val) => `${val} ${props.unit}`,
                    },
                },
            },
        },
    });
}

function syncChartData() {
    if (!chartInstance) {
        renderChart();
        return;
    }

    chartInstance.data = buildDataset();
    chartInstance.options.plugins.tooltip.callbacks.label = (ctx) => `${ctx.dataset.label}: ${ctx.parsed.y} ${props.unit}`;
    chartInstance.options.scales.y.ticks.callback = (val) => `${val} ${props.unit}`;
    chartInstance.update('none');
}

onMounted(renderChart);
watch(() => [props.labels, props.rxBps, props.txBps, props.unit, props.divisor], syncChartData, { deep: true });
watch(() => [ui.darkMode, props.compact], renderChart);
onBeforeUnmount(() => chartInstance?.destroy());
</script>

<template>
    <div :class="['relative w-full', heightClass]">
        <canvas ref="canvasRef" />
    </div>
</template>
