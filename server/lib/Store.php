<?php
/**
 * Store.php — 状态持久化（JSON 文件，原子写入）
 * 数据文件位于项目根 data/store.json，不在 Web 文档根目录内。
 */

declare(strict_types=1);

require_once __DIR__ . '/Seed.php';

final class Store
{
    private string $file;

    public function __construct(?string $dataDir = null)
    {
        $dataDir = $dataDir ?? (dirname(__DIR__, 2) . '/data');
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0775, true);
        }
        $this->file = $dataDir . '/store.json';
    }

    /**
     * 读取状态；文件不存在或损坏时用确定性种子数据初始化。
     */
    public function load(): array
    {
        if (is_file($this->file)) {
            $raw = file_get_contents($this->file);
            $data = json_decode((string) $raw, true);
            if (is_array($data) && isset($data['points'], $data['curves'], $data['periods'], $data['meta'])) {
                // 历史数据中稀疏键数组可能被 json_encode 成对象，统一还原为顺序数组
                foreach ($data['curves'] as &$cRef) {
                    if (isset($cRef['pointIds']) && is_array($cRef['pointIds'])) {
                        $cRef['pointIds'] = array_values($cRef['pointIds']);
                    }
                    if (isset($cRef['knots']) && is_array($cRef['knots'])) {
                        $cRef['knots'] = array_values($cRef['knots']);
                    }
                }
                unset($cRef);
                return $data;
            }
        }
        $state = Seed::generate();
        $this->save($state);
        return $state;
    }

    /**
     * 整表保存（原子替换 + 锁）。
     */
    public function save(array $state): bool
    {
        $state['meta']['savedAt'] = date('Y-m-d H:i:s');
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new RuntimeException('状态编码失败: ' . json_last_error_msg());
        }
        $tmp = $this->file . '.tmp';
        $fp = fopen($tmp, 'w');
        if (!$fp) {
            throw new RuntimeException('无法写入临时文件: ' . $tmp);
        }
        try {
            flock($fp, LOCK_EX);
            fwrite($fp, $json);
            fflush($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }
        return rename($tmp, $this->file);
    }

    /**
     * 重置为示例种子数据。
     */
    public function reset(): array
    {
        $state = Seed::generate();
        $this->save($state);
        return $state;
    }

    public function file(): string
    {
        return $this->file;
    }
}
