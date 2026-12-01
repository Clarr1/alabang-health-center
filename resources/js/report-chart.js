export default (payload) => {
    let chart = null;
    let disposed = false;
    return {
        failed: false,
        init() {
            this.$nextTick(async () => {
                if (!this.$refs.canvas) return;
                try {
                    const { default: Chart } = await import('chart.js/auto');
                    if (disposed || !this.$el.isConnected) return;
                    const colors = ['#a8dcf0', '#f4a5c4', '#99cbb9', '#c4b5da', '#ebc78a', '#b7c4d7'];
                    const doughnut = payload.type === 'doughnut';
                    Chart.getChart(this.$refs.canvas)?.destroy();
                    chart = new Chart(this.$refs.canvas, {
                        type: payload.type,
                        data: {
                            labels: payload.labels,
                            datasets: payload.datasets.map((series, index) => ({
                                ...series,
                                backgroundColor: doughnut ? colors : colors[index % colors.length],
                                borderColor: doughnut ? '#ffffff' : colors[index % colors.length],
                                borderWidth: 2, borderRadius: payload.type === 'bar' ? 4 : 0,
                                maxBarThickness: 22, tension: 0.2, pointRadius: payload.labels.length > 40 ? 0 : 3,
                            })),
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 250 },
                            indexAxis: payload.horizontal ? 'y' : 'x',
                            plugins: {
                                legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, color: '#727d91', font: { family: 'Figtree, sans-serif', size: 11 } } },
                                tooltip: { backgroundColor: '#293952', padding: 10 },
                            },
                            ...(doughnut ? { cutout: '68%' } : {
                                scales: {
                                    x: { beginAtZero: true, grid: { display: !!payload.horizontal, color: '#edf0f5' }, ticks: { color: '#727d91', precision: 0, maxTicksLimit: 6, callback(value) { const text = this.getLabelForValue(value); return text.length > 24 ? text.slice(0, 24) + '…' : text; } } },
                                    y: { beginAtZero: true, grid: { display: !payload.horizontal, color: '#edf0f5' }, ticks: { color: '#727d91', precision: 0, callback(value) { const text = String(this.getLabelForValue(value)); return text.length > 24 ? text.slice(0, 24) + '…' : text; } } },
                                },
                            }),
                        },
                    });
                } catch (error) {
                    if (!disposed) this.failed = true;
                    console.error('Unable to display report chart.', error);
                }
            });
        },
        destroy() {
            disposed = true;
            chart?.destroy();
            chart = null;
        },
    };
};
