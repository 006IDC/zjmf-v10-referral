const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/plugins/addon/six_recommend/template/assets/referral.js', 'utf8');
const elements = {};
const requests = [];
function node(key) {
  return elements[key] ??= {
    addEventListener(event, fn) { this[event] = fn; },
    replaceChildren() { this.rows = []; },
    insertRow() {
      const row = { cells: [], insertCell() { const cell = { append() {} }; this.cells.push(cell); return cell; } };
      this.rows ??= [];
      this.rows.push(row);
      return row;
    },
    querySelector() { return { disabled: false }; },
    elements: { namedItem(name) { return node(`input:${key}:${name}`); } },
  };
}
const root = { dataset: { referral: 'admin' }, querySelector(selector) { return node(selector.slice(6, -1)); } };
vm.runInNewContext(script, {
  document: { readyState: 'complete', querySelector: () => root, createElement: () => ({ addEventListener() {} }) },
  Axios: { get: (_url, options) => new Promise((resolve) => requests.push({ params: options.params, resolve })) },
});
function reply(index, overrides = {}) {
  const { page, hold_page } = requests[index].params;
  requests[index].resolve({ data: { status: 200, data: {
    page, total: 51, hold_page, hold_total: 51, page_size: 25, freeze_days: 30,
    can_edit: true, rules: [], rewards: [{ order_id: page }], holds: [{ order_id: 100 - hold_page }],
    ...overrides,
  } } });
}
const tick = () => new Promise(setImmediate);
const params = (index) => JSON.parse(JSON.stringify(requests[index].params));
(async () => {
  assert.deepEqual(params(0), { page: 1, hold_page: 1 });
  reply(0); await tick();
  assert.equal(node('hold-page').textContent, '第 1 页，共 51 条');
  assert.equal(node('hold-prev').disabled, true);
  assert.equal(node('hold-next').disabled, false);
  node('hold-next').click();
  assert.deepEqual(params(1), { page: 1, hold_page: 2 });
  node('input:confirmation:freeze_days').value = '60';
  node('input:confirmation:freeze_days').input();
  reply(1); await tick();
  assert.equal(node('input:confirmation:freeze_days').value, '60');
  assert.equal(node('holds').rows[0].cells[0].textContent, 98);
  node('next').click();
  assert.deepEqual(params(2), { page: 2, hold_page: 2 });
  reply(2); await tick();
  assert.equal(node('rewards').rows[0].cells[0].textContent, 2);
  assert.equal(node('holds').rows[0].cells[0].textContent, 98);
  node('hold-next').click();
  assert.deepEqual(params(3), { page: 2, hold_page: 3 });
  reply(3); await tick();
  assert.equal(node('hold-next').disabled, true);
  assert.equal(node('hold-page').textContent, '第 3 页，共 51 条');
  node('hold-prev').click();
  node('hold-prev').click();
  reply(5); await tick();
  reply(4); await tick();
  assert.equal(node('hold-page').textContent, '第 1 页，共 51 条');
  node('hold-next').click();
  requests[6].resolve({data:{status:503,msg:'unavailable'}}); await tick();
  node('hold-next').click();
  assert.deepEqual(params(7), { page: 2, hold_page: 2 });
  reply(7, {hold_page:1,hold_total:1}); await tick();
  assert.equal(node('hold-prev').disabled,true);
  node('prev').click();
  assert.deepEqual(params(8), {page:1,hold_page:1});
  reply(8); await tick();
  console.log('PASS independent pending pagination, boundaries, edit preservation, stale responses');
})().catch((error) => { console.error(error); process.exitCode = 1; });
