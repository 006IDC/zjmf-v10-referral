<?php
/**
 * Run with the independently obtained official V10 application in a dedicated,
 * disposable local MySQL/MariaDB database populated with its original install schema.
 */
use addon\six_recommend\service\{Accounting,CreditTransfers,Money,Personal,Schema,Withdrawals};
use addon\six_recommend\service\Catalog;
use addon\six_recommend\service\Promoters;
use addon\six_recommend\controller\AdminController;
use addon\six_recommend\controller\clientarea\ReferralController;
use addon\six_recommend\SixRecommend;
use app\admin\model\PluginModel;
use think\facade\{Db,Event,Route};

if (PHP_SAPI!=='cli' || count($argv)!==4 || !extension_loaded('pdo_mysql')) {
    throw new RuntimeException('Usage: php tests/native.php OFFICIAL_V10_ROOT LOCAL_MYSQL_SOCKET REFERRAL_TEST_DATABASE');
}
$official = realpath($argv[1]);
$socket = $argv[2];
$database = $argv[3];
if (!$official || !is_file($official.'/vendor/autoload.php') || !$socket || filetype($socket)!=='socket'
    || !preg_match('/^(?:referral_test_[a-z0-9_]{4,40}|v10_public_referral_test)$/D',$database)) {
    throw new RuntimeException('A local socket and disposable referral_test_* schema are required');
}

$fixture = sys_get_temp_dir().'/referral-native-'.bin2hex(random_bytes(8)).'/';
mkdir($fixture,0700);
register_shutdown_function(static function () use ($fixture) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($fixture);
});
define('WEB_ROOT',$fixture.'public/');
define('IDCSMART_ROOT',$official.'/');
define('DIR_ADMIN','fixture-admin');
define('AUTHCODE',bin2hex(random_bytes(32)));
define('APP_DEBUG',false);
$_SERVER['REMOTE_ADDR'] = '192.0.2.40';
unset($_SERVER['SERVER_ADDR']);
mkdir(WEB_ROOT.'plugins/addon',0700,true);
symlink(dirname(__DIR__).'/public/plugins/addon/six_recommend',WEB_ROOT.'plugins/addon/six_recommend');
$withAddons=getenv('REFERRAL_TEST_ADDONS')==='1';
if ($withAddons) {
    foreach (['idcsmart_refund','idcsmart_renew'] as $name) {
        symlink($official.'/public/plugins/addon/'.$name,WEB_ROOT.'plugins/addon/'.$name);
    }
}
foreach (['admin'=>DIR_ADMIN,'clientarea'=>'clientarea'] as $from=>$to) {
    $languageRoot = $official.'/public/'.$from.'/language';
    if (!is_file($languageRoot.'/zh-cn.php')) {
        throw new RuntimeException('Official public/'.$from.'/language is required');
    }
    mkdir(WEB_ROOT.$to,0700);
    symlink($languageRoot,WEB_ROOT.$to.'/language');
}
error_reporting(E_ALL & ~E_DEPRECATED);
require $official.'/app/common.php';
$loader = require $official.'/vendor/autoload.php';
$loader->setPsr4('app\\',$official.'/app');
$loader->setPsr4('addon\\six_recommend\\',WEB_ROOT.'plugins/addon/six_recommend/');
if ($withAddons) $loader->setPsr4('addon\\idcsmart_refund\\',WEB_ROOT.'plugins/addon/idcsmart_refund/');
if ($withAddons) $loader->setPsr4('addon\\idcsmart_renew\\',WEB_ROOT.'plugins/addon/idcsmart_renew/');
$app = new think\App($fixture);
$initializers = new ReflectionProperty(think\App::class,'initializers');
$initializers->setAccessible(true);
$initializers->setValue($app,array_diff($initializers->getValue($app),[think\initializer\Error::class]));
$app->config->set([
    'default'=>'mysql','trigger_sql'=>false,'auto_timestamp'=>false,'datetime_format'=>false,
    'connections'=>['mysql'=>['type'=>'mysql','dsn'=>'mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4',
        'database'=>$database,'username'=>getenv('REFERRAL_TEST_MYSQL_USER')?:'root',
        'password'=>getenv('REFERRAL_TEST_MYSQL_PASSWORD')?:'','prefix'=>'idcsmart_','fields_strict'=>true]],
],'database');
$app->config->set(['default'=>'file','stores'=>['file'=>['type'=>'File','path'=>$fixture]]],'cache');
$app->config->set(['default'=>'file','channels'=>['file'=>['type'=>'File','path'=>$fixture,'close'=>true]]],'log');
$app->initialize();
$app->config->set(require $official.'/config/idcsmart.php','idcsmart');

function verified($condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS '.$message.PHP_EOL;
}

function fixtureRequest(array $cookies=[],array $params=[],int $client=0,int $admin=0): think\Cookie
{
    $request = new think\Request();
    $request->withRoute($params);
    $request->withCookie($cookies);
    $request->client_id = $client;
    $request->client_parent_id = 0;
    $request->admin_id = $admin;
    $request->admin_name = 'Synthetic';
    $request->setHost('example.invalid');
    $cookie = new think\Cookie($request);
    app()->instance(think\Request::class,$request);
    app()->instance(think\Cookie::class,$cookie);
    return $cookie;
}

function seed(string $table,array $row): void
{
    foreach (Db::query('SHOW COLUMNS FROM `'.Db::name($table)->getTable().'`') as $column) {
        $field = $column['Field'];
        if (!array_key_exists($field,$row) && $column['Default']===null && $column['Null']==='NO'
            && strpos($column['Extra'],'auto_increment')===false) {
            $row[$field] = preg_match('/int|decimal|float|double/',$column['Type']) ? 0 : '';
        }
    }
    Db::name($table)->insert($row);
}

function orderSample(int $id,int $client,string $type): void
{
    seed('order',['id'=>$id,'type'=>$type,'client_id'=>$client,'status'=>'Unpaid','credit'=>'0.00',
        'amount'=>'87.23','amount_unpaid'=>'87.23','gateway'=>'credit','create_time'=>time()]);
    seed('order_item',['id'=>$id,'order_id'=>$id,'type'=>$type==='renew'?'renew':'host','client_id'=>$client,
        'product_id'=>140,'host_id'=>70,'rel_id'=>$id,'amount'=>'87.23']);
}

function markPaid(int $id): void
{
    $client = Db::name('order')->where('id',$id)->value('client_id');
    Db::name('order')->where('id',$id)->update(['status'=>'Paid','pay_time'=>time(),'credit'=>'87.23','amount_unpaid'=>'0.00']);
    seed('client_credit',['order_id'=>$id,'client_id'=>$client,'type'=>'Applied','amount'=>'-87.23','credit'=>'12.77']);

}

function reward(int $id)
{
    return Db::name(Schema::name())->where('order_id',$id)->find();
}

fixtureRequest();
verified((string)Db::query('SELECT DATABASE() AS name')[0]['name']===$database
    && !Db::name('order')->whereIn('id',[201,202,203,204,205])->count()
    && !Db::name('client')->whereIn('id',[101,102,103,104])->count()
    && !Db::name('plugin')->whereIn('name',['SixRecommend','IdcsmartRecommend'])->count(),
    'isolated database without previous fixtures');
