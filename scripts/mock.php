<?php

$i = (int) ($_GET['attempt'] ?? 0);
$status = match ($_GET['case'] ?? '') {
    'recover' => [503, 429, 200][$i] ?? 200,
    'exhaust' => [503, 429, 0, 503][$i] ?? 503,
    'bad' => 400,
    default => 200
};
if (! $status) {
    usleep(1200000);
    $status = 503;
}
if ($status === 429) {
    header('Retry-After: 1');
}
http_response_code($status);
header('Content-Type: application/json');
echo json_encode($status === 200 ? ['id' => 1, 'count' => 7] : ['status' => $status]);
