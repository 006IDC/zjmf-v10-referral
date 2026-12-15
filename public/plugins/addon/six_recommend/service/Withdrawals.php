<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Cash payout is a recorded offline action. This class never sends money. */
final class Withdrawals
{
    public static function request(int $clientId,string $amount,string $key,bool $payoutConfirmed=false,string $profileRef=''): array
    {
        if ($clientId<=0 || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$amount)
            || !preg_match('/^[a-f0-9]{32}$/D',$key) || Money::cents($amount)<=0) {
            throw new \InvalidArgumentException('提现金额或请求编号无效');
        }
        if (!$payoutConfirmed) throw new \InvalidArgumentException('请先确认已向站点提供可核对的收款方式');
        if (!preg_match('/^(?:TKT|PAY)-[A-Za-z0-9][A-Za-z0-9-]{3,27}$/D',$profileRef) || preg_match('/[0-9]{9}/',$profileRef))
            throw new \InvalidArgumentException('请填写 TKT-工单编号或 PAY-已登记收款方式编号，不要填写账号');
        $cents=Money::cents($amount);
        return Db::transaction(static function () use ($clientId,$cents,$key,$profileRef) {
            $promoter=Db::name(Schema::name('promoter'))->where('client_id',$clientId)->lock(true)->find();
            if (!$promoter) throw new \DomainException('请先开启推介计划');
            $existing=Db::name(Schema::name('withdraw_request'))->where('client_id',$clientId)->where('request_key',$key)->find();
            if ($existing) {
                if (Money::cents($existing['amount'])!==$cents || (string)$existing['payout_profile_ref']!==$profileRef)
                    throw new \DomainException('该请求编号已用于其他金额或收款资料编号');
                return self::receipt($existing);
            }
            if ((int)Personal::setting('withdraw_enabled')!==1) throw new \DomainException('佣金提现尚未开放');
            $minimum=Money::cents((string)Personal::setting('withdraw_min'));
            $feeValue=Money::cents((string)Personal::setting('withdraw_fee'));
            $mode=(string)Personal::setting('withdraw_fee_mode');
            $fee=$mode==='fixed' ? $feeValue : intdiv($cents*$feeValue+5000,10000);
            if ($cents<$minimum || $cents<=$fee) throw new \DomainException('金额低于最低提现额或不足支付手续费');
            RewardOwner::requirePromoter((int)$promoter['id']);
            if (!Refunds::refreshPromoter((int)$promoter['id'])) throw new \DomainException('订单退款正在核对，请稍后申请');
            $available=Money::cents((string)Db::name(Schema::name('promoter'))->where('id',$promoter['id'])->lock(true)->value('withdrawable_amount'));
            if ($available<$cents) throw new \DomainException('已结算佣金不足');
            if (!Db::name('client')->where('id',$clientId)->where('status',1)->find()) throw new \DomainException('用户不可用');
            $now=time();
            $id=Db::name(Schema::name('withdraw_request'))->insertGetId([
                'promoter_id'=>$promoter['id'],'client_id'=>$clientId,'request_key'=>$key,
                'payout_profile_ref'=>$profileRef,
                'amount'=>Money::fromCents($cents),'fee'=>Money::fromCents($fee),
                'payout_amount'=>Money::fromCents($cents-$fee),'status'=>'Pending',
                'create_time'=>$now,'update_time'=>$now,
            ]);
            if (!$id || Db::name(Schema::name('promoter'))->where('id',$promoter['id'])->update([
                'withdrawable_amount'=>Money::fromCents($available-$cents),'update_time'=>$now,
            ])!==1) throw new \RuntimeException('佣金预留未完成');
            return self::receipt(Db::name(Schema::name('withdraw_request'))->where('id',$id)->find());
        });
    }

    public static function mine(int $clientId,int $page=1): array
    {
        $query=Db::name(Schema::name('withdraw_request'))->where('client_id',$clientId);
        return ['items'=>$query->order('id','desc')->page($page,20)->select()->toArray(),
            'total'=>Db::name(Schema::name('withdraw_request'))->where('client_id',$clientId)->count(),
            'page'=>$page,'page_size'=>20];
    }

    public static function queue(int $page=1,string $status=''): array
    {
        if (!in_array($status,['','Pending','Approved','Rejected','Paid'],true)) throw new \InvalidArgumentException('提现状态无效');
        $query=Db::name(Schema::name('withdraw_request'));
        if ($status!=='') $query->where('status',$status);
        $items=$query->order('id','desc')->page($page,20)->select()->toArray();
        $count=Db::name(Schema::name('withdraw_request'));
        if ($status!=='') $count->where('status',$status);
        return ['items'=>$items,'total'=>$count->count(),'page'=>$page,'page_size'=>20];
    }

    public static function review(int $id,int $actor,string $decision,string $reason): array
    {
        if ($id<=0 || $actor<=0 || !in_array($decision,['approve','reject'],true)
            || ($decision==='reject' && (mb_strlen($reason)<2 || mb_strlen($reason)>500))) {
            throw new \InvalidArgumentException('请填写有效的审核决定与拒绝原因');
        }
        return Db::transaction(static function () use ($id,$actor,$decision,$reason) {
            $row=Db::name(Schema::name('withdraw_request'))->where('id',$id)->find();
            if (!$row) throw new \DomainException('提现申请不存在');
            // All spending paths serialize on the same promoter row.
            $promoter=Db::name(Schema::name('promoter'))->where('id',$row['promoter_id'])->lock(true)->find();
            $row=Db::name(Schema::name('withdraw_request'))->where('id',$id)->lock(true)->find();
            if ($row['status']!=='Pending') throw new \DomainException('申请已审核，请刷新');
            if ($decision==='reject') {
                $available=Money::cents($promoter['withdrawable_amount'])+Money::cents($row['amount']);
                Db::name(Schema::name('promoter'))->where('id',$promoter['id'])->update([
                    'withdrawable_amount'=>Money::fromCents($available),'update_time'=>time()]);
            }
            Db::name(Schema::name('withdraw_request'))->where('id',$id)->update([
                'status'=>$decision==='approve'?'Approved':'Rejected','actor_id'=>$actor,
                'reason'=>$decision==='reject'?$reason:'','update_time'=>time(),
            ]);
            return self::receipt(Db::name(Schema::name('withdraw_request'))->where('id',$id)->find());
        });
    }

    public static function recordPaid(int $id,int $actor,string $reference): array
    {
        if ($id<=0 || $actor<=0 || mb_strlen($reference)<3 || mb_strlen($reference)>200) {
            throw new \InvalidArgumentException('请填写可回查的线下打款凭据');
        }
        return Db::transaction(static function () use ($id,$actor,$reference) {
            $row=Db::name(Schema::name('withdraw_request'))->where('id',$id)->lock(true)->find();
            if (!$row || $row['status']!=='Approved') throw new \DomainException('请先审核通过该申请');
            Db::name(Schema::name('withdraw_request'))->where('id',$id)->update([
                'status'=>'Paid','actor_id'=>$actor,'payout_reference'=>$reference,'update_time'=>time(),
            ]);
            return self::receipt(Db::name(Schema::name('withdraw_request'))->where('id',$id)->find());
        });
    }

    private static function receipt(array $row): array
    {
        return ['id'=>(int)$row['id'],'amount'=>$row['amount'],'fee'=>$row['fee'],
            'payout_amount'=>$row['payout_amount'],'status'=>$row['status'],
            'payout_profile_ref'=>$row['payout_profile_ref']];
    }
}
