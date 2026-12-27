<?php
use addon\six_recommend\service\{Channels,Campaigns,League,Schema,Catalog};
use think\facade\Db;

function blocked(callable $call,string $label): void
{
    try { $call(); } catch (\DomainException | \InvalidArgumentException $e) { verified(true,$label);return; }
    throw new \RuntimeException($label);
}
$publish=['op'=>'publish','gold'=>'300.00','silver'=>'150','bronze'=>'80'];
$month=date('Y-m');
$prev=date('Y-m',strtotime($month.'-01 -1 month'));
blocked(function()use($publish){League::handle(104,0,$publish);},'member cannot publish rewards');
League::handle(0,1,$publish);
blocked(function()use($publish){League::handle(0,1,$publish);},'no prize edits after publishing');
blocked(function(){League::handle(0,1,['op'=>'close']);},'live period cannot be locked early');
$score=League::handle(104,0,[]);
verified($score['mine']['count']===1 && $score['mine']['amount']==='300.00' && !isset($score['rows'][0]['client_id']) && !isset($score['rows'][0]['promoter_id']),'first new sale ranks once without disclosing client identity');
$reset=Db::name('order')->where('id',201)->value('pay_time');
$registered=Db::name(Schema::name('invite'))->where('client_id',102)->value('registered_at');
$stamp=strtotime($prev.'-12 12:00:00');
Db::name('order')->where('id',201)->update(['pay_time'=>$stamp]);
Db::name(Schema::name('invite'))->where('client_id',102)->update(['registered_at'=>$stamp-1]);
Db::name(Schema::name('season'))->insert(['period'=>$prev,'prizes'=>'["200.00","50.00","0.00"]','created_by'=>1,'created_at'=>$stamp-2]);
$snap=League::handle(0,1,['period'=>$prev]);
verified($snap['rows'][0]['client_id']==104,'ranking uses actual payment month');
$close=['op'=>'close','period'=>$prev,'revision'=>$snap['revision']];
Db::name(Schema::name())->where('order_id',201)->update(['frozen'=>1]);
blocked(function()use($close){League::handle(0,1,$close);},'stale ranking cannot be confirmed');
Db::name(Schema::name())->where('order_id',201)->update(['frozen'=>0]);
blocked(function()use($close){League::handle(0,1,$close);},'unconfirmed commission prevents early final ranking');
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Active']);
League::handle(0,1,$close);
$payment=['op'=>'paid','period'=>$prev,'position'=>1,'promoter_id'=>$second['id'],'receipt'=>'OFFLINE-001'];
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Invalid']);
blocked(function()use($payment){League::handle(0,1,$payment);},'late invalidation halts settlement even after locking');
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Active']);
$credit=Db::name('client')->where('id',104)->value('credit');
$receipt=League::handle(0,1,$payment);
verified($receipt['rows'][0]['paid'] && $receipt['rows'][0]['amount']==='200.00' && Db::name('client')->where('id',104)->value('credit')===$credit,'locked rank records offline award without credit mutation');
blocked(function()use($payment){League::handle(0,1,$payment);},'duplicate prize receipt blocked');
verified(!isset(League::handle(101,0,['period'=>$prev])['rows'][0]['receipt']),'receipt private');
Db::name('order')->where('id',201)->update(['pay_time'=>$reset]);
Db::name(Schema::name('invite'))->where('client_id',102)->update(['registered_at'=>$registered]);
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Pending']);
$task=Campaigns::handle(0,1,['op'=>'campaign_save','title'=>'测试推广','description'=>'演示活动','target_count'=>1,'bonus_amount'=>'1.25','starts_at'=>time()-60,'ends_at'=>time()+3600,'status'=>'active']);
$apply=['op'=>'campaign_apply','campaign_id'=>$task['id'],'achieved_count'=>1,'evidence'=>'SYNTHETIC-01'];
$application=Campaigns::handle(104,0,$apply);
blocked(function()use($apply){Campaigns::handle(104,0,$apply);},'reject repeated task application');
$review=['op'=>'campaign_review','decision'=>'approved','id'=>$application['id']];
blocked(function()use($review){Campaigns::handle(104,0,$review);},'no member self approval');
Campaigns::handle(0,1,$review);
$pay=['op'=>'campaign_paid','id'=>$application['id'],'payout_ref'=>'CAM-0001'];
Campaigns::handle(0,1,$pay);
blocked(function()use($pay){Campaigns::handle(0,1,$pay);},'task paid once');
$lead=['op'=>'lead_submit','kind'=>'email','contact'=>'synthetic@example.invalid'];
$l=Campaigns::handle(104,0,$lead);
Campaigns::handle(0,1,['op'=>'lead_review','decision'=>'approved','id'=>$l['id'],'protection_days'=>30]);
blocked(function()use($lead){Campaigns::handle(101,0,$lead);},'active lead protection prevents duplicate reports');
verified(count(Campaigns::handle(101,0,[])['leads'])===0 && strpos(json_encode(Campaigns::handle(0,1,[])),'synthetic@example.invalid')===false,'lead privacy and customer isolation');
