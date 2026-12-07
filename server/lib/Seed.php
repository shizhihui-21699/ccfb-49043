<?php
/**
 * Seed.php — 生成一套贴近真实整编场景的示例数据（确定性伪随机，无外部依赖）
 *
 * 场景设定（虚构站点“青柳水文站”，2026 年度汛后整编）：
 *   分期一 p1：2026-06-03 ~ 07-18，6 月两场洪水，河床相对稳定，
 *              涨水/落水点绕成绳套；先以一条粗略幂函数单一线硬套全点。
 *   7·20 大洪水：实测未测到洪峰（高水无点），洪痕调查最高水位 10.42m，
 *              洪水后河床明显冲刷。
 *   分期二 p2：2026-07-25 ~ 09-08，冲刷后点群，同水位流量增大，
 *              按涨水/落水各定一条支线，最高实测水位 9.32m，高水需外延。
 */

declare(strict_types=1);

require_once __DIR__ . '/Rating.php';
require_once __DIR__ . '/Tests.php';

final class Seed
{
    /** 可复现的伪随机数发生器（mulberry32 的 PHP 移植，全部按 uint32 位运算） */
    private static function rng(int $seed): \Closure
    {
        $a = $seed & 0xFFFFFFFF;
        return static function () use (&$a) {
            $u32 = static fn(int $v): int => $v & 0xFFFFFFFF;
            $a = $u32($a + 0x6D2B79F5);
            $t = $u32(imul32($a ^ ($a >> 15), $a | 1));
            $inner = $u32(imul32($t ^ ($t >> 7), 61 | $t));
            $t = $u32(($t + $inner) ^ $t);
            return ($u32($t ^ ($t >> 14))) / 4294967296.0;
        };
    }