$app->http->name('admin');
fixtureRequest([],[],0,1);
if (!$withAddons) {
    verified(!Db::name('plugin')->whereIn('name',['IdcsmartRenew','IdcsmartRefund'])->count()
        && !Db::query("SHOW TABLES LIKE 'idcsmart_addon_idcsmart_renew%'")
        && !Db::query("SHOW TABLES LIKE 'idcsmart_addon_idcsmart_refund%'")
        && !file_exists(WEB_ROOT.'plugins/addon/idcsmart_renew') && !file_exists(WEB_ROOT.'plugins/addon/idcsmart_refund'),
        'no renewal or refund provider registration, private tables or source in plugin root');
}
$native = new PluginModel();
$pluginArgs = ['name'=>'SixRecommend','module'=>'addon'];
$result = $native->install($pluginArgs);
verified($result['status']===200,'native plugin install '.$result['msg']);
$hooks = Db::name('plugin_hook')->where('plugin','SixRecommend')->column('name');
sort($hooks);
verified($hooks===['after_client_register','after_host_refund','after_order_create','after_order_refund','before_order_apply_credit',
    'before_order_pay','clientarea_view_append','five_minute_cron','order_paid','recommend_renew_order_paid'],'exact native hook roster');
verified(!array_key_exists('exclude_other_owner',Personal::paymentPolicy())
    && !array_key_exists('exclude_discounted',Personal::paymentPolicy()),
    'core payment policy has no external exclusions');
verified((require WEB_ROOT.'plugins/addon/six_recommend/route.php')===1 && count(Route::getRuleList())===41,'official router registered every endpoint');

$app->http->name('home');
$plugin = new SixRecommend();
$now = time();
foreach ([101,102,103,104] as $id) {
    seed('client',['id'=>$id,'username'=>'Synthetic '.$id,'status'=>1,'create_time'=>$now,'credit'=>'100.00']);
}
$homeEvent = ['page_type'=>'home','view_html'=>'home','public_themes'=>'pc/default'];
$assets = $plugin->clientareaViewAppend($homeEvent);
verified(strpos($assets['body']??'','/template/assets/home.js?')!==false
    && strpos($assets['head']??'','/template/assets/home.css?')!==false,
    'default home uses the native append hook');
foreach ([['page_type','clientarea_plugin'],['view_html','other'],['public_themes','pc/custom'],['public_themes','mobile/default']] as [$field,$value]) {
    verified($plugin->clientareaViewAppend([$field=>$value]+$homeEvent)===[],'skip unrelated template '.$value);
}
verified(Personal::overview(101,1,true)===['joined'=>false],'reading the home card never enrolls the client');

$first = Personal::join(101);
$summary = Personal::overview(101,1,true);
verified($summary['link']==='/referral-invite/'.$first['identify']
    && !array_intersect(['invited','rewards','featured','withdraw_fee','credit_scope'],array_keys($summary)),
    'home exposes only the current promoter summary');
verified(strpos(json_encode($plugin->clientareaViewAppend($homeEvent)),$first['identify'])===false,
    'no invitation token inside server rendered homepage');
$second = Personal::join(104);
verified(Personal::join(101)['identify']===$first['identify'],'joining twice returns the same invitation');
$cookie = fixtureRequest();
Personal::remember($first['identify']);
$sent = $cookie->getCookie();
$cookieName = array_key_first($sent);
verified($sent[$cookieName][2]['httponly'] && $sent[$cookieName][2]['samesite']==='Lax','invitation browser protection');
$cookie = fixtureRequest([$cookieName=>$sent[$cookieName][0]]);
Personal::remember($second['identify']);
$channels=\addon\six_recommend\service\Channels::class;
$ch=$channels::handle(104,0,['op'=>'create','name'=>'社区推广']);
$channel=$channels::handle(104,0,[])['channels'][0];
$channel['token']=basename($channel['url']);
verified(!$channels::visit('invalid') && $channels::visit($channel['token'])['id']==$ch['id'],'valid channel click captured, invalid token rejected');
$signedChannel=$cookie->getCookie()['six_recommend_channel'][0];
$latest = $cookie->getCookie()[$cookieName][0];
fixtureRequest([$cookieName=>$latest.'0']);
$plugin->afterClientRegister(['id'=>103]);
verified(!Db::name(Schema::name('invite'))->where('client_id',103)->count(),'invalid signature does not bind');
$cookie = fixtureRequest([$cookieName=>$latest,'six_recommend_channel'=>$signedChannel]);
$plugin->afterClientRegister(['id'=>102]);
verified((int)Db::name(Schema::name('invite'))->where('client_id',102)->value('promoter_id')===(int)$second['id'],
    'last valid invitation binds the new client');
$finished = $cookie->getCookie();
$cutoffName = array_values(array_diff(array_keys($finished),[$cookieName,'six_recommend_channel']))[0];
fixtureRequest([$cookieName=>$latest,$cutoffName=>$finished[$cutoffName][0]]);
$plugin->afterClientRegister(['id'=>103]);
verified(!Db::name(Schema::name('invite'))->where('client_id',103)->count(),'consumed invitation does not bind another client in the same browser');

seed('product',['id'=>140,'name'=>'Synthetic service']);
Personal::saveRule(['product_id'=>140,'settlement'=>'once','ratio'=>10,'amount'=>'0.00','renew_ratio'=>4,'renew_amount'=>'0.00']);
orderSample(201,102,'new');
$plugin->beforeOrderApplyCredit(['id'=>201]);
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>20]);
markPaid(201);
$plugin->orderPaid(['id'=>201]);
$plugin->orderPaid(['id'=>201]);
verified(Money::cents(reward(201)['awards_amount']??'0.00')===872
    && Db::name(Schema::name())->where('order_id',201)->count()===1,'payment locks the 10% rate and duplicate notifications stay idempotent');

$channels::handle(104,0,['op'=>'cost','id'=>$ch['id'],'amount'=>'12.51']);
$summary=$channels::handle(104,0,[])['summary'];
verified($summary['registrations']===1 && $summary['visits']===1 && $summary['first_orders']===1 && $summary['net']==='87.23' && $summary['commission']==='8.72' && $summary['acquisition_cost']==='12.51','channel click to registration to sale and cost');
verified(!$channels::handle(101,0,[])['channels'],'channel list scoped to owner');
require __DIR__.'/growth.php';
if (getenv('REFERRAL_ALLIANCE_ONLY')==='1') { require __DIR__.'/alliance.php'; exit(0); }
blocked(function()use($channels,$ch){$channels::handle(101,0,['op'=>'status','id'=>$ch['id'],'active'=>0]);},'cannot change another channel');
$channels::handle(104,0,['op'=>'status','id'=>$ch['id'],'active'=>0]);
verified(!$channels::visit($channel['token']),'disabled link no longer records visits');
orderSample(202,102,'new');
markPaid(202);
$plugin->orderPaid(['id'=>202]);
Accounting::retryPaid();
verified(!reward(202) && Db::name(Schema::name('paid_intent'))->where('order_id',202)->value('status')==='Hold',
    'paid order without qualifying evidence remains on hold');
