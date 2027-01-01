<?php
declare(strict_types=1);

// Towns of a postcode (?cp=56300), for the town field of "Mes frais kilométriques" (mileage.js): a JSON list of
// names. The server asks the public service, so that the browser of the member never does.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!app_can_declare_mileage($user) || !app_mileage_is_open(app_mileage_read())) {
    http_response_code(403);
    exit('[]');
}
$postcode = $_GET['cp'] ?? null;
if (!is_string($postcode) || preg_match('/^\d{5}$/', $postcode) !== 1) {
    http_response_code(400);
    exit('[]');
}
$communes = app_mileage_communes($postcode);
if ($communes === null) {
    http_response_code(503);
    exit('[]');
}
echo json_encode(array_column($communes, 'name'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
