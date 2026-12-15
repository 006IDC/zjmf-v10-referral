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
          tab: 'catalog', loading: false, saving: false, canEdit: false, canReviewRenewal: false, renewalVisible: false, renewal: {},
          rules: [], rewards: [], holds: [], page: 1, holdPage: 1,
          filters: { product_id:'',promoter_id:'',status:'',from:'',to:'' }, appliedFilters: {}, awardTotal:'0.00', now: Date.now(),
          catalogProducts: [], groups: [], catalogKeyword: '', catalogGroup: 0, catalogPage: 1, catalogTotal: 0,
          catalogLoading: false, selectedProducts: [], batchVisible: false, batch: { ratio:'',amount:'',renew_ratio:'',renew_amount:'',settlement:'' },
          featuredChoice: null, removeVisible: false, removeTarget: null,
          total: 0, holdTotal: 0, pageSize: 25, freezeDays: 30, confirmationDirty:false,
          ruleVisible: false, supplementVisible: false, requestVersion: 0,
          rule: { product_id: '', product_name: '', ratio: '', amount: '', renew_ratio: '', renew_amount: '', settlement: '', landing_path: '', expected_revision: '' },
          supplement: { order_id: '', snapshot: '', evidence_ref: '', note: '' },
          catalogColumns: columns(['select','选择'],['id','商品 ID'],['name','商品名称'],['group_name','商品分类'],['hidden','宿主状态'],['op','操作']),
          ruleColumns: columns(['product_id','商品 ID'],['product_name','商品名称'],['group_name','商品分类'],['ratio','新购比例 (%)'],['amount','新购最低金额'],['renew_ratio','续费比例 (%)'],['renew_amount','续费最低金额'],['settlement','结算方式'],['enabled','状态'],['op','操作']),
          featuredColumns: columns(['sort_order','顺序'],['product_name','商品'],['landing_path','站内落地页'],['op','操作']),
          rewardColumns: columns(['order_id','订单'],['client_id','客户'],['promoter_id','推广者'],['product_id','商品'],['buy_amount','实付'],['awards_amount','佣金'],['refund_amount','退款'],['status','状态'],['due_time','预计确认']),
          holdColumns: columns(['order_id','订单'],['status','状态'],['reason','原因'],['review','操作']),
        };
      },
      computed: {
        featuredRows() { return this.rules.filter(r => Number(r.sort_order)>0).sort((a,b)=>Number(a.sort_order)-Number(b.sort_order)); },
        eligibleFeatured() { return this.rules.filter(r => (r.enabled===null || Number(r.enabled)===1) && r.landing_path && !Number(r.sort_order)); },
      },
      methods: {
        statusLabel(value) { return labels[value] || value; },
        reasonLabel(value) { return reasons[value] || value; },
        changeTab(value) { if(value==='catalog')this.loadCatalog(1); },
        countdown(row) {
          if(row.status!=='Pending' || !Number(row.due_time))return '—';
          const seconds=Math.max(0,Number(row.due_time)-Math.floor(this.now/1000));
          if(!seconds)return '待系统确认';
          return Math.floor(seconds/86400)+' 天 '+Math.floor((seconds%86400)/3600)+' 小时 '+Math.floor((seconds%3600)/60)+' 分';
        },
        applyFilters() {
          if(['product_id','promoter_id'].some(k=>this.filters[k] && !/^\d+$/.test(String(this.filters[k]))))
            return this.$message.error('商品与推广者 ID 须为数字');
          this.appliedFilters={...this.filters};
          this.load(1,this.holdPage);
        },
        clearFilters() {
          this.filters={ product_id:'',promoter_id:'',status:'',from:'',to:'' };
          this.appliedFilters={};
          this.load(1,this.holdPage);
        },
        async request(path, values, params) {
          const response = values === undefined
            ? await Axios.get('/referral-program' + path, { params })
            : await Axios.post('/referral-program' + path, values);
          if (response.data.status !== 200) throw new Error(response.data.msg || '操作失败');
          return response.data.data;
        },
        error(error) { this.$message.error(error.message || '暂时无法完成，请重试'); },
        async loadCatalog(page=1) {
          this.catalogLoading=true;
          try {
            const data=await this.request('/catalog',undefined,{
              page:typeof page==='object' ? page.current || page.page : page,
              keyword:this.catalogKeyword,group_id:this.catalogGroup || 0,
            });
            this.groups=data.groups || [];
            this.catalogProducts=data.products || [];
            this.catalogPage=data.page;
            this.catalogTotal=data.total;
          } catch(error) { this.error(error); }
          finally { this.catalogLoading=false; }
        },
        toggleSelected(id) {
          this.selectedProducts=this.selectedProducts.includes(id)
            ? this.selectedProducts.filter(x=>x!==id) : [...this.selectedProducts,id];
        },
        openBatch() { if(this.selectedProducts.length) this.batchVisible=true; },
        validRule(value) {
          return ['once','daily'].includes(value.settlement) &&
            ['ratio','renew_ratio'].every(k => /^\d+$/.test(String(value[k])) && Number(value[k])<=100) &&
            ['amount','renew_amount'].every(k => /^\d+(\.\d{1,2})?$/.test(String(value[k])));
        },
        async saveBatch({e}) {
          if(e)e.preventDefault();
          if(!this.validRule(this.batch)) return this.$message.error('请核对返佣比例、金额和结算方式');
          await this.save('/rules',{...this.batch,product_ids:this.selectedProducts},'batchVisible');
          this.selectedProducts=[];
        },
        async toggleRule(row) {
          await this.save('/rule-status',{product_id:row.product_id,enabled:row.enabled===null || Number(row.enabled)===1?0:1});
        },
        askRemove(row) { this.removeTarget=row; this.removeVisible=true; },
        async removeRule() {
          if(!this.removeTarget)return;
          await this.save('/rule-remove',{product_id:this.removeTarget.product_id},'removeVisible');
          this.removeTarget=null;
        },
        async setFeatured(ids) {
          await this.save('/featured',{product_ids:ids});
          this.featuredChoice=null;
        },
        addFeatured() {
          if(!this.featuredChoice)return;
          this.setFeatured([...this.featuredRows.map(r=>r.product_id),this.featuredChoice]);
        },
        removeFeatured(row) { this.setFeatured(this.featuredRows.map(r=>r.product_id).filter(id=>id!==row.product_id)); },
        moveFeatured(row,direction) {
          const ids=this.featuredRows.map(r=>r.product_id);
          const from=ids.indexOf(row.product_id),to=from+direction;
          if(to<0 || to>=ids.length)return;
          [ids[from],ids[to]]=[ids[to],ids[from]];
          this.setFeatured(ids);
        },
        async load(page=this.page,holdPage=this.holdPage) {
          const version = ++this.requestVersion;
          this.loading = true;
          try {
            const data = await this.request('', undefined, { page, hold_page: holdPage,...this.appliedFilters });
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
            this.awardTotal = data.award_total || '0.00';
            this.holdTotal = data.hold_total || 0;
            this.pageSize = data.page_size || 25;
          } catch (error) { if (version === this.requestVersion) this.error(error); }
          finally { if (version === this.requestVersion) this.loading = false; }
        },
        changePage(value) { return this.load(typeof value === 'object' ? value.current || value.page : value,this.holdPage); },
        changeHoldPage(value) { return this.load(this.page,typeof value === 'object' ? value.current || value.page : value); },
        editRule(entry) {
          this.rule = entry ? Object.fromEntries(['product_id','product_name','ratio','amount','renew_ratio','renew_amount','settlement','landing_path','revision'].map(key => [key==='revision'?'expected_revision':key, entry[key] == null ? '' : entry[key]]))
            : { product_id: '', product_name:'', ratio: '', amount: '', renew_ratio: '', renew_amount: '', settlement: '',landing_path:'',expected_revision:'' };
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
          if (!Number.isInteger(Number(value.product_id)) || Number(value.product_id) < 1 || !this.validRule(value))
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
      mounted() { this.load(); this.loadCatalog(1); if(typeof setInterval==='function')this.clock=setInterval(()=>{this.now=Date.now();},60000); },
      beforeDestroy() { if(this.clock)clearInterval(this.clock); },
    }).$mount(mount);
    if (typeof previousOnload === 'function') previousOnload();
  };
})(window);
