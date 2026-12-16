(() => {
  'use strict';
  const id = document.currentScript?.dataset.sixHomeId;
  if (!/^[1-9]\d*$/.test(id || '')) return;

  function mount() {
    // Only enhance the default V10 placeholder, never operate the official plugin.
    const slot = document.querySelector('.home-main .right-box > .recommend-box');
    if (!slot?.querySelector('.recommend-text') || !window.Axios ||
        !document.querySelector('script[src^="/home/template/pc/default/js/home.js"]') ||
        document.querySelector('.recommend-box-open, [data-six-home]')) return;

    const node = (tag, text, cls) => {
      const el = document.createElement(tag);
      if (cls) el.className = cls;
      if (text !== undefined) el.textContent = text;
      return el;
    };
    const button = (label, action) => {
      const el = node('button', label);
      el.type = 'button';
      el.addEventListener('click', action);
      return el;
    };
    const card = node('section');
    card.dataset.sixHome = '';
    card.setAttribute('aria-label', '推介计划');
    const header = node('div', undefined, 'six-home-head');
    const details = node('a', '推介中心 ›');
    details.href = '/plugin/' + id + '/recommend.htm';
    header.append(node('h2', '推介计划'), details);
    const body = node('div');
    const message = node('p', '', 'six-home-message');
    message.setAttribute('role', 'status');
    card.append(header, body, message);

    function show(...content) {
      if (!slot.isConnected || !slot.querySelector('.recommend-text') ||
          document.querySelector('.recommend-box-open')) return;
      body.replaceChildren(...content);
      if (!card.isConnected) slot.after(card);
      slot.hidden = true;
      message.textContent = '';
    }
    function restore() {
      slot.hidden = false;
      card.remove();
    }
    function problem() {
      show(node('p', '暂时无法读取推介信息。'), button('重新加载', refresh));
    }
    function prompt(expired) {
      const prompt = node('div', undefined, 'six-home-join');
      const heading = node('strong', expired ? '邀请链接已过期' : '邀请好友，获得佣金');
      const hint = node('p', expired ? '生成新链接后，已有邀请关系和佣金不变。' :
        '分享专属链接，好友购买符合条件的商品后可获得佣金。');
      const action = button(expired ? '生成新链接' : '加入推介计划', async () => {
        if (action.disabled) return;
        action.disabled = true;
        message.textContent = '正在提交…';
        try {
          const response = await Axios.post('/referral-program/join', {});
          if (response.data.status !== 200) throw new Error();
          await refresh();
        } catch (_) {
          // A lost reply may already have created the membership. Read before retrying.
          problem();
          message.textContent = '提交结果未确认，请重新加载后查看。';
        }
      });
      const art = slot.querySelector('img');
      if (!expired && art) {
        const illustration = art.cloneNode(false);
        illustration.alt = '';
        prompt.append(illustration);
      }
      prompt.append(heading, hint, action);
      return prompt;
    }
    function linkRow(data) {
      const row = node('div', undefined, 'six-home-link');
      const field = node('input');
      field.readOnly = true;
      field.setAttribute('aria-label', '我的邀请链接');
      field.value = location.origin + data.link;
      field.addEventListener('click', () => field.select());
      const copy = button('复制链接', async () => {
        if (data.expires_at > 0 && Date.now() >= (data.expires_at + 1) * 1000) return refresh();
        try {
          await navigator.clipboard.writeText(field.value);
          message.textContent = '邀请链接已复制';
        } catch (_) {
          field.focus();
          field.select();
          message.textContent = '已选中邀请链接，请手动复制。';
        }
      });
      row.append(field, copy);
      return row;
    }
    function render(data) {
      if (data.joined === false) return show(prompt(false));
      if (data.joined !== true || (!data.link_expired && !/^\/referral-invite\/[a-f0-9]{32}$/.test(data.link)) ||
          !/^-?\d+(\.\d+)?$/.test(data.available) || !/^\d+(\.\d+)?$/.test(data.pending)) return problem();
      const stats = node('dl', undefined, 'six-home-totals');
      for (const [label, value] of [['可用佣金',data.available], ['待确认佣金',data.pending]]) {
        const item = node('div');
        item.append(node('dt', label), node('dd', (data.currency || '') + value));
        stats.append(item);
      }
      show(stats, node('p', '已邀请 ' + data.invites + ' 人'),
        data.link_expired ? prompt(true) : linkRow(data));
    }
    let version = 0;
    async function refresh() {
      const seq = ++version;
      try {
        const response = await Axios.get('/referral-program', {params:{view:'home'}, timeout:10000});
        if (seq !== version) return;
        const result = response.data;
        if (result.status === 401 || result.status === 404) return restore();
        if (result.status !== 200) return problem();
        render(result.data);
      } catch (error) {
        if (seq !== version) return;
        if ([401,404].includes(error?.data?.status || error?.response?.status)) return restore();
        problem();
      }
    }
    window.addEventListener('pagehide', () => { ++version; restore(); });
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    show(node('p', '正在读取推介信息…'));
    refresh();
  }
  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, { once:true });
})();
