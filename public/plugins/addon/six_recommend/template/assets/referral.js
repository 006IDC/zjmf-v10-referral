(() => {
  const statusLabels = {
    Pending: '待确认', Active: '已确认', Invalid: '已失效', Frozen: '已冻结',
    Hold: '待核对', Retry: '待重试',
  };
  const reasons = {
    official_payment_evidence_missing: '缺少原生付款证据',
    historical_snapshot_missing: '缺少原时返佣快照',
    payment_refund_pending: '订单退款待核对',
    native_commit_confirmation_pending: '付款提交待核对',
    accounting_write_failed: '佣金入账待重试',
    payment_identity_changed: '原生付款身份变化',
    exclusive_reward_owner_unproven: '缺少推荐归属证据',
  };

  function start() {
    const root = document.querySelector('[data-referral]');
    if (!root) return;
    const select = (key) => root.querySelector(`[data-${key}]`);
    const admin = root.dataset.referral === 'admin';
    const status = select('status');
    let page = 1;
    let holdPage = 1;
    let loadVersion = 0;
    let shownPage = 1, shownHoldPage = 1;
    let confirmationDirty = false;
    let pendingTransfer = null;
    let transferStore = null;
    let pendingWithdraw = null;
    let withdrawStore = null;

    async function api(path = '', values, params) {
      const url = '/referral-program' + path;
      const response = values === undefined ? await Axios.get(url, { params }) : await Axios.post(url, values);
      if ((path === '/credit' || path === '/withdraw') && response.data.status === 400 && response.data.data?.validation_failed === true) {
        throw new ReferralValidationError(response.data.msg);
      }
      if (response.data.status !== 200) throw new Error(response.data.msg || '操作失败');
      return response.data.data;
    }

    function rows(key, entries, fields, edit) {
      const body = select(key);
      body.replaceChildren();
      for (const entry of entries) {
        const line = body.insertRow();
        for (const field of fields) {
          const value = entry[field];
          line.insertCell().textContent = field === 'status' ? (key==='withdraw-rows' ? ({Pending:'待审核',Approved:'已批准',Rejected:'已拒绝',Paid:'已记录打款'})[value] || value : statusLabels[value] || value)
            : field === 'payout_profile_ref' ? value || '旧申请未提供'
            : field === 'reason' ? reasons[value] || value
              : field === 'registered_at' ? new Date(Number(value) * 1000).toLocaleString('zh-CN')
                : field === 'due_time' ? (entry.status === 'Pending' && Number(value)>0
                  ? (Number(value)>Date.now()/1000
                    ? '约 ' + Math.ceil((Number(value)-Date.now()/1000)/86400) + ' 天'
                    : '待系统确认')
                  : '—')
                : value;
        }
        if (edit) {
          const button = document.createElement('button');
          button.type = 'button';
          button.textContent = '编辑';
          button.addEventListener('click', () => edit(entry));
          line.insertCell().append(button);
        }
      }
      if (!entries.length) {
        const empty = body.insertRow().insertCell();
        empty.colSpan = fields.length;
        empty.textContent = '暂无记录';
      }
    }

    function fillRule(entry) {
      const form = select('rule');
      for (const field of Object.keys(entry)) {
        const input = form.elements.namedItem(field);
        if (input) input.value = entry[field];
      }
      form.elements.namedItem('product_id').focus();
    }

    function pagination(data) {
      select('page').textContent = `第 ${data.page} 页，共 ${data.total} 条`;
      select('prev').disabled = data.page <= 1;
      select('next').disabled = data.page * (data.page_size || 25) >= data.total;
      if (admin) {
        select('hold-page').textContent = `第 ${data.hold_page} 页，共 ${data.hold_total} 条`;
        select('hold-prev').disabled = data.hold_page <= 1;
        select('hold-next').disabled = data.hold_page * data.page_size >= data.hold_total;
      }
    }

    function showAlliance(data) {
      const box=select('alliance');
      const progress=data.alliance;
      if (!box || !progress || !Array.isArray(progress.tiers)) return;
      box.replaceChildren();
      box.hidden=false;
      const make=(el,tag,cls,value)=>{
        const node=document.createElement(tag);
        if(cls)node.className=cls;
        if(value!==undefined)node.textContent=value;
        el.appendChild(node);
        return node;
      };
      const titles=['联盟成员','新锐推广员','进阶推广员','金牌推广员'];
      const left=make(box,'div');
      make(left,'div','sr-topline','我的推广成就 · 已确认首购 '+progress.buyers+' 人');
      make(left,'strong','sr-title',titles[progress.level]);
      const amounts=make(left,'div','sr-balance');
      for(const [label,value] of [['可用佣金',data.available],['待确认佣金',data.pending]]) {
        make(make(amounts,'div','',label),'b','',value);
      }
      const right=make(box,'div');
      const medals=make(right,'div','sr-ranks');
      progress.tiers.forEach((step,i)=>{
        const earned=progress.level>i;
        const badge=make(medals,'div','sr-medal'+(earned?' earned':''));
        make(badge,'em','',earned?'★':'☆');
        make(badge,'b','',titles[i+1]);
        make(badge,'div','',step.buyers+' 人');
        make(badge,'div','',progress.enabled&&!progress.fixed?'加 '+step.bonus+' 个点':earned?'已获得':'待解锁');
      });
      const next=progress.tiers[progress.level];
      const track=make(right,'div','sr-track');
      make(track,'i').style.width=(next?Math.min(100,progress.buyers*100/next.buyers):100)+'%';
      const goal=next?'再有 '+(next.buyers-progress.buyers)+' 位新客首购确认即可升档。':'已达到最高档。';
      const detail=progress.fixed?'新购按个人专属比例结算。':!progress.enabled?'当前仅展示成就，未开启阶梯加佣。':
        (progress.bonus?'新购加 '+progress.bonus+' 个百分点。':'新购按商品基础比例结算。')+'零比例不加佣，最高 100%，续费不变。';
      make(right,'div','sr-detail',goal+detail);
    }

    async function load() {
      const version = ++loadVersion;
      let data;
      try {
        data = await api('', undefined, admin ? { page, hold_page: holdPage } : { page });
      } catch (error) {
        if (version !== loadVersion) return;
        page = shownPage;
        holdPage = shownHoldPage;
        throw error;
      }
      if (version !== loadVersion) return;
      page = shownPage = data.page || 1;
      if (admin) holdPage = shownHoldPage = data.hold_page;
      if (admin) {
        select('editor').hidden = !data.can_edit;
        if (!confirmationDirty) select('confirmation').elements.namedItem('freeze_days').value = data.freeze_days;
        rows('rules', data.rules, ['product_id', 'ratio', 'amount', 'renew_ratio', 'renew_amount'], data.can_edit ? fillRule : null);
        rows('rewards', data.rewards, ['order_id', 'client_id', 'promoter_id', 'product_id', 'buy_amount', 'awards_amount', 'refund_amount', 'status']);
        rows('holds', data.holds, ['order_id', 'status', 'reason']);
      } else {
        select('join').hidden = data.joined && !data.link_expired;
        select('join').textContent = data.link_expired ? '重新生成邀请链接' : '加入推介计划';
        select('account').hidden = !data.joined;
        if (!data.joined) return;
        if(data.alliance)showAlliance(data);
        if (typeof window!=='undefined' && window.SixWorkspace) {
          if (root.dataset.expired==='true' && !data.link_expired) {
            const panel=root.querySelector('.six-channels');
            panel.replaceChildren();delete panel.dataset.ready;
            if (!panel.hidden) window.SixPanel('channels',panel,false);
          }
          root.dataset.expired=String(!!data.link_expired);
          window.SixWorkspace(root);
        }
        const withdrawal=select('withdraw-section');
        if(withdrawal) {
          withdrawal.hidden=false;
          select('withdraw').hidden=!data.withdraw_enabled;
          select('withdraw-closed').hidden=!!data.withdraw_enabled;
          select('withdraw-min').textContent=data.withdraw_min;
          select('withdraw-fee').textContent=data.withdraw_fee;
          select('withdraw-fee-type').textContent=data.withdraw_fee_mode==='fixed'?'固定手续费':'比例手续费';
          select('withdraw-fee-unit').textContent=data.withdraw_fee_mode==='fixed'?' 元':'%';
          try {
            const record=await api('/withdrawals',undefined,{page:1});
            rows('withdraw-rows',record.items||[],['id','payout_profile_ref','amount','fee','payout_amount','status','reason','payout_reference']);
          } catch (_) { select('withdraw-rows').replaceChildren(); }
        }
        select('link').value = data.link_expired ? '' : new URL(data.link, window.location.origin).href;
        select('copy').disabled = !!data.link_expired;
        const validity = select('validity');
        if (validity) validity.textContent = data.link_expired ? '链接已过期。重新生成后请分享新链接，已有邀请关系和佣金保留。'
          : data.expires_at ? '有效期至 ' + new Date(data.expires_at * 1000).toLocaleString() : '长期有效';
        const featured = select('featured');
        if (featured) {
          featured.replaceChildren();
          for (const product of data.featured || []) {
            const line = document.createElement('p');
            const title = document.createElement('strong');
            title.textContent = product.name + '（' + product.product_id + '） ';
            const input = document.createElement('input');
            input.readOnly = true;
            input.value = new URL(product.link, window.location.origin).href;
            const copy = document.createElement('button');
            copy.type = 'button';
            copy.textContent = '复制专属链接';
            copy.addEventListener('click', async () => {
              input.select();
              try {
                if (typeof navigator.clipboard?.writeText !== 'function') throw new Error('no clipboard');
                await navigator.clipboard.writeText(input.value);
                status.textContent = '已复制商品推广链接';
              } catch (_) { status.textContent = '无法自动复制，请手动复制已选中的链接'; }
            });
            line.append(title,input,copy);
            featured.append(line);
          }
          if (!(data.featured || []).length) featured.textContent = '暂无可推广的主打商品';
        }
        if (!transferStore) {
          transferStore = 'referral-credit:' + (data.credit_scope || data.link);
          try {
            const outstanding = JSON.parse(sessionStorage.getItem(transferStore));
            if (outstanding) {
              pendingTransfer = outstanding;
              select('transfer').elements.namedItem('amount').value = outstanding.amount;
            }
          } catch (_) {}
        }
        if(!withdrawStore) {
          withdrawStore='referral-withdraw:'+(data.credit_scope||data.link);
          try { const outstanding=JSON.parse(sessionStorage.getItem(withdrawStore));
            if(outstanding) { pendingWithdraw=outstanding;select('withdraw').elements.namedItem('amount').value=outstanding.amount;select('withdraw').elements.namedItem('payout_profile_ref').value=outstanding.payout_profile_ref||''; }
          } catch(_) {}
        }
        const values = { invites: data.invites, pending: data.pending, available: data.available };
        for (const key of Object.keys(values)) select(key).textContent = values[key];
        select('buyer-ratio').textContent = data.invites ? ((Number(data.buyer_count)||0)/Number(data.invites)*100).toFixed(1)+'%' : '暂无受邀用户';
        rows('invited', data.invited || [], ['client_id','registered_at']);
        rows('rewards', data.rewards, ['order_id', 'product_id', 'buy_amount', 'awards_amount', 'refund_amount', 'status','due_time']);
      }
      pagination(data);
    }

    async function action(callback, success = '') {
      status.textContent = '正在处理…';
      try {
        const message = await callback();
        status.textContent = message || success;
      } catch (error) {
        status.textContent = error.data?.msg || error.message || '暂时无法完成，请重试';
      }
    }

    function submit(key, callback) {
      const form = select(key);
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type=submit]');
        if (button.disabled) return;
        button.disabled = true;
        action(async () => {
          const values = Object.fromEntries(new FormData(form));
          const transfer = key === 'transfer';
          const withdraw = key === 'withdraw';
          if ((transfer || withdraw) && !values.amount) throw new Error('请输入金额');
          await callback(values);
          if (transfer || withdraw) form.elements.namedItem('amount').value = '';
          const result = transfer ? '已转入余额' : withdraw ? '提现申请已提交' : '已保存';
          try { await load(); }
          catch (_) { return result + '，请刷新页面查看最新记录'; }
          return result;
        }).finally(() => { button.disabled = false; });
      });
    }

    if (admin) {
      select('confirmation').elements.namedItem('freeze_days').addEventListener('input', () => { confirmationDirty = true; });
      submit('confirmation', async (values) => {
        await api('/confirmation', values);
        confirmationDirty = false;
      });
      submit('rule', (values) => api('/rule', values));
      submit('supplement', (values) => api('/supplement', values));
    } else {
      select('join').addEventListener('click', (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        action(async () => {
          const renewed = button.textContent === '重新生成邀请链接';
          await api('/join', {});
          button.hidden = true;
          try { await load(); }
          catch (_) { return renewed ? '链接已更新，请刷新页面查看' : '已开启推介计划，请刷新页面查看'; }
          return renewed ? '新链接已生成，请重新分享' : '已开启推介计划';
        })
          .finally(() => { button.disabled = false; });
      });
      select('copy').addEventListener('click', async () => {
        const link = select('link');
        link.select();
        try {
          if (typeof navigator.clipboard?.writeText !== 'function') {
            status.textContent = '无法自动复制，请手动复制已选中的链接';
            return;
          }
          await navigator.clipboard.writeText(link.value);
          status.textContent = '已复制邀请链接';
        } catch (_) {
          link.select();
          status.textContent = '无法自动复制，请手动复制已选中的链接';
        }
      });
      submit('withdraw', async ({ amount, payout_confirmed, payout_profile_ref }) => {
        if(payout_confirmed!=='1')throw new Error('请确认收款资料编号可供双方核对');
        if(!/^(?:TKT|PAY)-[A-Za-z0-9][A-Za-z0-9-]{3,27}$/.test(payout_profile_ref) || /[0-9]{9}/.test(payout_profile_ref))throw new Error('请填写 TKT-工单编号或 PAY-收款方式编号');
        if(pendingWithdraw && (pendingWithdraw.amount!==amount || pendingWithdraw.payout_profile_ref!==payout_profile_ref))throw new Error('上一笔申请尚未确认，请用原金额和收款资料编号重试');
        if(!pendingWithdraw) {
          const random=crypto.getRandomValues(new Uint8Array(16));
          pendingWithdraw={amount,payout_profile_ref,payout_confirmed:1,request_key:Array.from(random,byte=>byte.toString(16).padStart(2,'0')).join('')};
          try { sessionStorage.setItem(withdrawStore,JSON.stringify(pendingWithdraw)); } catch(_) {}
        }
        try {
          const receipt=await api('/withdraw',pendingWithdraw);
          if(!(Number(receipt?.id)>0) || Number(receipt.amount)!==Number(amount) || receipt.payout_profile_ref!==payout_profile_ref)throw new Error('申请记录未确认');
          pendingWithdraw=null;
          try { sessionStorage.removeItem(withdrawStore); } catch(_) {}
        } catch(error) {
          if(error instanceof ReferralValidationError) {
            pendingWithdraw=null;
            try { sessionStorage.removeItem(withdrawStore); } catch(_) {}
            throw error;
          }
          throw new Error('申请结果暂未确认，请核对记录后按原金额重试');
        }
      });
      submit('transfer', async ({ amount }) => {
        if (pendingTransfer && pendingTransfer.amount !== amount) {
          throw new Error('上一笔请求尚未确认，请用原金额重试，避免重复转入');
        }
        if (!pendingTransfer) {
          const random = crypto.getRandomValues(new Uint8Array(16));
          const key = Array.from(random, (byte) => byte.toString(16).padStart(2, '0')).join('');
          pendingTransfer = { amount, request_key: key };
          try { sessionStorage.setItem(transferStore, JSON.stringify(pendingTransfer)); } catch (_) {}
        }
        try {
          const receipt = await api('/credit', pendingTransfer);
          if (!(Number(receipt?.transfer_id) > 0) || Number(receipt.amount) !== Number(amount)) {
            throw new Error('转入记录未确认');
          }
          pendingTransfer = null;
          try { sessionStorage.removeItem(transferStore); } catch (_) {}
        } catch (error) {
          // An explicit validation failure confirms there was no transfer.
          if (error instanceof ReferralValidationError) {
            pendingTransfer = null;
            try { sessionStorage.removeItem(transferStore); } catch (_) {}
            throw error;
          }
          throw new Error('转入结果暂未确认，请核对余额后在本页按原金额重试');
        }
      });
    }

    select('prev').addEventListener('click', () => action(async () => { page -= 1; await load(); }));
    select('next').addEventListener('click', () => action(async () => { page += 1; await load(); }));
    if (admin) {
      select('hold-prev').addEventListener('click', () => action(async () => { holdPage -= 1; await load(); }));
      select('hold-next').addEventListener('click', () => action(async () => { holdPage += 1; await load(); }));
    }
    action(load);
  }

  class ReferralValidationError extends Error {}
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