$originalCapture=new ReflectionMethod(Accounting::class,'capture');
$originalCapture->setAccessible(true);
$originalSnapshot=$originalCapture->invoke(null,202,'new');
verified(is_array($originalSnapshot) && !empty($originalSnapshot['rewards']),
    'an original payment-time reward snapshot is available in the isolated fixture');
$rejected=false;
try { Accounting::supplement(1,202,'{}','synthetic original payment record','original attribution and rule proof'); }
catch (DomainException $error) { $rejected=true; }
verified($rejected && !reward(202),'missing original reward evidence cannot be approved');
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>99]);
verified(Accounting::supplement(1,202,json_encode($originalSnapshot),
    'synthetic original payment record','original attribution and rule proof'),
    'finance can supplement an exact original receipt against native payment');
verified(Money::cents(reward(202)['awards_amount']??'0.00')===1744,
    'supplement uses frozen original 20% rather than current 99% rule');
verified(Accounting::supplement(1,202,json_encode($originalSnapshot),
    'synthetic original payment record','original attribution and rule proof'),
    'identical evidence resubmission is idempotent');
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>20]);

orderSample(206,102,'new');
Db::name('order')->where('id',206)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>206,'order_id'=>206,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'87.23','transaction_number'=>'']);
$plugin->orderPaid(['id'=>206]);
Accounting::retryPaid();
verified(Money::cents(reward(206)['awards_amount']??'0.00')===1744,
    'native admin marked payment with optional empty transaction number earns once');

orderSample(211,102,'new');
Db::name('order')->where('id',211)->update(['gateway'=>'','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>211,'order_id'=>211,'client_id'=>102,'gateway'=>'',
    'amount'=>'87.23','transaction_number'=>'']);
$plugin->orderPaid(['id'=>211]);
Accounting::retryPaid();
verified(Money::cents(reward(211)['awards_amount']??'0.00')===1744
    && Db::name(Schema::name())->where('order_id',211)->count()===1,
    'native manual mark Paid with empty gateway and empty transaction number earns once');

orderSample(207,102,'new');
Db::name('order')->where('id',207)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>207,'order_id'=>207,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'40.00','transaction_number'=>'first']);
seed('transaction',['id'=>208,'order_id'=>207,'client_id'=>102,'gateway'=>'manual_gateway_two',
    'amount'=>'47.23','transaction_number'=>'second']);
$plugin->orderPaid(['id'=>207]);
Accounting::retryPaid();
verified(Money::cents(reward(207)['awards_amount']??'0.00')===1744,
    'two native payment transactions with an exact total earn once');

orderSample(209,102,'new');
Db::name('order')->where('id',209)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>209,'order_id'=>209,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'87.24','transaction_number'=>'overpaid']);
$plugin->orderPaid(['id'=>209]);
Accounting::retryPaid();
verified(!reward(209) && Db::name(Schema::name('paid_intent'))->where('order_id',209)->value('status')==='Hold',
    'native transaction overpayment stays held');

$refund = ['id'=>1,'order_id'=>201,'client_id'=>102,'host_id'=>70,'refund_type'=>'order','status'=>'Refunded',
    'amount'=>'17.49','refund_credit'=>'17.49','refund_gateway'=>'0.00','create_time'=>time()];
seed('refund_record',['status'=>'Pending']+$refund);
verified(!\addon\six_recommend\service\League::handle(104,0,[])['mine'],'open refund excludes buyer even after repeat purchases');
Db::name('refund_record')->where('id',1)->update(['status'=>'Refunded']);
$plugin->afterOrderRefund(['id'=>201]);
$plugin->afterOrderRefund(['id'=>201]);
verified(Money::cents(reward(201)['refund_amount']??'0.00')===1749
    && Money::cents(reward(201)['awards_amount']??'0.00')===697,'partial refund reduces the commission only once');
verified(\addon\six_recommend\service\League::handle(104,0,[])['mine']['count']===1 && $channels::handle(104,0,[])['summary']['refund']==='17.49','partial refund keeps one distinct first buyer, net reduced');
Db::name('refund_record')->where('id',1)->update(['refund_credit'=>'0.00']);
verified(\addon\six_recommend\service\Refunds::refreshOrder(201)===false
    && Money::cents(reward(201)['refund_amount']??'0.00')===1749,
    'a terminal refund without native payout channels holds the existing commission balance');
Db::name('refund_record')->where('id',1)->update(['refund_credit'=>'17.49']);

Db::name(Schema::name())->where('order_id',201)->update(['due_time'=>time()-1]);
$plugin->fiveMinuteCron();
$key = str_repeat('a',32);
$transfer = CreditTransfers::transfer(104,'2.00',$key);
verified((int)$transfer['transfer_id'] > 0 && $transfer['amount'] === '2.00'
    && CreditTransfers::transfer(104,'2.00',$key)===$transfer
    && Money::cents(Db::name('client')->where('id',104)->value('credit'))===10200
    && Db::name('client_credit')->where('client_id',104)->count()===1,'balance transfer writes one official balance entry');
seed('refund_record',array_replace($refund,['id'=>2,'amount'=>'69.74','refund_credit'=>'69.74']));
$plugin->afterOrderRefund(['id'=>201]);
verified(Money::cents(reward(201)['awards_amount'])===0
    && Money::cents(Db::name(Schema::name('promoter'))->where('id',$second['id'])->value('withdrawable_amount'))===-200
    && Money::cents(Db::name('client')->where('id',104)->value('credit'))===10200,
    'full refund records commission debt without taking unrelated account funds');
verified(!\addon\six_recommend\service\League::handle(104,0,[])['mine'],'full refund cannot be replaced by repeat purchase');
verified(reward(201)['status']==='Invalid' && reward(201)['invalid_reason']==='订单已全额退款',
    'full refund closes the commission even after settlement');
foreach (['Pending','Active'] as $priorStatus) {
    Db::name(Schema::name())->where('order_id',201)->update(['status'=>$priorStatus,'invalid_reason'=>'']);
    $plugin->afterOrderRefund(['id'=>201]);
    $plugin->afterOrderRefund(['id'=>201]);
    verified(reward(201)['status']==='Invalid'
        && Money::cents(Db::name(Schema::name('promoter'))->where('id',$second['id'])->value('withdrawable_amount'))===-200,
        'close previously fully refunded '.$priorStatus.' once without a second debit');
}

$app->http->name('admin');
fixtureRequest([],[],0,1);
verified($native->status($pluginArgs+['status'=>0])['status']===200 && !Personal::enabled(),'native disable stops plugin service');
verified($plugin->clientareaViewAppend($homeEvent)===[],'disabled plugin leaves the native homepage unchanged');
$homeHook = ['plugin'=>'SixRecommend','module'=>'addon','name'=>'clientarea_view_append'];
Db::name('plugin_hook')->where($homeHook)->delete();
verified($plugin->upgrade() && $plugin->upgrade()
    && Db::name('plugin_hook')->where($homeHook)->count()===1
    && (int)Db::name('plugin_hook')->where($homeHook)->value('status')===0,
    'old disabled installation gains one inactive home hook on repeat upgrade');
