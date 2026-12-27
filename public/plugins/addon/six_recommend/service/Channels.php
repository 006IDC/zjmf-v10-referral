<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Independent campaign attribution. Never changes invite ownership or commissions. */
final class Channels
{
    public static function tables(): array
    {
        return [
            'channel' => 'id int unsigned AUTO_INCREMENT PRIMARY KEY, promoter_id int unsigned NOT NULL, name varchar(80) NOT NULL, token char(32) NOT NULL, product_id int unsigned NOT NULL DEFAULT 0, landing_path varchar(500) NOT NULL DEFAULT \'\', active tinyint unsigned NOT NULL DEFAULT 1, created_at int unsigned NOT NULL, UNIQUE KEY token_unique(token), KEY owner(promoter_id,id)',
            'channel_visit' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, channel_id int unsigned NOT NULL, visited_at int unsigned NOT NULL, KEY channel_time(channel_id,visited_at)',
            'channel_registration' => 'client_id int unsigned PRIMARY KEY, channel_id int unsigned NOT NULL, registered_at int unsigned NOT NULL, KEY channel_time(channel_id,registered_at)',
            'channel_cost' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, channel_id int unsigned NOT NULL, amount decimal(18,2) NOT NULL, note varchar(200) NOT NULL DEFAULT \'\', spent_at int unsigned NOT NULL, created_at int unsigned NOT NULL, KEY channel_time(channel_id,spent_at)',
        ];
    }

