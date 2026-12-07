<?php
/**
 * Math.php — 定线工具用到的数值计算
 *
 * 1. 单调三次插值 (PCHIP, Fritsch–Carlson 1980)：
 *    水位流量关系线要求随水位单调递增、不能反曲，PCHIP 在节点单调时
 *    保证插值结果单调，且比普通三次样条更少过冲。
 * 2. 规范临界值表 (SL 247-1999 表2.4.1-1 / 表2.4.1-2，
 *    SL/T 247-2020 §5.4.1 沿用同一套检验)。
 */

declare(strict_types=1);

final class HydroMath
{
    /**
     * 计算 PCHIP 节点导数。
     *
     * @param float[] $x 严格递增的自变量（水位 H）
     * @param float[] $y 与 x 等长的因变量（流量 Q）
     * @return float[] 每个节点处的导数 dq/dh
     */
    public static function pchipSlopes(array $x, array $y): array
    {
        $n = count($x);
        $d = array_fill(0, $n, 0.0);
        if ($n < 2) {
            return $d;
        }
        $h = [];
        $delta = [];
        for ($i = 0; $i < $n - 1; $i++) {
            $h[$i] = $x[$i + 1] - $x[$i];
            $delta[$i] = $h[$i] == 0.0 ? 0.0 : ($y[$i + 1] - $y[$i]) / $h[$i];
        }

        // 端点：单侧三点估计（带单调性保护）
        $d[0] = self::endpointDerivative($h[0], $h[1] ?? $h[0], $delta[0], $delta[1] ?? $delta[0]);
        $d[$n - 1] = self::endpointDerivative(
            $h[$n - 2],
            $h[$n - 3] ?? $h[$n - 2],
            $delta[$n - 2],
            $delta[$n - 3] ?? $delta[$n - 2],
            true
        );

        for ($i = 1; $i < $n - 1; $i++) {
            if ($delta[$i - 1] == 0.0 || $delta[$i] == 0.0 || sign($delta[$i - 1]) != sign($delta[$i])) {
                // 相邻割线异号或为零 → 极值点，导数置 0（保证不过冲）
                $d[$i] = 0.0;
                continue;
            }
            $w1 = 2.0 * $h[$i] + $h[$i - 1];
            $w2 = $h[$i] + 2.0 * $h[$i - 1];
            // 加权调和平均
            $d[$i] = ($w1 + $w2) / ($w1 / $delta[$i - 1] + $w2 / $delta[$i]);

            // Fritsch–Carlson 单调性限幅：tau = 3 / sqrt(alpha^2 + beta^2)
            $alpha = $d[$i] / $delta[$i - 1];
            $beta = $d[$i] / $delta[$i];
            $tau = 3.0 / sqrt($alpha * $alpha + $beta * $beta + 1e-30);
            if ($tau < 1.0) {
                $d[$i] *= $tau;
            }
        }
        return $d;
    }

    private static function endpointDerivative(float $hNear, float $hFar, float $dNear, float $dFar, bool $right = false): float
    {
        // 三点单侧导数
        $d = ((2 * $hNear + $hFar) * $dNear - $hNear * $dFar) / ($hNear + $hFar + 1e-12);
        if ($dNear == 0.0) {
            return 0.0;
        }
        // 端点单调性保护：与最近割线同号，且不超过 3 倍
        if (sign($d) != sign($dNear)) {
            $d = 0.0;
        } elseif (abs($d) > 3.0 * abs($dNear)) {
            $d = 3.0 * $dNear;
        }
        return $d;
    }

    /**
     * PCHIP 求值；超出节点范围时按端点导数线性外推。
     */
    public static function pchipEval(array $x, array $y, array $d, float $xx): float
    {
        $n = count($x);
        if ($n === 0) {
            return 0.0;
        }
        if ($n === 1) {
            return $y[0];
        }
        if ($xx <= $x[0]) {
            return $y[0] + $d[0] * ($xx - $x[0]);
        }
        if ($xx >= $x[$n - 1]) {
            return $y[$n - 1] + $d[$n - 1] * ($xx - $x[$n - 1]);
        }
        $i = 0;
        while ($i < $n - 2 && $xx > $x[$i + 1]) {
            $i++;
        }
        $h = $x[$i + 1] - $x[$i];
        $t = ($xx - $x[$i]) / $h;
        $t2 = $t * $t;
        $t3 = $t2 * $t;
        // Hermite 基函数
        $h00 = 2 * $t3 - 3 * $t2 + 1;
        $h10 = $t3 - 2 * $t2 + $t;
        $h01 = -2 * $t3 + 3 * $t2;
        $h11 = $t3 - $t2;
        return $h00 * $y[$i] + $h10 * $h * $d[$i] + $h01 * $y[$i + 1] + $h11 * $h * $d[$i + 1];
    }

    /**
     * 生成曲线采样点（用于绘图 path）。
     *
     * @param array $knots [['h'=>float,'q'=>float], ...]
     * @param int   $steps 采样段数（按节点间总数）
     * @return array<int,array{h:float,q:float}>
     */
    public static function samples(array $knots, int $steps = 260): array
    {
        $knots = self::sortedKnots($knots);
        $n = count($knots);
        if ($n === 0) {
            return [];
        }
        if ($n === 1) {
            return [['h' => $knots[0]['h'], 'q' => $knots[0]['q']]];
        }
        $x = array_column($knots, 'h');
        $y = array_column($knots, 'q');
        $d = self::pchipSlopes($x, $y);
        $h0 = $x[0];
        $h1 = $x[$n - 1];
        $out = [];
        for ($i = 0; $i <= $steps; $i++) {
            $h = $h0 + ($h1 - $h0) * $i / $steps;
            $out[] = ['h' => $h, 'q' => self::pchipEval($x, $y, $d, $h)];
        }
        return $out;
    }

