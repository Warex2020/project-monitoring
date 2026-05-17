<?php
declare(strict_types=1);

namespace App;

/**
 * Domain logic for projects and steps.
 *
 * Storage shape (config/projects.json) is identical to the Node.js backend:
 *   { "<projectId>": { id, title, status, progress, nextStep, team[], deadline,
 *                      steps: [ { id, projectId, title, description, completed,
 *                                 createdAt, updatedAt } ],
 *                      createdAt, updatedAt } }
 */
final class Projects
{
    private string $projectsFile;
    private EventLog $events;
    private array $allowedStatuses;

    public function __construct(string $baseDir, EventLog $events)
    {
        $this->projectsFile = $baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'projects.json';
        $this->events = $events;
        $this->allowedStatuses = (array)Config::get('projectSettings.statuses', [
            'on-track', 'at-risk', 'delayed', 'completed',
        ]);
    }

    public function all(): array
    {
        return FileStore::readJson($this->projectsFile, []);
    }

    public function get(string $id): ?array
    {
        $all = $this->all();
        return $all[$id] ?? null;
    }

    public function addProject(array $data): array
    {
        $project = $this->normalizeProject($data, /*existing*/ null);
        $project['createdAt'] = self::nowIso();
        $project['updatedAt'] = $project['createdAt'];

        $all = $this->all();
        if (isset($all[$project['id']])) {
            throw new ValidationException('project_already_exists');
        }
        $all[$project['id']] = $project;
        FileStore::writeJson($this->projectsFile, $all, /*backup*/ true);
        $this->events->append('add_project', $project);
        return $project;
    }

    public function updateProject(array $data): array
    {
        if (empty($data['id'])) {
            throw new ValidationException('missing_project_id');
        }
        $all = $this->all();
        if (!isset($all[$data['id']])) {
            throw new ValidationException('project_not_found');
        }
        $existing = $all[$data['id']];
        $project = $this->normalizeProject($data, $existing);
        $project['createdAt'] = $existing['createdAt'] ?? self::nowIso();
        $project['updatedAt'] = self::nowIso();
        $all[$project['id']] = $project;
        FileStore::writeJson($this->projectsFile, $all);
        $this->events->append('update_project', $project);
        return $project;
    }

    public function deleteProject(string $id): void
    {
        $all = $this->all();
        if (!isset($all[$id])) {
            throw new ValidationException('project_not_found');
        }
        unset($all[$id]);
        FileStore::writeJson($this->projectsFile, $all, /*backup*/ true);
        $this->events->append('delete_project', ['id' => $id]);
    }

    public function upsertStep(array $data): array
    {
        if (empty($data['projectId'])) {
            throw new ValidationException('missing_project_id');
        }
        $all = $this->all();
        if (!isset($all[$data['projectId']])) {
            throw new ValidationException('project_not_found');
        }
        $project = $all[$data['projectId']];
        if (!isset($project['steps']) || !is_array($project['steps'])) {
            $project['steps'] = [];
        }

        $step = $this->normalizeStep($data);
        $existingIdx = null;
        foreach ($project['steps'] as $idx => $existing) {
            if (($existing['id'] ?? null) === $step['id']) {
                $existingIdx = $idx;
                break;
            }
        }

        $now = self::nowIso();
        $step['updatedAt'] = $now;

        $isUpdate = $existingIdx !== null;
        if ($isUpdate) {
            $step['createdAt'] = $project['steps'][$existingIdx]['createdAt'] ?? $now;
            $project['steps'][$existingIdx] = $step;
        } else {
            $step['createdAt'] = $now;
            $project['steps'][] = $step;
        }

        $project = $this->recomputeProgress($project);
        $project['updatedAt'] = $now;
        $all[$project['id']] = $project;
        FileStore::writeJson($this->projectsFile, $all);

        $this->events->append($isUpdate ? 'update_step' : 'add_step', $step);
        $this->events->append('update_project', $project);
        return $step;
    }

