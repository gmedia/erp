<?php

namespace App\Support\Projects;

use App\Models\ProjectTask;

/**
 * Penjaga hierarki WBS (T4C-PR1, #1073): mendeteksi siklus parent-task dengan DFS iteratif.
 */
final class ProjectTaskHierarchy
{
    /**
     * True bila menjadikan `$newParentId` sebagai induk `$taskId` membentuk siklus,
     * yaitu `$newParentId` adalah tugas itu sendiri atau salah satu keturunannya (DFS ke bawah).
     */
    public static function wouldCreateCycle(int $projectId, int $taskId, int $newParentId): bool
    {
        if ($newParentId === $taskId) {
            return true;
        }

        $childrenByParent = [];

        ProjectTask::query()
            ->where('project_id', $projectId)
            ->whereNotNull('parent_task_id')
            ->get(['id', 'parent_task_id'])
            ->each(function (ProjectTask $row) use (&$childrenByParent): void {
                $childrenByParent[(int) $row->parent_task_id][] = (int) $row->id;
            });

        $stack = [$taskId];
        $visited = [];

        while ($stack !== []) {
            $current = array_pop($stack);

            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;

            foreach ($childrenByParent[$current] ?? [] as $childId) {
                if ($childId === $newParentId) {
                    return true;
                }

                $stack[] = $childId;
            }
        }

        return false;
    }
}
