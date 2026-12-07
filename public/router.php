<?php
/**
 * router.php — PHP 内置服务器路由
 * 启动：php -S 127.0.0.1:8080 -t public public/router.php
 *
 * /api/* 转发到 server/lib/Api.php；其余已存在的静态文件交给内置服务器；
 * 根路径返回 index.html（由内置服务器的目录索引处理）。
 */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($path, '/api/')) {
    require __DIR__ . '/../server/lib/Api.php';
    return true;
}

// 静态资源（assets、vendor、index.html）存在则直接由内置服务器返回
if ($path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}

if ($path === '/') {
    return false;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "404 Not Found: $path\n";
echo "可用入口：/ （定线工具页面）、/api/health\n";
