<?php
namespace addon\six_recommend\controller\clientarea;


class ReferralController extends \app\event\controller\PluginBaseController
{
    public function storefront()
    {
        $page=\addon\six_recommend\service\Storefront::page((string)$this->request->route('token'));
        return response($page??'该推荐页暂不可用',$page?200:404,[
            'Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer',
            'Content-Security-Policy'=>"default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    public function storeProduct()
    {
        $id=filter_var($this->request->route('product'),FILTER_VALIDATE_INT);
        $path=$id ? \addon\six_recommend\service\Storefront::go((string)$this->request->route('token'),$id) : null;
        if (!$path) return response('该推荐商品暂不可用',404,['Cache-Control'=>'no-store']);
        return redirect($path,302)->header(['Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer']);
    }

    public function channelVisit()
    {
        $service = \addon\six_recommend\service\Channels::class;
        try {
            $channel=$service::visit((string)$this->request->route('token'));
            if (!$channel) return redirect('/regist.htm',302);
            $path=$channel['landing_path'] ?: \addon\six_recommend\service\Catalog::landingFor((int)$channel['product_id']);
            if (!$path) $path=\addon\six_recommend\service\Personal::setting('default_landing_path') ?: '/regist.htm';
            return redirect(\addon\six_recommend\service\Catalog::safePath($path),302);
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Channel unavailable');
            return redirect('/regist.htm',302);
        }
    }

    public function invite()
    {
        $code=(string)$this->request->route('code');
        $valid=\addon\six_recommend\service\Personal::enabled() && \addon\six_recommend\service\Personal::validLink($code);
        if ($valid) \addon\six_recommend\service\Personal::remember($code);
        $productId=(int)$this->request->param('product_id',0);
        $landing=$valid && $productId>0 ? \addon\six_recommend\service\Catalog::landingFor($productId) : null;
        $default=\addon\six_recommend\service\Personal::setting('default_landing_path') ?: '/regist.htm';
        try { $default=\addon\six_recommend\service\Catalog::safePath((string)$default); }
        catch (\InvalidArgumentException $error) { $default='/regist.htm'; }
        return redirect($landing ?: $default,302);
    }

    public function channels()
    {
        return $this->withClient(static function (int $clientId) {
            if (!\think\facade\Db::name(\addon\six_recommend\service\Schema::name('promoter'))->where('client_id',$clientId)->count())
                throw new \DomainException('请先加入推广联盟');
            return \addon\six_recommend\service\Channels::handle($clientId,0,['op'=>'list']);
        });
    }

    public function channelsManage()
    {
        return $this->withClient(static function (int $clientId) {
            if (!\think\facade\Db::name(\addon\six_recommend\service\Schema::name('promoter'))->where('client_id',$clientId)->count())
                throw new \DomainException('请先加入推广联盟');
            return \addon\six_recommend\service\Channels::handle($clientId,0,request()->param());
        });
    }

    public function league()
    {
        return $this->withClient(static function (int $clientId) {
            if (!\think\facade\Db::name(\addon\six_recommend\service\Schema::name('promoter'))->where('client_id',$clientId)->count())
                throw new \DomainException('请先加入推广联盟');
            return \addon\six_recommend\service\League::handle($clientId,0,['op'=>'list','period'=>request()->param('period',date('Y-m'))]);
        });
    }

    public function campaigns()
    {
        return $this->withClient(static function (int $clientId) {
            if (!\think\facade\Db::name(\addon\six_recommend\service\Schema::name('promoter'))->where('client_id',$clientId)->count())
                throw new \DomainException('请先加入推广联盟');
            return \addon\six_recommend\service\Campaigns::handle($clientId,0,['op'=>'list']);
        });
    }

    public function campaignsManage()
    {
        return $this->withClient(static function (int $clientId) {
            if (!\think\facade\Db::name(\addon\six_recommend\service\Schema::name('promoter'))->where('client_id',$clientId)->count())
                throw new \DomainException('请先加入推广联盟');
            return \addon\six_recommend\service\Campaigns::handle($clientId,0,request()->param());
        });
    }

    public function overview()
    {
        return $this->withClient(static function (int $clientId) {
            if (request()->get('view') === 'home') {
                return \addon\six_recommend\service\Personal::overview($clientId, 1, true) + ['currency'=>(string)configuration('currency_prefix')];
            }
            $page = max(1,min(10000,(int)request()->param('page',1)));
            return \addon\six_recommend\service\Personal::overview($clientId, $page);
        });
    }

    public function join()
    {
        return $this->withClient(static function (int $clientId) {
            \addon\six_recommend\service\Personal::join($clientId);
            return [];
        });
    }

    public function transfer()
    {
        return $this->withClient(static function (int $clientId) {
            $amount = request()->param('amount');
            $key = request()->param('request_key');
            if (!is_string($amount) || !is_string($key)) {
                throw new \InvalidArgumentException('请提供有效的金额和请求编号');
            }
            return \addon\six_recommend\service\CreditTransfers::transfer($clientId,$amount,$key);
        });
    }

    public function withdraw()
    {
        return $this->withClient(static function (int $clientId) {
            $amount=request()->param('amount');$key=request()->param('request_key');$ref=request()->param('payout_profile_ref');
            if (!is_string($amount) || !is_string($key) || !is_string($ref)) throw new \InvalidArgumentException('请填写提现金额与收款资料编号');
            return \addon\six_recommend\service\Withdrawals::request($clientId,$amount,$key,in_array(request()->param('payout_confirmed'),[1,'1',true],true),trim($ref));
        });
    }

    public function withdrawals()
    {
        return $this->withClient(static function (int $clientId) {
            return \addon\six_recommend\service\Withdrawals::mine($clientId,max(1,min(10000,(int)request()->param('page',1))));
        });
    }

    private function withClient(callable $action)
    {
        $id = (int)get_client_id();
        if ($id<=0) {
            return json(['status'=>401,'msg'=>'请先登录']);
        }
        if ((int)get_client_id(false)!==$id) {
            return json(['status'=>404,'msg'=>'请使用主客户账户管理推介佣金']);
        }
        if (!\addon\six_recommend\service\Personal::enabled()) {
            return json(['status'=>404,'msg'=>'推介计划当前不可用']);
        }
        try {
            return json(['status'=>200,'msg'=>'操作成功','data'=>$action($id)]);
        } catch (\DomainException | \InvalidArgumentException $error) {
            return json(['status'=>400,'msg'=>$error->getMessage(),'data'=>['validation_failed'=>true]]);
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Customer action failed: '.get_class($error));
            return json(['status'=>500,'msg'=>'服务暂不可用，请重试']);
        }
    }
}
