<?php
namespace addon\six_recommend;

use addon\six_recommend\service\{Accounting,Installments,Personal,Refunds,RenewalProof,Schema};
use think\facade\Db;

class SixRecommend extends \app\common\lib\Plugin
{
    public $info = [
        'name'=>'SixRecommend', 'title'=>'V10 推介计划插件', 'description'=>'邀请、商品返佣与原生退款核对',
        'author'=>'006IDC', 'version'=>'1.0.0',
    ];

    public function install()
    {
        if (Personal::officialEnabled()) {
            throw new \RuntimeException('请先停用原生应用管理中的官方推介计划。');
        }
        Schema::install();
        return true;
    }

    public function upgrade()
    {
        Schema::install();
        return true;
    }

    public function uninstall()
    {
        // Retain the financial ledger and invitation identity for safe reinstallation.
        return true;
    }

    public function afterClientRegister($event)
    {
        $this->observe(static function () use ($event) { Personal::registered((array)$event); });
    }

    public function afterOrderCreate($event)
    {
        $this->observe(static function () use ($event) { Installments::captureOrder((int)($event['id']??0)); });
    }

    public function beforeOrderPay($event)
    {
        if (($event['gateway']??null)==='credit') {
            $this->prepare((int)($event['order_id']??0));
        }
        return ['status'=>200];
    }

    public function beforeOrderApplyCredit($event)
    {
        $this->prepare((int)($event['id']??0));
        return ['status'=>200];
    }

    private function prepare(int $id): void
    {
        $this->observe(static function () use ($id) { Accounting::prepareOfficialPayment($id); });
    }

    public function orderPaid($event)
    {
        $this->paid((int)($event['id']??0),null);
    }

    public function recommendRenewOrderPaid($event)
    {
        $this->paid((int)($event['id']??0),'renew');
    }

    private function paid(int $id,?string $type): void
    {
        $this->observe(static function () use ($id,$type) {
            $actual=$id>0 ? Db::name('order')->where('id',$id)->value('type') : null;
            if ($type==='renew' && $actual==='renew') { RenewalProof::record($id); }
            $type=$type??$actual;
            if ($actual===$type && in_array($type,['new','renew'],true)) {
                Accounting::captureOfficialPayment($id,$type);
                Accounting::paid($id,$type);
            }
        });
    }

    public function afterHostRefund($event)
    {
        $this->observe(static function () use ($event) { Refunds::refreshHost((int)($event['host_id']??0)); });
    }

    public function afterOrderRefund($event)
    {
        $this->observe(static function () use ($event) { Refunds::refreshOrder((int)($event['id']??0)); });
    }

    public function fiveMinuteCron()
    {
        $this->observe(static function () {
            Refunds::sync();
            Accounting::dailyCron();
        });
    }

    private function observe(callable $operation): void
    {
        try {
            if (Personal::enabled()) {
                $operation();
            }
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Hook deferred: '.get_class($error));
        }
    }
}
