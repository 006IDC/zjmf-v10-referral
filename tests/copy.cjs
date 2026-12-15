const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/plugins/addon/six_recommend/template/assets/referral.js', 'utf8');

async function check(mode) {
  const elements = {};
  function element(selector) {
    return elements[selector] ??= {
      select() { this.selected = true; },
      replaceChildren() {},
      addEventListener(name, callback) { this[name] = callback; },
    };
  }
  const root = { dataset: { referral: 'client' }, querySelector: element };
  const copied = [];
  const navigator = mode === 'unavailable' ? {} : {
    clipboard: { writeText: async (value) => {
      if (mode === 'denied') throw new Error('NotAllowedError');
      copied.push(value);
    } },
  };
  vm.runInNewContext(script, {
    URL, navigator,
    window: { location: { origin: 'https://fixture.invalid' } },
    document: { readyState: 'complete', querySelector: () => root },
    Axios: { get: async () => ({ data: { status: 200, data: {
      joined: true, link: '/referral-invite/test', rewards: [], page: 1, total: 0,
    } } }) },
  });
  await new Promise(setImmediate);
  element('[data-copy]').click();
  await new Promise(setImmediate);
  assert.equal(element('[data-link]').value, 'https://fixture.invalid/referral-invite/test');
  assert.equal(element('[data-link]').selected, true);
  assert.deepEqual(copied, mode === 'allowed' ? [element('[data-link]').value] : []);
  assert.equal(element('[data-status]').textContent, mode === 'allowed'
    ? '已复制邀请链接' : '无法自动复制，请手动复制已选中的链接');
  console.log(`PASS ${mode}`);
}

(async () => {
  for (const mode of ['allowed', 'unavailable', 'denied']) await check(mode);
})().catch((error) => { console.error(error); process.exitCode = 1; });
