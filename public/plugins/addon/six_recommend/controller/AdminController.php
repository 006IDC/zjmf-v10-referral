<?php
namespace addon\six_recommend\controller;

use app\admin\model\AuthRuleModel;

class AdminController extends \app\event\controller\PluginAdminBaseController
{
    public function saveAlliance()
    {
        return $this->withAdmin('saveAlliance',static function () {
            return \addon\six_recommend\service\Alliance::save(request()->param());
        });
    }

    public function channels()
    {
        return $this->withAdmin('channels',static function () {
            return \addon\six_recommend\service\Channels::handle(0,(int)get_admin_id(),['op'=>'list']);
        });
    }

    public function league()
    {
        return $this->withAdmin('league',static function () {
            return ['configure'=>self::allowed('leagueManage'),'review'=>self::allowed('growthReview'),'receipt'=>self::allowed('growthPaid')] +
                \addon\six_recommend\service\League::handle(0,(int)get_admin_id(),['op'=>'list','period'=>request()->param('period',date('Y-m'))]);
        });
    }

    public function leagueManage()
    {
        return $this->growthAction('leagueManage',['publish']);
    }

    public function campaigns()
    {
        return $this->withAdmin('campaigns',static function () {
            return ['configure'=>self::allowed('campaignsManage'),'review'=>self::allowed('growthReview'),'receipt'=>self::allowed('growthPaid')] +
                \addon\six_recommend\service\Campaigns::handle(0,(int)get_admin_id(),['op'=>'list']);
        });
    }

    public function campaignsManage()
    {
        return $this->growthAction('campaignsManage',['campaign_save']);
    }

    public function growthReview()
    {
        return $this->growthAction('growthReview',['close','campaign_review','lead_review']);
    }

    public function growthPaid()
    {
        return $this->growthAction('growthPaid',['paid','campaign_paid']);
    }

    private function growthAction(string $action,array $allowed)
    {
        return $this->withAdmin($action,static function () use ($allowed) {
            $input=request()->param();
            $op=$input['op']??'';
            if (!in_array($op,$allowed,true)) throw new \DomainException('此入口无权执行该操作');
            $league=in_array($op,['publish','close','paid'],true);
            if (!self::allowed($league?'league':'campaigns')) throw new \DomainException('没有对应活动权限');
            $service=$league ? \addon\six_recommend\service\League::class : \addon\six_recommend\service\Campaigns::class;
            return $service::handle(0,(int)get_admin_id(),$input);
        });
    }

