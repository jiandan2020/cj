<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$db = sys_get_temp_dir() . '/score-query-import-test-' . getmypid() . '.sqlite';
@unlink($db);
putenv('SCORE_DB=' . $db);
putenv('SCORE_SKIP_SEED=1');

require $root . '/src/bootstrap.php';
require $root . '/src/Scoreboard.php';

function assert_true(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, $label . PHP_EOL);
        exit(1);
    }
}

// 自定义字段在 CSV 导入后保留
Scoreboard::saveQueryField(0, 'id_suffix', '证件后四位', true, true);
Scoreboard::save(0, '26010001', '甲', [['subject' => '语文', 'score' => 90.0]], ['id_suffix' => '1234']);
Scoreboard::importCsv("26010001,甲,语文,95\n");
$pdo = app_pdo();
$value = $pdo->query('SELECT value FROM candidate_field_values')->fetchColumn();
assert_true($value === '1234', 'csv import cleared custom field');
$score = $pdo->query('SELECT score FROM scores')->fetchColumn();
assert_true((float) $score === 95.0, 'csv import did not update score');

// 整批导入失败整体回滚
try {
    Scoreboard::importCsv("26010002,乙,语文,80\n26010001,别人,语文,70\n");
    assert_true(false, 'conflicting import should fail');
} catch (InvalidArgumentException) {
}
$count = (int) $pdo->query("SELECT COUNT(*) FROM candidates WHERE ticket_no = '26010002'")->fetchColumn();
assert_true($count === 0, 'failed batch import was partially committed');

// 浮点总分相同应并列
Scoreboard::save(0, '26010003', '丙', [
    ['subject' => '语文', 'score' => 0.1],
    ['subject' => '数学', 'score' => 0.2],
], ['id_suffix' => '5678']);
Scoreboard::save(0, '26010004', '丁', [
    ['subject' => '语文', 'score' => 0.3],
], ['id_suffix' => '9012']);
$rankC = Scoreboard::lookup('26010003', '丙', ['id_suffix' => '5678'])['total_rank'];
$rankD = Scoreboard::lookup('26010004', '丁', ['id_suffix' => '9012'])['total_rank'];
assert_true($rankC === $rankD, 'equal totals did not tie');

// 限流达到上限后拒绝，窗口过期后放行
assert_true(rate_limit_allows('test', 2, 60), 'first hit should pass');
assert_true(rate_limit_allows('test', 2, 60), 'second hit should pass');
assert_true(!rate_limit_allows('test', 2, 60), 'third hit should be limited');
$pdo->exec('UPDATE rate_limits SET window_started = window_started - 120');
assert_true(rate_limit_allows('test', 2, 60), 'expired window should pass');

echo "ok\n";
