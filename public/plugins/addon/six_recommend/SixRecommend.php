<?php
namespace addon\six_recommend;

use think\facade\Db;

class SixRecommend extends \app\common\lib\Plugin
{
    public $info = [
        'name'=>'SixRecommend', 'title'=>'零零陆推广联盟', 'description'=>'邀请返佣、阶梯加佣、专属推荐页、推广成就、月榜和任务',
        'author'=>'006IDC', 'version'=>'1.2.0',
    ];

    public function install()
    {
        if (\addon\six_recommend\service\Personal::officialEnabled()) {
            throw new \RuntimeException('请先停用原生应用管理中的官方推介计划。');
        }
        \addon\six_recommend\service\Schema::install();
        return true;
    }

    public function upgrade()
    {
        \addon\six_recommend\service\Schema::install();
        // V10 discovers public hooks at install time only. Serialize on our registry
        // row. Never enable the addon or override an existing hook on upgrade.
        Db::transaction(static function () {
            $status = Db::name('plugin')->where('module','addon')->where('name','SixRecommend')
                ->lock(true)->value('status');
            if ($status === null) return;
            // Remove only our retired listener. Keep historical ledger data intact.
            \think\facade\Db::name('plugin_hook')->where([
                'module'=>'addon', 'plugin'=>'SixRecommend', 'name'=>'six_referral_owner_at_payment',
            ])->delete();
            $hook = ['module'=>'addon','plugin'=>'SixRecommend','name'=>'clientarea_view_append'];
            if (!Db::name('plugin_hook')->where($hook)->value('id')) {
                Db::name('plugin_hook')->insert($hook + ['status'=>(int)$status]);
            }
        });
        return true;
    }

    public function uninstall()
    {
        // Retain the financial ledger and invitation identity for safe reinstallation.
        return true;
    }

    /** Append only static assets. Private data stays behind the authenticated API. */
    public function clientareaViewAppend($event)
    {
        if (($event['page_type'] ?? '') !== 'home' || ($event['view_html'] ?? '') !== 'home'
            || ($event['public_themes'] ?? '') !== 'pc/default') {
            return [];
        }
        try {
            if (!\addon\six_recommend\service\Personal::enabled()) return [];
            $id = (int)Db::name('plugin')->where('module','addon')->where('name','SixRecommend')
                ->where('status',1)->value('id');
            if ($id <= 0) return [];
            $root = '/plugins/addon/six_recommend/template/assets/home.';
            $version = rawurlencode($this->info['version']);
            return [
                'head'=>'<link rel="stylesheet" href="'.$root.'css?v='.$version.'">',
                'body'=>'<script defer src="'.$root.'js?v='.$version.'" data-six-home-id="'.$id.'"></script>',
            ];
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Homepage extension skipped: '.get_class($error));
            return [];
        }
    }

    public function afterClientRegister($event)
    {
        $this->observe(static function () use ($event) { \addon\six_recommend\service\Personal::registered((array)$event); });
    }

    public function afterOrderCreate($event)
    {
        $this->observe(static function () use ($event) { \addon\six_recommend\service\Installments::captureOrder((int)($event['id']??0)); });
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
        $this->observe(static function () use ($id) { \addon\six_recommend\service\Accounting::prepareOfficialPayment($id); });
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
            if ($type==='renew' && $actual==='renew') { \addon\six_recommend\service\RenewalProof::record($id); }
            $type=$type??$actual;
            if ($actual===$type && in_array($type,['new','renew'],true)) {
                \addon\six_recommend\service\Accounting::captureOfficialPayment($id,$type);
                \addon\six_recommend\service\Accounting::paid($id,$type);
            }
        });
    }

    public function afterHostRefund($event)
    {
        $this->observe(static function () use ($event) { \addon\six_recommend\service\Refunds::refreshHost((int)($event['host_id']??0)); });
    }

    public function afterOrderRefund($event)
    {
        $this->observe(static function () use ($event) { \addon\six_recommend\service\Refunds::refreshOrder((int)($event['id']??0)); });
    }

    public function fiveMinuteCron()
    {
        $this->observe(static function () {
            \addon\six_recommend\service\Refunds::sync();
            \addon\six_recommend\service\Accounting::dailyCron();
        });
    }

    private function observe(callable $operation): void
    {
        try {
            if (\addon\six_recommend\service\Personal::enabled()) {
                $operation();
            }
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Hook deferred: '.get_class($error));
        }
    }
}