    public function overview()
    {
        return $this->withAdmin('overview',static function () {
            $page = max(1,min(10000,(int)request()->param('page',1)));
            $holdPage = max(1,min(10000,(int)request()->param('hold_page',1)));
            $filter=[
                'product_id'=>self::integer(request()->param('product_id',0),0,2147483647),
                'promoter_client_id'=>self::integer(request()->param('promoter_client_id',0),0,2147483647),
                'status'=>(string)request()->param('status',''),
                'from'=>(string)request()->param('from',''),
                'to'=>(string)request()->param('to',''),
            ];
            if (!in_array($filter['status'],['','Pending','Active','Invalid','Frozen'],true)) {
                throw new \InvalidArgumentException('佣金状态无效');
            }
            foreach (['from','to'] as $key) {
                if ($filter[$key]!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$filter[$key])
                    || date('Y-m-d',strtotime($filter[$key]))!==$filter[$key])) {
                    throw new \InvalidArgumentException('日期格式无效');
                }
            }
            $overview = \addon\six_recommend\service\Accounting::overview($page, $holdPage,$filter);
            $overview['can_alliance']=self::allowed('saveAlliance');
            $overview['alliance']=\addon\six_recommend\service\Alliance::policy();
            $overview['can_channels']=self::allowed('channels');
            $overview['can_league']=self::allowed('league');
            $overview['can_campaigns']=self::allowed('campaigns');
            $overview['can_edit'] = self::allowed('saveRule') && self::allowed('saveConfirmation');
            $overview['can_review_renewal'] = self::allowed('reviewRenewal');
            $overview['can_manage_promoters'] = self::allowed('setPromoterRate');
            $overview['can_manage_withdrawals'] = self::allowed('withdrawReview');
            foreach (['binding_mode','join_bonus_enabled','join_bonus_amount','withdraw_enabled','withdraw_min','withdraw_fee','withdraw_fee_mode'] as $key) {
                $overview[$key]=\addon\six_recommend\service\Personal::setting($key);
            }
            $overview['link_days'] = (int)\addon\six_recommend\service\Personal::setting('link_days');
            $overview['default_landing_path'] = \addon\six_recommend\service\Personal::setting('default_landing_path') ?: '/regist.htm';
            return $overview;
        });
    }

    public function saveRule()
    {
        return $this->withAdmin('saveRule',static function () {
            $productId = self::integer(request()->param('product_id'),1,2147483647);
            $row=self::ruleFields()+['product_id'=>$productId];
            $expected=request()->param('expected_revision');
            if (!is_string($expected) || ($expected!=='' && !preg_match('/^[a-f0-9]{64}$/D',$expected))) {
                throw new \InvalidArgumentException('请刷新商品规则后重试');
            }
            $row['expected_revision']=$expected;
            $path=request()->param('landing_path');
            if ($path!==null) {
                if (!is_string($path)) throw new \InvalidArgumentException('落地页路径无效');
                $row['landing_path']=$path;
            }
            return \addon\six_recommend\service\Personal::saveRule($row);
        });
    }

    private static function ruleFields(): array
    {
            $row = ['settlement'=>request()->param('settlement')];
            foreach (['ratio','renew_ratio'] as $field) {
                $row[$field] = self::integer(request()->param($field),0,100);
            }
            foreach (['amount','renew_amount'] as $field) {
                $amount = request()->param($field);
                if (!is_string($amount) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$amount)) {
                    throw new \InvalidArgumentException('最低付款金额最多保留两位小数');
                }
                $row[$field] = \addon\six_recommend\service\Money::fromCents(\addon\six_recommend\service\Money::cents($amount));
            }
            return $row;
    }

    public function catalog()
    {
        return $this->withAdmin('overview',static function () {
            $keyword=trim((string)request()->param('keyword',''));
            if (mb_strlen($keyword)>80) throw new \InvalidArgumentException('搜索词过长');
            return \addon\six_recommend\service\Catalog::products($keyword,self::integer(request()->param('group_id',0),0,2147483647),
                self::integer(request()->param('page',1),1,10000));
        });
    }

    public function batchAdd()
    {
        return $this->withAdmin('saveRule',static function () {
            $ids=request()->param('product_ids');
            if (!is_array($ids) || !$ids || count($ids)>50) throw new \InvalidArgumentException('每次请选择 1 至 50 件商品');
            return \addon\six_recommend\service\Catalog::addMany(array_map(static function ($value) {
                return self::integer($value,1,2147483647);
            },$ids),self::ruleFields());
        });
    }

    public function toggleRule()
    {
        return $this->withAdmin('saveRule',static function () {
            $enabled=request()->param('enabled');
            if (!in_array($enabled,[0,1,'0','1'],true)) throw new \InvalidArgumentException('启停值无效');
            return \addon\six_recommend\service\Catalog::setEnabled(self::integer(request()->param('product_id'),1,2147483647),(bool)$enabled);
        });
    }

    public function removeRule()
    {
        return $this->withAdmin('saveRule',static function () {
            return \addon\six_recommend\service\Catalog::remove(self::integer(request()->param('product_id'),1,2147483647));
        });
    }

    public function landing()
    {
        return $this->withAdmin('saveRule',static function () {
            $path=request()->param('landing_path');
            if (!is_string($path)) throw new \InvalidArgumentException('落地页路径无效');
            return \addon\six_recommend\service\Catalog::landing(self::integer(request()->param('product_id'),1,2147483647),$path);
        });
    }

    public function featured()
    {
        return $this->withAdmin('saveRule',static function () {
            $ids=request()->param('product_ids');
            if (!is_array($ids) || count($ids)>20) throw new \InvalidArgumentException('主打商品最多 20 件');
            return \addon\six_recommend\service\Catalog::setFeatured(array_map(static function ($value) {
                return self::integer($value,1,2147483647);
            },$ids));
        });
    }

    public function promoters()
    {
        return $this->withAdmin('overview',static function () {
            $keyword=trim((string)request()->param('keyword',''));
            if (mb_strlen($keyword)>80) throw new \InvalidArgumentException('搜索词过长');
            return \addon\six_recommend\service\Promoters::list($keyword,self::integer(request()->param('page',1),1,10000));
        });
    }

    public function invited()
    {
        return $this->withAdmin('overview',static function () {
            return \addon\six_recommend\service\Promoters::invited(self::integer(request()->param('promoter_id'),1,2147483647),
                self::integer(request()->param('page',1),1,10000));
        });
    }

    public function setPromoterRate()
    {
        return $this->withAdmin('setPromoterRate',static function () {
            $parse=static function ($name) {
                $value=request()->param($name);
                return $value===null || $value==='' ? null : self::integer($value,0,100);
            };
            return \addon\six_recommend\service\Promoters::saveRate(self::integer(request()->param('promoter_id'),1,2147483647),
                $parse('new_ratio'),$parse('renew_ratio'));
        });
    }

    public function linkPolicy()
    {
        return $this->withAdmin('saveConfirmation',static function () {
            $path=request()->param('default_landing_path');
            if (!is_string($path)) throw new \InvalidArgumentException('默认落地页路径无效');
            return \addon\six_recommend\service\Personal::saveLinkPolicy(self::integer(request()->param('link_days'),0,3650),$path);
        });
    }

    public function policy()
    {
        return $this->withAdmin('policy',static function () {
            $fields=['binding_mode','join_bonus_enabled','join_bonus_amount','withdraw_enabled','withdraw_min','withdraw_fee','withdraw_fee_mode'];
            $policy=[];
            foreach ($fields as $field) {
                $value=request()->param($field);
                $policy[$field]=in_array($field,['join_bonus_enabled','withdraw_enabled'],true)
                    ? self::integer($value,0,1) : $value;
            }
            return \addon\six_recommend\service\Personal::saveFinancialPolicy($policy);
        });
    }

    public function withdrawals()
    {
        return $this->withAdmin('withdrawals',static function () {
            return \addon\six_recommend\service\Withdrawals::queue(self::integer(request()->param('page',1),1,10000),
                (string)request()->param('status',''));
        });
    }

    public function withdrawReview()
    {
        return $this->withAdmin('withdrawReview',static function () {
            return \addon\six_recommend\service\Withdrawals::review(self::integer(request()->param('id'),1,2147483647),
                (int)get_admin_id(),(string)request()->param('decision',''),trim((string)request()->param('reason','')));
        });
    }

    public function withdrawPaid()
    {
        return $this->withAdmin('withdrawPaid',static function () {
            return \addon\six_recommend\service\Withdrawals::recordPaid(self::integer(request()->param('id'),1,2147483647),
                (int)get_admin_id(),trim((string)request()->param('payout_reference','')));
        });
    }

    public function reviewRenewal()
    {
        return $this->withAdmin('reviewRenewal',static function () {
            $id=self::integer(request()->param('order_id'),1,2147483647);
            $ref=request()->param('evidence_ref');
            $note=request()->param('note');
            if (!is_string($ref) || !is_string($note)
                || !\addon\six_recommend\service\RenewalProof::record($id,(int)get_admin_id(),trim($ref),trim($note))) {
                throw new \DomainException('未确认续费履约，请核对订单、客户、商品和实例到期时间');
            }
            return ['order_id'=>$id,'accounted'=>\addon\six_recommend\service\Accounting::paid($id,'renew')];
        });
    }

    public function saveConfirmation()
    {
        return $this->withAdmin('saveConfirmation',static function () {
            $days = self::integer(request()->param('freeze_days'),30,365);
            return \addon\six_recommend\service\Personal::saveConfirmation($days);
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
            return ['order_id'=>$orderId,'recorded'=>\addon\six_recommend\service\Accounting::supplement((int)get_admin_id(),$orderId,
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
        if (!\addon\six_recommend\service\Personal::enabled()) {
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