verified(Db::name('plugin_hook')->where('plugin','SixRecommend')->where('status',1)->count()===0,'native disable stops all hooks');
verified((new PluginModel())->uninstall($pluginArgs)['status']===200
    && !Db::name('plugin_hook')->where('plugin','SixRecommend')->count() && reward(201),'native uninstall removes hooks and preserves ledger');
seed('plugin',['name'=>'IdcsmartRecommend','module'=>'addon','status'=>1]);
verified((new PluginModel())->install($pluginArgs)['status']===400,'native installation refuses an existing official referral provider');
Db::name('plugin')->where('name','IdcsmartRecommend')->update(['status'=>0]);
verified((new PluginModel())->install($pluginArgs)['status']===200
    && (int)Personal::join(104)['id']===(int)$second['id'] && reward(201),'native reinstall resumes the same ledger');
Db::name('plugin_hook')->where($homeHook)->delete();
verified($plugin->upgrade() && $plugin->upgrade()
    && Db::name('plugin_hook')->where($homeHook)->where('status',1)->count()===1
    && $plugin->clientareaViewAppend($homeEvent)!==[] && reward(201),
    'old active installation gains one working home hook without losing the ledger');
$other = Db::name('plugin')->where('name','IdcsmartRecommend')->find();
verified(Personal::enabled() && (new SixRecommend())->upgrade()
    && Db::name('plugin')->where('name','IdcsmartRecommend')->find()===$other,
    'disabled official provider stays untouched during install and upgrade');
Db::name('plugin')->where('name','IdcsmartRecommend')->update(['status'=>1]);
verified(!Personal::enabled() && $plugin->clientareaViewAppend($homeEvent)===[],
    'official provider takes precedence after reactivation, including the homepage');
Db::name('plugin')->where('name','IdcsmartRecommend')->update(['status'=>0]);


$plugin = new SixRecommend();
Event::listen('before_order_pay',[$plugin,'beforeOrderPay']);
Event::listen('order_paid',[$plugin,'orderPaid']);
Event::listen('recommend_renew_order_paid',[$plugin,'recommendRenewOrderPaid']);
$app->http->name('home');
fixtureRequest([],[],102);
Db::name('product')->where('id',140)->update(['auto_setup'=>0]);
Db::name('client')->where('id',102)->update(['credit'=>'250.00','receive_email'=>0,'receive_sms'=>0]);
seed('host',['id'=>203,'order_id'=>203,'client_id'=>102,'product_id'=>140,'name'=>'Synthetic service 203',
    'status'=>'Unpaid','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'Synthetic month',
    'billing_cycle_time'=>2592000,'active_time'=>time(),'due_time'=>time()+2592000]);
orderSample(203,102,'new');
Db::name('order_item')->where('id',203)->update(['host_id'=>203]);
$result = (new app\common\model\OrderTmpModel())->pay(['id'=>203,'gateway'=>'credit']);
verified($result['status']===200 && Db::name('host')->where('id',203)->value('status')==='Pending'
    && Money::cents(reward(203)['awards_amount']??'0.00')===1744,
    'official balance payment and successful service handling generate one 20% commission');
$ordinaryReward=reward(203);
$ordinaryRule=json_decode((string)$ordinaryReward['rule_snapshot'],true);
verified((int)$ordinaryReward['installment_enabled']===0
    && ($ordinaryRule['settlement']??'')==='once'
    && !($ordinaryRule['installments']??true),
    'new non-daily purchase has a single settlement snapshot without monthly installments');

function renewalSample(int $id,int $hostId): void
{
    orderSample($id,102,'renew');
    $begin=strtotime('tomorrow');
    seed('host',['id'=>$hostId,'order_id'=>203,'client_id'=>102,'product_id'=>140,'name'=>'Synthetic renewal',
        'status'=>'Active','is_delete'=>0,'billing_cycle_time'=>2592000,'due_time'=>$begin]);
    Db::name('order_item')->where('id',$id)->update(['host_id'=>$hostId,
        'description'=>'Service '.date('Y/m/d',$begin).'-'.date('Y/m/d',$begin+2592000)]);
}
renewalSample(204,204);
$plugin->beforeOrderApplyCredit(['id'=>204]);
markPaid(204);
$plugin->orderPaid(['id'=>204]);
verified(!reward(204),'the generic paid hook cannot award a renewal');
verified(Db::name(Schema::name('paid_intent'))->where('order_id',204)->value('reason')==='renewal_fulfilment_pending',
    'generic receipt retains payment-time commissions while waiting for renewal');
$app->http->name('admin');
$review204=['_plugin'=>'six_recommend','_controller'=>'admin','_action'=>'reviewRenewal','order_id'=>204,
    'evidence_ref'=>'service-receipt-204','note'=>'matched service renewal period against order 204'];
fixtureRequest([],$review204,0,1);
$reviewer=new AdminController($app);
verified($reviewer->reviewRenewal()->getData()['status']===400 && !reward(204),'review with unchanged expiry cannot settle');
Db::name('host')->where('id',204)->update(['due_time'=>strtotime('tomorrow')+2592000,'client_id'=>103]);
verified($reviewer->reviewRenewal()->getData()['status']===400 && !reward(204),'wrong renewal owner cannot settle');
Db::name('host')->where('id',204)->update(['client_id'=>102,'product_id'=>999]);
verified($reviewer->reviewRenewal()->getData()['status']===400 && !reward(204),'wrong renewal product cannot settle');
Db::name('host')->where('id',204)->update(['product_id'=>140]);
$description=Db::name('order_item')->where('id',204)->value('description');
Db::name('order_item')->where('id',204)->update(['description'=>'different term']);
verified($reviewer->reviewRenewal()->getData()['status']===400 && !reward(204),'altering a paid renewal period blocks confirmation');
Db::name('order_item')->where('id',204)->update(['description'=>$description]);
Accounting::retryPaid();
verified(!reward(204),'expiry alone cannot prove which payment fulfilled');
if ($withAddons) {
    seed('addon_idcsmart_renew',['id'=>204,'client_id'=>102,'host_id'=>204,'status'=>'Completed']);
    verified((new addon\idcsmart_renew\IdcsmartRenew())->orderPaid(['id'=>204])===true,
        'official completion dispatcher replays an already fulfilled renewal');
} else {
    verified($reviewer->reviewRenewal()->getData()['status']===200,'administrator verifies the independent renewal against its service evidence');
}
verified(Money::cents(reward(204)['awards_amount']??'0.00')===348,'verified fulfilment with matching host pays the 4% renewal rate');
$app->http->name('home');
fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'referral','_action'=>'overview'],104);
$customer = new ReferralController($app);
$own = $customer->overview()->getData()['data'];
$ownOrders = array_map('intval', array_column($own['rewards'], 'order_id'));
sort($ownOrders);
verified($own['total']===7 && $ownOrders===[201,202,203,204,206,207,211]
    && Money::cents(reward(202)['awards_amount']??'0.00')===1744
    && Money::cents(reward(206)['awards_amount']??'0.00')===1744
    && Money::cents(reward(207)['awards_amount']??'0.00')===1744,
    'the inviter sees exactly the original, supplemented, and native transaction commissions');
fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'referral','_action'=>'overview'],101);
$customer = new ReferralController($app);
verified($customer->channels()->getData()['status']===200 && $customer->league()->getData()['status']===200 && $customer->campaigns()->getData()['status']===200,'member controller reads all independent panels');
verified($customer->overview()->getData()['data']['total']===0,'another inviter cannot read those commission records');

$app->http->name('admin');
$revision=array_values(array_filter(Accounting::overview(1,1)['rules'],static function ($row) {
    return (int)$row['product_id']===140;
}))[0]['revision'];
fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'admin','_action'=>'saveRule',
    'product_id'=>'140','ratio'=>'17','amount'=>'5.00','renew_ratio'=>'8','renew_amount'=>'2.00','settlement'=>'daily',
    'expected_revision'=>$revision],0,1);
$admin = new AdminController($app);
verified($admin->channels()->getData()['status']===200 && $admin->league()->getData()['data']['receipt'] && $admin->campaigns()->getData()['data']['review'],'admin controller exposes scoped growth panels');
verified($admin->saveRule()->getData()['status']===200
    && (int)Db::name(Schema::name('product'))->where('product_id',140)->value('ratio')===17,
    'authorized native admin controller saves the selected product rule');
fixtureRequest([],[],0,9991);
$limited = (new ReflectionClass(AdminController::class))->newInstanceWithoutConstructor();
verified($limited->saveRule()->getData()['status']===404,'administrator without plugin permissions cannot edit commission rules');

verified($limited->growthReview()->getData()['status']===404 && $limited->growthPaid()->getData()['status']===404,'restricted operator cannot review or register growth payouts');
fixtureRequest([],['op'=>'paid'],0,1);
verified($limited->leagueManage()->getData()['status']===400 && $limited->growthReview()->getData()['status']===400,'configuration and review endpoints reject payout commands');
fixtureRequest([],[],0,9991);
verified($limited->league()->getData()['status']===404 && $limited->channels()->getData()['status']===404 && $limited->campaigns()->getData()['status']===404,'denied administrator cannot inspect channel or activity data');
verified($limited->saveAlliance()->getData()['status']===404,'tier settings require explicit permission');
verified($limited->reviewRenewal()->getData()['status']===404,'renewal proof requires separate permission');
$app->http->name('admin');
fixtureRequest([],[],0,1);
$refundArgs=['name'=>'IdcsmartRefund','module'=>'addon'];
if ($withAddons) {
    verified(Db::name('plugin')->where('name','IdcsmartRefund')->count()===1
        && Db::name('plugin')->where('name','IdcsmartRenew')->count()===1,'both native addons registered');
    verified((new PluginModel())->status($refundArgs+['status'=>0])['status']===200,'disable refund provider');
}
$app->http->name('home');
fixtureRequest([],[],102);
orderSample(214,102,'new');
seed('host',['id'=>214,'order_id'=>214,'client_id'=>102,'product_id'=>140,'name'=>'Synthetic daily service 214',
    'status'=>'Unpaid','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'Synthetic month',
    'billing_cycle_time'=>2592000,'active_time'=>time(),'due_time'=>time()+2592000]);
Db::name('order_item')->where('id',214)->update(['host_id'=>214]);
$plugin->afterOrderCreate(['id'=>214]);
$plugin->beforeOrderApplyCredit(['id'=>214]);
markPaid(214);
$plugin->orderPaid(['id'=>214]);
Accounting::retryPaid();
$dailyIntent=Db::name(Schema::name('paid_intent'))->where('order_id',214)->find();
$dailyPayload=json_decode((string)($dailyIntent['payload_json']??''),true);
$dailyRule=json_decode((string)($dailyPayload['rewards'][0]['reward']['rule_snapshot']??''),true);
verified(reward(214) && $dailyIntent['status']==='Done' && $dailyRule['settlement']==='daily'
    && $dailyRule['settlement_source']==='product_rule'
    && Db::name(Schema::name('installment'))->where('recommend_id',reward(214)['id'])->count()===30,
    'daily commission comes from the saved product rule without a refund provider');
$once=['product_id'=>140,'settlement'=>'once','ratio'=>17,'amount'=>'5.00','renew_ratio'=>8,'renew_amount'=>'2.00'];
Personal::saveRule($once);
orderSample(215,102,'new');
$plugin->beforeOrderApplyCredit(['id'=>215]);
markPaid(215);
$plugin->orderPaid(['id'=>215]);
Accounting::retryPaid();
verified(Money::cents(reward(215)['awards_amount']??'0.00')===1482,
    'a rule change applies only to subsequent purchases');
if ($withAddons) {
    $app->http->name('admin');
    fixtureRequest([],[],0,1);
    verified((new PluginModel())->status($refundArgs+['status'=>1])['status']===200,'enable refund provider');
    $app->http->name('home');
    fixtureRequest([],[],102);
}
$dailyReward=reward(214);
verified($dailyReward && (int)$dailyReward['installment_enabled']===1
    && Db::name(Schema::name('paid_intent'))->where('order_id',214)->value('status')==='Done',
    'daily reward retains its original schedule after a rule edit');
$firstPeriod=Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->order('id')->find();
Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->update(['due_time'=>time()-1]);
Db::name(Schema::name())->where('id',$dailyReward['id'])->update(['due_time'=>time()-1]);
$case=['id'=>33,'host_id'=>214,'order_id'=>214,'client_id'=>102,'refund_type'=>'addon','status'=>'Pending',
    'create_time'=>time(),'refund_time'=>0,'amount'=>'16.26','refund_credit'=>'10.00','refund_gateway'=>'6.26'];
seed('refund_record',$case);
Db::name(Schema::name())->where('order_id',215)->update(['due_time'=>time()-1]);
Accounting::dailyCron();
verified(Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->value('status')==='Pending'
    && Db::name(Schema::name())->where('order_id',215)->value('status')==='Active',
    'a pending host refund pauses the affected daily installment while a normal commission matures');
Db::name('refund_record')->where('id',33)->update(['status'=>'Reject']);
Accounting::dailyCron();
$released=Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->find();
Accounting::dailyCron();
verified($released['status']==='Active'
    && Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->value('status')==='Active'
    && Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->where('status','Active')->count()===1,
    'restored daily installment releases once and duplicate cron does not release another period');

// Official uninstall drops the refund rule table, but must not rewrite an already paid daily snapshot.
$secondPeriod=Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])
    ->where('status','Pending')->order('id')->find();
