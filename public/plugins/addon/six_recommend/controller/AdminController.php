<?php
namespace addon\six_recommend\controller;

use addon\six_recommend\service\{Accounting,Money,Personal,RenewalProof};
use app\admin\model\AuthRuleModel;

class AdminController extends \app\event\controller\PluginAdminBaseController
{
    public function overview()
    {
        return $this->withAdmin('overview',static function () {
            $page = max(1,min(10000,(int)request()->param('page',1)));
            $holdPage = max(1,min(10000,(int)request()->param('hold_page',1)));
            $overview = Accounting::overview($page, $holdPage);
            $overview['can_edit'] = self::allowed('saveRule') && self::allowed('saveConfirmation');
            $overview['can_review_renewal'] = self::allowed('reviewRenewal');
            return $overview;
        });
    }

    public function saveRule()
    {
        return $this->withAdmin('saveRule',static function () {
            $productId = self::integer(request()->param('product_id'),1,2147483647);
            $row = ['product_id'=>$productId,'settlement'=>request()->param('settlement')];
            foreach (['ratio','renew_ratio'] as $field) {
                $row[$field] = self::integer(request()->param($field),0,100);
            }
            foreach (['amount','renew_amount'] as $field) {
                $amount = request()->param($field);
                if (!is_string($amount) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$amount)) {
                    throw new \InvalidArgumentException('最低付款金额最多保留两位小数');
                }
                $row[$field] = Money::fromCents(Money::cents($amount));
            }
            return Personal::saveRule($row);
        });
    }

    public function reviewRenewal()
    {
        return $this->withAdmin('reviewRenewal',static function () {
            $id=self::integer(request()->param('order_id'),1,2147483647);
            $ref=request()->param('evidence_ref');
            $note=request()->param('note');
            if (!is_string($ref) || !is_string($note)
                || !RenewalProof::record($id,(int)get_admin_id(),trim($ref),trim($note))) {
                throw new \DomainException('未确认续费履约，请核对订单、客户、商品和实例到期时间');
            }
            return ['order_id'=>$id,'accounted'=>Accounting::paid($id,'renew')];
        });
    }

    public function saveConfirmation()
    {
        return $this->withAdmin('saveConfirmation',static function () {
            $days = self::integer(request()->param('freeze_days'),30,365);
            return Personal::saveConfirmation($days);
        });
    }

    public function supplement()
    {
        return $this->withAdmin('saveRule',static function () {
            $orderId=self::integer(request()->param('order_id'),1,2147483647);
            $snapshot=request()->param('snapshot');
            $reference=request()->param('evidence_ref');
            $note=request()->param('note');
            if (!is_string($snapshot) || !is_string($reference) || !is_string($note)) {
                throw new \InvalidArgumentException('补证内容格式无效');
            }
            return ['order_id'=>$orderId,'recorded'=>Accounting::supplement((int)get_admin_id(),$orderId,
                $snapshot,trim($reference),trim($note))];
        });
    }

    private static function integer($value,int $min,int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,10}$/D',(string)$value)
            || (int)$value<$min || (int)$value>$max) {
            throw new \InvalidArgumentException('输入超出有效整数范围');
        }
        return (int)$value;
    }

    private static function allowed(string $action): bool
    {
        $id = (int)get_admin_id();
        return $id===1 || ($id>1 && in_array(self::class.'::'.$action,(new AuthRuleModel())->getAdminAuthRule($id),true));
    }

    private function withAdmin(string $action,callable $callback)
    {
        if (!self::allowed('overview') || !self::allowed($action)) {
            return json(['status'=>404,'msg'=>'当前账号没有此操作权限']);
        }
        if (!Personal::enabled()) {
            return json(['status'=>404,'msg'=>'推介计划当前不可用']);
        }
        try {
            return json(['status'=>200,'msg'=>'操作成功','data'=>$callback()]);
        } catch (\InvalidArgumentException | \DomainException $error) {
            return json(['status'=>400,'msg'=>$error->getMessage()]);
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Admin action failed: '.get_class($error));
            return json(['status'=>500,'msg'=>'服务暂不可用，请重试']);
        }
    }
}
