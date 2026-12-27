<?php
use addon\six_recommend\service\{Alliance,Money,Promoters,Schema,Personal};
use think\facade\Db;

// Run in its own disposable schema. Real commission settlement requires an outer commit.
$pid=(int)$second['id'];
$policy=Alliance::policy();
verified(!$policy['enabled'] && Alliance::progress($pid)['buyers']===0,'tiers default off and pending buyer earns no badge');
$tiers=[['buyers'=>1,'bonus'=>3],['buyers'=>3,'bonus'=>5],['buyers'=>8,'bonus'=>8]];
$save=['enabled'=>1,'tiers'=>$tiers,'revision'=>$policy['revision']];
blocked(static function()use($save){$bad=$save;$bad['tiers'][1]['buyers']=1;Alliance::save($bad);},'no duplicate tier thresholds');
blocked(static function()use($save){$bad=$save;$bad['tiers'][1]['bonus']='7.5';Alliance::save($bad);},'no fractional tier override');
$applied=Alliance::save($save);
blocked(static function()use($save){Alliance::save($save);},'outdated tier edits rejected');
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Active']);
$progress=Alliance::progress($pid);
verified($progress['buyers']===1 && $progress['bonus']===3 && $progress['level']===1,'first confirmed customer earns first badge');
verified(Alliance::progress((int)$first['id'])['buyers']===0,'achievement belongs to the referring promoter only');
Db::name(Schema::name())->where('order_id',201)->update(['frozen'=>1]);
verified(Alliance::progress($pid)['bonus']===0,'frozen reward excluded');
Db::name(Schema::name())->where('order_id',201)->update(['frozen'=>0]);
$snapshot=static function(int $id)use($plugin){
    fixtureRequest([],[],102);
    orderSample($id,102,'new');
    $plugin->beforeOrderApplyCredit(['id'=>$id]);
};
$settle=static function(int $id)use($plugin){
    markPaid($id);
    $plugin->orderPaid(['id'=>$id]);
    $plugin->orderPaid(['id'=>$id]);
    return reward($id);
};
$snapshot(620);
Alliance::save(['enabled'=>0,'tiers'=>$tiers,'revision'=>$applied['revision']]);
$r=$settle(620);
$info=json_decode($r['rule_snapshot'],true);
verified((int)$r['ratio']===23 && Money::cents($r['awards_amount'])===2006 &&
    $info['rate_source']==='alliance_tier' && $info['alliance']['buyers']===1 &&
    Db::name(Schema::name())->where('order_id',620)->count()===1,'20 plus 3 frozen at payment, duplicate notification counts once');
verified((int)reward(201)['ratio']===10 && Alliance::progress($pid)['buyers']===1,'old commission preserved and repeat buyer deduplicated');
$snapshot(621);
verified((int)$settle(621)['ratio']===20,'turning off tiers restores product rate');
$save['revision']=Alliance::policy()['revision'];
Alliance::save($save);
Promoters::saveRate($pid,17,6);
$snapshot(622);
verified((int)$settle(622)['ratio']===17,'fixed promoter rate wins over alliance');
Promoters::saveRate($pid,null,null);
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>0]);
$snapshot(623);
verified(!$settle(623),'zero-rate product cannot earn tier commission');
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>99]);
$snapshot(624);
verified((int)$settle(624)['ratio']===100,'total percentage capped at 100');
Db::name(Schema::name())->where('order_id',201)->update(['status'=>'Invalid']);
verified(Alliance::progress($pid)['buyers']===0 && (int)reward(620)['ratio']===23,'lost eligibility does not rewrite earlier awards');
