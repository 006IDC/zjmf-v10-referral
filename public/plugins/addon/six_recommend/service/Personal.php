<?php
namespace addon\six_recommend\service;

use think\facade\Db;
use app\common\model\ClientModel;

final class Personal
{
    // Only inspect V10's active add-ons and registered events. Never open another add-on's tables.
    public static function salesAvailable(): bool
    {
        $peer = 'SixDistribution';
        $event = 'six_sales_owner_at_payment';
        $active = Db::name('plugin')->where('module', 'addon')->where('status', 1)
            ->whereIn('name', [$peer, 'IdcsmartSale'])->column('name');
        if (count($active) !== 1 || !in_array($peer, $active, true)) return false;
        return (bool) Db::name('plugin_hook')->where([
            'module' => 'addon', 'plugin' => $peer, 'name' => $event, 'status' => 1,
        ])->value('id') && method_exists(get_plugin_class($peer, 'addon'), parse_name($event, 1));
    }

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
        return ['enabled'=>$registered && (int)$registered['status']===1, 'freeze_days'=>max(30,(int)self::setting('freeze_days')),
            'exclude_discounted'=>(int)self::setting('exclude_discounted')===1,
            'exclude_other_owner'=>(int)self::setting('exclude_other_owner')===1];
    }

    public static function ownerForPayment(array $order, array $policy): int
    {
        if (!$policy['enabled'] || !self::eligibleForPayment((int)$order['client_id'],(int)$order['pay_time'])) {
            return 0;
        }
        $owner = Db::name(Schema::name('invite'))->where('client_id',(int)$order['client_id'])->value('promoter_id');
        if (!$owner) {
            $owner=Db::name(Schema::name('invite_candidate'))->where('client_id',(int)$order['client_id'])->value('promoter_id');
        }
        $client = Db::name(Schema::name('promoter'))->where('id',(int)$owner)->value('client_id');
        return $client && Db::name('client')->where('id',(int)$client)->where('status',1)->count() ? (int)$owner : 0;
    }

    public static function hasOwnerAtPayment(int $orderId): bool
    {
        if ($orderId<1) return false;
        $order=Db::name('order')->where('id',$orderId)->find();
        return $order && in_array($order['status'],['Paid','Refunded'],true)
            && (int)$order['pay_time']>0 && self::ownerForPayment($order,['enabled'=>self::enabled()])>0;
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
                self::grantJoinBonus($clientId,(int)$row['id'],$client);
            }
            Db::execute('INSERT IGNORE INTO '.Schema::table('promoter_link').' (promoter_id,issued_at) VALUES (?,?)',
                [$row['id'],time()]);
            // The client lock serializes retries. Never reactivate a previously shared expired URL.
            if (!self::validLink((string)$row['identify'])) {
                $row['identify'] = bin2hex(random_bytes(16));
                $promoters()->update(['identify'=>$row['identify']]);
                Db::name(Schema::name('promoter_link'))->where('promoter_id',$row['id'])->update(['issued_at'=>time()]);
            }
            return $row;
        });
    }

    public static function validLink(string $code): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$code)) return false;
        $owner=Db::name(Schema::name('promoter'))->where('identify',$code)->find();
        if (!$owner || !Db::name('client')->where('id',(int)$owner['client_id'])->where('status',1)->count()) return false;
        $days=(int)self::setting('link_days');
        if ($days<=0) return true;
        $issued=(int)Db::name(Schema::name('promoter_link'))->where('promoter_id',$owner['id'])->value('issued_at');
        return $issued>0 && time()<=$issued+$days*86400;
    }

    public static function remember(string $code): void
    {
        if (get_client_id(false)>0) return;
        if (self::validLink($code)) {
            RegistrationOrigin::remember($code);
        }
    }

    public static function saveLinkPolicy(int $days,string $path): array
    {
        if ($days<0 || $days>3650) throw new \InvalidArgumentException('链接有效期须为 0 至 3650 天，0 表示长期有效');
        Catalog::safePath($path);
        Db::transaction(static function () use ($days,$path) {
            self::setting('link_days',$days);
            self::setting('default_landing_path',$path);
        });
        return ['link_days'=>$days,'default_landing_path'=>$path];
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
                    || !self::validLink($invitation)
                    || !Db::name('client')->where('id',(int)$owner['client_id'])->where('status',1)->count()
                    || Db::name(Schema::name('invite'))->where('client_id',$id)->find()) {
                    return;
                }
                $table=self::setting('binding_mode')==='first_paid' ? 'invite_candidate' : 'invite';
                Db::execute('INSERT IGNORE INTO '.Schema::table($table).' (client_id,promoter_id,registered_at) VALUES (?,?,?)',
                    [$id,$owner['id'],$client['create_time']]);
            });
        } finally {
            RegistrationOrigin::finish();
        }
    }

    public static function eligibleForPayment(int $clientId,int $paidAt): bool
    {
        if (RewardOwner::matches($clientId,$paidAt)) return true;
        if (Db::name(Schema::name('invite'))->where('client_id',$clientId)->find()) return false;
        $registered=(int)Db::name(Schema::name('invite_candidate'))->where('client_id',$clientId)->value('registered_at');
        return $registered>=(int)self::setting('independent_registration_started_at') && $registered<=$paidAt;
    }

    /** Called only after the native receipt has confirmed an actual paid order. */
    public static function bindPaidCandidate(array $order): void
    {
        $clientId=(int)$order['client_id'];
        if ($order['status']!=='Paid'
            || Money::cents($order['amount'])<=0 || (int)$order['pay_time']<=0) return;
        $client=Db::name('client')->where('id',$clientId)->lock(true)->find();
        if (!$client || Db::name(Schema::name('invite'))->where('client_id',$clientId)->find()) return;
        $candidate=Db::name(Schema::name('invite_candidate'))->where('client_id',$clientId)->lock(true)->find();
        if (!$candidate || (int)$candidate['registered_at']>(int)$order['pay_time']
            || (int)$candidate['registered_at']<(int)self::setting('independent_registration_started_at')) return;
        $promoter=Db::name(Schema::name('promoter'))->where('id',$candidate['promoter_id'])->find();
        if (!$promoter || (int)$promoter['client_id']===$clientId
            || !Db::name('client')->where('id',$promoter['client_id'])->where('status',1)->find()) return;
        Db::execute('INSERT IGNORE INTO '.Schema::table('invite').' (client_id,promoter_id,registered_at) VALUES (?,?,?)',
            [$clientId,$candidate['promoter_id'],$candidate['registered_at']]);
        Db::name(Schema::name('invite_candidate'))->where('client_id',$clientId)->delete();
    }

    private static function grantJoinBonus(int $clientId,int $promoterId,array $client): void
    {
        if ((int)self::setting('join_bonus_enabled')!==1) return;
        $amount=(string)self::setting('join_bonus_amount');
        $cents=Money::cents($amount);
        if ($cents<=0 || Db::name(Schema::name('join_bonus'))->where('client_id',$clientId)->find()) return;
        $amount=Money::fromCents($cents);
        $notes='推介计划加入奖励 #'.$clientId;
        if (!update_credit(['client_id'=>$clientId,'type'=>'Artificial','amount'=>$amount,'notes'=>$notes])) {
            throw new \RuntimeException('加入奖励存款未完成');
        }
        $entry=Db::name('client_credit')->where('client_id',$clientId)->where('type','Artificial')->where('notes',$notes)->order('id','desc')->find();
        $balance=ClientModel::where('id',$clientId)->value('credit');
        if (!$entry || Money::cents($entry['amount'])!==$cents
            || Money::cents($balance)!==Money::cents($client['credit'])+$cents) {
            throw new \RuntimeException('加入奖励原生流水核对失败');
        }
        Db::name(Schema::name('join_bonus'))->insert(['client_id'=>$clientId,'promoter_id'=>$promoterId,
            'amount'=>$amount,'credit_entry_id'=>$entry['id'],'create_time'=>time()]);
    }

    public static function saveFinancialPolicy(array $policy): array
    {
        if (!in_array($policy['binding_mode']??null,['register','first_paid'],true)) throw new \InvalidArgumentException('绑定时机无效');
        foreach (['exclude_discounted','exclude_other_owner'] as $key) {
            if (!array_key_exists($key,$policy)) $policy[$key]=(int)self::setting($key);
        }
        foreach (['join_bonus_enabled','withdraw_enabled','exclude_discounted','exclude_other_owner'] as $key) {
            if (!in_array($policy[$key]??null,[0,1],true)) throw new \InvalidArgumentException('开关值无效');
        }
        if (!in_array($policy['withdraw_fee_mode']??null,['percent','fixed'],true)) throw new \InvalidArgumentException('手续费方式无效');
        foreach (['join_bonus_amount','withdraw_min','withdraw_fee'] as $key) {
            if (!is_string($policy[$key]??null) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$policy[$key]))
                throw new \InvalidArgumentException('金额最多保留两位小数');
            $policy[$key]=Money::fromCents(Money::cents($policy[$key]));
            if ($key==='withdraw_fee' && $policy['withdraw_fee_mode']==='percent' && Money::cents($policy[$key])>10000)
                throw new \InvalidArgumentException('比例手续费不能超过 100%');
        }
        Db::transaction(static function () use ($policy) {
            foreach ($policy as $key=>$value) self::setting($key,$value);
        });
        return $policy;
    }

    public static function saveRule(array $row): array
    {
        if (!in_array($row['settlement']??null,['once','daily'],true)) {
            throw new \InvalidArgumentException('请选择佣金结算方式');
        }
        if (isset($row['landing_path']) && $row['landing_path']!=='') {
            Catalog::safePath($row['landing_path']);
        }
        $productId = $row['product_id'];
        Db::transaction(static function () use ($productId,$row) {
            if (!self::paymentPolicy()['enabled'] || !Db::name('product')->where('id',$productId)->find()) {
                throw new \InvalidArgumentException('商品不存在或推介计划已停用');
            }
            if (array_key_exists('expected_revision',$row)) {
                $current=Db::name(Schema::name('product'))->alias('p')
                    ->leftJoin(Schema::name('settlement').' s','s.product_id=p.product_id')
                    ->leftJoin(Schema::name('product_display').' d','d.product_id=p.product_id')
                    ->where('p.product_id',$productId)
                    ->field('p.*,s.mode AS settlement,d.enabled,d.sort_order,d.landing_path')->lock(true)->find();
                $revision=$current ? Catalog::revision($current) : '';
                if (!hash_equals($revision,(string)$row['expected_revision'])) {
                    throw new \DomainException('商品规则已变化，请刷新后重新编辑');
                }
            }
            Db::execute('INSERT INTO '.Schema::table('product').' (product_id,ratio,amount,renew_ratio,renew_amount)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE ratio=VALUES(ratio), amount=VALUES(amount),
                renew_ratio=VALUES(renew_ratio), renew_amount=VALUES(renew_amount)',
                [$productId,$row['ratio'],$row['amount'],$row['renew_ratio'],$row['renew_amount']]);
            Db::execute('INSERT INTO '.Schema::table('settlement').' (product_id,mode) VALUES (?,?)
                ON DUPLICATE KEY UPDATE mode=VALUES(mode)',[$productId,$row['settlement']]);
            if (!empty($row['landing_path'])) {
                Db::execute('INSERT INTO '.Schema::table('product_display').' (product_id,enabled,sort_order,landing_path)
                    VALUES (?,1,0,?) ON DUPLICATE KEY UPDATE landing_path=VALUES(landing_path)',[$productId,$row['landing_path']]);
            } elseif (array_key_exists('landing_path',$row)) {
                Db::name(Schema::name('product_display'))->where('product_id',$productId)
                    ->update(['landing_path'=>'','sort_order'=>0]);
            }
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

    public static function overview(int $clientId, int $page, bool $summary = false): array
    {
        $promoter = Db::name(Schema::name('promoter'))->where('client_id',$clientId)
            ->field('id,identify,withdrawable_amount,pending_amount')->find();
        if (!$promoter) {
            return ['joined'=>false];
        }
        $invites = Db::name(Schema::name('invite'))->where('promoter_id',$promoter['id'])->count();
        $days=(int)self::setting('link_days');
        $issued=(int)Db::name(Schema::name('promoter_link'))->where('promoter_id',$promoter['id'])->value('issued_at');
        $expires=$days>0 ? $issued+$days*86400 : 0;
        $expired=$days>0 && (!$issued || time()>$expires);
        $card = ['joined'=>true, 'link'=>$expired?'':'/referral-invite/'.$promoter['identify'],
            'link_expired'=>$expired, 'expires_at'=>$expires, 'invites'=>$invites,
            'available'=>$promoter['withdrawable_amount'], 'pending'=>$promoter['pending_amount']];
        if ($summary) return $card;
        $size = 25;
        $rewards = static function () use ($promoter) {
            return Db::name(Schema::name())->where('promoter_id',$promoter['id']);
        };
        $items = $rewards()->field('id,order_id,product_id,buy_amount,awards_amount,refund_amount,status,type,due_time')
            ->order('id','desc')->page($page,$size)->select()->toArray();
        $invited=Db::name(Schema::name('invite'))->where('promoter_id',$promoter['id'])
            ->field('client_id,registered_at')->order('registered_at','desc')->limit(20)->select()->toArray();
        $buyerCount=(int)Db::query('SELECT COUNT(DISTINCT client_id) AS c FROM '.Schema::table('reward').' WHERE promoter_id=?',
            [$promoter['id']])[0]['c'];
        $featured=$expired ? [] : Catalog::featured();
        foreach ($featured as &$product) {
            $product['link']='/referral-invite/'.$promoter['identify'].'?product_id='.$product['product_id'];
        }
        unset($product);
        return $card + ['credit_scope'=>'account-'.$clientId,'featured'=>$featured,
            'withdraw_enabled'=>(int)self::setting('withdraw_enabled')===1,
            'withdraw_min'=>self::setting('withdraw_min'), 'withdraw_fee'=>self::setting('withdraw_fee'),
            'withdraw_fee_mode'=>self::setting('withdraw_fee_mode'),
            'invited'=>$invited,'buyer_count'=>$buyerCount,
            'rewards'=>$items,'page'=>$page,'page_size'=>$size,'total'=>$rewards()->count()];    }
}