    public function deleteStep(string $projectId, string $stepId): void
    {
        $all = $this->all();
        if (!isset($all[$projectId])) {
            throw new ValidationException('project_not_found');
        }
        $project = $all[$projectId];
        if (!isset($project['steps']) || !is_array($project['steps'])) {
            throw new ValidationException('step_not_found');
        }
        $newSteps = array_values(array_filter(
            $project['steps'],
            static fn ($s) => ($s['id'] ?? null) !== $stepId
        ));
        if (count($newSteps) === count($project['steps'])) {
            throw new ValidationException('step_not_found');
        }
        $project['steps'] = $newSteps;
        $project = $this->recomputeProgress($project);
        $project['updatedAt'] = self::nowIso();
        $all[$projectId] = $project;
        FileStore::writeJson($this->projectsFile, $all, /*backup*/ true);

        $this->events->append('delete_step', ['id' => $stepId, 'projectId' => $projectId]);
        $this->events->append('update_project', $project);
    }

    private function normalizeProject(array $data, ?array $existing): array
    {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            throw new ValidationException('invalid_title');
        }
        if (strlen($title) > 200) {
            throw new ValidationException('title_too_long');
        }
        $status = (string)($data['status'] ?? ($existing['status'] ?? 'on-track'));
        if (!in_array($status, $this->allowedStatuses, true)) {
            throw new ValidationException('invalid_status');
        }
        $progress = (int)($data['progress'] ?? ($existing['progress'] ?? 0));
        if ($progress < 0 || $progress > 100) {
            throw new ValidationException('invalid_progress');
        }
        $team = $data['team'] ?? ($existing['team'] ?? []);
        if (is_string($team)) {
            $team = array_filter(array_map('trim', explode(',', $team)));
        }
        if (!is_array($team)) {
            $team = [];
        }
        $team = array_values(array_map(static fn ($n) => (string)$n, $team));

        $deadline = (string)($data['deadline'] ?? ($existing['deadline'] ?? ''));
        if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}/', $deadline)) {
            throw new ValidationException('invalid_deadline');
        }

        $id = $data['id'] ?? ($existing['id'] ?? null);
        if (!$id) {
            $id = self::generateId('p');
        } elseif (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$id)) {
            throw new ValidationException('invalid_project_id');
        }

        $steps = $data['steps'] ?? ($existing['steps'] ?? []);
        if (!is_array($steps)) {
            $steps = [];
        }

        return [
            'id'        => $id,
            'title'     => self::sanitize($title),
            'status'    => $status,
            'progress'  => $progress,
            'nextStep'  => self::sanitize((string)($data['nextStep'] ?? ($existing['nextStep'] ?? ''))),
            'team'      => array_map([self::class, 'sanitize'], $team),
            'deadline'  => $deadline,
            'steps'     => $steps,
        ];
    }

    private function normalizeStep(array $data): array
    {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            throw new ValidationException('invalid_step_title');
        }
        if (strlen($title) > 200) {
            throw new ValidationException('step_title_too_long');
        }
        $id = $data['id'] ?? null;
        if (!$id) {
            $id = self::generateId('s');
        } elseif (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$id)) {
            throw new ValidationException('invalid_step_id');
        }
        return [
            'id'          => $id,
            'projectId'   => (string)$data['projectId'],
            'title'       => self::sanitize($title),
            'description' => self::sanitize((string)($data['description'] ?? '')),
            'completed'   => !empty($data['completed']),
        ];
    }

    private function recomputeProgress(array $project): array
    {
        $steps = $project['steps'] ?? [];
        if (!is_array($steps) || count($steps) === 0) {
            return $project;
        }
        $completed = 0;
        foreach ($steps as $s) {
            if (!empty($s['completed'])) {
                $completed++;
            }
        }
        $project['progress'] = (int)round(($completed / count($steps)) * 100);
        if ($project['progress'] === 100) {
            $project['status'] = 'completed';
        } elseif (($project['status'] ?? '') === 'completed') {
            $project['status'] = 'on-track';
        }
        return $project;
    }

    private static function generateId(string $prefix): string
    {
        return $prefix . substr(bin2hex(random_bytes(6)), 0, 10);
    }

    private static function sanitize(string $value): string
    {
        $value = strip_tags($value);
        return trim($value);
    }

    private static function nowIso(): string
    {
        return gmdate('Y-m-d\\TH:i:s.000\\Z');
    }
}
