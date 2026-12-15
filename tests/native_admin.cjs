const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const html = fs.readFileSync('public/plugins/addon/six_recommend/template/admin/index.html', 'utf8');
assert.match(html, /<com-config>/);
assert.match(html, /<t-tabs/);
assert.match(html, /<t-table/);
assert.match(html, /@page-change="changePage"/);
assert.doesNotMatch(html, /referral\.css/);
const calls = [];
let app;
const context = {
  window: {},
  document: { getElementById: () => ({}) },
  Vue: function (options) {
    const instance = { ...options.data(), $message: { success() {}, error(message) { throw Error(message); } } };
    for (const [name, fn] of Object.entries(options.methods)) instance[name] = fn.bind(instance);
    instance.$mount = () => { app = instance; options.mounted.call(instance); };
    return instance;
  },
  comConfig: {}, comPagination: {},
  Axios: {
    get(url, options) {
      calls.push({ url, params: options.params });
      if(url.endsWith('/catalog')) return Promise.resolve({ data: { status: 200, data: {
        page: options.params.page, total: 1, page_size: 20, groups: [], products: [{id:7,name:'Test'}],
      } } });
      return Promise.resolve({ data: { status: 200, data: {
        page: options.params.page, hold_page: options.params.hold_page, page_size: 25,
        total: 51, hold_total: 2, freeze_days: 60, can_edit: true,
        rules: [{ product_id: 7 }], rewards: [{ order_id: 8 }], holds: [{ order_id: 9 }],
      } } });
    },
    post(url, values) { calls.push({ url, values }); return Promise.resolve({ data: { status: 200, data: {} } }); },
  },
};
vm.runInNewContext(fs.readFileSync('public/plugins/addon/six_recommend/template/admin/admin.js', 'utf8'), context);
const tick = () => new Promise(setImmediate);
(async () => {
  context.window.onload();
  await tick();
  assert.equal(app.rules[0].product_id, 7);
  assert.equal(app.freezeDays, 60);
  app.changePage(2);
  await tick();
  assert.equal(calls.filter(c=>c.url==='/referral-program').at(-1).params.page, 2);
  app.changeHoldPage(2);
  await tick();
  assert.equal(calls.filter(c=>c.url==='/referral-program').at(-1).params.hold_page, 2);
  app.editRule({ product_id: 7, ratio: 10, amount: '2.00', renew_ratio: 5, renew_amount: '1.00', settlement: 'daily' });
  app.saveRule({});
  await tick();
  const saveRule=calls.find(c=>c.url==='/referral-program/rule');
  assert.equal(saveRule.values.product_id, 7);
  assert.equal(app.ruleVisible, false);
  assert.equal(saveRule.values.settlement, 'daily');
  app.editRule();
  assert.throws(() => app.saveRule({}), /请核对商品/);
  app.canEdit = false;
  app.canReviewRenewal = true;
  app.reviewRenewal({ order_id: 81 });
  assert.throws(() => app.saveRenewal({}), /凭据编号/);
  Object.assign(app.renewal, {evidence_ref:'example-attachment-81',note:'checked renewal period 81'});
  app.saveRenewal({});
  await tick();
  const renewal=calls.find(c=>c.url==='/referral-program/renewal');
  assert.equal(renewal.values.order_id, 81);
  console.log('PASS native admin load, independent pagination, rule save');
})().catch(error => { console.error(error); process.exitCode = 1; });