    public static function visit(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !Personal::enabled()) return null;
        $row=Db::name(Schema::name('channel'))->where('token',$token)->where('active',1)->find();
        if (!$row || ((int)$row['product_id']>0 && !Catalog::landingFor((int)$row['product_id']))) return null;
        if ((int)$row['product_id']>0 && !Db::name('product')->where('id',$row['product_id'])->where('hidden',0)->count()) return null;
        $owner=Db::name(Schema::name('promoter'))->where('id',$row['promoter_id'])->find();
        if (!$owner || !Db::name('client')->where('id',$owner['client_id'])->where('status',1)->count()) return null;
        if (!Personal::validLink((string)$owner['identify'])) return null;
        Db::name(Schema::name('channel_visit'))->insert(['channel_id'=>$row['id'],'visited_at'=>time()]);
        if (get_client_id(false)<=0) {
            Personal::remember((string)$owner['identify']);
            self::remember((int)$row['id']);
        }
        return $row;
    }

    public static function registered(int $clientId): void
    {
        $cookie=request()->cookie('six_recommend_channel');
        $parts=is_string($cookie)?explode('.',$cookie,2):[];
        $id=count($parts)===2 && ctype_digit($parts[0]) && hash_equals(hash_hmac('sha256',$parts[0],AUTHCODE),$parts[1]) ? (int)$parts[0] : 0;
        $channel=$id>0 ? Db::name(Schema::name('channel'))->where('id',$id)->where('active',1)->find() : null;
        $code=$channel ? Db::name(Schema::name('promoter'))->where('id',$channel['promoter_id'])->value('identify') : null;
        $client=$clientId>0 ? Db::name('client')->where('id',$clientId)->find() : null;
        if ($client && (int)$client['create_time']>=time()-300 && $channel && $code && hash_equals((string)$code,(string)RegistrationOrigin::invitation()) && Personal::validLink((string)$code)) {
            Db::execute('INSERT IGNORE INTO '.Schema::table('channel_registration').' (client_id,channel_id,registered_at) VALUES (?,?,?)',[$clientId,$id,$client['create_time']]);
        }
        self::clearOrigin();
    }

    public static function clearOrigin(): void
    {
        cookie('six_recommend_channel',null,['path'=>'/','expire'=>-1,'httponly'=>true,'samesite'=>'Lax','secure'=>request()->isSsl()]);
    }

    private static function remember(int $id): void
    {
        // The signed invitation cookie remains owned by RegistrationOrigin.
        $sig=hash_hmac('sha256',(string)$id,AUTHCODE);
        cookie('six_recommend_channel',$id.'.'.$sig,['path'=>'/','expire'=>604800,'httponly'=>true,'samesite'=>'Lax','secure'=>request()->isSsl()]);
    }

    public static function handle(int $clientId,int $adminId,array $input): array
    {
        if (($clientId>0)==($adminId>0)) throw new \DomainException('无效的操作身份');
        $op=(string)($input['op']??'list');
        if ($op==='list') return self::listing($clientId,$adminId);
        $owner=(int)($input['promoter_id']??0);
        if ($clientId>0) $owner=(int)Db::name(Schema::name('promoter'))->where('client_id',$clientId)->value('id');
        if ($owner<=0 || !Db::name(Schema::name('promoter'))->where('id',$owner)->find()) throw new \DomainException('请先加入推介计划');
        if ($op==='create') {
            if (!Personal::validLink((string)Db::name(Schema::name('promoter'))->where('id',$owner)->value('identify')))
                throw new \DomainException('请先重新生成邀请链接');
            $name=trim((string)($input['name']??''));
            if ($name==='' || mb_strlen($name)>80) throw new \InvalidArgumentException('渠道名称须为 1 至 80 字');
            $productId=max(0,(int)($input['product_id']??0));
            $path=(string)($input['landing_path']??'');
            if ($productId>0 && !Db::name('product')->where('id',$productId)->where('hidden',0)->find()) throw new \InvalidArgumentException('商品不可用');
            if ($path!=='' && !$adminId) throw new \InvalidArgumentException('请选用商家配置的商品落地页');
            if ($path!=='') $path=Catalog::safePath($path);
            if ($productId>0 && $path==='' && !Catalog::landingFor($productId)) throw new \InvalidArgumentException('该商品未配置可用落地页');
            $id=Db::name(Schema::name('channel'))->insertGetId(['promoter_id'=>$owner,'name'=>$name,'token'=>bin2hex(random_bytes(16)),'product_id'=>$productId,'landing_path'=>$path,'active'=>1,'created_at'=>time()]);
            return ['id'=>$id];
        }
        $id=(int)($input['id']??0);
        $channel=Db::name(Schema::name('channel'))->where('id',$id)->where('promoter_id',$owner)->find();
        if (!$channel) throw new \DomainException('渠道不存在');
        if ($op==='status') {
            Db::name(Schema::name('channel'))->where('id',$id)->update(['active'=>!empty($input['active'])?1:0]);
            return ['id'=>$id];
        }
        if ($op==='cost') {
            $amount=(string)($input['amount']??'');
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$amount) || Money::cents($amount)<=0) throw new \InvalidArgumentException('请输入有效成本');
            $note=trim((string)($input['note']??''));
            if (mb_strlen($note)>200) throw new \InvalidArgumentException('备注过长');
            $spentAt=(int)($input['spent_at']??time());
            if ($spentAt<strtotime('-10 years') || $spentAt>time()+86400) throw new \InvalidArgumentException('成本日期无效');
            Db::name(Schema::name('channel_cost'))->insert(['channel_id'=>$id,'amount'=>Money::fromCents(Money::cents($amount)),'note'=>$note,'spent_at'=>$spentAt,'created_at'=>time()]);
            return ['id'=>$id];
        }
        throw new \InvalidArgumentException('未知操作');
    }

    private static function listing(int $clientId,int $adminId): array
    {
        $q=Db::name(Schema::name('channel'))->alias('c');
        if ($clientId>0) {
            $owner=(int)Db::name(Schema::name('promoter'))->where('client_id',$clientId)->value('id');
            if (!$owner) return ['channels'=>[]];
            $q->where('c.promoter_id',$owner);
        }
        $expired=$clientId>0 && !Personal::validLink((string)Db::name(Schema::name('promoter'))->where('id',$owner)->value('identify'));
        $rows=$q->field('c.*')->order('c.id','desc')->limit(500)->select()->toArray();
        if (!$rows) return ['channels'=>[],'expired'=>$expired,'products'=>Catalog::featured(),'summary'=>[]];
        $ids=array_map(static function ($row) { return (int)$row['id']; },$rows);
        $in=implode(',',array_fill(0,count($ids),'?'));
        $channel=Schema::table('channel');$visit=Schema::table('channel_visit');$registration=Schema::table('channel_registration');$cost=Schema::table('channel_cost');$reward=Schema::table('reward');
        $order=self::nativeTable('order');$client=self::nativeTable('client');$refundRecord=self::nativeTable('refund_record');
        $maps=[];
        foreach (['visits'=>"SELECT channel_id,COUNT(*) value FROM $visit WHERE channel_id IN ($in) GROUP BY channel_id",
                  'registrations'=>"SELECT r.channel_id,COUNT(*) value FROM $registration r JOIN $client u ON u.id=r.client_id AND u.status=1 WHERE r.channel_id IN ($in) GROUP BY r.channel_id",
                  'cost'=>"SELECT channel_id,SUM(amount) value FROM $cost WHERE channel_id IN ($in) GROUP BY channel_id"] as $key=>$sql) {
            foreach (Db::query($sql,$ids) as $entry) $maps[$key][(int)$entry['channel_id']]=$entry['value'];
        }
        $refunds="SELECT order_id,SUM(refund_credit+refund_gateway) amount FROM $refundRecord WHERE status='Refunded' GROUP BY order_id";
        $sales="SELECT r.channel_id,
            COUNT(DISTINCT CASE WHEN o.type='new' THEN o.client_id END) first_orders,
            SUM(CASE WHEN o.type='renew' THEN 1 ELSE 0 END) renew_orders,
            SUM(o.amount) gross,
            SUM(CASE WHEN o.status='Refunded' AND COALESCE(o.refund_amount,0)=0 AND COALESCE(f.amount,0)=0
                THEN o.amount ELSE LEAST(o.amount,GREATEST(COALESCE(o.refund_amount,0),COALESCE(f.amount,0))) END) refund
            FROM $registration r JOIN $client u ON u.id=r.client_id AND u.status=1
            JOIN $order o ON o.client_id=r.client_id AND o.pay_time>=r.registered_at
                AND o.status IN ('Paid','Refunded') AND o.type IN ('new','renew') AND o.amount>0
            LEFT JOIN ($refunds) f ON f.order_id=o.id
            WHERE r.channel_id IN ($in) GROUP BY r.channel_id";
        foreach (Db::query($sales,$ids) as $entry) $maps['sales'][(int)$entry['channel_id']]=$entry;
        $commissions="SELECT r.channel_id,SUM(w.awards_amount) value FROM $registration r
            JOIN $channel c ON c.id=r.channel_id JOIN $reward w ON w.client_id=r.client_id
                AND w.promoter_id=c.promoter_id AND w.create_time>=r.registered_at
            WHERE r.channel_id IN ($in) AND w.status<>'Invalid' GROUP BY r.channel_id";
        foreach (Db::query($commissions,$ids) as $entry) $maps['commission'][(int)$entry['channel_id']]=$entry['value'];
        $summary=['visits'=>0,'registrations'=>0,'first_orders'=>0,'renew_orders'=>0,'gross'=>'0.00','refund'=>'0.00','net'=>'0.00','cost'=>'0.00','commission'=>'0.00'];
        $totals=['gross'=>0,'refund'=>0,'net'=>0,'cost'=>0,'commission'=>0];
        foreach ($rows as &$row) {
            $id=(int)$row['id'];
            $sale=$maps['sales'][$id]??[];
            foreach (['visits','registrations'] as $metric) $row[$metric]=(int)($maps[$metric][$id]??0);
            $row['first_orders']=(int)($sale['first_orders']??0);$row['renew_orders']=(int)($sale['renew_orders']??0);
            foreach (['gross','refund','cost','commission'] as $metric) $row[$metric]=Money::fromCents(Money::cents((string)($metric==='gross'||$metric==='refund' ? ($sale[$metric]??0) : ($maps[$metric][$id]??0))));
            $row['net']=Money::fromCents(max(0,Money::cents($row['gross'])-Money::cents($row['refund'])));
            $row['conversion_rate']=$row['registrations'] ? round($row['first_orders']/$row['registrations']*100,1) : null;
            $row['acquisition_cost']=$row['first_orders'] ? Money::fromCents((int)round(Money::cents($row['cost'])/$row['first_orders'])) : null;
            $row['active']=(int)$row['active'];
            $row['url']=!$adminId && !$expired && $row['active'] ? '/referral-channel/'.$row['token'] : '';
            unset($row['token']);
            $row['roi']=$row['cost']!=='0.00' ? round((Money::cents($row['net'])-Money::cents($row['cost']))/Money::cents($row['cost'])*100,1) : null;
            foreach (['visits','registrations','first_orders','renew_orders'] as $metric) $summary[$metric]+=$row[$metric];
            foreach ($totals as $metric=>$unused) $totals[$metric]+=Money::cents($row[$metric]);
        }
        unset($row);
        foreach ($totals as $metric=>$cents) $summary[$metric]=Money::fromCents($cents);
        $summary['conversion_rate']=$summary['registrations'] ? round($summary['first_orders']/$summary['registrations']*100,1) : null;
        $summary['acquisition_cost']=$summary['first_orders'] ? Money::fromCents((int)round($totals['cost']/$summary['first_orders'])) : null;
        $summary['roi']=$totals['cost'] ? round(($totals['net']-$totals['cost'])/$totals['cost']*100,1) : null;
        return ['channels'=>$rows,'expired'=>$expired,'products'=>Catalog::featured(),'summary'=>$summary,'metric_note'=>'最多展示最近 500 个渠道。访问按次数，首购按付费新购人数，含后续退款。转化率为首购人数占有效注册人数的比例。净成交额为新购和续费实付减退款，未扣佣金和成本。'];
    }

    private static function nativeTable(string $name): string
    {
        $table=Db::name($name)->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D',$table)) throw new \RuntimeException('数据库表名无效');
        return '`'.$table.'`';
    }
}
