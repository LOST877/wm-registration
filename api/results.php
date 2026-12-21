<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json");
header("Cache-Control: no-store, no-cache, must-revalidate");

if (!isset($_GET['race_id']) || !is_numeric($_GET['race_id'])) {
  http_response_code(400);
  echo json_encode(['error' => 'race_id обязателен']);
  exit;
}

$raceId = (int)$_GET['race_id'];

/**
 * Порядок показателей теста FTP: FTP, Вт/кг, Вес (зависит от порядка ключей
 * в уже сохранённом metrics, поэтому задаётся явно).
 */
function orderMetrics(array $metrics) {
  $ordered = [];
  foreach (['FTP, Вт', 'Вт/кг', 'Вес, кг'] as $label) {
    if (array_key_exists($label, $metrics)) $ordered[$label] = $metrics[$label];
  }
  foreach ($metrics as $label => $value) {
    if (!array_key_exists($label, $ordered)) $ordered[$label] = $value;
  }
  return $ordered;
}

try {
  $config = require_once __DIR__ . '/../config/db.php';
  $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset=utf8mb4";
  $pdo = new PDO($dsn, $config['username'], $config['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  ]);

  $stmt = $pdo->prepare("
    SELECT place, bib_number, last_name, first_name,
           city, birth_year, category, laps, metrics
    FROM race_results
    WHERE race_id = ?
    ORDER BY place ASC
  ");
  $stmt->execute([$raceId]);
  $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

  foreach ($results as &$r) {
    $r['laps'] = $r['laps'] ? json_decode($r['laps'], true) : [];

    // Показатели теста FTP выводятся в порядке FTP, Вт/кг, Вес
    $r['metrics'] = $r['metrics'] ? orderMetrics(json_decode($r['metrics'], true) ?: []) : null;
  }
  unset($r);

  echo json_encode(['success' => true, 'results' => $results]);
  exit;
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['error' => 'Ошибка сервера: ' . $e->getMessage()]);
  exit;
}
