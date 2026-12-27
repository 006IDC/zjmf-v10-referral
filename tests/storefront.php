<?php
use addon\six_recommend\service\Schema;
use think\facade\Db;
// Include after Catalog::setFeatured([142,141]) and creation of $special in native.php,
// before product 142 is hidden. Uses the existing disposable native database fixture.
$storefront = \addon\six_recommend\service\Storefront::class;
$visitsBefore = Db::name(Schema::name('channel_visit'))->count();
$page = $storefront::page($special);
if (getenv('REFERRAL_DEMO')==='1') file_put_contents('storefront-demo.html',$page);
verified(is_string($page) && strpos($page, '精选产品推荐') !== false
    && strpos($page, '/referral-shop-go/'.$special.'/142') !== false
    && strpos($page, '/referral-shop-go/'.$special.'/141') === false,
    'product-specific channel shelf shows its featured product only');
verified(Db::name(Schema::name('channel_visit'))->count() === $visitsBefore,
    'viewing recommendation shelf does not count a channel visit');
$storeJar=fixtureRequest();
verified($storefront::go($special, 141) === null && $storefront::go($special, 142) === '/cart?product_id=142',
    'only configured visible featured product redirects to safe site path');
verified(Db::name(Schema::name('channel_visit'))->count() === $visitsBefore + 1,
    'product click counts one visit through existing channel attribution');
verified($storefront::page('invalid') === null && $storefront::go('invalid', 142) === null,
    'invalid token cannot open or redirect from recommendation shelf');

$sentShop=$storeJar->getCookie();
verified(isset($sentShop['six_recommend_public_invitation'],$sentShop['six_recommend_channel']),
    'shop click sets both original invitation and channel attribution cookies');
