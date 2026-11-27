import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

export default class extends Controller {
    static targets = ['canvas', 'empty'];
    static values = {
        labels: { type: Array, default: [] },
        datasets: { type: Array, default: [] },
        stacking: { type: Boolean, default: false },
        horizontal: { type: Boolean, default: false },
    };

    connect() {
        this.chartInstance = null;
        this.themeListener = () => this.applyThemeToChart();
        window.addEventListener('theme:changed', this.themeListener);

        const hasLabels = Array.isArray(this.labelsValue) && this.labelsValue.length > 0;
        const totalSum = (this.datasetsValue || []).reduce(
            (acc, ds) => acc + (Array.isArray(ds.data) ? ds.data.reduce((s, val) => s + Number(val || 0), 0) : 0),
            0
        );

        if (!hasLabels || totalSum === 0) {
            if (this.hasCanvasTarget) {
                this.canvasTarget.classList.add('d-none');
            }
            if (this.hasEmptyTarget) {
                this.emptyTarget.classList.remove('d-none');
                this.emptyTarget.classList.add('d-flex');
            }
            return;
        }

        if (this.hasEmptyTarget) {
            this.emptyTarget.classList.add('d-none');
            this.emptyTarget.classList.remove('d-flex');
        }
        if (this.hasCanvasTarget) {
            this.canvasTarget.classList.remove('d-none');
        }

        this.renderChart();
    }

    disconnect() {
        if (this.themeListener) {
            window.removeEventListener('theme:changed', this.themeListener);
            this.themeListener = null;
        }
        if (this.chartInstance) {
            this.chartInstance.destroy();
            this.chartInstance = null;
        }
    }

    isDarkMode() {
        return document.documentElement.getAttribute('data-bs-theme') === 'dark';
    }

    getThemeColors() {
        const isDark = this.isDarkMode();
        return {
            textColor: isDark ? '#a1a1a6' : '#6e6e73',
            gridColor: isDark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.06)',
            tooltipBg: isDark ? 'rgba(30, 30, 32, 0.96)' : 'rgba(255, 255, 255, 0.96)',
            tooltipTitle: isDark ? '#ffffff' : '#1d1d1f',
            tooltipBody: isDark ? '#e5e5ea' : '#3a3a3c',
            tooltipBorder: isDark ? 'rgba(255, 255, 255, 0.12)' : 'rgba(0, 0, 0, 0.08)',
        };
    }

    renderChart() {
        const canvas = this.hasCanvasTarget ? this.canvasTarget : this.element.querySelector('canvas');
        if (!canvas) {
            return;
        }

        if (this.chartInstance) {
            this.chartInstance.destroy();
        }

        const theme = this.getThemeColors();
        const isHorizontal = this.horizontalValue;

        const categoryScale = {
            stacked: this.stackingValue,
            grid: { display: false },
            ticks: {
                color: theme.textColor,
                autoSkip: !isHorizontal,
                font: { size: 11.5, weight: '500' },
            },
        };

        const valueScale = {
            stacked: this.stackingValue,
            beginAtZero: true,
            grid: { color: theme.gridColor },
            ticks: {
                precision: 0,
                color: theme.textColor,
                font: { size: 11.5 },
            },
        };

        this.chartInstance = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: this.labelsValue,
                datasets: (this.datasetsValue || []).map((ds) => ({
                    ...ds,
                    borderRadius: 6,
                    maxBarThickness: 42,
                })),
            },
            options: {
                indexAxis: isHorizontal ? 'y' : 'x',
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false,
                },
                scales: isHorizontal
                    ? { x: valueScale, y: categoryScale }
                    : { x: categoryScale, y: valueScale },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            color: theme.textColor,
                            usePointStyle: true,
                            boxWidth: 8,
                            padding: 16,
                            font: { size: 12, weight: '500' },
                        },
                    },
                    tooltip: {
                        backgroundColor: theme.tooltipBg,
                        titleColor: theme.tooltipTitle,
                        bodyColor: theme.tooltipBody,
                        borderColor: theme.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 10,
                        usePointStyle: true,
                    },
                },
            },
        });
    }

    applyThemeToChart() {
        if (!this.chartInstance) {
            return;
        }
        const theme = this.getThemeColors();
        const { scales, plugins } = this.chartInstance.options;

        scales.x.ticks.color = theme.textColor;
        scales.y.ticks.color = theme.textColor;
        if (this.horizontalValue) {
            scales.x.grid.color = theme.gridColor;
        } else {
            scales.y.grid.color = theme.gridColor;
        }

        plugins.legend.labels.color = theme.textColor;
        plugins.tooltip.backgroundColor = theme.tooltipBg;
        plugins.tooltip.titleColor = theme.tooltipTitle;
        plugins.tooltip.bodyColor = theme.tooltipBody;
        plugins.tooltip.borderColor = theme.tooltipBorder;
        this.chartInstance.update();
    }
}
