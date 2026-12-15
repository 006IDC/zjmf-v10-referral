<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** A paid renewal is not proof that service was extended. Never perform fulfilment here. */
final class RenewalProof
{
    private static function digest(array $order, array $items): string
    {
        $lines=[];
        foreach ($items as $item) {
            $lines[]=[(int)$item['id'],(int)$item['order_id'],(int)$item['client_id'],(int)$item['product_id'],
                (int)$item['host_id'],(int)$item['rel_id'],$item['type'],Money::cents($item['amount']),
                (string)($item['description']??'')];
        }
        return hash('sha256',json_encode([(int)$order['id'],(int)$order['client_id'],(int)$order['pay_time'],
            Money::cents($order['amount']),$lines],JSON_THROW_ON_ERROR));
    }

    public static function matches(array $order, array $items): bool
    {
        $hash=Db::name(Schema::name('renewal_proof'))->master()->where('order_id',$order['id'])->value('digest');
        return is_string($hash) && hash_equals($hash,self::digest($order,$items));
    }

    /** Called only by the completion hook or a separately authorised, recorded review. */
    public static function record(int $id, int $actor=0, string $reference='', string $note=''): bool
    {
        if ($id<=0) { return false; }
        return Db::transaction(static function () use ($id,$actor,$reference,$note) {
            $order=Db::name('order')->where('id',$id)->lock(true)->find();
            if (!$order || $order['type']!=='renew' || $order['status']!=='Paid'
                || (int)$order['pay_time']<=0 || (int)$order['pay_time']>time()
                || !RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time'])) { return false; }
            $intent=Db::name(Schema::name('paid_intent'))->where('order_id',$id)->lock(true)->find();
            $items=Db::name('order_item')->where('order_id',$id)->order('id')->lock(true)->select()->toArray();
            if (self::matches($order,$items)) { return true; }
            if ($intent && $intent['payload_json']!==null
                && !Accounting::validPaymentIdentity($order,json_decode((string)$intent['identity_json'],true),$items)) {
                throw new \DomainException('续费订单明细已变动，不能按原付款快照确认');
            }
            if ($actor!==0) {
                if ($actor<1 || !Db::name('admin')->where('id',$actor)->where('status',1)->value('id')
                    || strlen($reference)<10 || strlen($reference)>200 || strlen($note)<10 || strlen($note)>500
                    || !$intent || $intent['type']!=='renew' || $intent['status']!=='Hold'
                    || !in_array($intent['reason'],['renewal_fulfilment_pending','official_payment_evidence_missing','historical_snapshot_missing'],true)) {
                    throw new \DomainException('请核对待处理订单、履约凭据和说明');
                }
            }
            $seen=[]; $evidence=[];
            foreach ($items as $item) {
                if ($item['type']!=='renew') {
                    if (Money::cents($item['amount'])>0) { return false; }
                    continue;
                }
                $hostId=(int)$item['host_id'];
                $rel=(int)$item['rel_id'];
                if ($hostId<=0 || isset($evidence[$hostId]) || $rel<=0 || isset($seen[$rel])
                    || (int)$item['client_id']!==(int)$order['client_id']) { return false; }
                if (Db::name('order_item')->master()->where('type','renew')->where('rel_id',$rel)->count()!==1) {
                    return false;
                }
                $seen[$rel]=true;
                $host=Db::name('host')->where('id',$hostId)->lock(true)->find();
                if (!$host || (int)$host['is_delete'] || (int)$host['client_id']!==(int)$order['client_id']
                    || (int)$host['product_id']!==(int)$item['product_id'] || (int)$host['due_time']<=0) { return false; }
                // V10 freezes the purchased interval on the order line. A later expiry alone
                // never authorises commission. Require the completion event or reviewed receipt too.
                try { $period=Installments::servicePeriod($item,true); }
                catch (\DomainException $error) { return false; }
                if ((int)$host['due_time']<$period['end']) { return false; }
                $evidence[$hostId]=['item'=>(int)$item['id'],'period'=>$period,'due'=>(int)$host['due_time']];
            }
            if (!$evidence) { return false; }
            Db::name(Schema::name('renewal_proof'))->insert([
                'order_id'=>$id,'digest'=>self::digest($order,$items),'actor_id'=>$actor,
                'evidence_ref'=>$actor===0?'recommend_renew_order_paid':$reference,'note'=>$note,
                'hosts'=>json_encode($evidence,JSON_THROW_ON_ERROR),'reviewed_at'=>time()]);
            return true;
        });
    }
}
