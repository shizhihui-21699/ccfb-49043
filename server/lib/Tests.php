<?php
/**
 * Tests.php — 水位流量关系曲线三项检验（SL 247-1999 §2.4.1 / SL/T 247-2020 §5.4.1，
 * 公式与临界值表与 T/HBSL 时序型水文定线技术规程 附录C 一致）
 *
 *   符号检验   α=0.25  u = (|k - 0.5n| - 0.5) / (0.5√n)，u < u_{1-α/2}=1.15 通过
 *   适线检验   α=0.05  按水位由低到高排列偏离符号，统计相邻符号变换次数 k：
 *                       u = (0.5(n-1) - k - 0.5) / (0.5√(n-1))，u < u_{1-α}=1.64 通过
 *                       （k ≥ 0.5(n-1) 时变换充分，规范规定不作此检验）
 *   偏离数值检验 α=0.10  p_i=(Q_i-Q_ci)/Q_ci；t = p̄ / (s_p/√n)，|t| < t_{1-α/2}(n-1) 通过
 *
 * 测点少于 10 个时，规范要求“测点在 10 个以上者”才做三项检验，
 * 此时返回 applicable=false，结果仅供参考。
 */

declare(strict_types=1);

require_once __DIR__ . '/Math.php';
require_once __DIR__ . '/Rating.php';

final class Tests
{
    public const MIN_POINTS = 10;

    /** 站类定线精度指标（单一曲线法，SL 247 表 / 湖南水文整编知识 5.19） */
    public const CLASS_LIMITS = [
        'I'   => ['sysPct' => 1.0, 'randPct' => 8.0,  'label' => '一类精度水文站'],
        'II'  => ['sysPct' => 1.0, 'randPct' => 10.0, 'label' => '二类精度水文站'],
        'III' => ['sysPct' => 2.0, 'randPct' => 11.0, 'label' => '三类精度水文站'],
    ];

    /**
     * 对一条曲线及其归属测点执行全部检验。
     *
     * @param array $curve 曲线
     * @param array $points 归属该曲线的实测点（参与三检）
     * @param string $stationClass I|II|III
     * @param array|null $loopPoints 整分期全部点（用于绳套诊断；默认同 $points）
     */
    public static function evaluate(array $curve, array $points, string $stationClass = 'II', ?array $loopPoints = null): array
    {
        $rows = Rating::residuals($curve, $points);
        $n = count($rows);
        $applicable = $n >= self::MIN_POINTS;

        $sign = self::signTest($rows, $n, $applicable);
        $fit = self::fitTest($rows, $n, $applicable);
        $dev = self::deviationTest($rows, $n, $applicable);
        $metrics = self::precisionMetrics($rows, $stationClass);

        $gates = [
            'sign' => ['key' => 'sign', 'name' => '符号检验', 'pass' => $sign['pass'], 'applicable' => $applicable],
            'fit'  => ['key' => 'fit',  'name' => '适线检验', 'pass' => $fit['pass'],  'applicable' => $applicable],
            'dev'  => ['key' => 'dev',  'name' => '偏离数值检验', 'pass' => $dev['pass'], 'applicable' => $applicable],
        ];
        $allPass = $applicable && $sign['pass'] === true && $fit['pass'] === true && $dev['pass'] === true;

        return [
            'n' => $n,
            'applicable' => $applicable,
            'rows' => $rows,
            'sign' => $sign,
            'fit' => $fit,
            'dev' => $dev,
            'metrics' => $metrics,
            'gates' => $gates,
            'allPass' => $allPass,
            'loop' => self::loopDiagnosis($loopPoints ?? $points),
            'extension' => Rating::extensionCap($points),
        ];
    }

    /**
     * 一、符号检验
     */
    private static function signTest(array $rows, int $n, bool $applicable): array
    {
        $nPlus = 0;
        $nMinus = 0;
        $nZero = 0;
        foreach ($rows as $r) {
            if ($r['sign'] > 0) {
                $nPlus++;
            } elseif ($r['sign'] < 0) {
                $nMinus++;
            } else {
                $nZero++;
            }
        }
        // 偏离值为零者，作为正、负号测点各半分配
        $kPlus = $nPlus + $nZero / 2.0;
        $kMinus = $nMinus + $nZero / 2.0;
        $k = min($kPlus, $kMinus); // 较短一侧个数（统计量对称，用哪侧绝对值相同）

        $u = null;
        $pass = null;
        $uCrit = 1.15; // u_{1-0.25/2} = u_0.875，表2.4.1-1
        if ($n > 0) {
            $u = (abs($kPlus - 0.5 * $n) - 0.5) / (0.5 * sqrt($n));
            // 规范判据：u < u_{1-α/2} 即接受
            $pass = $u < $uCrit;
        }
        return [
            'alpha' => 0.25,
            'uCrit' => $uCrit,
            'stat' => 'u',
            'u' => $u === null ? null : round($u, 3),
            'k' => round($k, 1),
            'nPlus' => $nPlus,
            'nMinus' => $nMinus,
            'nZero' => $nZero,
            'pass' => $applicable ? $pass : null,
            'verdict' => $pass === null ? '无测点' : ($pass ? '通过' : '不通过'),
            'rule' => 'u = (|k − 0.5n| − 0.5) / (0.5√n)，α=0.25，u₁₋α/₂=1.15；u < 1.15 通过',
        ];
    }

