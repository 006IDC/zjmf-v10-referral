<?php
// Guard the MySQL 5.7 outer-reference failure in both the leaderboard and the member overview.
$sql = file_get_contents(__DIR__ . '/../public/plugins/addon/six_recommend/service/League.php');
if (preg_match('/JOIN \$refund hf ON [^\n]*\bo\.pay_time/', $sql)
    || strpos($sql, 'WHERE rr.order_id=o.id AND hf.create_time>=o.pay_time AND part.host_id>0') === false) {
    throw new RuntimeException('Preserve the correlated refund time condition in WHERE');
}
echo "PASS MySQL 5.7 correlated refund predicate\n";
