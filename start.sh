#!/usr/bin/env bash
# 青柳水文站 · 水位流量关系曲线定线工具 启动脚本
# 用法：./start.sh [端口]   （默认 8080；端口被占用时自动顺延）
set -euo pipefail
cd "$(dirname "$0")"
PORT="${1:-8080}"

if ! command -v php >/dev/null 2>&1; then
  echo "未找到 PHP，请先安装 PHP 8.1+（macOS: brew install php）" >&2
  exit 1
fi

# 端口占用检测（lsof 随 macOS 自带）；被占用则向后找空闲端口
while command -v lsof >/dev/null 2>&1 && lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; do
  echo "端口 $PORT 已被占用，尝试 $((PORT + 1)) ..."
  PORT=$((PORT + 1))
  if [ "$PORT" -gt 65535 ]; then
    echo "8080-65535 范围内没有可用端口" >&2
    exit 1
  fi
done

echo "=========================================================="
echo " 水位流量关系曲线定线工具"
echo " 页面地址: http://127.0.0.1:${PORT}/"
echo " 健康检查: http://127.0.0.1:${PORT}/api/health"
echo " 按 Ctrl+C 停止"
echo "=========================================================="
exec php -S "127.0.0.1:${PORT}" -t public public/router.php