    /**
     * 二、适线检验（符号排列 / 变换次数检验）
     */
    private static function fitTest(array $rows, int $n, bool $applicable): array
    {
        // rows 已按水位升序；剔除零偏离点后得到二值符号序列
        $seq = [];
        foreach ($rows as $r) {
            if ($r['sign'] !== 0) {
                $seq[] = $r['sign'];
            }
        }
        $m = count($seq);
        $changes = 0;
        $changeAt = []; // 发生变换的相邻位置（用于前端符号序列条）
        for ($i = 1; $i < $m; $i++) {
            if ($seq[$i] !== $seq[$i - 1]) {
                $changes++;
                $changeAt[] = $i;
            }
        }
        $uCrit = 1.64; // u_{1-0.05}，单侧
        $u = null;
        $pass = null;
        $needTest = $m >= 2 && $changes < 0.5 * ($m - 1);
        if ($m >= 2) {
            $u = (0.5 * ($m - 1) - $changes - 0.5) / (0.5 * sqrt($m - 1));
            // 规范：u < u_{1-α} 接受；变换次数本身已达期望一半以上时免验
            $pass = !$needTest || ($u < $uCrit);
        }
        return [
            'alpha' => 0.05,
            'uCrit' => $uCrit,
            'stat' => 'u',
            'u' => $u === null ? null : round($u, 3),
            'changes' => $changes,
            'expected' => round(0.5 * ($m - 1), 1),
            'seqLen' => $m,
            'seq' => $seq,
            'changeAt' => $changeAt,
            'needTest' => $needTest,
            'pass' => $applicable ? $pass : null,
            'verdict' => $pass === null ? '点数不足' : ($pass ? '通过' : '不通过'),
            'rule' => '按水位由低到高排列偏离符号，统计变换次数 k；u = [0.5(n−1) − k − 0.5] / [0.5√(n−1)]，α=0.05 单侧，u₁₋α=1.64；u < 1.64 通过',
        ];
    }

    /**
     * 三、偏离数值检验（学生氏 t 检验，针对平均相对偏离）
     */
    private static function deviationTest(array $rows, int $n, bool $applicable): array
    {
        if ($n < 2) {
            return [
                'alpha' => 0.10, 'tCrit' => null, 't' => null, 'pBarPct' => null,
                'sdPct' => null, 'sePct' => null, 'df' => max(0, $n - 1),
                'pass' => null, 'verdict' => '点数不足',
                'rule' => 'pᵢ=(Qᵢ−Qci)/Qci；t = p̄ / (s/√n)，α=0.10 双尾，|t| < t₁₋α/₂(n−1) 通过',
            ];
        }
        $ps = array_map(static fn($r) => $r['p'], $rows);
        $pBar = array_sum($ps) / $n;
        $ss = 0.0;
        foreach ($ps as $p) {
            $ss += ($p - $pBar) ** 2;
        }
        $sd = sqrt($ss / ($n - 1));                 // p 的标准差 s
        $se = $sd / sqrt($n);                       // 均值标准差 s_p̄
        $t = $se > 1e-12 ? $pBar / $se : 0.0;
        $df = $n - 1;
        $tCrit = HydroMath::tCritical($df, 0.10);
        $pass = abs($t) < $tCrit;
        return [
            'alpha' => 0.10,
            'tCrit' => round($tCrit, 3),
            't' => round($t, 3),
            'pBarPct' => round($pBar * 100, 2),
            'sdPct' => round($sd * 100, 2),
            'sePct' => round($se * 100, 2),
            'df' => $df,
            'pass' => $applicable ? $pass : null,
            'verdict' => $pass ? '通过' : '不通过',
            'rule' => 'pᵢ=(Qᵢ−Qci)/Qci；p̄ 为平均相对偏离，s 为标准差；t = p̄/(s/√n)，α=0.10 双尾查 t 表，|t| < t₁₋α/₂(n−1) 通过',
        ];
    }