    /**
     * 按 h 升序整理节点，并保证 h 严格递增、q 为正。
     */
    public static function sortedKnots(array $knots): array
    {
        $ks = array_map(static fn($k) => [
            'h' => (float) $k['h'],
            'q' => (float) $k['q'],
            'ext' => !empty($k['ext']),
        ], $knots);
        usort($ks, static fn($a, $b) => $a['h'] <=> $b['h']);
        $clean = [];
        foreach ($ks as $k) {
            if ($k['q'] <= 0) {
                $k['q'] = 1.0;
            }
            if ($clean && $k['h'] <= end($clean)['h'] + 1e-9) {
                // 同水位节点：保留 q 较大者？不应出现；合并为后者
                $clean[count($clean) - 1]['q'] = max($clean[count($clean) - 1]['q'], $k['q']);
                continue;
            }
            $clean[] = $k;
        }
        return $clean;
    }

    /**
     * 规范表2.4.1-2 临界值 t_{1-α/2}（双尾）。
     * 行键为自由度 k=n-1（'inf' 表示 ∞）；列键为显著性水平 α 的字符串。
     */
    private const T_TABLE = [
        6    => ['0.05' => 2.45, '0.10' => 1.94, '0.20' => 1.44, '0.30' => 1.13],
        8    => ['0.05' => 2.31, '0.10' => 1.86, '0.20' => 1.40, '0.30' => 1.11],
        10   => ['0.05' => 2.23, '0.10' => 1.81, '0.20' => 1.37, '0.30' => 1.09],
        15   => ['0.05' => 2.13, '0.10' => 1.75, '0.20' => 1.34, '0.30' => 1.07],
        20   => ['0.05' => 2.09, '0.10' => 1.73, '0.20' => 1.33, '0.30' => 1.06],
        30   => ['0.05' => 2.04, '0.10' => 1.70, '0.20' => 1.31, '0.30' => 1.05],
        60   => ['0.05' => 2.00, '0.10' => 1.67, '0.20' => 1.30, '0.30' => 1.04],
        'inf' => ['0.05' => 1.96, '0.10' => 1.65, '0.20' => 1.28, '0.30' => 1.04],
    ];

    /**
     * 查 t 临界值；自由度落在表列之间时线性插值，超出范围取端点。
     */
    public static function tCritical(float $df, float $alpha = 0.10): float
    {
        $ak = match (true) {
            abs($alpha - 0.05) < 1e-9 => '0.05',
            abs($alpha - 0.10) < 1e-9 => '0.10',
            abs($alpha - 0.20) < 1e-9 => '0.20',
            abs($alpha - 0.30) < 1e-9 => '0.30',
            default => '0.10',
        };
        $cols = [6, 8, 10, 15, 20, 30, 60];
        if ($df <= $cols[0]) {
            return self::T_TABLE[6][$ak];
        }
        if ($df >= 60) {
            // 60 与 ∞ 之间向 ∞ 收敛；df≥60 直接用 60 行（n 很大时与 ∞ 差≤0.02）
            return $df >= 1000 ? self::T_TABLE['inf'][$ak] : self::T_TABLE[60][$ak];
        }
        for ($i = 0; $i < count($cols) - 1; $i++) {
            if ($df >= $cols[$i] && $df <= $cols[$i + 1]) {
                $lo = $cols[$i];
                $hi = $cols[$i + 1];
                $vLo = self::T_TABLE[$lo][$ak];
                $vHi = self::T_TABLE[$hi][$ak];
                $t = ($df - $lo) / ($hi - $lo);
                return $vLo + ($vHi - $vLo) * $t;
            }
        }
        return self::T_TABLE[60][$ak];
    }

    /**
     * 正态分位数（用于诊断展示，Acklam 近似，精度 ~1e-9）。
     */
    public static function normInv(float $p): float
    {
        if ($p <= 0.0) {
            return -INF;
        }
        if ($p >= 1.0) {
            return INF;
        }
        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02, 1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02, 6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00, -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00, 3.754408661907416e+00];
        $plow = 0.02425;
        $phigh = 1 - $plow;
        if ($p < $plow) {
            $q = sqrt(-2 * log($p));
            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }
        if ($p <= $phigh) {
            $q = $p - 0.5;
            $r = $q * $q;
            return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
                / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
        }
        $q = sqrt(-2 * log(1 - $p));
        return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
            / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
    }
}

if (!function_exists('sign')) {
    function sign(float $v): int
    {
        return ($v > 0.0) - ($v < 0.0);
    }
}

if (!function_exists('imul32')) {
    /**
     * 模拟 JS Math.imul：返回两个整数乘积的低 32 位（无符号表示，0..2^32-1）。
     * 用 16 位分解避免 64 位浮点/整型溢出问题。
     */
    function imul32(int $a, int $b): int
    {
        $a &= 0xFFFFFFFF;
        $b &= 0xFFFFFFFF;
        $aLo = $a & 0xFFFF;
        $aHi = $a >> 16;
        $bLo = $b & 0xFFFF;
        $bHi = $b >> 16;
        $lo = $aLo * $bLo;
        $mid = $aLo * $bHi + $aHi * $bLo;
        return (($lo & 0xFFFFFFFF) + (($mid & 0xFFFF) << 16)) & 0xFFFFFFFF;
    }
}
