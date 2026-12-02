/* Dashboard-only charts; the server-rendered tables remain usable without CDN/JS. */
(() => {
  'use strict';
  const source = document.getElementById('dashboard-chart-data');
  if (!source) return;
  const status = (name, message) => {
    const node = document.querySelector('[data-dashboard-chart-status="' + name + '"]');
    if (node) node.textContent = message;
  };
  const fallback = message => {
    status('sales', message);
    status('categories', message);
  };
  if (typeof window.Chart !== 'function') {
    fallback('Interactive charts are unavailable. View the saved figures in the table below.');
    return;
  }
  let data;
  try {
    data = JSON.parse(source.textContent);
    const series = data.sales;
    const categories = data.categories;
    const validValues = values => Array.isArray(values)
      && values.every(value => typeof value === 'number' && Number.isFinite(value) && value >= 0);
    if (!series || !categories || !Array.isArray(series.labels) || series.labels.length !== 14
        || !series.labels.every(label => typeof label === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(label))
        || !validValues(series.values) || series.values.length !== 14
        || !validValues(series.orders) || series.orders.length !== 14
        || !Array.isArray(categories.labels) || !categories.labels.every(label => typeof label === 'string')
        || !validValues(categories.values) || categories.values.length !== categories.labels.length
        || !validValues(categories.units) || categories.units.length !== categories.labels.length) {
      throw new Error('Unexpected chart data.');
    }
  } catch (_) {
    fallback('The chart could not be prepared. View the saved figures in the table below.');
    return;
  }
  const number = new Intl.NumberFormat('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const peso = value => '\u20b1' + number.format(value);
  const compact = new Intl.NumberFormat('en-US', {notation: 'compact', maximumFractionDigits: 1});
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
  const font = {family: '-apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif', size: 13};
  const colors = ['#1B3A57', '#2EA9B0', '#EF7EAC', '#7CA6CA', '#E9B64F', '#7C99A3', '#A47DB0', '#768470'];
  const create = (name, canvasId, frameId, detailsId, config) => {
    const canvas = document.getElementById(canvasId);
    const frame = document.getElementById(frameId);
    if (!canvas || !frame) return;
    let chart;
    try {
      frame.hidden = false;
      chart = new window.Chart(canvas, config);
      const details = document.getElementById(detailsId);
      if (details) details.open = false;
      status(name, 'Hover or tap the chart to explore. The saved figures are also available below.');
    } catch (_) {
      frame.hidden = true;
      chart?.destroy();
      status(name, 'The chart could not be displayed. View the saved figures in the table below.');
    }
  };
  const common = {
    responsive: true,
    maintainAspectRatio: false,
    animation: reducedMotion ? false : {duration: 450},
    color: '#1B3A57',
    font,
    plugins: {legend: {display: false}},
  };
  create('sales', 'sales-trends-chart', 'sales-chart-frame', 'sales-data-summary', {
    type: 'line',
    data: {
      labels: data.sales.labels,
      datasets: [{
        label: 'Recognized order value',
        data: data.sales.values,
        borderColor: colors[0],
        backgroundColor: 'rgba(46,169,176,.12)',
        pointBackgroundColor: '#2EA9B0',
        pointBorderColor: '#FFFFFF',
        pointRadius: 3,
        pointHoverRadius: 6,
        pointHitRadius: 16,
        borderWidth: 3,
        tension: 0.25,
        fill: true,
      }],
    },
    options: {
      ...common,
      interaction: {mode: 'index', intersect: false},
      scales: {
        x: {
          grid: {display: false},
          ticks: {color: '#586B79', maxRotation: 0, autoSkip: true, maxTicksLimit: 7,
            callback(value) {
              const date = this.getLabelForValue(value);
              return date.slice(5).replace('-', '/');
            }},
        },
        y: {beginAtZero: true, grid: {color: '#E8EEF2'}, border: {display: false},
          ticks: {color: '#586B79', callback: value => '\u20b1' + compact.format(value)}},
      },
      plugins: {
        legend: {display: false},
        tooltip: {backgroundColor: '#1B3A57', padding: 12,
          callbacks: {
            label: context => 'Recognized value: ' + peso(context.parsed.y),
            afterLabel: context => 'Orders placed: ' + data.sales.orders[context.dataIndex],
          }},
      },
    },
  });
  if (data.categories.values.some(value => value > 0)) {
    create('categories', 'category-performance-chart', 'category-chart-frame', 'category-data-summary', {
      type: 'pie',
      data: {labels: data.categories.labels, datasets: [{
        label: 'Recognized merchandise value',
        data: data.categories.values,
        backgroundColor: colors,
        borderColor: '#FFFFFF',
        borderWidth: 3,
        hoverOffset: 8,
      }]},
      options: {
        ...common,
        layout: {padding: 8},
        plugins: {
          legend: {display: true, position: 'bottom',
            labels: {color: '#1B3A57', usePointStyle: true, boxWidth: 10, padding: 16, font}},
          tooltip: {backgroundColor: '#1B3A57', padding: 12,
            callbacks: {label: context => {
              const total = data.categories.values.reduce((sum, value) => sum + value, 0);
              const share = total > 0 ? context.parsed / total * 100 : 0;
              return context.label + ': ' + peso(context.parsed) + ' (' + share.toFixed(1) + '%)';
            }}},
        },
      },
    });
  }
})();