    /**
     * 定线精度指标（参考项，非三关之一）：
     * 系统误差 = 平均相对偏离；随机不确定度 ≈ 2·Se，
     * Se = sqrt(1/(n−2) Σ p_i²)（规范过渡表C 之四）。
     */
    private static function precisionMetrics(array $rows, string $stationClass): array
    {
        $n = count($rows);
        $limits = self::CLASS_LIMITS[$stationClass] ?? self::CLASS_LIMITS['II'];
        $sysPct = null;
        $sePct = null;
        $randPct = null;
        if ($n > 0) {
            $ps = array_map(static fn($r) => $r['p'], $rows);
            $sysPct = array_sum($ps) / $n * 100.0;
        }
        if ($n > 2) {
            $ss = 0.0;
            foreach ($rows as $r) {
                $ss += $r['p'] ** 2;
            }
            $sePct = sqrt($ss / ($n - 2)) * 100.0;
            $randPct = 2.0 * $sePct; // 约 95% 随机不确定度
        }
        return [
            'stationClass' => $stationClass,
            'classLabel' => $limits['label'],
            'sysPct' => $sysPct === null ? null : round($sysPct, 2),
            'sysLimitPct' => $limits['sysPct'],
            'sysPass' => $sysPct === null ? null : abs($sysPct) <= $limits['sysPct'],
            'sePct' => $sePct === null ? null : round($sePct, 2),
            'randPct' => $randPct === null ? null : round($randPct, 2),
            'randLimitPct' => $limits['randPct'],
            'randPass' => $randPct === null ? null : $randPct <= $limits['randPct'],
        ];
    }

    /**
     * 绳套诊断（咨询性）：同一水位级内涨水点与落水点的流量系统性差异。
     * 三检验是对“单值曲线”的统计把关，无法识别对称绳套；
     * 本诊断按水位分箱比较 phase=rising 与 phase=falling 的点群中心，
     * 若多数有水相共存的箱内涨水 Q 持续大于落水 Q，则提示应分涨/落支线定线。
     */
    public static function loopDiagnosis(array $points): array
    {
        $rise = [];
        $fall = [];
        foreach ($points as $p) {
            $ph = $p['phase'] ?? '';
            if ($ph === 'rising' || $ph === 'peak') {
                $rise[] = ['h' => (float) $p['h'], 'q' => (float) $p['q']];
            } elseif ($ph === 'falling') {
                $fall[] = ['h' => (float) $p['h'], 'q' => (float) $p['q']];
            }
        }
        if (!$rise || !$fall) {
            return ['suspected' => false, 'reason' => '缺少涨水或落水相测点', 'bands' => [], 'meanSepPct' => null, 'consistent' => 0, 'bandsWithBoth' => 0];
        }
        $allH = array_merge(array_column($rise, 'h'), array_column($fall, 'h'));
        $hMin = min($allH);
        $hMax = max($allH);
        $bandCount = 6;
        $width = ($hMax - $hMin) / $bandCount;
        $bands = [];
        $seps = [];
        $consistent = 0;
        $both = 0;
        for ($b = 0; $b < $bandCount; $b++) {
            $lo = $hMin + $b * $width;
            $hi = $b === $bandCount - 1 ? $hMax + 1e-9 : $lo + $width;
            $rq = [];
            $fq = [];
            foreach ($rise as $p) {
                if ($p['h'] >= $lo - 1e-9 && $p['h'] < $hi) {
                    $rq[] = $p['q'];
                }
            }
            foreach ($fall as $p) {
                if ($p['h'] >= $lo - 1e-9 && $p['h'] < $hi) {
                    $fq[] = $p['q'];
                }
            }
            if (!$rq || !$fq) {
                continue;
            }
            $rMean = array_sum($rq) / count($rq);
            $fMean = array_sum($fq) / count($fq);
            $mid = ($rMean + $fMean) / 2.0;
            $sep = ($rMean - $fMean) / $mid * 100.0; // 涨水相对落水的偏差 %
            $seps[] = $sep;
            if ($sep > 0) {
                $consistent++;
            }
            $both++;
            $bands[] = [
                'hMid' => round(($lo + $hi) / 2, 2),
                'riseQ' => round($rMean, 1),
                'fallQ' => round($fMean, 1),
                'sepPct' => round($sep, 1),
                'nRise' => count($rq),
                'nFall' => count($fq),
            ];
        }
        $meanSep = $seps ? array_sum($seps) / count($seps) : null;
        $suspected = $both >= 3 && $meanSep !== null && abs($meanSep) >= 4.0 && $consistent >= max(3, (int) ceil($both * 0.7));
        return [
            'suspected' => $suspected,
            'meanSepPct' => $meanSep === null ? null : round($meanSep, 1),
            'consistent' => $consistent,
            'bandsWithBoth' => $both,
            'bands' => $bands,
            'reason' => $suspected
                ? '同水位级涨水点流量系统大于落水点，点群呈绳套，单一线无法同时贴合，建议分涨水/落水支线定线'
                : '未发现显著涨落系统分离',
        ];
    }
}