    public static function generate(): array
    {
        $rnd = self::rng(20261208);
        $points = [];
        $seq = 0;
        $add = function (string $periodId, string $t, float $h, float $q, string $phase, string $event, string $method)
        use (&$points, &$seq) {
            $seq++;
            $points[] = [
                'id' => 'pt-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
                'periodId' => $periodId,
                't' => $t,
                'h' => round($h, 2),
                'q' => round($q, 1),
                'phase' => $phase, // rising 涨水 / peak 洪峰 / falling 落水 / steady 稳水
                'event' => $event,
                'method' => $method,
            ];
        };
        $jitter = static function (float $amp) use ($rnd): float {
            return 1.0 + ($rnd() * 2.0 - 1.0) * $amp;
        };
        $fmt = static fn(int $ts): string => date('Y-m-d H:i', $ts);

        // ---------- 分期一：冲刷前（淤积/稳定河床）中心关系 Q = 46 (H-5.35)^2.15 ----------
        $q1 = static fn(float $h): float => 46.0 * pow(max(0.05, $h - 5.35), 2.15);

        // 稳定/基流测点
        $steady1 = [
            ['2026-06-03 09:30', 6.22],
            ['2026-06-15 16:10', 6.35],
            ['2026-06-28 11:00', 6.55],
            ['2026-07-05 08:40', 6.48],
            ['2026-07-16 15:20', 6.62],
        ];
        foreach ($steady1 as [$t, $h]) {
            $add('p1', $t, $h, $q1($h) * $jitter(0.02), 'steady', 'base', '流速仪');
        }

        // 事件生成器：沿涨/落两支布置测点，绳套分离包络 sin(pi u)
        $event = static function (
            string $pid, string $eid, string $start, float $hb, float $hpk,
            int $nRise, int $nFall, float $loop, float $noise, string $method
        ) use ($add, $q1, $jitter, $fmt) {
            $t0 = strtotime($start);
            // 涨水支：历时约 10~26 小时，点距 1.5~3.5h
            $riseDur = $nRise * (1.6 + $jitter(0.15) * 2.0);
            for ($i = 0; $i < $nRise; $i++) {
                $u = $i / max(1, $nRise - 1);
                $h = $hb + ($hpk - $hb) * pow($u, 0.92);
                $env = $loop * pow(sin(M_PI * min(1.0, $u)), 0.85);
                $ts = $t0 + (int) ($u * $riseDur * 3600);
                $add($pid, $fmt($ts), $h, $q1($h) * (1.0 + $env) * $jitter($noise), 'rising', $eid, $method);
            }
            // 洪峰点（绳套两分支汇合处）
            $tPeak = $t0 + (int) ($riseDur * 3600) + 1800;
            $add($pid, $fmt($tPeak), $hpk, $q1($hpk) * $jitter($noise * 0.8), 'peak', $eid, $method);
            // 落水支：历时 1.5~3.5 天，点距 4~10h
            $fallDur = $nFall * (5.0 + $jitter(0.2) * 6.0);
            for ($i = 0; $i < $nFall; $i++) {
                $v = $i / max(1, $nFall - 1);
                $h = $hpk - ($hpk - $hb) * pow($v, 0.95);
                $env = $loop * pow(sin(M_PI * min(1.0, $v)), 0.85);
                $ts = $tPeak + (int) ($v * $fallDur * 3600);
                $add($pid, $fmt($ts), $h, $q1($h) * (1.0 - $env) * $jitter($noise), 'falling', $eid, $method);
            }
        };

        $event('p1', 'e1', '2026-06-08 02:00', 6.30, 7.55, 7, 9, 0.075, 0.022, '流速仪');
        $event('p1', 'e2', '2026-06-21 14:00', 6.42, 8.30, 8, 10, 0.090, 0.025, '流速仪');
        // 7 月上旬一场小洪水（分期一尾部）
        $event('p1', 'e3', '2026-07-10 20:00', 6.55, 7.92, 6, 8, 0.060, 0.020, 'ADCP');

        // ---------- 7·20 大洪水（造床事件，未实测到峰）：洪痕 H=10.42 ----------
        // （该事件不生成实测点；仅在 p2 分期上挂调查最高水位标记）

        // ---------- 分期二：7·20 冲刷后，中心关系 Q = 40 (H-5.00)^2.15 ----------
        $q2 = static fn(float $h): float => 40.0 * pow(max(0.05, $h - 5.00), 2.15);

        $steady2 = [
            ['2026-07-25 10:00', 6.50],
            ['2026-07-30 09:10', 6.42],
            ['2026-08-12 14:30', 6.70],
            ['2026-08-28 11:20', 6.60],
            ['2026-09-08 16:00', 6.36],
        ];
        foreach ($steady2 as [$t, $h]) {
            $add('p2', $t, $h, $q2($h) * $jitter(0.02), 'steady', 'base', 'ADCP');
        }

        // p2 事件使用 q2：临时替换事件闭包中的 q1 —— 直接内联一个 q2 版生成器
        $event2 = static function (
            string $eid, string $start, float $hb, float $hpk,
            int $nRise, int $nFall, float $loop, float $noise, string $method
        ) use ($add, $q2, $jitter, $fmt) {
            $pid = 'p2';
            $t0 = strtotime($start);
            $riseDur = $nRise * (1.6 + $jitter(0.15) * 2.0);
            for ($i = 0; $i < $nRise; $i++) {
                $u = $i / max(1, $nRise - 1);
                $h = $hb + ($hpk - $hb) * pow($u, 0.92);
                $env = $loop * pow(sin(M_PI * min(1.0, $u)), 0.85);
                $ts = $t0 + (int) ($u * $riseDur * 3600);
                $add($pid, $fmt($ts), $h, $q2($h) * (1.0 + $env) * $jitter($noise), 'rising', $eid, $method);
            }
            $tPeak = $t0 + (int) ($riseDur * 3600) + 1800;
            $add($pid, $fmt($tPeak), $hpk, $q2($hpk) * $jitter($noise * 0.8), 'peak', $eid, $method);
            $fallDur = $nFall * (5.0 + $jitter(0.2) * 6.0);
            for ($i = 0; $i < $nFall; $i++) {
                $v = $i / max(1, $nFall - 1);
                $h = $hpk - ($hpk - $hb) * pow($v, 0.95);
                $env = $loop * pow(sin(M_PI * min(1.0, $v)), 0.85);
                $ts = $tPeak + (int) ($v * $fallDur * 3600);
                $add($pid, $fmt($ts), $h, $q2($h) * (1.0 - $env) * $jitter($noise), 'falling', $eid, $method);
            }
        };

        $event2('e4', '2026-08-03 06:00', 6.45, 9.32, 9, 11, 0.100, 0.028, 'ADCP');
        $event2('e5', '2026-08-19 20:00', 6.55, 8.72, 7, 9, 0.085, 0.025, '流速仪');
        $event2('e6', '2026-09-02 08:00', 6.38, 7.95, 6, 8, 0.070, 0.022, 'ADCP');

        // ---------- 组装曲线与点归属 ----------
        $byPeriod = static fn(string $pid) => array_values(array_filter($points, static fn($p) => $p['periodId'] === $pid));
        $p1All = $byPeriod('p1');
        $p2All = $byPeriod('p2');
        $ids = static fn(array $ps) => array_values(array_map(static fn($p) => $p['id'], $ps));
        $phaseIds = static function (array $ps, array $phases) use ($ids) {
            return $ids(array_filter($ps, static fn($p) => in_array($p['phase'], $phases, true)));
        };

        // P1 初始线：值班员最初在方格纸上试描的一条直线弦（曲率没跟上，适线检验不通过）；
        // 用户在页面上点“自动定线”即由点群中心法重建为光滑曲线，再按涨落分枝。
        $cP1Main = [
            'id' => 'c-p1-main',
            'periodId' => 'p1',
            'name' => '一期初始线（直线试描）',
            'branch' => 'all',
            'color' => '#d6336c',
            'knots' => Rating::linearChordKnots($p1All),
            'pointIds' => $ids($p1All),
            'note' => '最初试描的直线弦，未贴合上凹趋势，适线检验不通过；点群实为涨落绳套',
        ];
        // P1 涨/落支线（自动定线，作为“正确做法”的对照，用户也可在页面上点按钮重建）
        $cP1Rise = [
            'id' => 'c-p1-rise',
            'periodId' => 'p1',
            'name' => 'P1 涨水支线',
            'branch' => 'rising',
            'color' => '#e8590c',
            'knots' => Rating::autofitKnots(array_filter($p1All, static fn($p) => in_array($p['phase'], ['rising', 'peak'], true))),
            'pointIds' => $phaseIds($p1All, ['rising', 'peak']),
            'note' => '涨水段同水位流量偏大，单独定线',
        ];
        $cP1Fall = [
            'id' => 'c-p1-fall',
            'periodId' => 'p1',
            'name' => 'P1 落水支线',
            'branch' => 'falling',
            'color' => '#1971c2',
            'knots' => Rating::autofitKnots(array_filter($p1All, static fn($p) => in_array($p['phase'], ['falling', 'steady'], true))),
            'pointIds' => $phaseIds($p1All, ['falling', 'steady']),
            'note' => '落水段（含稳水基流点）单独定线',
        ];

        // P2 冲刷后两支线；涨水支线带高水外延（默认按规范 30% 上限内取 0.85m）
        $p2RisePts = array_filter($p2All, static fn($p) => in_array($p['phase'], ['rising', 'peak'], true));
        $p2FallPts = array_filter($p2All, static fn($p) => in_array($p['phase'], ['falling', 'steady'], true));
        $cP2Rise = [
            'id' => 'c-p2-rise',
            'periodId' => 'p2',
            'name' => 'P2 涨水支线（含高水外延）',
            'branch' => 'rising',
            'color' => '#e8590c',
            'knots' => Rating::autofitKnots($p2RisePts),
            'pointIds' => $phaseIds($p2All, ['rising', 'peak']),
            'note' => '7·20 冲刷后关系；高水无实测点，沿顶端趋势外延',
        ];
        $hMaxP2Rise = max(array_map(static fn($p) => $p['h'], $p2RisePts)); // 9.32
        $cP2Rise = Rating::withExtension($cP2Rise, $hMaxP2Rise, 0.85);
        $cP2Fall = [
            'id' => 'c-p2-fall',
            'periodId' => 'p2',
            'name' => 'P2 落水支线',
            'branch' => 'falling',
            'color' => '#1971c2',
            'knots' => Rating::autofitKnots($p2FallPts),
            'pointIds' => $phaseIds($p2All, ['falling', 'steady']),
            'note' => '冲刷后落水段关系',
        ];

        return [
            'meta' => [
                'station' => [
                    'name' => '青柳水文站',
                    'code' => 'QL-2026-07',
                    'river' => '青柳河',
                    'basin' => '青柳河流域',
                    'class' => 'II', // 二类精度水文站
                    'year' => 2026,
                    'task' => '2026 年度汛后水位流量关系曲线整编',
                    'datum' => '冻结基面以上高程（m）',
                ],
                'createdAt' => '2026-12-08 09:00',
            ],
            'periods' => [
                [
                    'id' => 'p1',
                    'index' => '①',
                    'name' => '冲刷前临时曲线（6月洪水期）',
                    'start' => '2026-06-03',
                    'end' => '2026-07-18',
                    'color' => '#2f9e44',
                    'note' => '6月三场洪水，河床相对稳定；涨落绳套明显，不宜单一线硬套',
                    'highWaterMark' => null,
                ],
                [
                    'id' => 'p2',
                    'index' => '②',
                    'name' => '7·20大洪水冲刷后临时曲线',
                    'start' => '2026-07-25',
                    'end' => '2026-09-08',
                    'color' => '#e8590c',
                    'note' => '7月20日大洪水冲刷河床，同水位流量较前期增大，须分期另定线；洪峰未实测',
                    'highWaterMark' => [
                        'h' => 10.42,
                        'label' => '7·20 洪痕调查最高水位 10.42m（洪峰流量缺测）',
                    ],
                ],
            ],
            'points' => $points,
            'curves' => [$cP1Main, $cP1Rise, $cP1Fall, $cP2Rise, $cP2Fall],
            'ui' => [
                'activePeriodId' => 'p1',
                'activeCurveId' => 'c-p1-main',
                'showLoopLines' => true,
                'showResiduals' => true,
                'showPointLabels' => false,
            ],
        ];
    }
}
