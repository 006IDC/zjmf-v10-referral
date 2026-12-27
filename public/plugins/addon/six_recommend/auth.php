<?php

return [[
    'title'=>'auth_six_recommend', 'url'=>'', 'description'=>'推广联盟', 'parent'=>'',
    'child'=>[
        [
            'title'=>'auth_six_recommend_alliance', 'url'=>'', 'description'=>'配置阶梯返佣',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::saveAlliance'],
        ],
        [
            'title'=>'auth_six_recommend_growth_paid', 'url'=>'', 'description'=>'登记线下活动奖金凭据',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::growthPaid'],
        ],
        [
            'title'=>'auth_six_recommend_growth_review', 'url'=>'', 'description'=>'审核任务、客户报备及月榜',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::growthReview'],
        ],
        [
            'title'=>'auth_six_recommend_growth_config', 'url'=>'', 'description'=>'配置任务及月榜奖金',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::leagueManage','addon\\six_recommend\\controller\\AdminController::campaignsManage'],
        ],
        [
            'title'=>'auth_six_recommend_channels', 'url'=>'', 'description'=>'渠道分析',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::channels'],
        ],
        [
            'title'=>'auth_six_recommend_league', 'url'=>'', 'description'=>'拉新光荣榜',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::league'],
        ],
        [
            'title'=>'auth_six_recommend_campaigns', 'url'=>'', 'description'=>'推广任务与报备',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::campaigns'],
        ],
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
