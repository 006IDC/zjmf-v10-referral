<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        public static $official = false;
        private $table;
        private $filters = [];
        public static function name($table)
        {
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function value($field)
        {
            if ($this->table === 'plugin' && ($this->filters['name'] ?? '') === 'IdcsmartRecommend') {
                return self::$official ? 9 : null;
            }
            if ($field === 'version') throw new \RuntimeException('Current schema upgrade should not read old version numbers');
            if ($this->table !== 'plugin' || $this->filters['name'] !== self::$registry['name']) return null;
            return self::$registry[$field];
        }
        public function getTable() { return 'test_' . $this->table; }
        public static function execute($sql, $params = [])
        {
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_recommend') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return 'test_'; }
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Schema.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/service/Personal.php';
    require __DIR__ . '/../public/plugins/addon/six_recommend/SixRecommend.php';

    $plugin = new \addon\six_recommend\SixRecommend();
    foreach ([0, 1] as $enabled) {
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixRecommend', 'version' => $plugin->info['version'],
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    Db::$official = true;
    Db::$registry['status'] = 0;
    if ($plugin->upgrade() !== true || Db::$registry['status'] !== 0
        || \addon\six_recommend\service\Personal::enabled()) {
        throw new RuntimeException('Disabled plugin must upgrade after official recommendation takes over');
    }
    try {
        $plugin->install();
        throw new LogicException('Fresh install must reject official recommendation');
    } catch (RuntimeException $e) {
        if (strpos($e->getMessage(), '官方推介计划') === false) throw $e;
    }
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}
