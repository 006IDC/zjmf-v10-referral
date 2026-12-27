<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        public static $official = false;
        public static $payoutReferenceColumn = false;
        public static $payoutReferenceAlterCount = 0;
        private $table;
        private $filters = [];
        public static function name($table)
        {
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public static $homeHook;
        public static function transaction(callable $work) { return $work(); }
        public function lock($lock) { return $this; }
        public function where($key, $value = null) {
            if (is_array($key)) $this->filters = $key + $this->filters;
            else $this->filters[$key] = $value;
            return $this;
        }
        public static $legacyHook = true;
        public function delete() {
            if ($this->table !== 'plugin_hook' || $this->filters !== [
                'module'=>'addon', 'plugin'=>'SixRecommend', 'name'=>'six_referral_owner_at_payment',
            ]) throw new \RuntimeException('Unsafe hook removal');
            $removed = self::$legacyHook;
            self::$legacyHook = false;
            return (int) $removed;
        }
        public function insert($row) {
            if ($this->table !== 'plugin_hook' || self::$homeHook !== null ||
                $row !== ['module'=>'addon','plugin'=>'SixRecommend','name'=>'clientarea_view_append',
                    'status'=>self::$registry['status']]) {
                throw new \RuntimeException('Unexpected homepage hook migration');
            }
            self::$homeHook = $row;
            return 1;
        }
        public function value($field)
        {
            if ($this->table === 'plugin' && ($this->filters['name'] ?? '') === 'IdcsmartRecommend') {
                return self::$official ? 9 : null;
            }
            if ($this->table === 'plugin_hook' && $field === 'id') return self::$homeHook ? 1 : null;
            if ($field === 'version') throw new \RuntimeException('Current schema upgrade should not read old version numbers');
            if ($this->table !== 'plugin' || $this->filters['name'] !== self::$registry['name']) return null;
            return self::$registry[$field];
        }
        public function getTable() { return 'test_' . $this->table; }
        public static function query($sql)
        {
            if (!preg_match('/^SHOW COLUMNS FROM `test_addon_six_recommend_public_withdraw_request` LIKE \'payout_profile_ref\'$/D',$sql)) {
                throw new \RuntimeException('Unexpected schema inspection');
            }
            return self::$payoutReferenceColumn ? [['Field'=>'payout_profile_ref']] : [];
        }
        public static function execute($sql, $params = [])
        {
            if (preg_match('/^ALTER TABLE `test_addon_six_recommend_public_withdraw_request` ADD COLUMN payout_profile_ref varchar\(64\) NOT NULL DEFAULT \'\' AFTER request_key$/D',$sql)) {
                if (self::$payoutReferenceColumn) throw new \RuntimeException('Repeated payout reference migration');
                self::$payoutReferenceColumn = true;
                self::$payoutReferenceAlterCount++;
                return;
            }
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_recommend') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
    }
}
namespace {
    use think\facade\Db;
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Channels.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/League.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Campaigns.php';
    function config($key) { return 'test_'; }
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Schema.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Personal.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/SixRecommend.php';

    $plugin = new \addon\six_recommend\SixRecommend();
    foreach ([0, 1] as $enabled) {
        Db::$legacyHook = true;
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixRecommend', 'version' => $plugin->info['version'],
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        Db::$homeHook = null;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$legacyHook || Db::$registry !== $expected || Db::$homeHook['status'] !== $enabled) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    if (!Db::$payoutReferenceColumn || Db::$payoutReferenceAlterCount !== 1) {
        throw new RuntimeException('Payout reference column must migrate once across repeated upgrades');
    }
    Db::$official = true;
    Db::$registry['status'] = 0;
    if ($plugin->upgrade() !== true || Db::$legacyHook || Db::$registry['status'] !== 0
        || \addon\six_recommend\service\Personal::enabled()) {
        throw new RuntimeException('Disabled plugin must upgrade after official recommendation takes over');
    }
    try {
        $plugin->install();
        throw new LogicException('Fresh install must reject official recommendation');
    } catch (RuntimeException $e) {
        if (strpos($e->getMessage(), '官方推介计划') === false) throw $e;
    }
    if (Db::$payoutReferenceAlterCount !== 1) throw new RuntimeException("Repeated upgrade altered payout reference again");
    echo "PASS enabled and disabled upgrades preserve configuration and payout reference migration\n";
}
