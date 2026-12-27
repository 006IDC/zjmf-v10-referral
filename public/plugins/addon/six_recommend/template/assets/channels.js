(function(){
  'use strict';
  window.SixChannels=function(root,api,admin){
    if(root.dataset.ready)return;
    root.dataset.ready=1;
    function add(box,tag,text,cls){
      const n=document.createElement(tag);if(cls)n.className=cls;if(text!=null)n.textContent=text;
      box.appendChild(n);return n;
    }
    function button(box,text,fn){
      const n=add(box,'button',text,'six-channel-button');n.type='button';n.onclick=fn;return n;
    }
    function input(box,label,name,hint){
      const n=add(add(box,'label',label,'six-channel-field'),'input');
      n.placeholder=hint;n.name=name;n.maxLength=80;n.required=true;return n;
    }
    const msg=add(root,'p','正在加载渠道…','six-channel-notice'),body=add(root,'div');
    msg.setAttribute('role','status');
    let busy=false;
    async function load(payload={op:'list'}){
      if(busy)return;
      busy=true;
      try{
        if(payload.op!=='list')await api(payload);
        const data=await api({op:'list'});
        render(data);msg.textContent=payload.op==='list'?'':'已保存';
      }catch(e){msg.textContent=e.message||'暂时无法读取渠道';if(!body.children.length)button(body,'重试',()=>load());}
      finally{busy=false;}
    }
    async function copy(s,b){
      try{await navigator.clipboard.writeText(s);const old=b.textContent;b.textContent='已复制';setTimeout(()=>b.textContent=old,1600);}
      catch(e){prompt('请选择并复制以下内容',s);}
    }
    function poster(row,title,url,trigger){
      const modal=add(root,'dialog',null,'six-channel-poster');
      const frame=add(modal,'div');
      const canvas=add(frame,'canvas');canvas.width=900;canvas.height=1200;
      const ctx=canvas.getContext('2d');
      const bg=ctx.createLinearGradient(0,0,900,1200);
      bg.addColorStop(0,'#0b2547');bg.addColorStop(1,'#106891');ctx.fillStyle=bg;ctx.fillRect(0,0,900,1200);
      ctx.strokeStyle='#ffffff1c';ctx.lineWidth=2;
      for(let i=0;i<17;i++){ctx.beginPath();ctx.arc(835,870,200+i*26,0,Math.PI*2);ctx.stroke();}
      ctx.textAlign='center';
      function line(y,text,size,color,weight=500){
        ctx.fillStyle=color;ctx.font=weight+' '+size+'px "PingFang SC", sans-serif';ctx.fillText(text,450,y,790);
      }
      line(122,location.host,32,'#afdbff');
      line(260,title,60,'#fff',700);
      line(336,'扫码查看产品与服务详情',32,'#d7ecff');
      const qr=add(frame,'div');qr.hidden=true;
      try{
        new window.QRCode(qr,{text:url,width:460,height:460,correctLevel:window.QRCode.CorrectLevel.M});
        const code=qr.querySelector('canvas');
        if(!code)throw new Error();
        ctx.fillStyle='#fff';ctx.fillRect(175,426,550,550);ctx.drawImage(code,220,471);
        line(1094,'长按识别二维码  ·  打开专属邀请',30,'#d7ecff');
        button(modal,'下载海报',()=>{
          const link=document.createElement('a');link.download='推广海报-'+row.id+'.png';link.href=canvas.toDataURL('image/png');link.click();
        });
      }catch(e){canvas.hidden=true;add(frame,'p','未能生成二维码，请复制推广链接。');}
      button(modal,'复制链接',e=>copy(url,e.currentTarget));button(modal,'关闭',()=>modal.close());
      modal.onclose=()=>{modal.remove();trigger.focus();};modal.showModal();
    }
    const pct=v=>v==null?'—':v+'%';
    function metrics(box,pairs,cls){
      const grid=add(box,'div',null,cls);
      for(const [key,value] of pairs){
        const field=add(grid,'div');add(field,'span',key);add(field,'strong',value);
      }
    }
    function render(data){
      body.replaceChildren();
      const channels=data.channels||[], products=data.products||[];
      const header=add(body,'div',null,'sc-heading');
      add(header,'h2',admin?'渠道效果':'我的推广渠道');
      button(header,'刷新',()=>load());
      if(channels.length){
        const s=data.summary;
        metrics(body,[['访问次数',s.visits],['注册人数',s.registrations],['首购人数',s.first_orders],['注册转化',pct(s.conversion_rate)],['净成交额',s.net],['渠道佣金',s.commission]],'sc-totals');
      }
      if(data.expired)add(body,'p','邀请链接已过期，请先重新生成，再分享更新后的海报或链接。','six-channel-notice');
      if(!admin&&!data.expired){
        const f=add(body,'form',null,'six-channel-form');
        input(f,'渠道名称','name','例如「技术博客」');
        const select=add(add(f,'label','推广商品','six-channel-field'),'select');select.name='product_id';
        add(select,'option','通用邀请链接').value='0';
        products.forEach(p=>{add(select,'option',p.name).value=p.product_id;});
        add(f,'button','创建渠道','six-channel-button').type='submit';
        f.onsubmit=e=>{e.preventDefault();load({op:'create',...Object.fromEntries(new FormData(f))});};
      }
      if(!channels.length){add(body,'p',admin?'暂无推广渠道。':'为每个投放位置创建专属链接，分享后可在这里查看访问、首购和退款。','six-channel-note');return;}
      const list=add(body,'div',null,'six-channel-list');
      for(const r of channels){
        const product=products.find(p=>Number(p.product_id)===Number(r.product_id));
        const title=product?product.name:'云服务专属邀请';
        const url=new URL(r.url,location.origin).href;
        const active=!data.expired&&r.url&&Number(r.active)&&(!Number(r.product_id)||product);
        const card=add(list,'article',null,'six-channel-card');
        const top=add(card,'div',null,'sc-heading');add(top,'h3',r.name);
        add(top,'span',(admin?'推广员 #'+r.promoter_id+' · ':'')+(Number(r.product_id)?(product?title:'商品已下架'):'通用邀请')+(Number(r.active)?'':' · 已停用'));
        if(admin&&Number(r.gross)>0&&Number(r.refund)>=Number(r.gross)*.5) add(card,'p','退款额达到成交额的一半，请核对渠道订单。','six-channel-notice');
        metrics(card,[['访问',r.visits],['注册',r.registrations],['首购人数',r.first_orders],['转化率',pct(r.conversion_rate)],['续费单',r.renew_orders],['实付',r.gross],['退款',r.refund],['净成交',r.net],['佣金',r.commission],['投放成本',r.cost],['获客成本',r.acquisition_cost||'—']], 'six-channel-metrics');
        if(active&&!admin){
          button(card,'复制链接',e=>copy(url,e.currentTarget));
          button(card,'复制推广文案',e=>copy(title+'\n查看产品与服务详情，点击专属邀请链接进入：\n'+url,e.currentTarget));
          button(card,'推广海报',e=>poster(r,title,url,e.currentTarget));
          const shelfUrl=new URL('/referral-shop/'+encodeURIComponent(r.url.split('/').pop()),location.origin).href;
          button(card,'复制商品推荐页',e=>copy(shelfUrl,e.currentTarget));
          button(card,'推荐页文案',e=>copy('精选云产品推荐\n查看商品详情与购买方式：\n'+shelfUrl,e.currentTarget));
          button(card,'推荐页海报',e=>poster(r,'精选产品推荐',shelfUrl,e.currentTarget));
        }
        if(admin)continue;
        button(card,Number(r.active)?'停用':'启用',()=>load({op:'status',id:r.id,active:Number(r.active)?0:1}));
        const detail=add(card,'details');add(detail,'summary','登记投放成本');
        const cost=add(detail,'form',null,'six-channel-cost');
        const amount=input(cost,'新增金额（元）','amount','0.00');amount.type='number';amount.min='0.01';amount.step='0.01';
        input(cost,'备注（选填）','note','投放位置或批次').required=false;
        add(cost,'button','确认追加','six-channel-button').type='submit';
        cost.onsubmit=e=>{e.preventDefault();load({op:'cost',id:r.id,...Object.fromEntries(new FormData(cost))});};
      }
      add(body,'p',data.metric_note,'six-channel-note');
    }
    load();
  };
})();
