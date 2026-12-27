(function () {
  'use strict';
  function el(tag, text, className) {
    var n = document.createElement(tag);
    if (text != null) n.textContent = String(text);
    if (className) n.className = className;
    return n;
  }
  function add(parent, tag, text, className) { var n=el(tag,text,className); parent.appendChild(n); return n; }
  function form(parent, fields, label, submit) {
    var f=add(parent,'form',null,'six-campaigns-form');
    fields.forEach(function (field) {
      var wrap=add(f,'label',field[1]);
      var type=field[2]||'text';
      var input=el(type==='textarea'?'textarea':type==='select'?'select':'input'); input.name=field[0];
      if (input.tagName==='INPUT') { input.type=type; if(type==='number') { input.min=field[0]==='bonus_amount'?'0':'1'; input.step=field[0]==='bonus_amount'?'0.01':'1'; } }
      if (type==='select') (field[5]||[]).forEach(function(option){var o=add(input,'option',option[1]);o.value=option[0];});
      if (field[3]!=null) input.value=field[3];
      input.required=field[4]!==false; wrap.appendChild(input);
    });
    var b=add(f,'button',label); b.type='submit';
    f.addEventListener('submit',function (event) {
      event.preventDefault(); var data={}; new FormData(f).forEach(function(v,k){data[k]=v;}); submit(data);
    });
    return f;
  }
  function date(v) { return v ? new Date(Number(v)*1000).toLocaleString('zh-CN') : '—'; }
  function localTime(v) { if (!v) return ''; var d=new Date(Number(v)*1000); var pad=function(n){return String(n).padStart(2,'0');}; return d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate())+'T'+pad(d.getHours())+':'+pad(d.getMinutes()); }
  function epoch(v) { var n=new Date(v).getTime(); if(!Number.isFinite(n)) throw new Error('日期时间无效'); return String(Math.floor(n/1000)); }
  function state(v) { return ({draft:'草稿',active:'进行中',closed:'已关闭',pending:'待审核',approved:'已通过',rejected:'已拒绝',paid:'已登记付款'})[v] || v; }
  var states=[['draft','草稿'],['active','进行中'],['closed','已关闭']];
  function taskTime(v) { v.starts_at=epoch(v.starts_at); v.ends_at=epoch(v.ends_at); return v; }
  window.SixCampaigns=function(root,api,admin) {
    if (!root || root.dataset.sixCampaignsReady==='1') return;
    root.dataset.sixCampaignsReady='1';
    var notice=add(root,'p','载入中…','six-campaigns-notice');
    var body=add(root,'div');
    function send(data) { notice.textContent='正在保存…'; Promise.resolve().then(function(){return api(data);}).then(function(){notice.textContent='已保存'; load();},function(e){notice.textContent=e && e.message ? e.message : '操作失败';}); }
    function action(parent,label,data) { var b=add(parent,'button',label); b.type='button'; b.addEventListener('click',function(){send(data);}); return b; }
    function section(title) { var s=add(body,'section'); add(s,'h3',title); return s; }
    function load() { Promise.resolve().then(function(){return api({op:'list'});}).then(render,function(e){ notice.textContent=e && e.message ? e.message : '加载失败'; }); }
    function render(data) {
      body.replaceChildren(); notice.textContent='';
      var alerts=section('异常与待办');
      if (!data.alerts || !data.alerts.length) add(alerts,'p','暂无提醒');
      (data.alerts||[]).forEach(function(a){add(alerts,'p',a.label+'：'+a.count,'six-campaigns-alert');});
      var tasks=section('推广任务');
      if (!data.campaigns || !data.campaigns.length) add(tasks,'p','暂无开放任务');
      var applied={}; (data.applications||[]).forEach(function(a){applied[a.campaign_id]=true;});
      (data.campaigns||[]).forEach(function(t){
        var card=add(tasks,'article',null,'six-campaigns-card'); add(card,'h4',t.title);
        add(card,'p',t.description); add(card,'p','目标 '+t.target_count+' · 奖金 ¥'+t.bonus_amount+' · '+date(t.starts_at)+' 至 '+date(t.ends_at));
        if(admin && data.configure) {
          add(card,'small','状态：'+state(t.status)+' · 编号 '+t.id);
          var edit=add(card,'details'); add(edit,'summary','编辑任务');
          form(edit,[['title','任务名称','text',t.title],['description','任务说明','textarea',t.description],['target_count','目标数量','number',t.target_count],['bonus_amount','奖金金额','number',t.bonus_amount],['starts_at','开始时间','datetime-local',localTime(t.starts_at)],['ends_at','结束时间','datetime-local',localTime(t.ends_at)],['status','状态','select',t.status,true,states]],'更新任务',function(v){v.op='campaign_save';v.id=t.id;try{send(taskTime(v));}catch(e){notice.textContent=e.message;}});
        }
        else if(!admin&&!applied[t.id]) form(card,[['achieved_count','已完成数量','number'],['evidence','完成凭据或说明','textarea']], '申请完成审核',function(v){v.op='campaign_apply';v.campaign_id=t.id;send(v);});
      });
      if (admin && data.configure) form(tasks,[['title','任务名称'],['description','任务说明','textarea'],['target_count','目标数量','number'],['bonus_amount','奖金金额','number'],['starts_at','开始时间','datetime-local'],['ends_at','结束时间','datetime-local'],['status','状态','select','draft',true,states]], '创建任务',function(v){v.op='campaign_save';try{send(taskTime(v));}catch(e){notice.textContent=e.message;}});
      var apps=section('任务申请与线下奖励');
      if (!data.applications || !data.applications.length) add(apps,'p','暂无申请');
      (data.applications||[]).forEach(function(a){
        var card=add(apps,'article',null,'six-campaigns-card');
        add(card,'h4',(a.campaign_title||('任务 '+a.campaign_id))+' · '+state(a.status));
        add(card,'p','奖金 ¥'+a.bonus_amount+(admin?' · 申请人客户编号 '+a.client_id:''));
        add(card,'p','完成数 '+a.achieved_count+' · '+a.evidence);
        if (a.review_note) add(card,'p','审核备注：'+a.review_note);
        if (a.payout_ref) add(card,'p','线下付款凭据：'+a.payout_ref);
        if (admin && data.review && a.status==='pending') {
          action(card,'通过',{op:'campaign_review',id:a.id,decision:'approved'});
          form(card,[['note','拒绝原因']], '拒绝',function(v){v.op='campaign_review';v.id=a.id;v.decision='rejected';send(v);});
        }
        if (admin && data.receipt && a.status==='approved') form(card,[['payout_ref','线下付款唯一凭据']], '登记已付款',function(v){v.op='campaign_paid';v.id=a.id;send(v);});
      });
      var leads=section('意向客户报备');
      if (!admin) form(leads,[['kind','联系方式类型','select','phone',true,[['phone','电话'],['email','邮箱']]],['contact','电话或邮箱'],['customer_name','客户称呼','text','',false],['note','跟进说明','textarea','',false]],'提交报备',function(v){v.op='lead_submit';send(v);});
      if (!data.leads || !data.leads.length) add(leads,'p','暂无报备');
      (data.leads||[]).forEach(function(l){
        var card=add(leads,'article',null,'six-campaigns-card');
        add(card,'h4',l.masked_contact+' · '+state(l.status));
        if(admin) add(card,'p','报备人客户编号 '+l.client_id);
        add(card,'p',(l.customer_name||'')+' '+(l.note||''));
        if(l.protected_until) add(card,'p','保护至 '+date(l.protected_until));
        if(l.review_note) add(card,'p','审核备注：'+l.review_note);
        if(admin && data.review && l.status==='pending') {
          form(card,[['protection_days','保护天数（1–365）','number','30'],['note','审核备注','text','',false]],'通过并设置保护期',function(v){v.op='lead_review';v.id=l.id;v.decision='approved';send(v);});
          form(card,[['note','拒绝原因']], '拒绝报备',function(v){v.op='lead_review';v.id=l.id;v.decision='rejected';send(v);});
        }
      });
    }
    load();
  };
}());
