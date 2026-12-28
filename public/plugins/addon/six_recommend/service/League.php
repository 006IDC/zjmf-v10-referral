<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Monthly first-purchase leaderboard. Only an offline receipt, never an account credit. */
final class League
{
    public static function tables(): array
    {
        return [
            'season'=>'period char(7) PRIMARY KEY, prizes text NOT NULL, created_by int unsigned NOT NULL, created_at int unsigned NOT NULL, closed_at int unsigned NOT NULL DEFAULT 0, closed_by int unsigned NOT NULL DEFAULT 0, standings longtext NULL',
            'season_receipt'=>'period char(7) NOT NULL, position_no int unsigned NOT NULL, promoter_id int unsigned NOT NULL, amount decimal(12,2) NOT NULL, receipt varchar(80) NOT NULL, actor_id int unsigned NOT NULL, paid_at int unsigned NOT NULL, PRIMARY KEY(period,position_no), UNIQUE KEY ref_unique(receipt), UNIQUE KEY winner(period,promoter_id)',
        ];
    }

    private static function native(string $table): string
    {
        $name=Db::name($table)->getTable();
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$name)) throw new \RuntimeException();
        return chr(96).$name.chr(96);
    }

    // An earlier positive, paid purchase remains a first purchase even after a refund.
    // Billing order, not the number of reward rows, determines the buyer's first month.
    public static function confirmedBuyers(int $promoterId): int
    {
        if ($promoterId<=0) return 0;
        $rows=self::scores('',true,$promoterId);
        return (int)($rows[0]['buyers']??0);
    }

    private static function scores(string $period,bool $confirmed=false,int $promoterId=0): array
    {
        $from=$promoterId ? 1 : strtotime($period.'-01 00:00:00');
        $until=$promoterId ? time()+1 : strtotime('+1 month',$from);
        $scope=$promoterId ? ' AND i.promoter_id=?' : '';
        $bindings=$promoterId ? [$from,$until,$promoterId] : [$from,$until];
        $order=self::native('order');
        $client=self::native('client');
        $refund=self::native('refund_record');
        $invite=Schema::table('invite');
        $promoter=Schema::table('promoter');
        $reward=Schema::table('reward');
        $parts=Schema::table('item');
        $terms=Schema::table('installment');
        $effective=$confirmed ? " AND (r.status='Active' OR (r.installment_enabled=1 AND EXISTS
            (SELECT 1 FROM $terms t WHERE t.recommend_id=r.id AND t.status='Active' AND t.net_cents>0)))" : '';
        // MySQL 5.7 resolves the outer order alias in the correlated WHERE, outside the inner JOIN.
        return Db::query("SELECT p.id AS promoter_id,p.client_id, COUNT(DISTINCT o.client_id) AS buyers,
                    MAX(o.pay_time) AS reached
            FROM $order o JOIN $invite i ON i.client_id=o.client_id AND i.registered_at<=o.pay_time
            JOIN $promoter p ON p.id=i.promoter_id AND p.client_id<>i.client_id
            JOIN $client c ON c.id=p.client_id AND c.status=1
            JOIN $client b ON b.id=i.client_id AND b.status=1
            WHERE o.type='new' AND o.status='Paid' AND o.amount>0 AND o.pay_time>=? AND o.pay_time<? $scope
              AND o.refund_amount<o.amount
              AND NOT EXISTS (SELECT 1 FROM $order prior WHERE prior.client_id=o.client_id
                AND prior.type='new' AND prior.status IN ('Paid','Refunded') AND prior.amount>0 AND prior.pay_time>0
                AND (prior.pay_time<o.pay_time OR (prior.pay_time=o.pay_time AND prior.id<o.id)))
              AND EXISTS (SELECT 1 FROM $reward r WHERE r.order_id=o.id AND r.client_id=i.client_id
                AND r.promoter_id=p.id AND r.type='new' AND r.status IN ('Pending','Active')
                $effective AND r.frozen=0 AND r.buy_amount>r.refund_amount AND r.awards_amount>0)
              AND NOT EXISTS (SELECT 1 FROM $parts part JOIN $reward rr ON rr.id=part.recommend_id
                JOIN $refund hf ON hf.host_id=part.host_id AND hf.refund_type='addon'
                WHERE rr.order_id=o.id AND hf.create_time>=o.pay_time AND part.host_id>0 AND hf.status NOT IN ('Reject','Cancelled','Refunded'))
              AND NOT EXISTS (SELECT 1 FROM $refund f WHERE f.order_id=o.id AND f.refund_type<>'addon'
                AND (f.status NOT IN ('Refunded','Cancelled','Reject') OR
                   (f.status='Refunded' AND (f.amount<=0 OR f.refund_credit+f.refund_gateway<>f.amount))))
              AND COALESCE((SELECT SUM(f.amount) FROM $refund f WHERE f.order_id=o.id
                AND f.refund_type<>'addon' AND f.status='Refunded'),0)<o.amount
            GROUP BY p.id,p.client_id ORDER BY buyers DESC,reached ASC,p.id ASC",$bindings);
    }

    private static function prizes(array $in): array
    {
        $prizes=[];$last=100000000;
        foreach (['gold','silver','bronze'] as $key) {
            $value=$in[$key]??null;
            if (!is_string($value) || !preg_match('/^\d{1,6}(\.\d{1,2})?$/D',$value)
                || Money::cents($value)>$last) throw new \InvalidArgumentException('请按名次从高到低填写奖金，最多六位整数、两位小数');
            $last=Money::cents($value);
            $prizes[]=Money::fromCents($last);
        }
        return $prizes;
    }

    public static function handle(int $clientId,int $adminId,array $input): array
    {
        if (($clientId>0)===($adminId>0)) throw new \DomainException('身份无效');
        $op=$input['op']??'list';
        $current=date('Y-m');
        $period=$input['period']??$current;
        if (!is_string($period) || !preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$period) || $period>date('Y-m',strtotime($current.'-01 +1 month')))
            throw new \InvalidArgumentException('月份无效');
        if ($op!=='list') {
            if (!$adminId) throw new \DomainException('不可修改榜单');
            Db::transaction(static function () use ($op,$adminId,$period,$current,$input) {
                $store=Db::name(Schema::name('season'));
                $row=$store->where('period',$period)->lock(true)->find();
                if ($op==='publish') {
                    if ($row || $period<$current) throw new \DomainException('仅可发布本月或下月新活动，发布后奖金固定');
                    Db::name(Schema::name('season'))->insert(['period'=>$period,'prizes'=>json_encode(self::prizes($input)),
                        'created_by'=>$adminId,'created_at'=>time()]);
                    return;
                }
                if (!$row || $period>=$current) throw new \DomainException('请在自然月结束后核榜');
                if ($op==='close') {
                    if ($row['closed_at'] && Db::name(Schema::name('season_receipt'))->where('period',$period)->count())
                        throw new \DomainException('已有付款登记，不能重新锁榜');
                    $scores=self::scores($period);
                    if ($scores!==self::scores($period,true)) throw new \DomainException('仍有计榜首单未确认。请等待佣金确认或首期到账，再刷新核榜');
                    if (!hash_equals(self::revision($scores),(string)($input['revision']??''))) throw new \DomainException('排名有变化，请刷新后重新核对');
                    Db::name(Schema::name('season'))->where('period',$period)->update(['standings'=>json_encode($scores),
                        'closed_by'=>$adminId,'closed_at'=>time()]);
                    return;
                }
                if ($op!=='paid' || !$row['closed_at']) throw new \DomainException('请核对榜单状态');
                $locked=json_decode($row['standings'],true);
                if (self::changed($period,$locked)) throw new \DomainException('锁榜后有效成交有变化，请先核对退款和已付记录');
                $place=filter_var($input['position']??0,FILTER_VALIDATE_INT);
                $winner=json_decode($row['standings'],true)[$place-1]??null;
                $prize=json_decode($row['prizes'],true)[$place-1]??'0.00';
                $ref=trim((string)($input['receipt']??''));
                if (!$winner || $place<1 || $place>3 || Money::cents($prize)<=0
                    || (int)$winner['promoter_id']!==(int)($input['promoter_id']??0)
                    || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{3,79}$/D',$ref))
                    throw new \InvalidArgumentException('请核实获奖人及线下凭据编号（4 至 80 位字母、数字、点、横线或下划线）');
                $receipt=Schema::name('season_receipt');
                if (Db::name($receipt)->where(['period'=>$period,'position_no'=>$place])->find() || Db::name($receipt)->where('receipt',$ref)->find())
                    throw new \DomainException('该名次或凭据已经登记');
                Db::name($receipt)->insert(['period'=>$period,'position_no'=>$place,'promoter_id'=>$winner['promoter_id'],
                    'amount'=>$prize,'receipt'=>$ref,'actor_id'=>$adminId,'paid_at'=>time()]);
            });
        }
        $row=Db::name(Schema::name('season'))->where('period',$period)->find();
        $out=['period'=>$period,'current'=>$current,'periods'=>Db::name(Schema::name('season'))->order('period','desc')->column('period'),
            'published'=>(bool)$row,'closed'=>!empty($row['closed_at']),'rows'=>[],'mine'=>null];
        if (!$row) return $out;
        $out['prizes']=json_decode($row['prizes'],true);
        $scores=$out['closed']?json_decode($row['standings'],true):self::scores($period);
        if ($adminId) $out['revision']=self::revision($out['closed'] ? self::scores($period) : $scores);
        $receipts=Db::name(Schema::name('season_receipt'))->where('period',$period)->column('receipt','position_no');
        if ($adminId) {
            $out['changed']=$out['closed'] && self::changed($period,$scores);
            $out['can_relock']=$out['changed'] && !$receipts;
            $out['ready']=!$out['closed'] && $period<$current && $scores===self::scores($period,true);
        }
        foreach ($scores as $k=>$s) {
            $position=$k+1;
            $entry=['position'=>$position,'name'=>'推广员 · '.strtoupper(substr(hash_hmac('sha256',$period.':'.$s['promoter_id'],AUTHCODE),0,6)),
                'count'=>(int)$s['buyers'],'amount'=>$out['prizes'][$k]??'0.00','mine'=>$clientId===(int)$s['client_id']];
            if ($entry['mine'] || $adminId) $entry['paid']=isset($receipts[$position]);
            if ($adminId) $entry+=['receipt'=>$receipts[$position]??'','client_id'=>(int)$s['client_id'],'promoter_id'=>(int)$s['promoter_id']];
            if ($entry['mine']) $out['mine']=$entry;
            if ($position<=30) $out['rows'][]=$entry;
        }
        return $out;
    }

    private static function changed(string $period,array $locked): bool
    {
        // Only changes to the prize places affect outstanding receipts.
        $top=array_slice($locked,0,3);
        return $top!==array_slice(self::scores($period),0,3) || $top!==array_slice(self::scores($period,true),0,3);
    }

    private static function revision(array $scores): string
    {
        return hash('sha256',json_encode($scores));
    }
}