$originalDailySnapshot=Db::name(Schema::name())->where('id',$dailyReward['id'])->value('rule_snapshot');
Db::name(Schema::name('installment'))->where('id',$secondPeriod['id'])->update(['due_time'=>time()-1]);
Db::name(Schema::name())->where('id',$dailyReward['id'])->update(['due_time'=>time()-1]);
if ($withAddons) {
    $app->http->name('admin');
    fixtureRequest([],[],0,1);
    verified((new PluginModel())->uninstall($refundArgs)['status']===200,'official refund provider uninstalled');
    $app->http->name('home');
    fixtureRequest([],[],102);
}
Accounting::dailyCron();
Accounting::dailyCron();
verified(Db::name(Schema::name('installment'))->where('id',$secondPeriod['id'])->value('status')==='Active'
    && Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->where('status','Active')->count()===2
    && Db::name(Schema::name())->where('id',$dailyReward['id'])->value('rule_snapshot')===$originalDailySnapshot,
    'daily settlement continues without provider or private tables and uses original terms');
seed('refund_record',array_replace($case,['id'=>34,'status'=>'Refunded','refund_time'=>time(),'client_id'=>103]));
verified(!\addon\six_recommend\service\Refunds::refreshReward($dailyReward['id']),'mismatched refund owner is held');
Db::name('refund_record')->where('id',34)->update(['client_id'=>102,'refund_gateway'=>'0.00']);
verified(!\addon\six_recommend\service\Refunds::refreshReward($dailyReward['id']),'inconsistent channel split is held');
Db::name('refund_record')->where('id',34)->update(['refund_gateway'=>'6.26']);
$plugin->afterHostRefund(['host_id'=>214]);
$plugin->afterHostRefund(['host_id'=>214]);
verified(Money::cents(reward(214)['refund_amount'])===1626,'repeated host refund reconciles actual Core payout exactly once');

renewalSample(216,216);
if ($withAddons) {
    seed('addon_idcsmart_renew',['id'=>216,'client_id'=>102,'host_id'=>216,'status'=>'Pending',
        'new_billing_cycle_time'=>2592000,'new_billing_cycle'=>'30 days','new_billing_cycle_amount'=>'87.23','create_time'=>time()]);
}
Db::name('client')->where('id',102)->update(['credit'=>'200.00']);
$result=(new app\common\model\OrderTmpModel())->pay(['id'=>216,'gateway'=>'credit']);
if ($result['status']!==200 || !Db::name(Schema::name('paid_intent'))->where('order_id',216)->count()) {
    throw new RuntimeException('Renewal fixture payment: '.($result['msg']??'missing result').' '.Db::name('order')->where('id',216)->value('status'));
}
if ($withAddons) {
    Accounting::retryPaid();
    verified(Db::name('addon_idcsmart_renew')->where('id',216)->value('status')==='Completed'
        && (int)Db::name('host')->where('id',216)->value('due_time')>=strtotime('tomorrow')+2592000
        && Money::cents(reward(216)['awards_amount']??'0.00')===697,'native renewal provider extends the service and pays 8 percent once');
    $app->http->name('admin');
    fixtureRequest([],[],0,1);
} else {
verified($result['status']===200 && !reward(216)
    && Db::name(Schema::name('paid_intent'))->where('order_id',216)->value('reason')==='renewal_fulfilment_pending',
    'native balance payment captures a renewal but never performs service or pays out on its own');
Personal::saveRule(array_replace($once,['renew_ratio'=>99]));
$app->http->name('admin');
$params=['_plugin'=>'six_recommend','_controller'=>'admin','_action'=>'reviewRenewal','order_id'=>216,
    'evidence_ref'=>'fixture-service-216','note'=>'checked all host dates against invoice'];
fixtureRequest([],$params,0,1);
$admin=new AdminController($app);
verified($admin->reviewRenewal()->getData()['status']===400 && !reward(216),'review cannot bypass unextended service');
Db::name('host')->where('id',216)->update(['due_time'=>strtotime('tomorrow')+2592000]);
verified($admin->reviewRenewal()->getData()['status']===200 && Money::cents(reward(216)['awards_amount']??'0.00')===697,
    'manual renewal review without provider uses original 8 percent rate');
verified($admin->reviewRenewal()->getData()['status']===200
    && Db::name(Schema::name('renewal_proof'))->where('order_id',216)->where('actor_id',1)->count()===1
    && Db::name(Schema::name())->where('order_id',216)->count()===1,'review replays cannot duplicate proof or reward');
}
$creditBefore=Money::cents(Db::name('client')->where('id',104)->value('credit'));
CreditTransfers::transfer(104,'0.01',str_repeat('b',32));
verified(Money::cents(Db::name('client')->where('id',104)->value('credit'))===$creditBefore+1,
    'confirmed commission transfers after Core refund reconciliation');
if ($withAddons) {
    verified((new PluginModel())->install($refundArgs)['status']===200,'reinstall optional refund addon');
    Accounting::dailyCron();
    verified(Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->where('status','Active')->count()===2,
        'reinstallation of refund provider never duplicates daily payments');
}

Event::listen('after_order_refund',[$plugin,'afterOrderRefund']);
$applied=(new app\common\model\OrderModel())->orderRefund(['id'=>203,'type'=>'credit','amount'=>'10.00','host_id'=>203]);
verified($applied['status']===200,'Core created a pending order refund '.($applied['msg']??''));
$pending=Db::name('refund_record')->where('order_id',203)->where('status','Pending')->find();
verified($pending && !\addon\six_recommend\service\Refunds::refreshOrder(203)
    && Money::cents(reward(203)['refund_amount'])===0,'pending Core refund holds the original commission');
$result=(new app\common\model\RefundRecordModel())->pendingRefundRecord($pending['id']);
verified($result['status']===200 && Money::cents(reward(203)['refund_amount'])===1000
    && Money::cents(reward(203)['awards_amount'])===1544,'Core credit refund approval updates reward from 17.44 to 15.44 '.($result['msg']??''));
$plugin->afterOrderRefund(['id'=>203]);
verified(Money::cents(reward(203)['awards_amount'])===1544,'duplicate native refund notification is idempotent');
verified((new PluginModel())->status($pluginArgs+['status'=>0])['status']===200,'disable after independent accounting');
verified((new PluginModel())->status($pluginArgs+['status'=>1])['status']===200,'resume after independent accounting');
verified((new PluginModel())->uninstall($pluginArgs)['status']===200,'uninstall after independent accounting');
verified((new PluginModel())->install($pluginArgs)['status']===200 && Money::cents(reward(203)['awards_amount'])===1544
    && Db::name(Schema::name('renewal_proof'))->where('order_id',216)->count()===1,
    'same-site reinstall retains both ledger and renewal evidence');
$app->http->name('home');
fixtureRequest([],[],102);
Personal::saveRule(array_replace($once,['renew_ratio'=>0]));
renewalSample(218,218);
$plugin->beforeOrderApplyCredit(['id'=>218]);
markPaid(218);
$plugin->orderPaid(['id'=>218]);
verified(!reward(218) && Db::name(Schema::name('paid_intent'))->where('order_id',218)->value('status')==='Done',
    'no manual review queue for a zero-commission renewal');
