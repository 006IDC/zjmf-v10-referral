const assert = require('node:assert/strict');
const vm = require('node:vm');
const path = require('node:path');
const source = require('node:fs').readFileSync(path.join(__dirname,
  '../public/plugins/addon/six_recommend/template/assets/home.js'), 'utf8');

function page({id='73', changed=false, custom=false, official=false, data, error}={}) {
  const seen = [];
  let card;
  const el = tag => ({
    tag, children: [], dataset: {}, hidden: false,
    append(...items) {this.children.push(...items);},
    replaceChildren(...items) {this.children=items;},
    setAttribute() {}, addEventListener() {},
    remove() {card = undefined;},
  });
  const slot = Object.assign(el('div'), {
    isConnected:true,
    querySelector: selector => selector === '.recommend-text' && !changed,
    after(element) {card = element; element.isConnected = true;},
  });
  const document = {
    currentScript:{dataset:{sixHomeId:id}}, readyState:'complete', createElement:el,
    querySelector(selector) {
      if (selector.startsWith('script')) return !custom;
      if (selector.startsWith('.recommend-box-open')) return official || (selector.includes('[data-six-home]') && card);
      return selector.startsWith('.home-main') ? slot : null;
    }
  };
  const window = {document, addEventListener(){},location:{origin:'https://example.test'}, Axios:{
    async get(url, options) {
      seen.push([url, options.params.view]);
      if (error) throw error;
      return {data:{status:200,data}};
    },
  }};
  window.window=window;
  vm.runInNewContext(source,window);
  const flatten = parent => parent ? [parent, ...parent.children.flatMap(flatten)] : [];
  return {slot, seen, nodes:()=>flatten(card)};
}
(async () => {
  for (const options of [{changed:true},{custom:true},{official:true},{id:'invalid'}]) {
    const site=page(options);
    assert.equal(site.seen.length,0);
    assert(!site.slot.hidden);
  }
  const visitors=page({error:{data:{status:404}}});
  const newMember=page({data:{joined:false}});
  const record={joined:true,link_expired:false,invites:3,link:'/referral-invite/'+'f'.repeat(32),currency:'￥',available:'-1.20',pending:'8.00'};
  const account=page({data:record});
  const expired=page({data:{...record,link_expired:true}});
  const invalid=page({data:{...record,link:'https://example.test/'}});
  await new Promise(done=>setImmediate(done));
  assert(!visitors.slot.hidden && visitors.nodes().length===0);
  assert(newMember.nodes().some(n=>n.textContent==='加入推介计划'));
  assert.deepEqual(account.seen,[['/referral-program','home']]);
  assert(account.nodes().some(n=>n.href==='/plugin/73/recommend.htm'));
  assert(account.nodes().some(n=>n.textContent==='￥-1.20'));
  assert(account.nodes().some(n=>n.value==='https://example.test'+record.link));
  assert(expired.nodes().some(n=>n.textContent==='生成新链接'));
  for(const site of [expired, invalid]) assert(!site.nodes().some(n=>n.tag==='input'));
  console.log('PASS home template fallback, single read, no automatic enrollment, private links and expiry');
})().catch(error=>{console.error(error);process.exitCode=1;});
