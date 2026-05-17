<?php
declare(strict_types=1);

namespace App;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$service = singleton_projects();

switch ($method) {
    case 'GET':
        if (isset($_GET['id'])) {
            $project = $service->get((string)$_GET['id']);
            if ($project === null) {
                send_json(['error' => 'project_not_found'], 404);
                return;
            }
            send_json(['project' => $project]);
            return;
        }
        send_json(['projects' => $service->all(), 'lastEventId' => singleton_events()->lastId()]);
        return;

    case 'POST':
        Auth::requireWriteAuth();
        Csrf::requireValid(csrf_from_request());
        $body = read_json_body();
        $project = $service->addProject($body);
        send_json(['project' => $project], 201);
        return;

    case 'PUT':
        Auth::requireWriteAuth();
        Csrf::requireValid(csrf_from_request());
        $body = read_json_body();
        if (isset($_GET['id'])) {
            $body['id'] = (string)$_GET['id'];
        }
        $project = $service->updateProject($body);
        send_json(['project' => $project]);
        return;

    case 'DELETE':
        Auth::requireWriteAuth();
        Csrf::requireValid(csrf_from_request());
        if (!isset($_GET['id'])) {
            send_json(['error' => 'missing_id'], 400);
            return;
        }
        $service->deleteProject((string)$_GET['id']);
        send_json(['deleted' => $_GET['id']]);
        return;

    default:
        header('Allow: GET, POST, PUT, DELETE');
        send_json(['error' => 'method_not_allowed'], 405);
}
