<?php
/**
 * tune.php — 调参实验台（不参与应用运行）：
 * 用同一套确定性种子数据，比较不同自动定线/初始线策略下三项检验的结果。
 * 用法：php tools/tune.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../server/lib/Math.php';
require_once __DIR__ . '/../server/lib/Rating.php';
require_once __DIR__ . '/../server/lib/Tests.php';
require_once __DIR__ . '/../server/lib/Seed.php';

$state = Seed::generate();
$byId = [];
foreach ($state['points'] as $p) {
    $byId[$p['id']] = $p;
}
$curveById = [];
foreach ($state['curves'] as $c) {
    $curveById[$c['id']] = $c;
}

function ptsOf(array $state, array $byId, array $c): array
{
    $out = [];
    foreach ($c['pointIds'] as $id) {
        if (isset($byId[$id])) {
            $out[] = $byId[$id];
        }
    }
    return $out;
}

function show(string $label, array $curve, array $pts, string $class = 'II'): void
{
    $r = Tests::evaluate($curve, $pts, $class);
    printf(
        "%-28s n=%2d | 符号 u=%6s %s | 适线 u=%7s k=%2d %s | 偏离 t=%7s tc=%5s pbar=%6s%% %s | all=%s\n",
        $label,
        $r['n'],
        (string) $r['sign']['u'],
        $r['sign']['pass'] ? 'P' : 'F',
        (string) $r['fit']['u'],
        $r['fit']['changes'],
        $r['fit']['pass'] ? 'P' : 'F',
        (string) $r['dev']['t'],
        (string) $r['dev']['tCrit'],
        (string) $r['dev']['pBarPct'],
        $r['dev']['pass'] ? 'P' : 'F',
        $r['allPass'] ? 'PASS' : 'FAIL'
    );
}

// 1) 现有种子曲线
foreach ($state['curves'] as $c) {
    show('seed:' . $c['id'], $c, ptsOf($state, $byId, $c));
}

$p1All = array_values(array_filter($state['points'], fn($p) => $p['periodId'] === 'p1'));
$p2Rise = array_values(array_filter($state['points'], fn($p) => $p['periodId'] === 'p2' && in_array($p['phase'], ['rising', 'peak'], true)));
$p2Fall = array_values(array_filter($state['points'], fn($p) => $p['periodId'] === 'p2' && in_array($p['phase'], ['falling', 'steady'], true)));
$p1Rise = array_values(array_filter($state['points'], fn($p) => $p['periodId'] === 'p1' && in_array($p['phase'], ['rising', 'peak'], true)));
$p1Fall = array_values(array_filter($state['points'], fn($p) => $p['periodId'] === 'p1' && in_array($p['phase'], ['falling', 'steady'], true)));

// 2) 粗略直线弦（最小二乘 Q=a+bH）作为“最初手描线”候选
function linearChord(array $pts): array
{
    $n = count($pts);
    $sh = $sq = $shh = $shq = 0.0;
    foreach ($pts as $p) {
        $h = $p['h']; $q = $p['q'];
        $sh += $h; $sq += $q; $shh += $h * $h; $shq += $h * $q;
    }
    $b = ($n * $shq - $sh * $sq) / ($n * $shh - $sh * $sh);
    $a = ($sq - $b * $sh) / $n;
    $hLo = min(array_column($pts, 'h'));
    $hHi = max(array_column($pts, 'h'));
    $knots = [];
    for ($i = 0; $i < 5; $i++) {
        $h = $hLo + ($hHi - $hLo) * $i / 4;
        $knots[] = ['h' => round($h, 3), 'q' => round($a + $b * $h, 2)];
    }
    return $knots;
}

$chord = linearChord($p1All);
show('P1 直线弦(候选初线)', ['knots' => $chord], $p1All);

// 3) 改进 autofit 变体：中位数 H + 中位数 Q 分箱
function autofitMedMed(array $points, int $bins = 8): array
{
    $pts = $points;
    usort($pts, fn($a, $b) => $a['h'] <=> $b['h']);
    $n = count($pts);
    $per = (int) ceil($n / $bins);
    $raw = [];
    for ($i = 0; $i < $n; $i += $per) {
        $g = array_slice($pts, $i, $per);
        $hs = array_column($g, 'h');
        $qs = array_column($g, 'q');
        sort($hs); sort($qs);
        $m = intdiv(count($g), 2);
        $hMed = count($g) % 2 ? $hs[$m] : ($hs[$m - 1] + $hs[$m]) / 2;
        $qMed = count($g) % 2 ? $qs[$m] : ($qs[$m - 1] + $qs[$m]) / 2;
        $raw[] = ['h' => $hMed, 'q' => $qMed];
    }
    return Rating::pavaIncreasing($raw);
}

foreach (['p1All' => $p1All, 'p1Rise' => $p1Rise, 'p1Fall' => $p1Fall, 'p2Rise' => $p2Rise, 'p2Fall' => $p2Fall] as $name => $pts) {
    foreach ([6, 8, 10] as $b) {
        $k = autofitMedMed($pts, $b);
        show("medmed bins=$b $name", ['knots' => $k], $pts);
    }
    $k0 = Rating::autofitKnots($pts);
    show("current autofit $name", ['knots' => $k0], $pts);
}

// 4) 对 p2Rise 的 current autofit 加外延后的影响
$k = Rating::autofitKnots($p2Rise);
$c = Rating::withExtension(['knots' => $k], 9.32, 0.85);
show('p2Rise current+ext0.85', $c, $p2Rise);
$c2 = Rating::withExtension(['knots' => autofitMedMed($p2Rise, 8)], 9.32, 0.85);
show('p2Rise medmed8+ext', $c2, $p2Rise);

// 5) 直线弦在各分支上的表现（若用户在分支上用粗糙线）
show('P2rise 直线弦', ['knots' => linearChord($p2Rise)], $p2Rise);
