<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MIN_SECONDS_PER_WAVE = 6;
const RUN_START_SLACK      = 3;
const MAX_RUN_SECONDS      = 86400;

function makeRunToken($startedAt, $secret) {
  return $startedAt . '.' . hash_hmac('sha256', 'run-token|' . $startedAt, $secret);
}

function checkRunToken($token, $secret) {
  if (!is_string($token) || !preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/', $token, $m)) return null;
  if (!hash_equals(hash_hmac('sha256', 'run-token|' . $m[1], $secret), $m[2])) return null;
  return (int)$m[1];
}

function respond($status, $body) {
  http_response_code($status);
  echo json_encode($body);
  exit;
}

$config = require dirname(__DIR__, 4) . '/cube-wars-config.php';

try {
  $pdo = new PDO(
    'mysql:host=' . $config['host'] . ';dbname=' . $config['name'] . ';charset=utf8mb4',
    $config['user'],
    $config['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
  );
} catch (PDOException $e) {
  respond(500, ['error' => 'database unavailable', 'detail' => $e->getMessage()]);
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
  $rows = $pdo->query('SELECT wave, score FROM runs ORDER BY score DESC, wave DESC, id DESC LIMIT 5')
              ->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$row) { $row['wave'] = (int)$row['wave']; $row['score'] = (int)$row['score']; }
  respond(200, $rows);
}

if ($method === 'POST') {
  $data = json_decode(file_get_contents('php://input'), true);
  if (!is_array($data)) respond(400, ['error' => 'invalid json']);

  if (($data['action'] ?? null) === 'start') {
    respond(200, ['token' => makeRunToken(time(), $config['salt'])]);
  }

  $limits = ['score' => 99999999, 'wave' => 999, 'kills' => 999999, 'cards' => 999];
  $values = [];
  foreach ($limits as $key => $max) {
    if (!isset($data[$key]) || !is_int($data[$key]) || $data[$key] < 0 || $data[$key] > $max) {
      respond(400, ['error' => 'invalid ' . $key]);
    }
    $values[$key] = $data[$key];
  }

  $startedAt = checkRunToken($data['token'] ?? null, $config['salt']);
  if ($startedAt === null) respond(400, ['error' => 'invalid token']);
  $elapsed = time() - $startedAt;
  if ($elapsed > MAX_RUN_SECONDS) respond(400, ['error' => 'token expired']);
  $minSeconds = max(0, ($values['wave'] - 1) * MIN_SECONDS_PER_WAVE - RUN_START_SLACK);
  if ($elapsed < $minSeconds) respond(400, ['error' => 'run too short for wave']);

  $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . $config['salt']);
  $recent = $pdo->prepare('SELECT COUNT(*) FROM runs WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 10 SECOND)');
  $recent->execute([$ipHash]);
  if ((int)$recent->fetchColumn() > 0) respond(429, ['error' => 'slow down']);

  $insert = $pdo->prepare('INSERT INTO runs (score, wave, kills, cards, ip_hash) VALUES (?, ?, ?, ?, ?)');
  $insert->execute([$values['score'], $values['wave'], $values['kills'], $values['cards'], $ipHash]);
  respond(201, ['ok' => true]);
}

respond(405, ['error' => 'method not allowed']);