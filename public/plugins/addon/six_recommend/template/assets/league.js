(function(){
  'use strict';
  function add(parent,tag,text,cls){
    const n=document.createElement(tag);
    if(text!=null)n.textContent=text;
    if(cls)n.className=cls;
    parent.appendChild(n);
    return n;
  }
  function button(parent,label,fn){
    const b=add(parent,'button',label);
    b.type='button';b.addEventListener('click',fn);
    return b;
  }
  window.SixLeague=function(root,api,admin){
    if(root.dataset.ready)return;
    root.dataset.ready=1;
    const notice=add(root,'p','','sl-notice'), body=add(root,'div');
    notice.setAttribute('role','status');
    let busy=false;
    async function load(data){
      if(busy)return;
      busy=true;notice.textContent='正在核对榜单…';
      try {
        let result=await api(data);
        if(data.op!=='list')result=await api({op:'list',period:data.period});
        body.replaceChildren(); render(result);
        notice.textContent=data.op==='list'?'':'已保存';
      }catch(e){notice.textContent=e.message||'请稍后重试';if(!body.children.length)button(body,'重试',()=>load(data));}
      finally{busy=false;}
    }
    function render(d){
      const header=add(body,'div',null,'sl-header');
      add(header,'h2','拉新光荣榜');
      const months=add(header,'select');
      months.setAttribute('aria-label','活动月份');
      const date=new Date(d.current+'-01T00:00:00Z');date.setUTCMonth(date.getUTCMonth()+1);
      const set=new Set([d.current,...d.periods,...(admin?[date.toISOString().slice(0,7)]:[])]);
      for(const p of [...set].sort().reverse()){
        const o=add(months,'option',p.replace('-',' 年 ')+' 月');o.value=p;o.selected=p===d.period;
      }
      months.onchange=()=>{const p=months.value;months.value=d.period;load({op:'list',period:p});};
      button(header,'刷新',()=>load({op:'list',period:d.period}));
      const rules='按站点自然月统计首笔付费新购且产生有效佣金的新客，每人一次。续费、全退、冻结和退款待审不计。同分先达成者优先，再按推广员编号升序。';
      if(!d.published){
        add(body,'p',admin?'本月尚未发布活动。奖金填 0 可只展示荣誉排名。':'本月暂未开放拉新活动。可选择其他月份查看历史榜单。','sl-note');
        if(!admin||!d.configure)return;
        const f=add(body,'form',null,'sl-form');
        ['gold','silver','bronze'].forEach((key,i)=>{
          const label=add(f,'label','第 '+(i+1)+' 名奖金（元）');
          const field=add(label,'input');field.name=key;field.type='number';field.step='0.01';field.min=0;field.max='999999.99';field.value='0';field.required=true;
        });
        add(f,'button','发布月榜').type='submit';
        f.onsubmit=e=>{
          e.preventDefault();
          const prizes=Object.fromEntries(new FormData(f));
          if(confirm('发布 '+d.period+' 月榜？前三名奖金依次为 '+Object.values(prizes).join('、')+' 元。按整月统计，发布后金额固定。')) load({op:'publish',period:d.period,...prizes});
        };
        add(body,'p',rules+' 月末核榜后，按线下实际打款凭据登记。系统不自动付款。','sl-note');
        return;
      }
      const hero=add(body,'div',null,'sl-hero');
      add(hero,'div',d.closed?'已定榜 · 最终名次':d.period>d.current?'下月预告 · 已公布奖金':d.period<d.current?'已结束 · 待核榜':'本月进行中 · 暂估名次','sl-kicker');
      const podium=add(hero,'div',null,'sl-podium');
      ['冠军','亚军','季军'].forEach((title,k)=>{
        const row=d.rows[k], box=add(podium,'div',null,'sl-place');
        add(box,'span',title);
        add(box,'strong',row?(!admin&&row.mine?'我':row.name):'虚位以待');
        add(box,'b',row?row.count+' 位新客':'—');
        add(box,'small',Number(d.prizes[k])?'奖金 ¥'+d.prizes[k]:'荣誉席位');
      });
      if(!admin){
        const m=d.mine;
        add(body,'div',m?'我的排名  第 '+m.position+' 名　·　'+m.count+' 位新客'+(Number(m.amount)?'　·　'+(m.paid?'已登记付款':d.closed?'应得奖金':'预计奖金')+' ¥'+m.amount:''):'我暂未上榜　·　首位有效新客成交后即可参与排名','sl-mine');
      }
      add(body,'p',rules+(d.closed?' 按核榜时的数据记录名次，异常退款由商家复核。':' 榜单随退款等变化，奖金以核榜结果为准。'),'sl-note');
      if(admin&&d.changed)add(body,'p',d.can_relock?'前三名有效成交已变化，当前不可登记。请核对后重新锁榜。':'前三名有效成交已变化且已有付款记录。请线下核对并处理差额，系统暂停后续登记。','sl-notice');
      if(admin&&!d.closed&&d.period<d.current&&!d.ready)add(body,'p','等待计榜订单佣金确认或首期到账后再锁榜。','sl-note');
      if(admin&&d.review&&(d.ready||d.can_relock))button(body,d.can_relock?'按复核后的排名重新锁榜':'核对完成，锁定本月榜单',()=>{
        if(confirm('请先核对退款和异常订单。锁定后遇到影响前三名的退款需人工复核，是否继续？'))load({op:'close',period:d.period,revision:d.revision});
      });
      if(!d.rows.length){add(body,'p','暂无符合条件的新客订单。');return;}
      const wrap=add(body,'div',null,'sl-scroll'), table=add(wrap,'table');
      const head=table.createTHead().insertRow();
      ['名次',admin?'推广员 / 客户编号':'推广员','新客人数',d.closed?'奖金':'预计奖金',...(admin?['线下登记']:[])].forEach(v=>add(head,'th',v));
      const rows=table.createTBody();
      for(const r of d.rows){
        const tr=rows.insertRow();if(!admin&&r.mine)tr.className='sl-self';
        [String(r.position).padStart(2,'0'),admin?r.name+' / '+r.client_id:r.name+(r.mine?'（我）':''),r.count,Number(r.amount)?'¥'+r.amount:'—'].forEach(v=>tr.insertCell().textContent=v);
        if(!admin)continue;
        const cell=tr.insertCell();
        if(!d.receipt||d.changed||!d.closed||!Number(r.amount)||r.paid)cell.textContent=r.paid?'已登记 · '+r.receipt:'—';
        else button(cell,'登记已付款',()=>{
          const ref=prompt('确认已向客户 '+r.client_id+' 线下支付 ¥'+r.amount+' 后，填写唯一凭据编号。请勿填写收款账号。');
          if(ref)load({op:'paid',period:d.period,position:r.position,promoter_id:r.promoter_id,receipt:ref});
        });
      }
      add(body,'p','展示前 30 名，推广员代号按月生成。','sl-note');
    }
    load({op:'list'});
  };
  window.SixPanel=function(name,root,admin){
    if(!root)return;
    const init={channels:window.SixChannels,league:window.SixLeague,campaigns:window.SixCampaigns}[name];
    const api=async payload=>{
      const path=['paid','campaign_paid'].includes(payload.op)?'growth-paid':['close','campaign_review','lead_review'].includes(payload.op)?'growth-review':name;
      const url='/referral-program/'+path;
      const response=payload.op==='list'?await Axios.get(url,{params:payload.period?{period:payload.period}:{}}):await Axios.post(url,payload);
      if(response.data.status!==200)throw new Error(response.data.msg||'操作失败');
      return response.data.data;
    };
    if(init)init(root,api,admin);
  };
  window.SixWorkspace=function(root){
    if(root.dataset.workspace)return;
    root.dataset.workspace='ready';
    const tabs=root.querySelectorAll('[data-page-link]');
    function open(name){
      tabs.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.pageLink===name)));
      root.querySelectorAll('[data-page-body]').forEach(el=>{
        el.hidden=el.dataset.pageBody!==name;
        if(!el.hidden&&name!=='wallet')window.SixPanel(name,el,false);
      });
    }
    function route(){
      const name=location.hash.slice(1);
      open(['league','campaigns','wallet','channels'].includes(name)?name:'channels');
    }
    tabs.forEach(b=>b.addEventListener('click',()=>{location.hash=b.dataset.pageLink;}));
    window.addEventListener('hashchange',route);
    route();
  };
})();
