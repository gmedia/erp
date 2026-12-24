<?php

namespace App\Console\Commands;

use Illuminate\Console\Scheduling\ScheduleWorkCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * `schedule:work` yang berhenti bersih saat menerima SIGTERM.
 *
 * Command bawaan Laravel tidak memasang handler sinyal. Sebagai PID 1 di container,
 * SIGTERM tanpa handler diabaikan kernel, sehingga `docker stop` selalu menunggu
 * `stop_grace_period` lalu mengirim SIGKILL (exit 137).
 *
 * `init: true` di compose bukan pengganti: tini langsung keluar begitu `schedule:work`
 * mati, sehingga tugas yang sedang berjalan ikut terbunuh dan kunci `withoutOverlapping`
 * miliknya tertinggal sampai kedaluwarsa (bawaan 24 jam).
 */
#[AsCommand(name: 'schedule:work')]
class GracefulScheduleWorkCommand extends ScheduleWorkCommand
{
    public function getSubscribedSignals(): array
    {
        return [SIGTERM];
    }

    /**
     * Symfony Console mengakhiri proses dengan exit code yang dikembalikan di sini.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Tunggu `schedule:run` yang masih berjalan; batas waktunya `stop_grace_period`.
        do {
            $childPid = pcntl_waitpid(-1, $status);
        } while ($childPid > 0);

        return self::SUCCESS;
    }
}
