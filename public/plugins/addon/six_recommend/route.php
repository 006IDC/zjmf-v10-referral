<?php

use addon\six_recommend\controller\AdminController;
use addon\six_recommend\controller\clientarea\ReferralController;
use app\http\middleware\{Check,CheckAdmin,CheckHome,ParamFilter,RejectRepeatRequest};
use think\facade\Route;

$register = static function ($method,$path,$name,$class,$action) {
    return Route::{$method}($path,'\\'.$class.'@'.$action)->append([
        '_plugin'=>'six_recommend', '_controller'=>$name, '_action'=>$action,
    ]);
};

$register('get','referral-invite/:code','referral',ReferralController::class,'invite')->middleware(Check::class);

Route::group('console/v1',static function () use ($register) {
    $register('get','referral-program','referral',ReferralController::class,'overview');
    $register('post','referral-program/join','referral',ReferralController::class,'join');
    $register('post','referral-program/credit','referral',ReferralController::class,'transfer');
    $register('post','referral-program/withdraw','referral',ReferralController::class,'withdraw');
    $register('get','referral-program/withdrawals','referral',ReferralController::class,'withdrawals');
})->middleware([ParamFilter::class,CheckHome::class,RejectRepeatRequest::class]);

Route::group(DIR_ADMIN.'/v1',static function () use ($register) {
    $register('get','referral-program','admin',AdminController::class,'overview');
    $register('get','referral-program/catalog','admin',AdminController::class,'catalog');
    $register('get','referral-program/promoters','admin',AdminController::class,'promoters');
    $register('get','referral-program/invited','admin',AdminController::class,'invited');
    $register('post','referral-program/rule','admin',AdminController::class,'saveRule');
    $register('post','referral-program/rules','admin',AdminController::class,'batchAdd');
    $register('post','referral-program/rule-status','admin',AdminController::class,'toggleRule');
    $register('post','referral-program/rule-remove','admin',AdminController::class,'removeRule');
    $register('post','referral-program/landing','admin',AdminController::class,'landing');
    $register('post','referral-program/featured','admin',AdminController::class,'featured');
    $register('post','referral-program/promoter-rate','admin',AdminController::class,'setPromoterRate');
    $register('post','referral-program/link-policy','admin',AdminController::class,'linkPolicy');
    $register('post','referral-program/confirmation','admin',AdminController::class,'saveConfirmation');
    $register('post','referral-program/policy','admin',AdminController::class,'policy');
    $register('get','referral-program/withdrawals','admin',AdminController::class,'withdrawals');
    $register('post','referral-program/withdraw-review','admin',AdminController::class,'withdrawReview');
    $register('post','referral-program/withdraw-paid','admin',AdminController::class,'withdrawPaid');
    $register('post','referral-program/renewal','admin',AdminController::class,'reviewRenewal');
    $register('post','referral-program/supplement','admin',AdminController::class,'supplement');
})->middleware([ParamFilter::class,CheckAdmin::class]);

return 1;
