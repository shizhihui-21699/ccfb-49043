<?php
/**
 * Api.php — 极简 JSON API（无框架、无依赖）
 *
 * 路由（由 public/router.php 把 /api/* 转发到这里）：
 *   GET  /api/state          读取整站状态（首次自动播种示例数据）
 *   POST /api/state          保存整站状态（前端防抖自动保存）
 *   POST /api/reset          重置为示例数据
 *   POST /api/evaluate       对一条曲线 + 归属测点执行三检/精度/绳套诊断
 *   POST /api/autofit        自动定线，返回节点 knots
 *
 * 也兼容 ?action=state 形式。
 */

declare(strict_types=1);

require_once __DIR__ . '/Math.php';
require_once __DIR__ . '/Rating.php';
require_once __DIR__ . '/Tests.php';
require_once __DIR__ . '/Seed.php';
require_once __DIR__ . '/Store.php';

// ---- 基础响应与 CORS（同源使用不受影响；允许 file:// 直接打开页面时调用）----
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function api_json($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function api_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return $_POST ?: [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function api_action(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, '/api/')) {
        return trim(substr($path, 5), '/');
    }
    return trim((string) ($_GET['action'] ?? ''), '/');
}

try {
    $store = new Store();
    $action = api_action();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    switch ($action) {
        case 'state':
            if ($method === 'POST') {
                $body = api_body();
                if (!isset($body['points'], $body['curves'], $body['periods'], $body['meta'])) {
                    api_json(['error' => '状态缺少必要字段（meta/periods/points/curves）'], 400);
                }
                $store->save($body);
                api_json(['ok' => true, 'savedAt' => $body['meta']['savedAt'] ?? date('Y-m-d H:i:s')]);
            }
            api_json($store->load());

        case 'reset':
            if ($method !== 'POST') {
                api_json(['error' => 'reset 需要 POST'], 405);
            }
            api_json($store->reset());

        case 'evaluate':
            if ($method !== 'POST') {
                api_json(['error' => 'evaluate 需要 POST'], 405);
            }
            $body = api_body();
            $curve = $body['curve'] ?? null;
            $points = $body['points'] ?? [];
            if (!is_array($curve) || !isset($curve['knots'])) {
                api_json(['error' => '缺少 curve.knots'], 400);
            }
            if (!is_array($points)) {
                $points = [];
            }
            $class = (string) ($body['stationClass'] ?? 'II');
            $loopPoints = isset($body['loopPoints']) && is_array($body['loopPoints']) ? $body['loopPoints'] : null;
            $result = Tests::evaluate($curve, $points, $class, $loopPoints);
            // 附带曲线采样，便于前端在服务端复核时直接绘图
            $result['samples'] = Rating::samples($curve, 240);
            api_json(['ok' => true, 'result' => $result]);

        case 'autofit':
            if ($method !== 'POST') {
                api_json(['error' => 'autofit 需要 POST'], 405);
            }
            $body = api_body();
            $points = is_array($body['points'] ?? null) ? $body['points'] : [];
            $mode = (string) ($body['method'] ?? 'center');
            switch ($mode) {
                case 'power':
                    $fit = Rating::fitPower($points);
                    api_json(['ok' => true, 'knots' => $fit['knots'], 'model' => $fit['model']]);
                case 'chord':
                    api_json(['ok' => true, 'knots' => Rating::linearChordKnots($points)]);
                case 'center':
                default:
                    api_json(['ok' => true, 'knots' => Rating::autofitKnots($points)]);
            }

        case 'health':
            api_json(['ok' => true, 'service' => 'rating-curve-api', 'php' => PHP_VERSION, 'time' => date('c')]);

        default:
            api_json(['error' => "未知 API 动作: {$action}", 'actions' => ['state', 'reset', 'evaluate', 'autofit', 'health']], 404);
    }
} catch (Throwable $e) {
    api_json(['error' => $e->getMessage(), 'file' => basename($e->getFile()), 'line' => $e->getLine()], 500);
}
