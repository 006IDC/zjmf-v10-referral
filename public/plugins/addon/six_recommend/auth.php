<?php

return [[
    'title'=>'auth_six_recommend', 'url'=>'', 'description'=>'推介计划', 'parent'=>'',
    'child'=>[
        [
            'title'=>'auth_six_recommend_view', 'url'=>'index', 'description'=>'查看推介与佣金',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::overview',
                'addon\\six_recommend\\controller\\AdminController::withdrawals'],
        ],
        [
            'title'=>'auth_six_recommend_edit', 'url'=>'', 'description'=>'编辑商品返佣规则',
            'auth_rule'=>[
                'addon\\six_recommend\\controller\\AdminController::saveRule',
                'addon\\six_recommend\\controller\\AdminController::batchAdd',
                'addon\\six_recommend\\controller\\AdminController::toggleRule',
                'addon\\six_recommend\\controller\\AdminController::removeRule',
                'addon\\six_recommend\\controller\\AdminController::landing',
                'addon\\six_recommend\\controller\\AdminController::featured',
                'addon\\six_recommend\\controller\\AdminController::saveConfirmation',
                'addon\\six_recommend\\controller\\AdminController::linkPolicy',
                'addon\\six_recommend\\controller\\AdminController::policy',
                'addon\\six_recommend\\controller\\AdminController::supplement',
            ],
        ],
        [
            'title'=>'auth_six_recommend_promoters', 'url'=>'', 'description'=>'管理推介人专属比例',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::setPromoterRate'],
        ],
        [
            'title'=>'auth_six_recommend_withdraw', 'url'=>'', 'description'=>'审核并记录线下佣金提现',
            'auth_rule'=>[
                'addon\\six_recommend\\controller\\AdminController::withdrawReview',
                'addon\\six_recommend\\controller\\AdminController::withdrawPaid',
            ],
        ],
        [
            'title'=>'auth_six_recommend_renewal', 'url'=>'', 'description'=>'核对续费履约凭据',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::reviewRenewal'],
        ],
    ],
]];
