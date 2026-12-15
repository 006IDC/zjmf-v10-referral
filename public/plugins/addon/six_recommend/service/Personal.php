<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Personal
{
    public static function enabled(): bool
    {
        return (bool)Db::name('plugin')->where('module','addon')->where('name','SixRecommend')
            ->where('status',1)->value('id')
            && !self::officialEnabled();
    }

    public static function officialEnabled(): bool
    {
        return (bool)Db::name('plugin')->where('module','addon')->where('name','IdcsmartRecommend')
            ->where('status',1)->value('id');
    }

    public static function setting(string $key, $value = null)
    {
        if ($value === null) {
            return Db::name(Schema::name('setting'))->where('k',$key)->value('v');
        }
        Db::execute('INSERT INTO '.Schema::table('setting').' (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [$key,(string)$value]);
        return $value;
    }

    public static function paymentPolicy(): array
    {
        $registered = Db::name('plugin')->where('module','addon')->where('name','SixRecommend')->lock(true)->find();
        return ['enabled'=>$registered && (int)$registered['status']===1, 'freeze_days'=>max(30,(int)self::setting('freeze_days'))];
    }

    public static function ownerForPayment(array $order, array $policy): int
    {
        if (!$policy['enabled'] || !RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time'])) {
            return 0;
        }
        $owner = Db::name(Schema::name('invite'))->where('client_id',(int)$order['client_id'])->value('promoter_id');
        $client = Db::name(Schema::name('promoter'))->where('id',(int)$owner)->value('client_id');
        return $client && Db::name('client')->where('id',(int)$client)->where('status',1)->count() ? (int)$owner : 0;
    }

    public static function join(int $clientId): array
    {
        return Db::transaction(static function () use ($clientId) {
            $client = Db::name('client')->where('id',$clientId)->lock(true)->find();
            if (!$client || (int)$client['status'] !== 1) {
                throw new \DomainException('用户不可用');
            }
            $promoters = static function () use ($clientId) {
                return Db::name(Schema::name('promoter'))->where('client_id',$clientId);
            };
            $row = $promoters()->find();
            if (!$row) {
                Db::name(Schema::name('promoter'))->insert(['client_id'=>$clientId,'identify'=>bin2hex(random_bytes(16))]);
                $row = $promoters()->find();
            }
            return $row;
        });
    }

    public static function remember(string $code): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$code) || get_client_id(false)>0) {
            return;
        }
        $owner = Db::name(Schema::name('promoter'))->where('identify',$code)->value('client_id');
        if ($owner && Db::name('client')->where('id',(int)$owner)->where('status',1)->count()) {
            RegistrationOrigin::remember($code);
        }
    }

    public static function registered(array $event): void
    {
        $id = (int)($event['id']??0);
        if ($id <= 0 || (int)get_admin_id()>0 || !self::enabled()) {
            return;
        }
        $invitation = RegistrationOrigin::invitation();
        if (!$invitation) {
            return;
        }
        try {
            Db::transaction(static function () use ($id,$invitation) {
                $client = Db::name('client')->where('id',$id)->lock(true)->find();
                if (!$client || (int)$client['create_time'] < time()-300) {
                    return;
                }
                $owner = Db::name(Schema::name('promoter'))->where('identify',$invitation)->find();
                if (!$owner || (int)$owner['client_id']===$id
                    || !Db::name('client')->where('id',(int)$owner['client_id'])->where('status',1)->count()
                    || Db::name(Schema::name('invite'))->where('client_id',$id)->find()) {
                    return;
                }
                Db::name(Schema::name('invite'))->insert([
                    'client_id'=>$id, 'promoter_id'=>$owner['id'], 'registered_at'=>$client['create_time'],
                ]);
            });
        } finally {
            RegistrationOrigin::finish();
        }
    }

    public static function saveRule(array $row): array
    {
        if (!in_array($row['settlement']??null,['once','daily'],true)) {
            throw new \InvalidArgumentException('请选择佣金结算方式');
        }
        $productId = $row['product_id'];
        Db::transaction(static function () use ($productId,$row) {
            if (!self::paymentPolicy()['enabled'] || !Db::name('product')->where('id',$productId)->find()) {
                throw new \InvalidArgumentException('商品不存在或推介计划已停用');
            }
            Db::execute('INSERT INTO '.Schema::table('product').' (product_id,ratio,amount,renew_ratio,renew_amount)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE ratio=VALUES(ratio), amount=VALUES(amount),
                renew_ratio=VALUES(renew_ratio), renew_amount=VALUES(renew_amount)',
                [$productId,$row['ratio'],$row['amount'],$row['renew_ratio'],$row['renew_amount']]);
            Db::execute('INSERT INTO '.Schema::table('settlement').' (product_id,mode) VALUES (?,?)
                ON DUPLICATE KEY UPDATE mode=VALUES(mode)',[$productId,$row['settlement']]);
        });
        return $row;    }

    public static function saveConfirmation(int $days): array
    {
        return Db::transaction(static function () use ($days) {
            if (!self::paymentPolicy()['enabled']) {
                throw new \InvalidArgumentException('推介计划已停用');
            }
            return ['freeze_days'=>(int)self::setting('freeze_days',$days)];
        });    }

    public static function overview(int $clientId, int $page): array
    {
        $promoter = Db::name(Schema::name('promoter'))->where('client_id',$clientId)
            ->field('id,identify,withdrawable_amount,pending_amount')->find();
        if (!$promoter) {
            return ['joined'=>false];
        }
        $invites = Db::name(Schema::name('invite'))->where('promoter_id',$promoter['id'])->count();
        $size = 25;
        $rewards = static function () use ($promoter) {
            return Db::name(Schema::name())->where('promoter_id',$promoter['id']);
        };
        $items = $rewards()->field('id,order_id,product_id,buy_amount,awards_amount,refund_amount,status,type')
            ->order('id','desc')->page($page,$size)->select()->toArray();
        return ['joined'=>true,'link'=>'/referral-invite/'.$promoter['identify'],'invites'=>$invites,
            'available'=>$promoter['withdrawable_amount'],'pending'=>$promoter['pending_amount'],
            'rewards'=>$items,'page'=>$page,'page_size'=>$size,'total'=>$rewards()->count()];    }
}
