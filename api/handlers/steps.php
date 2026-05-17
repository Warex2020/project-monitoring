<?php
declare(strict_types=1);

namespace App;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$service = singleton_projects();

switch ($method) {
    case 'POST':
    case 'PUT':
        Auth::requireWriteAuth();
        Csrf::requireValid(csrf_from_request());
        $body = read_json_body();
        if (isset($_GET['id'])) {
            $body['id'] = (string)$_GET['id'];
        }
        $step = $service->upsertStep($body);
        send_json(['step' => $step], $method === 'POST' ? 201 : 200);
        return;

    case 'DELETE':
        Auth::requireWriteAuth();
        Csrf::requireValid(csrf_from_request());
        $projectId = $_GET['projectId'] ?? null;
        $stepId    = $_GET['id'] ?? null;
        if (!$projectId || !$stepId) {
            send_json(['error' => 'missing_id'], 400);
            return;
        }
        $service->deleteStep((string)$projectId, (string)$stepId);
        send_json(['deleted' => $stepId]);
        return;

    default:
        header('Allow: POST, PUT, DELETE');
        send_json(['error' => 'method_not_allowed'], 405);
}
