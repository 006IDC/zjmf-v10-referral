<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Schema
{
    public static function name($suffix = '')
    {
        return 'addon_six_recommend_public_'.($suffix === '' ? 'reward' : $suffix);
    }

    public static function table($suffix): string
    {
        $name = Db::name(self::name($suffix))->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
            throw new \RuntimeException('数据库表名前缀无效');
        }
        return '`'.$name.'`';
    }

    public static function install(): void
    {
        $tables = [
            'promoter_rate' => 'promoter_id int unsigned PRIMARY KEY, new_ratio tinyint unsigned NULL,
                renew_ratio tinyint unsigned NULL, updated_at int unsigned NOT NULL DEFAULT 0',
            'promoter_link' => 'promoter_id int unsigned PRIMARY KEY, issued_at int unsigned NOT NULL',
            'product_display' => 'product_id int unsigned PRIMARY KEY, enabled tinyint unsigned NOT NULL DEFAULT 1,
                sort_order int unsigned NOT NULL DEFAULT 0, landing_path varchar(500) NOT NULL DEFAULT \'\'',
            'settlement' => 'product_id int unsigned PRIMARY KEY, mode varchar(16) NOT NULL',
            'renewal_proof' => 'order_id bigint unsigned PRIMARY KEY, digest char(64) NOT NULL,
                actor_id int unsigned NOT NULL, evidence_ref varchar(200) NOT NULL, note text NOT NULL,
                hosts longtext NOT NULL, reviewed_at int unsigned NOT NULL',
            'setting' => 'k varchar(80) PRIMARY KEY COMMENT \'设置项名称\', v text NOT NULL COMMENT \'设置值\'',
            'promoter' => 'id int unsigned AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\', client_id int unsigned NOT NULL COMMENT \'客户编号\',
                identify char(32) NOT NULL COMMENT \'邀请标识\', withdrawable_amount decimal(18,2) NOT NULL DEFAULT 0 COMMENT \'可转余额佣金\',
                pending_amount decimal(18,2) NOT NULL DEFAULT 0 COMMENT \'待确认佣金\', active_amount decimal(18,2) NOT NULL DEFAULT 0 COMMENT \'已确认佣金\',
                frozen_amount decimal(18,2) NOT NULL DEFAULT 0 COMMENT \'冻结佣金\', update_time int unsigned NOT NULL DEFAULT 0 COMMENT \'更新时间\',
                UNIQUE KEY client_unique(client_id), UNIQUE KEY code_unique(identify)',
            'invite' => 'client_id int unsigned PRIMARY KEY COMMENT \'客户编号\', promoter_id int unsigned NOT NULL COMMENT \'推介人编号\',
                registered_at int unsigned NOT NULL COMMENT \'注册时间\', KEY promoter(promoter_id)',
            'invite_candidate' => 'client_id int unsigned PRIMARY KEY, promoter_id int unsigned NOT NULL, registered_at int unsigned NOT NULL, KEY promoter(promoter_id)',
            'join_bonus' => 'client_id int unsigned PRIMARY KEY, promoter_id int unsigned NOT NULL, amount decimal(18,2) NOT NULL, credit_entry_id bigint unsigned NOT NULL, create_time int unsigned NOT NULL',
            'withdraw_request' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, promoter_id int unsigned NOT NULL, client_id int unsigned NOT NULL, request_key char(32) NOT NULL, payout_profile_ref varchar(64) NOT NULL DEFAULT \'\', amount decimal(18,2) NOT NULL, fee decimal(18,2) NOT NULL, payout_amount decimal(18,2) NOT NULL, status varchar(16) NOT NULL, actor_id int unsigned NOT NULL DEFAULT 0, reason varchar(500) NOT NULL DEFAULT \'\', payout_reference varchar(200) NOT NULL DEFAULT \'\', create_time int unsigned NOT NULL, update_time int unsigned NOT NULL, UNIQUE KEY request_unique(client_id,request_key), KEY owner(promoter_id,id), KEY status_scan(status,id)',
            'product' => 'product_id int unsigned PRIMARY KEY COMMENT \'商品编号\', ratio tinyint unsigned NOT NULL COMMENT \'返佣比例（百分比）\',
                amount decimal(18,2) NOT NULL COMMENT \'新购最低付款金额\', renew_ratio tinyint unsigned NOT NULL COMMENT \'续费返佣比例（百分比）\', renew_amount decimal(18,2) NOT NULL COMMENT \'续费最低付款金额\'',
            'reward' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\', client_id int unsigned NOT NULL COMMENT \'客户编号\',
                product_id int unsigned NOT NULL COMMENT \'商品编号\', buy_amount decimal(18,2) NOT NULL COMMENT \'购买金额\', ratio tinyint unsigned NOT NULL COMMENT \'返佣比例（百分比）\',
                awards_amount decimal(18,2) NOT NULL COMMENT \'返佣金额\', original_awards_amount decimal(18,2) NOT NULL COMMENT \'原始返佣金额\',
                refund_amount decimal(18,2) NOT NULL COMMENT \'退款金额\', surplus_time int unsigned NOT NULL COMMENT \'剩余时长\', status varchar(16) NOT NULL COMMENT \'状态\',
                frozen tinyint unsigned NOT NULL COMMENT \'是否冻结\', promoter_id int unsigned NOT NULL COMMENT \'推介人编号\', invalid_reason text NOT NULL COMMENT \'失效原因\',
                create_time int unsigned NOT NULL COMMENT \'创建时间\', update_time int unsigned NOT NULL COMMENT \'更新时间\', frozen_time int unsigned NOT NULL COMMENT \'冻结时间\',
                unfrozen_time int unsigned NOT NULL COMMENT \'解冻时间\', due_time int unsigned NOT NULL COMMENT \'到期时间\', type varchar(16) NOT NULL COMMENT \'业务类型\',
                host_id int unsigned NOT NULL COMMENT \'实例编号\', order_id int unsigned NOT NULL COMMENT \'订单编号\', order_item_id int unsigned NOT NULL COMMENT \'订单明细编号\',
                event_key varchar(80) NOT NULL COMMENT \'事件去重标识\', installment_enabled tinyint unsigned NOT NULL COMMENT \'是否分期\', rule_snapshot text NOT NULL COMMENT \'返佣规则快照\',
                UNIQUE KEY event_unique(event_key), KEY order_source(order_id), KEY owner(promoter_id,id),
                KEY release_scan(installment_enabled,status,due_time,id)',
            'item' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\', recommend_id bigint unsigned NOT NULL COMMENT \'返佣记录编号\',
                order_item_id int unsigned NOT NULL COMMENT \'订单明细编号\', host_id int unsigned NOT NULL COMMENT \'实例编号\', product_id int unsigned NOT NULL COMMENT \'商品编号\',
                client_id int unsigned NOT NULL COMMENT \'客户编号\', buy_amount decimal(18,2) NOT NULL COMMENT \'购买金额\',
                UNIQUE KEY item_unique(recommend_id,order_item_id), KEY service_source(host_id)',
            'paid_intent' => 'order_id int unsigned PRIMARY KEY COMMENT \'订单编号\', type varchar(16) NOT NULL COMMENT \'业务类型\', status varchar(20) NOT NULL COMMENT \'状态\',
                identity_json text NOT NULL COMMENT \'付款身份快照\', payload_json longtext NULL COMMENT \'付款数据快照\', attempts int unsigned NOT NULL DEFAULT 0 COMMENT \'尝试次数\',
                next_at int unsigned NOT NULL DEFAULT 0 COMMENT \'下次重试时间\', reason varchar(80) NOT NULL DEFAULT \'\' COMMENT \'处理原因\',
                create_time int unsigned NOT NULL COMMENT \'创建时间\', update_time int unsigned NOT NULL COMMENT \'更新时间\',
                KEY retry_scan(status,next_at,order_id)',
            'evidence_review' => 'order_id int unsigned PRIMARY KEY COMMENT \'订单编号\', actor_id int unsigned NOT NULL COMMENT \'操作人编号\',
                evidence_ref varchar(200) NOT NULL COMMENT \'凭据编号\', note varchar(500) NOT NULL COMMENT \'处理备注\',
                payload_hash char(64) NOT NULL COMMENT \'付款数据摘要\', reviewed_at int unsigned NOT NULL COMMENT \'审核时间\'',
            'cycle_snapshot' => 'order_item_id int unsigned PRIMARY KEY COMMENT \'订单明细编号\', order_id int unsigned NOT NULL COMMENT \'订单编号\',
                host_id int unsigned NOT NULL COMMENT \'实例编号\', duration int unsigned NOT NULL COMMENT \'计费周期时长\', cycle_name varchar(255) NOT NULL COMMENT \'周期名称\',
                create_time int unsigned NOT NULL COMMENT \'创建时间\'',
            'installment' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\', recommend_id bigint unsigned NOT NULL COMMENT \'返佣记录编号\',
                order_item_id int unsigned NOT NULL COMMENT \'订单明细编号\', `sequence` int unsigned NOT NULL COMMENT \'期序号\', period_count int unsigned NOT NULL COMMENT \'总期数\',
                service_start int unsigned NOT NULL COMMENT \'服务开始时间\', service_end int unsigned NOT NULL COMMENT \'服务结束时间\', buy_cents bigint NOT NULL COMMENT \'购买金额（分）\',
                refund_cents bigint NOT NULL COMMENT \'退款金额（分）\', original_cents bigint NOT NULL COMMENT \'原始佣金（分）\', net_cents bigint NOT NULL COMMENT \'净佣金（分）\',
                basis_cents bigint NULL COMMENT \'计佣基数（分）\', basis_refund_cents bigint NULL COMMENT \'退款扣减基数（分）\', due_time int unsigned NOT NULL COMMENT \'到期时间\',
                surplus_time int unsigned NOT NULL COMMENT \'剩余时长\', status varchar(16) NOT NULL COMMENT \'状态\', create_time int unsigned NOT NULL COMMENT \'创建时间\',
                update_time int unsigned NOT NULL DEFAULT 0 COMMENT \'更新时间\', UNIQUE KEY period_unique(recommend_id,order_item_id,`sequence`),
                KEY release_scan(status,due_time,recommend_id)',
            'credit_transfer' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\', client_id int unsigned NOT NULL COMMENT \'客户编号\',
                request_key char(32) NOT NULL COMMENT \'请求去重标识\', amount decimal(18,2) NOT NULL COMMENT \'转入余额金额\', create_time int unsigned NOT NULL COMMENT \'创建时间\',
                UNIQUE KEY transfer_unique(client_id,request_key)',
        ];
        $tables += Channels::tables() + Campaigns::tables() + League::tables();
        foreach ($tables as $suffix => $columns) {
            Db::execute('CREATE TABLE IF NOT EXISTS '.self::table($suffix).' ('.$columns.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        // Existing payout rows remain intact; old rows have an empty reference.
        if (!Db::query('SHOW COLUMNS FROM '.self::table('withdraw_request').' LIKE \'payout_profile_ref\'')) {
            Db::execute('ALTER TABLE '.self::table('withdraw_request').' ADD COLUMN payout_profile_ref varchar(64) NOT NULL DEFAULT \'\' AFTER request_key');
        }
        $settings = [
            'accounting_started_at' => time(),
            'independent_registration_started_at' => time(),
            'official_hook_capture_after' => time(),
            'freeze_days' => 30,
            'binding_mode' => 'register',
            'join_bonus_enabled' => 0,
            'join_bonus_amount' => '0.00',
            'withdraw_enabled' => 0,
            'withdraw_min' => '0.00',
            'withdraw_fee' => '0.00',
            'withdraw_fee_mode' => 'percent',
            'link_days' => 0,
            'default_landing_path' => '/regist.htm',
            'reconciliation_hold_orders' => '[]',
        ];
        foreach ($settings as $key => $value) {
            Db::execute('INSERT IGNORE INTO '.self::table('setting').' (k,v) VALUES (?,?)', [$key, (string)$value]);
        }
        Db::execute('INSERT IGNORE INTO '.self::table('promoter_link').' (promoter_id,issued_at)
            SELECT id,? FROM '.self::table('promoter'),[time()]);
    }
}
