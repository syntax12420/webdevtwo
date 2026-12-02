const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'admin-dashboard.js'), 'utf8');
const values = () => ({
  sales: {labels: Array.from({length: 14}, (_, i) => '2026-11-' + String(i + 1).padStart(2, '0')),
    values: [2400, ...Array(13).fill(0)], orders: [2, ...Array(13).fill(0)]},
  categories: {labels: ['Mattresses', 'Pillows'], values: [2400, 600], units: [2, 5]},
});
function setup({payload = values(), missingLibrary = false, failChart = false, reduced = false} = {}) {
  const nodes = new Map([
    ['dashboard-chart-data', {textContent: typeof payload === 'string' ? payload : JSON.stringify(payload)}],
    ['sales-trends-chart', {}], ['category-performance-chart', {}],
    ['sales-chart-frame', {hidden: true}], ['category-chart-frame', {hidden: true}],
    ['sales-data-summary', {open: true}], ['category-data-summary', {open: true}],
  ]);
  const statuses = {sales: {textContent: ''}, categories: {textContent: ''}};
  const charts = [];
  const document = {
    getElementById: id => nodes.get(id),
    querySelector: selector => statuses[selector.includes('"sales"') ? 'sales' : 'categories'],
  };
  const window = {matchMedia: () => ({matches: reduced})};
  if (!missingLibrary) window.Chart = function (canvas, config) {
    if (failChart) throw new Error('Simulated canvas failure');
    charts.push({canvas, config});
  };
  vm.runInNewContext(source, {document, window, Intl});
  return {nodes, charts, statuses};
}

test('actual chart initializer retains fourteen zero-filled dates and formats saved peso amounts', () => {
  const ui = setup();
  assert.equal(ui.charts.length, 2);
  const sales = ui.charts[0].config;
  assert.equal(sales.type, 'line');
  assert.equal(sales.data.labels.length, 14);
  assert.equal(sales.data.datasets[0].data[13], 0);
  assert.equal(sales.options.plugins.tooltip.callbacks.label({parsed: {y: 2400}}), 'Recognized value: ₱2,400.00');
  assert.equal(sales.options.plugins.tooltip.callbacks.afterLabel({dataIndex: 0}), 'Orders placed: 2');
  assert.equal(ui.nodes.get('sales-chart-frame').hidden, false);
  assert.equal(ui.nodes.get('sales-data-summary').open, false);
  assert.equal(sales.options.maintainAspectRatio, false);
});

test('category pie uses recorded values and share percentages with interactive legend', () => {
  const ui = setup();
  const pie = ui.charts[1].config;
  assert.equal(pie.type, 'pie');
  assert.equal(pie.options.plugins.legend.display, true);
  assert.equal(pie.options.plugins.tooltip.callbacks.label({label: 'Mattresses', parsed: 2400}),
    'Mattresses: ₱2,400.00 (80.0%)');
  assert.equal(ui.nodes.get('category-chart-frame').hidden, false);
  assert.equal(ui.nodes.get('category-data-summary').open, false);
});

test('blocked CDN preserves visible server-rendered tables and reports chart unavailability', () => {
  const ui = setup({missingLibrary: true});
  assert.equal(ui.charts.length, 0);
  assert.equal(ui.nodes.get('sales-data-summary').open, true);
  assert.equal(ui.nodes.get('category-data-summary').open, true);
  assert.equal(ui.nodes.get('sales-chart-frame').hidden, true);
  assert.match(ui.statuses.sales.textContent, /unavailable/);
});

test('empty categories never produce fabricated slices and zero-sales line remains truthful', () => {
  const payload = values();
  payload.sales.values.fill(0);
  payload.categories = {labels: [], values: [], units: []};
  const ui = setup({payload});
  assert.equal(ui.charts.length, 1);
  assert.ok(ui.charts[0].config.data.datasets[0].data.every(value => value === 0));
  assert.equal(ui.nodes.get('category-chart-frame').hidden, true);
});

test('invalid series or JSON fail closed with readable fallback tables', () => {
  for (const payload of ['{bad', {...values(), sales: {labels: [], values: [], orders: []}}]) {
    const ui = setup({payload});
    assert.equal(ui.charts.length, 0);
    assert.equal(ui.nodes.get('sales-data-summary').open, true);
    assert.match(ui.statuses.sales.textContent, /could not be prepared/);
  }
});

test('canvas errors retain fallback figures and reduced motion disables chart animations', () => {
  const failed = setup({failChart: true});
  assert.equal(failed.nodes.get('sales-chart-frame').hidden, true);
  assert.equal(failed.nodes.get('sales-data-summary').open, true);
  assert.match(failed.statuses.sales.textContent, /could not be displayed/);
  const reduced = setup({reduced: true});
  assert.ok(reduced.charts.every(chart => chart.config.options.animation === false));
});