$app->http->name('admin');
fixtureRequest([],[],0,1);
// Older pending rows must remain reachable without moving the commission page.
for ($index=1;$index<=51;$index++) {
    seed(Schema::name('paid_intent'),['order_id'=>900000+$index,'type'=>'new','status'=>$index%2?'Hold':'Retry',
        'identity_json'=>'{}','reason'=>'fixture_pending','create_time'=>time(),'update_time'=>time()]);
}
$pendingCount=Db::name(Schema::name('paid_intent'))->whereIn('status',['Hold','Retry'])->count();
$rewardCount=Db::name(Schema::name())->count();
foreach ([1,2,3,999] as $requestedPage) {
    $holdPage=min($requestedPage,(int)ceil($pendingCount/25));
    fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'admin','_action'=>'overview',
        'page'=>1,'hold_page'=>$requestedPage],0,1);
    $data=(new AdminController($app))->overview()->getData()['data'];
    verified(($data['rules'][0]['settlement']??'')==='once' && $data['can_review_renewal']===true,
        'admin reads back the saved settlement mode and renewal review permission');
    verified($data['hold_page']===$holdPage && $data['hold_total']===$pendingCount
        && $data['total']===$rewardCount && $data['page']===1
        && count($data['holds'])===min(25,$pendingCount-25*($holdPage-1))
        && (int)$data['holds'][0]['order_id']===900051-25*($holdPage-1),
        'native admin pending page '.$requestedPage.' is independent from commissions');
}
seed('product',['id'=>141,'name'=>'轻量云服务器 A','product_group_id'=>1]);
seed('product',['id'=>142,'name'=>'轻量云服务器 B','product_group_id'=>1]);
$catalog=Catalog::products('轻量云服务器',1,1);
verified($catalog['total']===2 && count($catalog['products'])===2,'native product group and name search');
Catalog::addMany([141,142],['ratio'=>0,'amount'=>'0.00','renew_ratio'=>4,'renew_amount'=>'0.00','settlement'=>'once']);
verified((int)Db::name(Schema::name('product'))->where('product_id',141)->value('ratio')===0,'batch adds zero percent without losing it');
try { Catalog::addMany([140,141],['ratio'=>99,'amount'=>'0.00','renew_ratio'=>99,'renew_amount'=>'0.00','settlement'=>'once']); }
catch (\DomainException $error) {}
verified((int)Db::name(Schema::name('product'))->where('product_id',140)->value('ratio')===17,
    'batch rejects existing rules without overwriting');
Catalog::landing(141,'/cart?product_id=141');
Catalog::landing(142,'/cart?product_id=142');
try { Catalog::safePath('//evil.example/path'); throw new RuntimeException('unsafe path accepted'); }
catch (\InvalidArgumentException $error) {}
Catalog::setFeatured([142,141]);
$channels::handle(101,0,['op'=>'create','name'=>'指定商品渠道','product_id'=>142]);
$special=basename($channels::handle(101,0,[])['channels'][0]['url']);
verified((int)$channels::visit($special)['product_id']===142,'product channel uses merchant selected landing');
blocked(function()use($channels){$channels::handle(101,0,['op'=>'create','name'=>'无效地址','landing_path'=>'//example.invalid']);},'member cannot override landing');

verified(array_column(Catalog::featured(),'product_id')===[142,141]
    && Catalog::landingFor(142)==='/cart?product_id=142','featured order and same-site landing');
require __DIR__.'/storefront.php';
Db::name('product')->where('id',142)->update(['hidden'=>1]);
verified(!$channels::visit($special),'channel stops when the target product is hidden');
verified(Catalog::landingFor(142)===null && array_column(Catalog::featured(),'product_id')===[141],
    'hidden core product drops out of customer suggestions and redirect');
Db::name('product')->where('id',142)->update(['hidden'=>0]);
Personal::saveRule(['product_id'=>141,'ratio'=>0,'amount'=>'0.00','renew_ratio'=>4,'renew_amount'=>'0.00','settlement'=>'once','landing_path'=>'']);
verified(Catalog::landingFor(141)===null && array_column(Catalog::featured(),'product_id')===[142],
    'explicitly cleared landing removes only its own suggestion');
Catalog::setEnabled(142,false);
verified(Catalog::landingFor(142)===null,'disabled product link no longer redirects to landing');
$historic=Db::name(Schema::name())->count();
Catalog::remove(141);
verified(!Db::name(Schema::name('product'))->where('product_id',141)->count()
    && Db::name(Schema::name())->count()===$historic,'rule removal preserves historical commissions');
$promoterId=(int)Db::name(Schema::name('promoter'))->where('client_id',104)->value('id');
verified($promoterId>0 && Promoters::list('104',1)['total']===1
    && Promoters::invited($promoterId,1)['total']>=1,'admin promoter and invited-user lookup');
Promoters::saveRate($promoterId,23,7);
verified((int)Db::name(Schema::name('promoter_rate'))->where('promoter_id',$promoterId)->value('new_ratio')===23,
    'new-purchase promoter override saved separately from product rate');
$app->http->name('home');
fixtureRequest([],[],102);
orderSample(219,102,'new');
$plugin->beforeOrderApplyCredit(['id'=>219]);
markPaid(219);
$plugin->orderPaid(['id'=>219]);
$rateReward=reward(219);
$rateSnapshot=json_decode($rateReward['rule_snapshot']??'{}',true);
verified((int)($rateReward['ratio']??0)===23
    && ($rateSnapshot['rate_source']??'')==='promoter_override'
    && (int)($rateSnapshot['product']['ratio']??0)===23,
    'payment freezes the promoter rate in the original commission snapshot');
renewalSample(220,220);
$plugin->beforeOrderApplyCredit(['id'=>220]);
markPaid(220);
$plugin->orderPaid(['id'=>220]);
$renewalIntent=json_decode(Db::name(Schema::name('paid_intent'))->where('order_id',220)->value('payload_json') ?: '{}',true);
verified((int)($renewalIntent['rewards'][0]['reward']['ratio']??0)===7,
    'renewal payment freezes its distinct promoter rate before fulfilment');
$app->http->name('admin');
fixtureRequest([],[],0,1);
$policy=Personal::saveLinkPolicy(1,'/regist.htm');
verified($policy['link_days']===1 && Personal::validLink($second['identify']),'existing promoter link remains valid after policy update');
Db::name(Schema::name('promoter_link'))->where('promoter_id',$promoterId)->update(['issued_at'=>time()-2*86400]);
verified(!Personal::validLink($second['identify']),'expired promoter link no longer accepts new visits');
$channels::handle(104,0,['op'=>'status','id'=>$ch['id'],'active'=>1]);
verified($channels::handle(104,0,[])['channels'][0]['url']==='' && !$channels::visit($channel['token']),'expired invitation hides channel links');
$expired=Personal::overview(104,1);
verified($expired['link_expired'] && $expired['link']==='' && $expired['featured']===[], 'expired links are not offered for sharing');
$renewed=Personal::join(104);
$fresh=Personal::overview(104,1);
$rotated=$channels::handle(104,0,[])['channels'][0];
verified($rotated['url'] && $rotated['url']!==$channel['url'] && !$channels::visit($channel['token']) && $rotated['registrations']===1,'expired channel URLs stay invalid after reissue while counts survive');
verified((int)$renewed['id']===$promoterId && $renewed['identify']!==$second['identify']
    && Personal::validLink($renewed['identify']) && !Personal::validLink($second['identify'])
    && Personal::join(104)['identify']===$renewed['identify'] && !$fresh['link_expired'],
    'reissue changes only expired code and retry preserves new URL');
