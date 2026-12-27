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
          alliance:null, canAlliance:false, tierDirty:false, tierSaving:false, tierMessage:'',
          tab: 'catalog', can_channels:false,can_league:false,can_campaigns:false, loading: false, saving: false, canEdit: false, canReviewRenewal: false, renewalVisible: false, renewal: {},
          rules: [], rewards: [], holds: [], page: 1, holdPage: 1,
          promoters: [], promoterPage:1,promoterTotal:0,promoterKeyword:'',promoterLoading:false,
          invitedVisible:false,invitedRows:[],invitedPage:1,invitedTotal:0,invitedLoading:false,invitedPromoter:0,
          promoterRateVisible:false,promoterRate:{promoter_id:0,new_ratio:'',renew_ratio:''},
          canManagePromoters:false,canManageWithdrawals:false,withdrawRows:[],withdrawPage:1,withdrawTotal:0,withdrawStatus:'',withdrawLoading:false,withdrawVisible:false,withdrawAction:'',withdrawTarget:{},withdrawReason:'',withdrawReference:'',
          financialPolicy:{binding_mode:'register',join_bonus_enabled:false,join_bonus_amount:'0.00',withdraw_enabled:false,withdraw_min:'0.00',withdraw_fee:'0.00',withdraw_fee_mode:'percent'},policyDirty:false,linkDays:0,defaultLandingPath:'/regist.htm',linkPolicyDirty:false,
          filters: { product_id:'',promoter_client_id:'',status:'',from:'',to:'' }, appliedFilters: {}, awardTotal:'0.00', now: Date.now(),
          catalogProducts: [], groups: [], catalogKeyword: '', catalogGroup: 0, catalogPage: 1, catalogTotal: 0,
          catalogSeq:0, invitedSeq:0, promoterSeq:0, catalogLoading: false, selectedProducts: [], batchVisible: false, batch: { ratio:'',amount:'',renew_ratio:'',renew_amount:'',settlement:'' },
          featuredChoice: null, removeVisible: false, removeTarget: null,
          total: 0, holdTotal: 0, pageSize: 25, freezeDays: 30, confirmationDirty:false,
          ruleVisible: false, supplementVisible: false, requestVersion: 0,
          rule: { product_id: '', product_name: '', ratio: '', amount: '', renew_ratio: '', renew_amount: '', settlement: '', landing_path: '', expected_revision: '' },
          supplement: { order_id: '', snapshot: '', evidence_ref: '', note: '' },
          catalogColumns: columns(['select','选择'],['id','商品 ID'],['name','商品名称'],['group_name','商品分类'],['hidden','商品状态'],['rule_info','返佣规则'],['op','操作']),
          ruleColumns: columns(['product_id','商品 ID'],['product_name','商品名称'],['group_name','商品分类'],['ratio','新购比例 (%)'],['amount','新购最低金额'],['renew_ratio','续费比例 (%)'],['renew_amount','续费最低金额'],['settlement','结算方式'],['enabled','状态'],['op','操作']),
          featuredColumns: columns(['sort_order','顺序'],['product_name','商品'],['landing_path','站内落地页'],['op','操作']),
          promoterColumns: columns(['client_id','用户 ID'],['username','名称'],['invites','受邀用户'],['orders','返佣记录'],['pending_amount','待确认'],['withdrawable_amount','可转余额'],['new_ratio','新购专属比例'],['renew_ratio','续费专属比例'],['op','操作']),
          invitedColumns: columns(['client_id','受邀用户 ID'],['registered_at','注册时间'],['orders','返佣记录']),
          rewardColumns: columns(['order_id','订单'],['client_id','客户'],['promoter_id','推广者'],['product_id','商品'],['buy_amount','实付'],['awards_amount','佣金'],['refund_amount','退款'],['status','状态'],['due_time','预计确认']),
          withdrawColumns: columns(['id','申请 ID'],['client_id','用户 ID'],['payout_profile_ref','收款资料编号'],['amount','申请金额'],['fee','手续费'],['payout_amount','实付金额'],['status','状态'],['reason','原因'],['payout_reference','打款凭据'],['op','操作']),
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
        changeTab(value) {
          if (['channels','league','campaigns'].includes(value) && this['can_'+value]) {
            this.$nextTick(()=>window.SixPanel(value,document.getElementById('six-panel-'+value),true));
          }
          if(value==='catalog')this.loadCatalog(1); if(value==='promoters')this.loadPromoters(1); if(value==='withdrawals')this.loadWithdrawals(1); },
        withdrawStatusLabel(value) { return ({Pending:'待审核',Approved:'已批准',Rejected:'已拒绝',Paid:'已记录打款'})[value]||value; },
        async loadWithdrawals(page=1) {
          this.withdrawLoading=true;
          try { const data=await this.request('/withdrawals',undefined,{page:typeof page==='object'?page.current||page.page:page,status:this.withdrawStatus});
            this.withdrawRows=data.items||[];this.withdrawPage=data.page;this.withdrawTotal=data.total;
          } catch(error) { this.error(error); } finally { this.withdrawLoading=false; }
        },
        openWithdraw(row,action) { this.withdrawTarget=row;this.withdrawAction=action;this.withdrawReason='';this.withdrawReference='';this.withdrawVisible=true; },
        async submitWithdraw({e}) {
          if(e)e.preventDefault();
          if(this.withdrawAction==='reject' && this.withdrawReason.trim().length<2)return this.$message.error('请填写拒绝原因');
          if(this.withdrawAction==='paid' && this.withdrawReference.trim().length<3)return this.$message.error('请填写线下打款凭据');
          const action=this.withdrawAction==='paid'?'/withdraw-paid':'/withdraw-review';
          const values=this.withdrawAction==='paid'?{id:this.withdrawTarget.id,payout_reference:this.withdrawReference.trim()}
            :{id:this.withdrawTarget.id,decision:this.withdrawAction,reason:this.withdrawReason.trim()};
          if(await this.save(action,values,'withdrawVisible'))await this.loadWithdrawals(this.withdrawPage);
        },
        async saveAlliance() {
          if(!this.canAlliance || this.tierSaving)return;
          this.tierSaving=true;
          this.tierMessage='';
          try {
            const state=await this.request('/alliance',{...this.alliance,enabled:this.alliance.enabled?1:0});
            this.alliance=state;
            this.tierDirty=false;
            this.tierMessage='规则已保存，后续新购按新规则计算。';
          } catch(e) { this.tierMessage=e.message || '未能保存，请刷新核对'; }
          finally { this.tierSaving=false; }
        },
        savePolicy({e}) {
          if(e)e.preventDefault();
          const p=this.financialPolicy;
          if(['join_bonus_amount','withdraw_min','withdraw_fee'].some(k=>!/^\d{1,8}(?:\.\d{1,2})?$/.test(String(p[k]))))return this.$message.error('金额最多保留两位小数');
          this.policyDirty=true;
          this.save('/policy',{...p,join_bonus_enabled:p.join_bonus_enabled?1:0,withdraw_enabled:p.withdraw_enabled?1:0});
        },
        async loadPromoters(page=1) {
          const ticket=++this.promoterSeq;
          this.promoterLoading=true;
          try {
            const data=await this.request('/promoters',undefined,{page:typeof page==='object'?page.current||page.page:page,keyword:this.promoterKeyword});
            if(ticket!==this.promoterSeq)return;
            this.promoters=data.promoters||[];this.promoterPage=data.page;this.promoterTotal=data.total;
          } catch(error) { if(ticket===this.promoterSeq)this.error(error); }
          finally { if(ticket===this.promoterSeq)this.promoterLoading=false; }
        },
        showInvited(row) {
          this.invitedRows=[];this.invitedTotal=0;this.invitedPromoter=row.id;this.invitedVisible=true;this.loadInvited(1);
        },
        async loadInvited(page=1) {
          const ticket=++this.invitedSeq;
          this.invitedLoading=true;
          try {
            const data=await this.request('/invited',undefined,{promoter_id:this.invitedPromoter,page:typeof page==='object'?page.current||page.page:page});
            if(ticket!==this.invitedSeq)return;
            this.invitedRows=data.invited||[];this.invitedPage=data.page;this.invitedTotal=data.total;
          } catch(error) { if(ticket===this.invitedSeq)this.error(error); }
          finally { if(ticket===this.invitedSeq)this.invitedLoading=false; }
        },
        editPromoterRate(row) {
          this.promoterRate={promoter_id:row.id,new_ratio:row.new_ratio==null?'':row.new_ratio,renew_ratio:row.renew_ratio==null?'':row.renew_ratio};
          this.promoterRateVisible=true;
        },
        async savePromoterRate({e}) {
          if(e)e.preventDefault();
          if(['new_ratio','renew_ratio'].some(k=>this.promoterRate[k]!=='' && (!/^\d+$/.test(String(this.promoterRate[k])) || Number(this.promoterRate[k])>100)))
            return this.$message.error('专属比例须留空或填 0 至 100');
          await this.save('/promoter-rate',{...this.promoterRate},'promoterRateVisible');
          await this.loadPromoters(this.promoterPage);
        },
        saveLinkPolicy({e}) {
          if(e)e.preventDefault();
          if(!Number.isInteger(Number(this.linkDays)) || Number(this.linkDays)<0 || Number(this.linkDays)>3650)
            return this.$message.error('链接有效天数须为 0 至 3650');
          this.linkPolicyDirty=true;
          this.save('/link-policy',{link_days:Number(this.linkDays),default_landing_path:this.defaultLandingPath});
        },
        countdown(row) {
          if(row.status!=='Pending' || !Number(row.due_time))return '—';
          const seconds=Math.max(0,Number(row.due_time)-Math.floor(this.now/1000));
          if(!seconds)return '待系统确认';
          return Math.floor(seconds/86400)+' 天 '+Math.floor((seconds%86400)/3600)+' 小时 '+Math.floor((seconds%3600)/60)+' 分';
        },
        applyFilters() {
          if(['product_id','promoter_client_id'].some(k=>this.filters[k] && !/^\d+$/.test(String(this.filters[k]))))
            return this.$message.error('商品与推广者 ID 须为数字');
          this.appliedFilters={...this.filters};
          this.load(1,this.holdPage);
        },
        clearFilters() {
          this.filters={ product_id:'',promoter_client_id:'',status:'',from:'',to:'' };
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
          const ticket=++this.catalogSeq;
          this.catalogLoading=true;
          try {
            const data=await this.request('/catalog',undefined,{
              page:typeof page==='object' ? page.current || page.page : page,
              keyword:this.catalogKeyword,group_id:this.catalogGroup || 0,
            });
            if(ticket!==this.catalogSeq)return;
            this.groups=data.groups || [];
            this.catalogProducts=data.products || [];
            this.catalogPage=data.page;
            this.catalogTotal=data.total;
          } catch(error) { if(ticket===this.catalogSeq)this.error(error); }
          finally { if(ticket===this.catalogSeq)this.catalogLoading=false; }
        },
        ruleFor(id) { return this.rules.find(rule=>Number(rule.product_id)===Number(id)); },
        configureProduct(row) {
          this.editRule(this.ruleFor(row.id) || {product_id:row.id,product_name:row.name,amount:'0.00',renew_ratio:0,renew_amount:'0.00'});
        },
        toggleSelected(id) {
          if(this.ruleFor(id))return;
          if(!this.selectedProducts.includes(id) && this.selectedProducts.length>=50)return this.$message.error('每批最多选 50 件商品');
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
          if(await this.save('/rules',{...this.batch,product_ids:[...this.selectedProducts]},'batchVisible')) this.selectedProducts=[];
        },
        async toggleRule(row) {
          await this.save('/rule-status',{product_id:row.product_id,enabled:row.enabled===null || Number(row.enabled)===1?0:1});
        },
        askRemove(row) { this.removeTarget=row; this.removeVisible=true; },
        async removeRule() {
          if(!this.removeTarget)return;
          if(await this.save('/rule-remove',{product_id:this.removeTarget.product_id},'removeVisible')) this.removeTarget=null;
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
            this.canManagePromoters = !!data.can_manage_promoters;
            this.canManageWithdrawals = !!data.can_manage_withdrawals;
            this.canAlliance=!!data.can_alliance;
            if (!this.tierDirty && !this.tierSaving) this.alliance=data.alliance || null;
            this.can_channels=!!data.can_channels;
            this.can_league=!!data.can_league;
            this.can_campaigns=!!data.can_campaigns;
            if(!this.policyDirty)this.financialPolicy={binding_mode:data.binding_mode||'register',join_bonus_enabled:Number(data.join_bonus_enabled)===1,join_bonus_amount:data.join_bonus_amount||'0.00',withdraw_enabled:Number(data.withdraw_enabled)===1,withdraw_min:data.withdraw_min||'0.00',withdraw_fee:data.withdraw_fee||'0.00',withdraw_fee_mode:data.withdraw_fee_mode||'percent'};
            if(!this.linkPolicyDirty) {
              this.linkDays=Number(data.link_days||0);
              this.defaultLandingPath=data.default_landing_path||'/regist.htm';
            }
            if(!this.confirmationDirty)this.freezeDays = Number(data.freeze_days);
            this.rules = data.rules || [];
            this.selectedProducts=this.selectedProducts.filter(id=>!this.ruleFor(id));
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
          if ((path === '/renewal' ? !this.canReviewRenewal : path === '/promoter-rate' ? !this.canManagePromoters : path.startsWith('/withdraw-') ? !this.canManageWithdrawals : !this.canEdit) || this.saving) return;
          this.saving = true;
          try {
            const result = await this.request(path, values);
            if(path==='/confirmation')this.confirmationDirty=false;
            if(path==='/link-policy')this.linkPolicyDirty=false;
            if(path==='/policy')this.policyDirty=false;
            this.$message.success(path === '/renewal' && !result.accounted ? '履约凭据已记录，订单仍待核对' : '已保存');
            if (close) this[close] = false;
            await this.load();
            return true;
          } catch (error) { this.error(error); return false; }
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
