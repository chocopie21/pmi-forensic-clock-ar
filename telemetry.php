<?php
/**
 * PMI FORENSIC CLOCK AR — VPS HTTP Telemetry Relay
 * Menjembatani komunikasi real-time antara Mobile AR (mobile.html / Unity APK)
 * dengan Web Dashboard (dashboard.html) pada hosting Apache/Nginx + PHP.
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$rawRoom = $_GET['room'] ?? 'PMI-GLOBAL';
$room = preg_replace('/[^A-Z0-9_-]/i', '', strtoupper(trim($rawRoom)));
if ($room === '') {
    $room = 'PMI-GLOBAL';
}

$action = $_GET['action'] ?? '';
$dir = $_GET['dir'] ?? '';

function getRoomFile(string $r): string {
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pmi_v1_' . $r . '.json';
}

function readQueue(string $file): array {
    if (!file_exists($file)) {
        return ['events' => [], 'seq' => 0];
    }
    $raw = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || !isset($data['events'])) {
        return ['events' => [], 'seq' => 0];
    }
    $cutoff = (int)(microtime(true) * 1000) - 3600000;
    $data['events'] = array_values(array_filter(
        $data['events'],
        fn($e) => ($e['ts'] ?? 0) >= $cutoff
    ));
    return $data;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'ping') {
        echo json_encode(['status' => 'ok', 'service' => 'pmi-vps-relay']);
        exit;
    }

    $since = (int)($_GET['since'] ?? 0);
    $target = $_GET['target'] ?? 'dash';
    $wantDir = $target === 'mobile' ? ['d2m'] : ['m2d', 'unity'];

    $files = [getRoomFile($room)];
    if ($target === 'dash' && $room !== 'PMI-GLOBAL') {
        $files[] = getRoomFile('PMI-GLOBAL');
    }

    $out = [];
    foreach ($files as $file) {
        $q = readQueue($file);
        foreach ($q['events'] as $ev) {
            if (($ev['ts'] ?? 0) > $since && in_array($ev['dir'] ?? '', $wantDir, true)) {
                $out[] = $ev;
            }
        }
    }

    usort($out, fn($a, $b) => ($a['ts'] ?? 0) <=> ($b['ts'] ?? 0));
    echo json_encode([
        'status' => 'ok',
        'now' => (int)(microtime(true) * 1000),
        'events' => $out
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input', false, null, 0, 65536);
    $payload = json_decode($rawBody ?: '', true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Format JSON tidak valid']);
        exit;
    }

    if ($dir !== 'm2d' && $dir !== 'd2m') {
        $dir = 'unity';
        if (!isset($payload['tipe'])) {
            $payload['tipe'] = 'UNITY_TELEMETRY';
        }
    }

    $file = getRoomFile($room);
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Relay store error']);
        exit;
    }

    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $q = $raw ? json_decode($raw, true) : null;
    if (!is_array($q) || !isset($q['events'])) {
        $q = ['events' => [], 'seq' => 0];
    }

    $ts = (int)(microtime(true) * 1000);
    $lastTs = !empty($q['events']) ? (int)end($q['events'])['ts'] : 0;
    if ($ts <= $lastTs) {
        $ts = $lastTs + 1;
    }

    $skip = false;
    if (($payload['tipe'] ?? '') === 'ROOM_HEARTBEAT' && !empty($q['events'])) {
        $lastEv = end($q['events']);
        if (($lastEv['data']['tipe'] ?? '') === 'ROOM_HEARTBEAT' && ($ts - (int)$lastEv['ts']) < 3000) {
            $skip = true;
        }
    }

    if (!$skip) {
        $q['seq'] = ($q['seq'] ?? 0) + 1;
        $q['events'][] = [
            'id' => $q['seq'],
            'ts' => $ts,
            'dir' => $dir,
            'data' => $payload
        ];
        if (count($q['events']) > 40) {
            $q['events'] = array_slice($q['events'], -40);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($q));
    }

    flock($fp, LOCK_UN);
    fclose($fp);

    echo json_encode(['status' => 'ok', 'ts' => $ts, 'room' => $room]);
    exit;
}

http_response_code(405);
echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
