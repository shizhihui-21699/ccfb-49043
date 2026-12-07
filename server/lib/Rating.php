<?php
/**
 * Rating.php — 水位流量关系线（定线）领域逻辑
 *
 * 曲线用一组按水位 H 升序的节点 (h, q) 表示，节点间用 PCHIP 单调光滑连接。
 * 自动定线采用“分箱取中数 + 保单调”的点群中心法（手工定线时通过点群中心、
 * 左右点数大致相等的计算机化版本）；另提供对数幂函数最小二乘拟合法，
 * 用于生成示例数据中的“粗略单一线”对照。
 */

declare(strict_types=1);

require_once __DIR__ . '/Math.php';

final class Rating
{
    /**
     * 由节点构造求值器所需的 x/y/d。
     *
     * @return array{x:float[],y:float[],d:float[],knots:array}
     */
    public static function build(array $curve): array
    {
        $knots = HydroMath::sortedKnots($curve['knots'] ?? []);
        $x = array_column($knots, 'h');
        $y = array_column($knots, 'q');
        $d = HydroMath::pchipSlopes($x, $y);
        return ['x' => $x, 'y' => $y, 'd' => $d, 'knots' => $knots];
    }

    /**
     * 曲线上某水位对应的流量。
     */
    public static function qAtH(array $curveOrBuilt, float $h): float
    {
        $b = isset($curveOrBuilt['x']) ? $curveOrBuilt : self::build($curveOrBuilt);
        return HydroMath::pchipEval($b['x'], $b['y'], $b['d'], $h);
    }

    /**
     * 曲线采样（绘图用），返回 [{h,q}]。
     */
    public static function samples(array $curve, int $steps = 260): array
    {
        return HydroMath::samples($curve['knots'] ?? [], $steps);
    }

    /**
     * 给定测点，计算每个点对曲线的偏离。
     *
     * @param array $points 测点 [{id,h,q,...}]
     * @return array<int,array{id:mixed,h:float,q:float,qc:float,p:float,pct:float,sign:int}>
     */
    public static function residuals(array $curve, array $points): array
    {
        $b = self::build($curve);
        $rows = [];
        foreach ($points as $p) {
            $h = (float) $p['h'];
            $q = (float) $p['q'];
            $qc = HydroMath::pchipEval($b['x'], $b['y'], $b['d'], $h);
            if ($qc <= 0.0) {
                $qc = 1e-6;
            }
            $pRel = ($q - $qc) / $qc;                 // 相对偏离（小数），规范 p_i
            $eps = 1e-9;
            $sgn = abs($q - $qc) < $eps * max(1.0, $qc) ? 0 : sign($q - $qc);
            $rows[] = [
                'id' => $p['id'] ?? null,
                't' => $p['t'] ?? '',
                'phase' => $p['phase'] ?? '',
                'h' => $h,
                'q' => $q,
                'qc' => $qc,
                'p' => $pRel,
                'pct' => $pRel * 100.0,
                'sign' => $sgn,
            ];
        }
        // 按水位由低至高排序（适线检验要求），同水位保持原顺序
        usort($rows, static function ($a, $b) {
            if ($a['h'] == $b['h']) {
                return 0;
            }
            return $a['h'] <=> $b['h'];
        });
        return $rows;
    }

    /**
     * 自动定线：按水位排序后等频分 6 箱（小样本相应减少），
     * 箱内取水位中位数与流量中位数作为控制节点（点群中心法），
     * 再用 PAVA 保单调，得到一条不过冲、不反曲的光滑控制线。
     * 经种子数据（含绳套/噪声）核对，各分支曲线三检均有裕度通过。
     *
     * @param array $points
     * @return array<int,array{h:float,q:float}>
     */
    public static function autofitKnots(array $points): array
    {
        $pts = [];
        foreach ($points as $p) {
            $h = (float) $p['h'];
            $q = (float) $p['q'];
            if ($h > 0 && $q > 0) {
                $pts[] = ['h' => $h, 'q' => $q];
            }
        }
        usort($pts, static fn($a, $b) => $a['h'] <=> $b['h']);
        $n = count($pts);
        if ($n === 0) {
            return [];
        }
        if ($n <= 3) {
            return array_map(static fn($p) => ['h' => round($p['h'], 3), 'q' => round($p['q'], 2)], $pts);
        }

        // 大样本固定 6 箱（每箱约 4~10 点，中位数稳健）；小样本每箱约 2 点
        $bins = $n >= 12 ? 6 : max(2, (int) round($n / 2));
        $per = (int) ceil($n / $bins);

        $raw = [];
        for ($i = 0; $i < $n; $i += $per) {
            $group = array_slice($pts, $i, $per);
            $hs = array_column($group, 'h');
            $qs = array_column($group, 'q');
            sort($hs);
            sort($qs);
            $mid = intdiv(count($group), 2);
            $hMed = count($group) % 2 === 1 ? $hs[$mid] : ($hs[$mid - 1] + $hs[$mid]) / 2.0;
            $qMed = count($group) % 2 === 1 ? $qs[$mid] : ($qs[$mid - 1] + $qs[$mid]) / 2.0;
            $raw[] = ['h' => $hMed, 'q' => $qMed];
        }

        // PAVA：保证 q 随 h 单调不减（额定曲线不反曲）
        $knots = self::pavaIncreasing($raw);

        return array_map(static fn($k) => ['h' => round($k['h'], 3), 'q' => round(max(1.0, $k['q']), 2)], $knots);
    }

