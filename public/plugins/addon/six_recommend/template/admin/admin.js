(function (window) {
  const previousOnload = window.onload;
  window.onload = function () {
    const mount = document.getElementById('content');
    const columns = (...pairs) => pairs.map(([colKey, title]) => ({ colKey, title }));
    const labels = { Pending: '待确认', Active: '已确认', Invalid: '已失效', Frozen: '已冻结', Hold: '待核对', Retry: '待重试' };
    const reasons = {
      renewal_fulfilment_pending: '续费已付，待核对履约',
      official_payment_evidence_missing: '缺少原生付款证据',
      historical_snapshot_missing: '缺少原时返佣快照',
      payment_refund_pending: '订单退款待核对',
      native_commit_confirmation_pending: '付款提交待核对',
      accounting_write_failed: '佣金入账待重试',
      payment_identity_changed: '原生付款身份变化',
      exclusive_reward_owner_unproven: '缺少推荐归属证据',
    };
    new Vue({
      components: { comConfig, comPagination },
      data() {
        return {
          tab: 'rules', loading: false, saving: false, canEdit: false, canReviewRenewal: false, renewalVisible: false, renewal: {},
          rules: [], rewards: [], holds: [], page: 1, holdPage: 1,
          total: 0, holdTotal: 0, pageSize: 25, freezeDays: 30, confirmationDirty:false,
          ruleVisible: false, supplementVisible: false, requestVersion: 0,
          rule: { product_id: '', ratio: '', amount: '', renew_ratio: '', renew_amount: '', settlement: '' },
          supplement: { order_id: '', snapshot: '', evidence_ref: '', note: '' },
          ruleColumns: columns(['product_id','商品 ID'],['ratio','新购比例 (%)'],['amount','新购最低金额'],['renew_ratio','续费比例 (%)'],['renew_amount','续费最低金额'],['settlement','结算方式'],['op','操作']),
          rewardColumns: columns(['order_id','订单'],['client_id','客户'],['promoter_id','推广者'],['product_id','商品'],['buy_amount','实付'],['awards_amount','佣金'],['refund_amount','退款'],['status','状态']),
          holdColumns: columns(['order_id','订单'],['status','状态'],['reason','原因'],['review','操作']),
        };
      },
      methods: {
        statusLabel(value) { return labels[value] || value; },
        reasonLabel(value) { return reasons[value] || value; },
        async request(path, values, params) {
          const response = values === undefined
            ? await Axios.get('/referral-program' + path, { params })
            : await Axios.post('/referral-program' + path, values);
          if (response.data.status !== 200) throw new Error(response.data.msg || '操作失败');
          return response.data.data;
        },
        error(error) { this.$message.error(error.message || '暂时无法完成，请重试'); },
        async load(page=this.page,holdPage=this.holdPage) {
          const version = ++this.requestVersion;
          this.loading = true;
          try {
            const data = await this.request('', undefined, { page, hold_page: holdPage });
            if (version !== this.requestVersion) return;
            this.canEdit = !!data.can_edit;
            this.canReviewRenewal = !!data.can_review_renewal;
            if(!this.confirmationDirty)this.freezeDays = Number(data.freeze_days);
            this.rules = data.rules || [];
            this.rewards = data.rewards || [];
            this.holds = data.holds || [];
            this.page = data.page || 1;
            this.holdPage = data.hold_page || 1;
            this.total = data.total || 0;
            this.holdTotal = data.hold_total || 0;
            this.pageSize = data.page_size || 25;
          } catch (error) { if (version === this.requestVersion) this.error(error); }
          finally { if (version === this.requestVersion) this.loading = false; }
        },
        changePage(value) { return this.load(typeof value === 'object' ? value.current || value.page : value,this.holdPage); },
        changeHoldPage(value) { return this.load(this.page,typeof value === 'object' ? value.current || value.page : value); },
        editRule(entry) {
          this.rule = entry ? Object.fromEntries(['product_id','ratio','amount','renew_ratio','renew_amount','settlement'].map(key => [key, entry[key]]))
            : { product_id: '', ratio: '', amount: '', renew_ratio: '', renew_amount: '', settlement: '' };
          this.ruleVisible = true;
        },
        async save(path, values, close) {
          if ((path === '/renewal' ? !this.canReviewRenewal : !this.canEdit) || this.saving) return;
          this.saving = true;
          try {
            const result = await this.request(path, values);
            if(path==='/confirmation')this.confirmationDirty=false;
            this.$message.success(path === '/renewal' && !result.accounted ? '履约凭据已记录，订单仍待核对' : '已保存');
            if (close) this[close] = false;
            await this.load();
          } catch (error) { this.error(error); }
          finally { this.saving = false; }
        },
        saveConfirmation({ e }) {
          if (e) e.preventDefault();
          const value = Number(this.freezeDays);
          if (!Number.isInteger(value) || value < 30 || value > 365) return this.$message.error('确认天数须为 30 至 365');
          this.save('/confirmation', { freeze_days: value });
        },
        saveRule({ e }) {
          if (e) e.preventDefault();
          const value = this.rule;
          if (!['once','daily'].includes(value.settlement)) return this.$message.error('请选择佣金结算方式');
          if (!Number.isInteger(Number(value.product_id)) || Number(value.product_id) < 1 ||
              !['ratio','renew_ratio'].every(k => /^\d+$/.test(String(value[k])) && Number(value[k]) >= 0 && Number(value[k]) <= 100) ||
              !['amount','renew_amount'].every(k => /^\d+(\.\d{1,2})?$/.test(String(value[k]))))
            return this.$message.error('请核对商品 ID、返佣比例和金额');
          this.save('/rule', { ...value }, 'ruleVisible');
        },
        reviewRenewal(row) {
          this.renewal = { order_id: row.order_id, evidence_ref: '', note: '' };
          this.renewalVisible = true;
        },
        saveRenewal({ e }) {
          if (e) e.preventDefault();
          const v = this.renewal;
          if (v.evidence_ref.trim().length < 10 || v.note.trim().length < 10)
            return this.$message.error('凭据编号与核对说明各至少填写 10 个字符');
          this.save('/renewal', { ...v }, 'renewalVisible');
        },
        saveSupplement({ e }) {
          if (e) e.preventDefault();
          const value = this.supplement;
          if (!Number.isInteger(Number(value.order_id)) || Number(value.order_id) < 1 ||
              !value.snapshot || String(value.evidence_ref).length < 10 || String(value.note).length < 10 || String(value.note).length>500 || String(value.evidence_ref).length>200)
            return this.$message.error('请填写完整原时资料和核对说明');
          try { JSON.parse(value.snapshot); } catch (_) { return this.$message.error('原时快照须为有效 JSON'); }
          this.save('/supplement', { ...value }, 'supplementVisible');
        },
      },
      mounted() { this.load(); },
    }).$mount(mount);
    if (typeof previousOnload === 'function') previousOnload();
  };
})(window);
