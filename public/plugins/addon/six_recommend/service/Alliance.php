<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Alliance
{
    private const KEY = 'alliance_tiers_v1';

    public static function policy(): array
    {
        $raw = Personal::setting(self::KEY);
        $policy = $raw ? json_decode($raw,true) : [
            'enabled'=>false,
            'tiers'=>[['buyers'=>3,'bonus'=>1],['buyers'=>10,'bonus'=>2],['buyers'=>30,'bonus'=>3]],
        ];
        if (!is_array($policy) || count($policy['tiers'] ?? [])!==3) {
            throw new \DomainException('请重新核对阶梯返佣配置');
        }
        return $policy + ['revision'=>hash('sha256',(string)$raw)];
    }

    private static function positive($v,int $max): int
    {
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^[1-9][0-9]{0,5}$/D',(string)$v) || (int)$v>$max) {
            throw new \InvalidArgumentException('拉新门槛须为正整数，加佣须为 1 至 20 个整数百分点');
        }
        return (int)$v;
    }

    public static function save(array $input): array
    {
        $rows=$input['tiers'] ?? null;
        if (!is_array($rows) || array_keys($rows)!==[0,1,2] || !in_array($input['enabled']??null,[0,1,'0','1'],true)) {
            throw new \InvalidArgumentException('请完整填写三档返佣规则');
        }
        $tiers=[];
        $last=0;
        $prior=0;
        foreach ($rows as $row) {
            $buyers=self::positive($row['buyers']??null,999999);
            $bonus=self::positive($row['bonus']??null,20);
            if ($buyers<=$last || $bonus<=$prior) throw new \InvalidArgumentException('门槛和加佣点数均须逐档递增');
            $tiers[]=compact('buyers','bonus');
            $last=$buyers;
            $prior=$bonus;
        }
        return Db::transaction(static function () use ($tiers,$input) {
            $key=self::KEY;
            Db::execute('INSERT IGNORE INTO '.Schema::table('setting').' (k,v) VALUES (?,?)',[$key,'']);
            $raw=Db::name(Schema::name('setting'))->where('k',$key)->lock(true)->value('v');
            if (hash('sha256',(string)$raw)!==($input['revision']??null)) throw new \DomainException('配置已变化，请刷新后核对');
            Personal::setting($key,json_encode(['enabled'=>(bool)$input['enabled'],'tiers'=>$tiers]));
            return self::policy();
        });
    }

    public static function progress(int $promoterId,?array $policy=null): array
    {
        $policy=$policy ?? self::policy();
        $buyers=League::confirmedBuyers($promoterId);
        $level=0;
        $bonus=0;
        foreach ($policy['tiers'] as $i=>$row) {
            if ($buyers<$row['buyers']) break;
            $level=$i+1;
            if ($policy['enabled']) $bonus=$row['bonus'];
        }
        return compact('buyers','level','bonus')+['tiers'=>$policy['tiers'],'enabled'=>$policy['enabled']];
    }

    /** Preserve explicit personal rates, renewals and zero rates at the caller. */
    public static function payment(int $promoterId,int $base): ?array
    {
        $policy=self::policy();
        if (!$policy['enabled'] || $base<=0 || $base>=100) return null;
        $progress=self::progress($promoterId,$policy);
        if (!$progress['bonus']) return null;
        $progress['added']=min($progress['bonus'],100-$base);
        return $progress;
    }
}
