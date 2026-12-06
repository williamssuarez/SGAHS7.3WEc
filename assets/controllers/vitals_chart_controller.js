import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

export default class extends Controller {
    static values = {
        labels: Array,
        temp: Array,
        fc: Array
    }

    connect() {
        this.renderChart();

        this.themeObserver = new MutationObserver(() => {
            this.applyTheme();
        });
        this.themeObserver.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['data-bs-theme']
        });

        this.onTabShown = () => {
            if (this.chart) {
                this.chart.resize();
            }
        };
        document.addEventListener('shown.bs.tab', this.onTabShown);
    }

    disconnect() {
        if (this.themeObserver) {
            this.themeObserver.disconnect();
        }
        if (this.onTabShown) {
            document.removeEventListener('shown.bs.tab', this.onTabShown);
        }
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
    }

    getThemeColors() {
        const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        return {
            isDark,
            text: isDark ? '#e5e5ea' : '#3a3a3c',
            muted: isDark ? '#a1a1a6' : '#6e6e73',
            grid: isDark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.06)',
            tooltipBg: isDark ? 'rgba(28, 28, 30, 0.95)' : 'rgba(255, 255, 255, 0.96)',
            tooltipBorder: isDark ? 'rgba(255, 255, 255, 0.14)' : 'rgba(0, 0, 0, 0.08)',
            tempColor: isDark ? '#ffd60a' : '#f59e0b',
            fcColor: isDark ? '#ff453a' : '#ff3b30',
        };
    }

    renderChart() {
        const canvas = this.element.querySelector('canvas');
        if (!canvas) {
            return;
        }
        const ctx = canvas.getContext('2d');
        const palette = this.getThemeColors();

        if (this.chart) {
            this.chart.destroy();
        }

        this.chart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: this.labelsValue,
                datasets: [
                    {
                        label: 'Temperatura (°C)',
                        data: this.tempValue,
                        borderColor: palette.tempColor,
                        backgroundColor: palette.tempColor,
                        yAxisID: 'yTemp',
                        tension: 0.35,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    },
                    {
                        label: 'Frec. Cardíaca (lpm)',
                        data: this.fcValue,
                        borderColor: palette.fcColor,
                        backgroundColor: palette.fcColor,
                        yAxisID: 'yFC',
                        tension: 0.35,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        labels: {
                            color: palette.text,
                            usePointStyle: true,
                            padding: 16
                        }
                    },
                    tooltip: {
                        backgroundColor: palette.tooltipBg,
                        titleColor: palette.text,
                        bodyColor: palette.text,
                        borderColor: palette.tooltipBorder,
                        borderWidth: 1
                    }
                },
                scales: {
                    x: {
                        ticks: { color: palette.muted },
                        grid: { display: false }
                    },
                    yTemp: {
                        type: 'linear',
                        display: true,
                        position: 'left',
                        title: { display: true, text: 'Temperatura (°C)', color: palette.tempColor },
                        ticks: { color: palette.muted },
                        grid: { color: palette.grid },
                        suggestedMin: 35,
                        suggestedMax: 40
                    },
                    yFC: {
                        type: 'linear',
                        display: true,
                        position: 'right',
                        title: { display: true, text: 'Latidos por min (lpm)', color: palette.fcColor },
                        ticks: { color: palette.muted },
                        grid: { drawOnChartArea: false },
                        suggestedMin: 40,
                        suggestedMax: 150
                    }
                }
            }
        });
    }

    applyTheme() {
        if (!this.chart) {
            return;
        }
        const palette = this.getThemeColors();
        this.chart.data.datasets[0].borderColor = palette.tempColor;
        this.chart.data.datasets[0].backgroundColor = palette.tempColor;
        this.chart.data.datasets[1].borderColor = palette.fcColor;
        this.chart.data.datasets[1].backgroundColor = palette.fcColor;
        this.chart.options.plugins.legend.labels.color = palette.text;
        this.chart.options.plugins.tooltip.backgroundColor = palette.tooltipBg;
        this.chart.options.plugins.tooltip.titleColor = palette.text;
        this.chart.options.plugins.tooltip.bodyColor = palette.text;
        this.chart.options.plugins.tooltip.borderColor = palette.tooltipBorder;
        this.chart.options.scales.x.ticks.color = palette.muted;
        this.chart.options.scales.yTemp.title.color = palette.tempColor;
        this.chart.options.scales.yTemp.ticks.color = palette.muted;
        this.chart.options.scales.yTemp.grid.color = palette.grid;
        this.chart.options.scales.yFC.title.color = palette.fcColor;
        this.chart.options.scales.yFC.ticks.color = palette.muted;
        this.chart.update('none');
    }
}
