const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const crypto = require('node:crypto').webcrypto;

const script = fs.readFileSync('public/plugins/addon/six_recommend/template/assets/referral.js', 'utf8');
const elements = {}, store = new Map(), posts = [];
let refusal = null, refreshFails = false, unknown = false, resolvePost;
function element(key) {
  return elements[key] ??= {
    addEventListener(name, fn) { this[name] = fn; },
    replaceChildren() {}, insertRow() { return { insertCell: () => ({}) }; },
    querySelector: () => element('button'),
    elements: { namedItem: () => element('amount') },
  };
}
const root = { dataset: { referral: 'client' }, querySelector: element };
element('amount').value = '2.00';
vm.runInNewContext(script, {
  crypto, URL, window: { location: { origin: 'https://fixture.invalid' } },
  document: { readyState: 'complete', querySelector: () => root },
  sessionStorage: { getItem: k => store.get(k), setItem: (k,v) => store.set(k,v), removeItem: k => store.delete(k) },
  FormData: class { constructor() { return [['amount', element('amount').value]]; } },
  Axios: {
    get: async () => { if (refreshFails) throw new Error('Network Error'); return { data: { status: 200, data: {
      joined: true, link: '/referral-invite/test', rewards: [], available: '6.97', page: 1, total: 0, page_size: 25,
    } } }; },
    post: (_url, values) => { posts.push({ ...values }); return new Promise((resolve, reject) => { resolvePost = () => unknown ? reject(new Error('Network Error')) : resolve({ data: refusal || { status: 200, data: { transfer_id: 31, amount: values.amount } } }); }); },
  },
});
const tick = () => new Promise(setImmediate);
const submit = () => element('[data-transfer]').submit({ preventDefault() {} });
(async () => {
  await tick();
  submit(); submit();
  assert.equal(posts.length, 1, 'double click must send one request');
  refreshFails = true; resolvePost(); await tick(); await tick();
  assert.match(element('[data-status]').textContent, /已转入余额/);
  assert.equal(element('amount').value, '');
  assert.equal(store.size, 0);
  assert.equal(element('button').disabled, false);

  submit(); await tick();
  assert.equal(posts.length, 1, 'refresh failure must not repeat the cleared transfer');
  refreshFails = false; element('amount').value = '1.00'; unknown = true; submit();
  const uncertainKey = posts[1].request_key;
  resolvePost(); await tick(); await tick();
  assert.equal(store.size, 1, 'unknown result retains request key');
  assert.match(element('[data-status]').textContent, /暂未确认/);
  unknown = false; submit(); resolvePost(); await tick(); await tick();
  assert.equal(posts[2].request_key, uncertainKey);
  assert.equal(store.size, 0);
  assert.equal(element('[data-status]').textContent, '已转入余额');
  element('amount').value = '2.00'; submit(); resolvePost(); await tick(); await tick();
  assert.notEqual(posts[3].request_key, uncertainKey, 'new transaction gets a new key');
  element('amount').value = '3.00';
  refusal = {status:200,data:{}}; submit(); resolvePost(); await tick(); await tick();
  assert.equal(store.size, 1, 'a missing transfer receipt keeps the original key');
  assert.match(element('[data-status]').textContent, /暂未确认/);
  const receiptKey = posts.at(-1).request_key;
  refusal = {status:200,data:{transfer_id:45,amount:'0.01'}}; submit(); resolvePost(); await tick(); await tick();
  assert.equal(store.size, 1, 'a mismatched transfer receipt keeps the original key');
  refusal = {status:400,msg:'请求未确认'}; submit(); resolvePost(); await tick(); await tick();
  assert.equal(posts.at(-1).request_key, receiptKey, 'retry reuses the same transfer key');
  assert.equal(store.size, 1, 'an unclassified refusal must preserve the request key');
  refusal = {status:400,data:{validation_failed:true},msg:'金额无效'}; submit(); resolvePost(); await tick(); await tick();
  assert.equal(store.size, 0, 'explicit validation refusal allows a corrected amount');
  assert.match(element('[data-status]').textContent, /金额无效/);
  console.log('PASS credit commit, refresh failure, double click and unknown retry');
})().catch(error => { console.error(error); process.exitCode = 1; });
