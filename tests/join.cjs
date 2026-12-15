const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/plugins/addon/six_recommend/template/assets/referral.js', 'utf8');
const elements = {};
let joined = false;
let refreshFails = false;
let joinFails = false;
let joins = 0;
function element(key) {
  return elements[key] ??= { addEventListener(name, fn) { this[name] = fn; } };
}
const root = { dataset: { referral: 'client' }, querySelector: element };
vm.runInNewContext(script, {
  document: { readyState: 'complete', querySelector: () => root },
  Axios: {
    get: async () => {
      if (refreshFails) throw new Error('列表刷新失败');
      return { data: { status: 200, data: { joined } } };
    },
    post: async () => {
      joins++;
      if (joinFails) throw new Error('加入失败');
      joined = true;
      return { data: { status: 200, data: {} } };
    },
  },
});
const tick = () => new Promise(setImmediate);
(async () => {
  await tick();
  assert.equal(element('[data-join]').hidden, false);
  joinFails = true;
  element('[data-join]').click({ currentTarget: element('[data-join]') });
  await tick(); await tick();
  assert.equal(element('[data-join]').hidden, false, 'failed join remains available');
  assert.match(element('[data-status]').textContent, /加入失败/);
  joinFails = false;
  refreshFails = true;
  element('[data-join]').click({ currentTarget: element('[data-join]') });
  await tick(); await tick();
  assert.equal(joins, 2);
  assert.equal(element('[data-join]').hidden, true, 'successful join must no longer offer another join');
  assert.match(element('[data-status]').textContent, /已开启推介计划.*刷新页面/,
    'successful join must remain successful when the following refresh fails');
  assert.equal(element('[data-join]').disabled, false);
  console.log('PASS join survives a failed refresh');
})().catch((error) => { console.error(error); process.exitCode = 1; });