foreach (['credit_scope','available','pending','invites','buyer_count'] as $field) {
    verified($expired[$field]===$fresh[$field], 'reissue preserves '.$field);
}

// New 1.0.0 financial policy: candidate attribution, one-time native credit, and reserved withdrawals.
$app->http->name('admin');fixtureRequest([],[],0,1);
Personal::saveFinancialPolicy(['binding_mode'=>'first_paid','join_bonus_enabled'=>1,'join_bonus_amount'=>'3.00',
    'withdraw_enabled'=>1,'withdraw_min'=>'5.00','withdraw_fee'=>'10.00','withdraw_fee_mode'=>'percent']);
seed('client',['id'=>105,'username'=>'Bonus join','status'=>1,'create_time'=>time()-10,'credit'=>'100.00']);
$bonusPromoter=Personal::join(105);
verified(Money::cents(Db::name('client')->where('id',105)->value('credit'))===10300
    && Money::cents(Db::name(Schema::name('join_bonus'))->where('client_id',105)->value('amount'))===300
    && Db::name('client_credit')->where('client_id',105)->where('notes','推介计划加入奖励 #105')->count()===1,
    'new join deposits one audited native credit reward');
Personal::join(105);
verified(Db::name(Schema::name('join_bonus'))->where('client_id',105)->count()===1,
    'join reward is never issued twice');
seed('client',['id'=>106,'username'=>'Candidate invite','status'=>1,'create_time'=>time(),'credit'=>'100.00']);
$app->http->name('home');
$cookie=fixtureRequest();Personal::remember($renewed['identify']);
$candidateCookie=$cookie->getCookie();$candidateName=array_key_first($candidateCookie);
fixtureRequest([$candidateName=>$candidateCookie[$candidateName][0]]);
$plugin->afterClientRegister(['id'=>106]);
verified(Db::name(Schema::name('invite_candidate'))->where('client_id',106)->count()===1
    && !Db::name(Schema::name('invite'))->where('client_id',106)->count(),
    'registration stores only the future-payment candidate');
Personal::saveRule(['product_id'=>140,'settlement'=>'once','ratio'=>10,'amount'=>'0.00',
    'renew_ratio'=>4,'renew_amount'=>'0.00']);
orderSample(230,106,'new');$plugin->beforeOrderApplyCredit(['id'=>230]);
verified(!Db::name(Schema::name('invite'))->where('client_id',106)->count(),
    'balance prepayment prepares commission without early binding');
markPaid(230);$plugin->orderPaid(['id'=>230]);
verified((int)Db::name(Schema::name('invite'))->where('client_id',106)->value('promoter_id')===(int)$second['id']
    && !Db::name(Schema::name('invite_candidate'))->where('client_id',106)->count()
    && Db::name(Schema::name('paid_intent'))->where('order_id',230)->count()===1
    && (int)(reward(230)['promoter_id']??0)===(int)$second['id'],
    'confirmed balance payment binds once and preserves its commission receipt');
$plugin->orderPaid(['id'=>230]);
verified(Db::name(Schema::name('invite'))->where('client_id',106)->count()===1,
    'repeat payment callback never rebinds');
Db::name(Schema::name('promoter'))->where('id',$bonusPromoter['id'])->update(['withdrawable_amount'=>'20.00']);
$key=str_repeat('d',32);$withdraw=Withdrawals::request(105,'10.00',$key,true,'TKT-ABC1234');
verified($withdraw===Withdrawals::request(105,'10.00',$key,true,'TKT-ABC1234')
    && $withdraw['payout_profile_ref']==='TKT-ABC1234'
    && Money::cents($withdraw['fee'])===100 && Money::cents($withdraw['payout_amount'])===900
    && Money::cents(Db::name(Schema::name('promoter'))->where('id',$bonusPromoter['id'])->value('withdrawable_amount'))===1000,
    'withdraw request is idempotent and reserves the gross amount');
try { Withdrawals::request(105,'10.00',$key,true,'PAY-CHANGED01'); throw new RuntimeException('same key changed destination'); }
catch (\DomainException $error) {}
verified(Db::name(Schema::name('withdraw_request'))->where('client_id',105)->count()===1,
    'idempotent retry cannot silently change payout reference');
try { Withdrawals::request(105,'5.00',str_repeat('a',32),true,'PAY-6222021234567890'); throw new RuntimeException('raw bank account accepted'); }
catch (\InvalidArgumentException $error) {}
verified(Withdrawals::mine(105,1)['items'][0]['payout_profile_ref']==='TKT-ABC1234'
    && Withdrawals::queue(1)['items'][0]['payout_profile_ref']==='TKT-ABC1234',
    'both customer and admin can see the immutable payout reference');
try { CreditTransfers::transfer(105,'11.00',str_repeat('f',32)); throw new RuntimeException('reserved funds spent twice'); }
catch (\InvalidArgumentException $error) {}
verified(Money::cents(Db::name(Schema::name('promoter'))->where('id',$bonusPromoter['id'])->value('withdrawable_amount'))===1000,
    'reserved withdrawal cannot also transfer to native credit');
$app->http->name('admin');fixtureRequest([],[],0,1);
Withdrawals::review($withdraw['id'],1,'reject','synthetic rejection');
verified(Money::cents(Db::name(Schema::name('promoter'))->where('id',$bonusPromoter['id'])->value('withdrawable_amount'))===2000,
    'rejection releases reserved commission');
$app->http->name('home');fixtureRequest([],[],105);
$withdraw=Withdrawals::request(105,'10.00',str_repeat('e',32),true,'PAY-METHOD01');
$app->http->name('admin');fixtureRequest([],[],0,1);
Withdrawals::review($withdraw['id'],1,'approve','');
Withdrawals::recordPaid($withdraw['id'],1,'synthetic-bank-reference');
verified(Db::name(Schema::name('withdraw_request'))->where('id',$withdraw['id'])->value('status')==='Paid'
    && Money::cents(Db::name(Schema::name('promoter'))->where('id',$bonusPromoter['id'])->value('withdrawable_amount'))===1000,
    'offline payout records evidence without releasing or sending funds');

// Simulate upgrading a legacy payout table: preserve existing rows and add only the new nullable-like reference.
$legacyId=$withdraw['id'];$legacyAmount=Db::name(Schema::name('withdraw_request'))->where('id',$legacyId)->value('amount');
Db::execute('ALTER TABLE '.Schema::table('withdraw_request').' DROP COLUMN payout_profile_ref');
Schema::install();
$legacyRow=Db::name(Schema::name('withdraw_request'))->where('id',$legacyId)->find();
verified($legacyRow && $legacyRow['payout_profile_ref']==='' && $legacyRow['amount']===$legacyAmount
    && $legacyRow['status']==='Paid','schema upgrade retains historical withdrawal rows');
