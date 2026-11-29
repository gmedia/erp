<?php

namespace App\Health\Checks;

use App\Health\SystemHealthMessage;
use App\Health\SystemHealthThresholds;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Beban CPU dan memori. Angka ini milik CONTAINER (cgroup) tempat aplikasi berjalan.
 *
 * Bila cgroup tidak memberi batas (`max`), pemakaian dihitung terhadap kapasitas host
 * (/proc/meminfo MemTotal dan jumlah CPU di /proc/cpuinfo) dan hasilnya ditandai `unlimited`.
 * Hanya jika cgroup sama sekali tidak terbaca status dilaporkan "tidak tersedia".
 */
class ContainerResourcesCheck extends Check
{
    private const MEMORY_MAX = '/sys/fs/cgroup/memory.max';

    private const MEMORY_CURRENT = '/sys/fs/cgroup/memory.current';

    private const CPU_MAX = '/sys/fs/cgroup/cpu.max';

    private const HOST_MEMINFO = '/proc/meminfo';

    private const HOST_CPUINFO = '/proc/cpuinfo';

    public function run(): Result
    {
        $memory = $this->memoryUsagePercent();

        if ($memory === null) {
            return Result::make()
                ->meta([
                    'scope' => 'container',
                    'cpu_load_1m' => $this->loadAverage(),
                    'cpu_load_scope' => 'kernel',
                    'summary_code' => 'system_health.summary.unavailable',
                ] + SystemHealthMessage::meta('system_health.container.unavailable'))
                ->shortSummary('Tidak tersedia')
                ->warning('Pembacaan memori kontainer tidak tersedia di lingkungan ini.');
        }

        [$usedMb, $limitMb, $percent, $memoryUnlimited] = $memory;
        [$cpuCores, $cpuUnlimited] = $this->cpuCapacity();

        $baseMeta = [
            'scope' => 'container',
            'memory_used_mb' => $usedMb,
            'memory_limit_mb' => $limitMb,
            'memory_used_percent' => $percent,
            'cpu_cores' => $cpuCores,
            'cpu_load_1m' => $this->loadAverage(),
            // loadavg berasal dari kernel (bersama host), bukan dari cgroup container.
            'cpu_load_scope' => 'kernel',
        ];

        if ($memoryUnlimited || $cpuUnlimited) {
            $baseMeta['unlimited'] = true;
        }

        $result = Result::make()
            ->shortSummary($percent . '% memori');

        $warning = SystemHealthThresholds::get(SystemHealthThresholds::MEMORY_WARNING_PERCENT);
        $failed = SystemHealthThresholds::get(SystemHealthThresholds::MEMORY_FAILED_PERCENT);

        if ($percent >= $failed) {
            return $result
                ->meta($baseMeta + SystemHealthMessage::meta($this->memoryMessageKey('failed', $memoryUnlimited), [
                    'percent' => $percent,
                    'failed_at' => $failed,
                ]))
                ->failed("Memori kontainer terpakai {$percent}% (batas gagal {$failed}%).");
        }

        if ($percent >= $warning) {
            return $result
                ->meta($baseMeta + SystemHealthMessage::meta($this->memoryMessageKey('warning', $memoryUnlimited), [
                    'percent' => $percent,
                    'warning_at' => $warning,
                ]))
                ->warning("Memori kontainer terpakai {$percent}% (batas peringatan {$warning}%).");
        }

        return $result
            ->meta($baseMeta + SystemHealthMessage::meta($this->memoryMessageKey('ok', $memoryUnlimited), [
                'percent' => $percent,
            ]))
            ->ok("Memori kontainer terpakai {$percent}%.");
    }

    // protected: seam uji (test meng-override pembacaan cgroup/loadavg tanpa menyentuh /sys asli).
    protected function readFile(string $path): ?string
    {
        if (! is_readable($path)) {
            return null;
        }

        $value = trim((string) file_get_contents($path));

        return $value === '' ? null : $value;
    }

    /**
     * Kode pesan `memory_*` biasa, atau `memory_*_unlimited` saat batas diambil dari host.
     */
    private function memoryMessageKey(string $state, bool $unlimited): string
    {
        return 'system_health.container.memory_' . $state . ($unlimited ? '_unlimited' : '');
    }

    /**
     * @return array{0: float, 1: float, 2: int, 3: bool}|null
     */
    private function memoryUsagePercent(): ?array
    {
        $current = $this->readInt(self::MEMORY_CURRENT);
        $maxRaw = $this->readFile(self::MEMORY_MAX);

        if ($current === null || $maxRaw === null) {
            return null;
        }

        $unlimited = $maxRaw === 'max';
        $limit = $unlimited ? $this->hostMemoryBytes() : (int) $maxRaw;

        if ($limit === null || $limit <= 0) {
            return null;
        }

        $percent = (int) round($current / $limit * 100);

        return [round($current / 1048576, 1), round($limit / 1048576, 1), $percent, $unlimited];
    }

    /**
     * @return array{0: float|null, 1: bool}
     */
    private function cpuCapacity(): array
    {
        $raw = $this->readFile(self::CPU_MAX);

        if ($raw === null) {
            return [null, false];
        }

        [$quota, $period] = array_pad(explode(' ', $raw), 2, '');

        if ($quota === 'max') {
            return [$this->hostCpuCount(), true];
        }

        if ((int) $period <= 0) {
            return [null, false];
        }

        return [round((int) $quota / (int) $period, 2), false];
    }

    private function hostMemoryBytes(): ?int
    {
        $raw = $this->readFile(self::HOST_MEMINFO);

        if ($raw === null || preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $raw, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 1024;
    }

    private function hostCpuCount(): ?float
    {
        $raw = $this->readFile(self::HOST_CPUINFO);

        if ($raw === null) {
            return null;
        }

        $count = preg_match_all('/^processor\s*:/m', $raw);

        return $count > 0 ? (float) $count : null;
    }

    private function loadAverage(): ?float
    {
        $raw = $this->readFile('/proc/loadavg');

        if ($raw === null) {
            return null;
        }

        $parts = explode(' ', $raw);

        return is_numeric($parts[0]) ? (float) $parts[0] : null;
    }

    private function readInt(string $path): ?int
    {
        $value = $this->readFile($path);

        return $value !== null && is_numeric($value) ? (int) $value : null;
    }
}
