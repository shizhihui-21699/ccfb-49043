<?php
/**
 * selftest.php — 命令行自检：
 *   php server/bin/selftest.php            生成种子并对所有内置曲线跑三项检验
 *   php server/bin/selftest.php vectors     导出 PHP/JS 同构核对用向量 JSON
 *   php server/bin/selftest.php assert     公式正确性断言
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/Math.php';
require_once __DIR__ . '/../lib/Rating.php';
require_once __DIR__ . '/../lib/Tests.php';
require_once __DIR__ . '/../lib/Seed.php';

$cmd = $argv[1] ?? 'report';

if ($cmd === 'assert') {
    $fail = 0;
    $check = static function (string $name, bool $ok) use (&$fail) {
        echo ($ok ? 'PASS' : 'FAIL') . "  $name\n";
        if (!$ok) {
            $fail++;
        }
    };

    // 临界值表核对（df=19 在 15→1.75 与 20→1.73 间线性插值 = 1.734）
    $check('tCritical(19,0.10) ≈ 1.734', abs(HydroMath::tCritical(19, 0.10) - 1.734) < 0.005);
    $check('tCritical(10,0.10) = 1.81', abs(HydroMath::tCritical(10, 0.10) - 1.81) < 1e-9);
    $check('tCritical(60,0.10) = 1.67', abs(HydroMath::tCritical(60, 0.10) - 1.67) < 1e-9);
    $check('tCritical(999,0.10) 取 60 列 1.67（保守）', abs(HydroMath::tCritical(999, 0.10) - 1.67) < 1e-9);
    $check('tCritical(1e6,0.10) = ∞ 列 1.65', abs(HydroMath::tCritical(1000000, 0.10) - 1.65) < 1e-9);
    $check('normInv(0.875) ≈ 1.150', abs(HydroMath::normInv(0.875) - 1.1509) < 0.002);
    $check('normInv(0.95) ≈ 1.6449', abs(HydroMath::normInv(0.95) - 1.64485) < 0.001);

    // PCHIP 单调性：单调节点插值不得反曲
    $knots = [['h' => 6.0, 'q' => 50.0], ['h' => 7.0, 'q' => 120.0], ['h' => 8.0, 'q' => 260.0], ['h' => 9.0, 'q' => 480.0]];
    $samp = HydroMath::samples($knots, 200);
    $mono = true;
    for ($i = 1; $i < count($samp); $i++) {
        if ($samp[$i]['q'] < $samp[$i - 1]['q'] - 1e-6) {
            $mono = false;
        }
    }
    $check('PCHIP 采样单调不减', $mono);
    $kx = array_column($knots, 'h');
    $ky = array_column($knots, 'q');
    $kd = HydroMath::pchipSlopes($kx, $ky);
    $mid = HydroMath::pchipEval($kx, $ky, $kd, 7.0);
    $check('PCHIP 过节点 (h=7 → q=120)', abs($mid - 120.0) < 1e-6);
    $at8 = HydroMath::pchipEval($kx, $ky, $kd, 8.0);
    $check('PCHIP 过节点 (h=8 → q=260)', abs($at8 - 260.0) < 1e-6);

    // 符号检验公式核对：n=20, k(min)=7 → u=(|7-10|-0.5)/(0.5√20)=2.5/2.236=1.118 <1.15 通过
    $u7 = (abs(7 - 0.5 * 20) - 0.5) / (0.5 * sqrt(20));
    $check('符号 u(k=7,n=20)=1.118 < 1.15', abs($u7 - 1.118) < 0.005 && $u7 < 1.15);
    // k=6 → u=1.566 > 1.15 不通过
    $u6 = (abs(6 - 10) - 0.5) / (0.5 * sqrt(20));
    $check('符号 u(k=6,n=20)=1.566 > 1.15', abs($u6 - 1.566) < 0.005 && $u6 > 1.15);

    // 适线公式核对：n=20, k=1（两段聚类）→ u=(9.5-1-0.5)/(0.5√19)=8/2.179=3.67 >1.64
    $uf = (0.5 * 19 - 1 - 0.5) / (0.5 * sqrt(19));
    $check('适线 u(k=1,n=20)=3.67 > 1.64', abs($uf - 3.671) < 0.01 && $uf > 1.64);
    // k=9（接近期望 9.5）→ u=(9.5-9-0.5)/2.179=0 → 通过
    $uf2 = (0.5 * 19 - 9 - 0.5) / (0.5 * sqrt(19));
    $check('适线 u(k=9,n=20)=0 通过', abs($uf2) < 1e-9);

    echo $fail === 0 ? "\n全部断言通过\n" : "\n有 $fail 条断言失败\n";
    exit($fail === 0 ? 0 : 1);
}

$state = Seed::generate();
$periodPoints = [];
foreach ($state['points'] as $p) {
    $periodPoints[$p['periodId']][] = $p;
}

if ($cmd === 'vectors') {
    // 导出每条曲线的输入点与检验结果，供 Node 侧 math.js 交叉核对
    $out = ['generated' => true, 'curves' => []];
    $pointById = [];
    foreach ($state['points'] as $p) {
        $pointById[$p['id']] = $p;
    }
    foreach ($state['curves'] as $c) {
        $pts = [];
        foreach ($c['pointIds'] as $pid) {
            if (isset($pointById[$pid])) {
                $pts[] = $pointById[$pid];
            }
        }
        $res = Tests::evaluate($c, $pts, $state['meta']['station']['class'], $periodPoints[$c['periodId']] ?? $pts);
        $out['curves'][] = [
            'id' => $c['id'],
            'knots' => $c['knots'],
            'points' => array_map(static fn($p) => ['h' => $p['h'], 'q' => $p['q']], $pts),
            'expected' => [
                'n' => $res['n'],
                'sign' => ['u' => $res['sign']['u'], 'pass' => $res['sign']['pass'], 'nPlus' => $res['sign']['nPlus'], 'nMinus' => $res['sign']['nMinus']],
                'fit' => ['u' => $res['fit']['u'], 'pass' => $res['fit']['pass'], 'changes' => $res['fit']['changes']],
                'dev' => ['t' => $res['dev']['t'], 'tCrit' => $res['dev']['tCrit'], 'pBarPct' => $res['dev']['pBarPct'], 'pass' => $res['dev']['pass']],
                'allPass' => $res['allPass'],
                'rows' => array_map(static fn($r) => ['h' => $r['h'], 'qc' => round($r['qc'], 4), 'pct' => round($r['pct'], 4), 'sign' => $r['sign']], $res['rows']),
                'samples' => Rating::samples($c, 40),
            ],
        ];
    }
    file_put_contents(__DIR__ . '/../../data/vectors.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "wrote data/vectors.json\n";
    exit(0);
}

// report
echo "站点：{$state['meta']['station']['name']}  点数：" . count($state['points']) . "\n";
foreach ($state['periods'] as $p) {
    $cnt = count(array_filter($state['points'], static fn($x) => $x['periodId'] === $p['id']));
    echo "分期 {$p['index']} {$p['id']} {$p['name']}  点数=$cnt\n";
}
$pointById = [];
foreach ($state['points'] as $p) {
    $pointById[$p['id']] = $p;
}
foreach ($state['curves'] as $c) {
    $pts = [];
    foreach ($c['pointIds'] as $pid) {
        if (isset($pointById[$pid])) {
            $pts[] = $pointById[$pid];
        }
    }
    $res = Tests::evaluate($c, $pts, $state['meta']['station']['class'], $periodPoints[$c['periodId']] ?? $pts);
    echo "\n── 曲线 {$c['id']} 「{$c['name']}」 归属点 n={$res['n']} 节点=" . count($c['knots']) . "\n";
    echo "  符号检验: n+={$res['sign']['nPlus']} n-={$res['sign']['nMinus']} n0={$res['sign']['nZero']} u={$res['sign']['u']} 临界1.15 → {$res['sign']['verdict']} " . ($res['sign']['pass'] ? '✅' : '❌') . "\n";
    echo "  适线检验: 符号序列长度={$res['fit']['seqLen']} 变换k={$res['fit']['changes']} 期望≈{$res['fit']['expected']} u={$res['fit']['u']} 临界1.64 needTest=" . ($res['fit']['needTest'] ? '是' : '否') . " → {$res['fit']['verdict']} " . ($res['fit']['pass'] ? '✅' : '❌') . "\n";
    echo "  偏离数值: p̄={$res['dev']['pBarPct']}% s={$res['dev']['sdPct']}% t={$res['dev']['t']} tcrit={$res['dev']['tCrit']}(df={$res['dev']['df']}) → {$res['dev']['verdict']} " . ($res['dev']['pass'] ? '✅' : '❌') . "\n";
    echo "  精度指标: 系统误差={$res['metrics']['sysPct']}% (限{$res['metrics']['sysLimitPct']})  Se={$res['metrics']['sePct']}% 随机不确定度≈{$res['metrics']['randPct']}% (限{$res['metrics']['randLimitPct']})\n";
    echo "  绳套诊断: suspected=" . ($res['loop']['suspected'] ? '是' : '否') . " 平均涨落分离={$res['loop']['meanSepPct']}% 共存箱={$res['loop']['bandsWithBoth']} 同向={$res['loop']['consistent']}\n";
    echo "  外延: 实测H[{$res['extension']['hMin']}, {$res['extension']['hMax']}] 变幅={$res['extension']['range']} 30%上限={$res['extension']['cap30']}m\n";
    echo "  >>> 三关总判: " . ($res['allPass'] ? '全部通过 ✅' : '未全部通过 ❌') . "\n";
    // 打印符号序列便于调参
    echo "  H序符号: " . implode('', array_map(static fn($s) => $s > 0 ? '+' : '-', $res['fit']['seq'])) . "\n";
}