    /**
     * 最小二乘直线弦 Q = a + bH（仅用于构造“最初试描的粗糙线”对照，
     * 实际定线不应使用直线，因为水位流量关系通常为上凹曲线）。
     */
    public static function linearChordKnots(array $points, int $segments = 5): array
    {
        $pts = [];
        foreach ($points as $p) {
            $h = (float) $p['h'];
            $q = (float) $p['q'];
            if ($h > 0 && $q > 0) {
                $pts[] = [$h, $q];
            }
        }
        $n = count($pts);
        if ($n < 2) {
            return [];
        }
        $sh = $sq = $shh = $shq = 0.0;
        foreach ($pts as [$h, $q]) {
            $sh += $h;
            $sq += $q;
            $shh += $h * $h;
            $shq += $h * $q;
        }
        $den = $n * $shh - $sh * $sh;
        $b = abs($den) < 1e-12 ? 1.0 : ($n * $shq - $sh * $sq) / $den;
        $a = ($sq - $b * $sh) / $n;
        $hLo = min(array_column($pts, 0));
        $hHi = max(array_column($pts, 0));
        $qMin = min(array_column($pts, 1));
        // 直线在低水端截距可能为负；以最小实测流量的 15% 为下限，避免出现 q≈0 的假节点
        $qFloor = max(1.0, $qMin * 0.15);
        $knots = [];
        for ($i = 0; $i < $segments; $i++) {
            $h = $hLo + ($hHi - $hLo) * $i / max(1, $segments - 1);
            $q = max($qFloor, $a + $b * $h);
            $knots[] = ['h' => round($h, 3), 'q' => round($q, 2)];
        }
        return $knots;
    }

    /**
     * 保序回归（PAVA，递增），权重均等。
     */
    public static function pavaIncreasing(array $knots): array
    {
        $blocks = [];
        foreach ($knots as $k) {
            $blocks[] = ['h' => $k['h'], 'q' => $k['q'], 'n' => 1, 'hSum' => $k['h'], 'qSum' => $k['q']];
            while (count($blocks) >= 2) {
                $b = count($blocks) - 1;
                if ($blocks[$b - 1]['q'] <= $blocks[$b]['q'] + 1e-9) {
                    break;
                }
                // 合并相邻违例块，q 取加权均值、h 取加权均值
                $a = $blocks[$b - 1];
                $c = $blocks[$b];
                $merged = [
                    'h' => ($a['hSum'] + $c['hSum']) / ($a['n'] + $c['n']),
                    'q' => ($a['qSum'] + $c['qSum']) / ($a['n'] + $c['n']),
                    'n' => $a['n'] + $c['n'],
                    'hSum' => $a['hSum'] + $c['hSum'],
                    'qSum' => $a['qSum'] + $c['qSum'],
                ];
                array_splice($blocks, $b - 1, 2, [$merged]);
            }
        }
        return array_map(static fn($b) => ['h' => $b['h'], 'q' => $b['q']], $blocks);
    }

    /**
     * 对数幂函数拟合 Q = a (H - h0)^b。
     * 在 h0 候选网格上做 log 线性最小二乘，按相对残差平方和选最优 h0。
     * 返回覆盖测点水位范围的 5 个节点（供“粗略单一线”对照与种子数据使用）。
     *
     * @return array{knots:array,model:array{a:float,b:float,h0:float}}
     */
    public static function fitPower(array $points): array
    {
        $pts = [];
        foreach ($points as $p) {
            $h = (float) $p['h'];
            $q = (float) $p['q'];
            if ($h > 0 && $q > 0) {
                $pts[] = [$h, $q];
            }
        }
        usort($pts, static fn($a, $b) => $a[0] <=> $b[0]);
        $hMin = $pts[0][0];
        $best = null;
        for ($step = 0; $step <= 400; $step++) {
            $h0 = $hMin - 0.02 - $step * 0.02; // 向下搜索最多 8m
            $xs = [];
            $ys = [];
            foreach ($pts as [$h, $q]) {
                $z = $h - $h0;
                if ($z <= 0.05) {
                    continue;
                }
                $xs[] = log($z);
                $ys[] = log($q);
            }
            $m = count($xs);
            if ($m < 3) {
                continue;
            }
            $sx = array_sum($xs);
            $sy = array_sum($ys);
            $sxx = 0.0;
            $sxy = 0.0;
            for ($i = 0; $i < $m; $i++) {
                $sxx += $xs[$i] * $xs[$i];
                $sxy += $xs[$i] * $ys[$i];
            }
            $den = $m * $sxx - $sx * $sx;
            if (abs($den) < 1e-12) {
                continue;
            }
            $b = ($m * $sxy - $sx * $sy) / $den;
            $lnA = ($sy - $b * $sx) / $m;
            $a = exp($lnA);
            // 相对残差平方和（流量尺度）
            $sse = 0.0;
            foreach ($pts as [$h, $q]) {
                $qc = $a * pow(max(0.05, $h - $h0), $b);
                $r = ($q - $qc) / max(1e-9, $q);
                $sse += $r * $r;
            }
            if ($best === null || $sse < $best['sse']) {
                $best = ['h0' => $h0, 'a' => $a, 'b' => $b, 'sse' => $sse];
            }
        }
        if ($best === null) {
            // 退化：线性
            $best = ['h0' => $hMin - 1.0, 'a' => 1.0, 'b' => 1.0, 'sse' => 0.0];
        }
        [$hLo, $hHi] = [$pts[0][0], $pts[count($pts) - 1][0]];
        $knots = [];
        for ($i = 0; $i < 6; $i++) {
            $h = $hLo + ($hHi - $hLo) * $i / 5;
            $q = $best['a'] * pow(max(0.05, $h - $best['h0']), $best['b']);
            $knots[] = ['h' => round($h, 3), 'q' => round($q, 2)];
        }
        return ['knots' => $knots, 'model' => ['a' => $best['a'], 'b' => $best['b'], 'h0' => $best['h0']]];
    }

    /**
     * 高水外延：在节点末尾追加（或替换）一个外延端节点。
     * 长度 extraM 为超出“本线测点最高水位”的米数；
     * 外延流量沿顶端段割线趋势顺势外推（可由用户拖动修正）。
     *
     * @param array $curve   曲线（节点中 ext=true 的旧外延节点会被移除重建）
     * @param float $hMeasMax 本线实测点最高水位
     * @param float $extraM   外延水位幅度（m），0 表示不外延
     * @return array 新曲线数组（不修改入参）
     */
    public static function withExtension(array $curve, float $hMeasMax, float $extraM): array
    {
        $knots = HydroMath::sortedKnots($curve['knots'] ?? []);
        // 移除旧的外延节点
        $base = array_values(array_filter($knots, static fn($k) => empty($k['ext'])));
        $curve['knots'] = $base;
        $curve['extExtra'] = round(max(0.0, $extraM), 3);
        $curve['extHMeasMax'] = round($hMeasMax, 3);
        if ($extraM <= 1e-6 || count($base) < 2) {
            return $curve;
        }
        $top = $base[count($base) - 1];
        $prev = $base[count($base) - 2];
        $slope = ($top['q'] - $prev['q']) / max(1e-9, $top['h'] - $prev['h']);
        $hExt = $hMeasMax + $extraM;
        // 若最高控制节点本身已高于实测最高水位，从该节点起算
        $hRef = max($top['h'], $hMeasMax);
        $qExt = $top['q'] + $slope * ($hExt - $top['h']);
        if ($hRef > $top['h'] + 1e-9) {
            $qExt = $top['q'] + $slope * ($hExt - $top['h']);
        }
        $qExt = max($top['q'] * 1.01, $qExt);
        $curve['knots'][] = ['h' => round($hExt, 3), 'q' => round($qExt, 2), 'ext' => true];
        return $curve;
    }

    /**
     * 规范允许的高水外延幅度上限（米）：实测流量所占水位变幅的 30%。
     */
    public static function extensionCap(array $points): array
    {
        $hs = array_map(static fn($p) => (float) $p['h'], $points);
        if (!$hs) {
            return ['hMin' => 0.0, 'hMax' => 0.0, 'range' => 0.0, 'cap30' => 0.0];
        }
        $hMin = min($hs);
        $hMax = max($hs);
        $range = $hMax - $hMin;
        return ['hMin' => $hMin, 'hMax' => $hMax, 'range' => $range, 'cap30' => 0.30 * $range];
    }
}
