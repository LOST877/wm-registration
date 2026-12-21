<?php
session_start();
header("Content-Type: application/json");

if (!isset($_SESSION['admin_user'])) {
  http_response_code(401);
  echo json_encode(['error' => 'Unauthorized']);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['error' => 'Method not allowed']);
  exit;
}

if (!isset($_POST['race_id']) || !is_numeric($_POST['race_id'])) {
  http_response_code(400);
  echo json_encode(['error' => 'Invalid race_id']);
  exit;
}

if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
  http_response_code(400);
  echo json_encode(['error' => 'Файл не загружен']);
  exit;
}

$raceId = (int)$_POST['race_id'];
$tmpFile = $_FILES['file']['tmp_name'];

$content = file_get_contents($tmpFile);
$encoding = mb_detect_encoding($content, ['UTF-8', 'Windows-1251', 'CP1251'], true);
if ($encoding && strtolower($encoding) !== 'utf-8') {
  $content = mb_convert_encoding($content, 'UTF-8', $encoding);
}

$tmpConverted = tempnam(sys_get_temp_dir(), 'csv_');
file_put_contents($tmpConverted, $content);

/**
 * Тест FTP: протокол с колонками ФИО, FTP (Вт), Вес (кг), Вт/кг.
 * Формат определяется по заголовку с колонкой FTP.
 */
function isFtpProtocol(array $header) {
  foreach ($header as $h) {
    $n = mb_strtolower(trim((string)$h), 'UTF-8');
    if (strpos($n, 'ftp') !== false) return true;
  }
  return false;
}

/**
 * Порядок колонок теста FTP не фиксирован — ищем по подписи заголовка.
 */
function findFtpColumn(array $header, array $needles) {
  foreach ($header as $i => $h) {
    $n = mb_strtolower(trim((string)$h), 'UTF-8');
    foreach ($needles as $needle) {
      if ($needle !== '' && mb_strpos($n, $needle, 0, 'UTF-8') !== false) return $i;
    }
  }
  return null;
}

/** "3,57" / "3.57" → 3.57 */
function parseFtpNumber($value) {
  $v = trim(str_replace([',', ' '], ['.', ''], (string)$value));
  return is_numeric($v) ? (float)$v : null;
}

/**
 * Строка теста FTP → запись race_results.
 * ФИО одной колонкой: первое слово — фамилия, остальные — имя и отчество.
 */
function parseFtpRow(array $row, array $cols) {
  $parts  = preg_split('/\s+/u', trim(preg_replace('/[\x00-\x1F]/u', ' ', (string)($row[$cols['name']] ?? '')))) ?: [];
  $parts  = array_values(array_filter($parts, 'strlen'));
  if (count($parts) < 2) return null;

  $ftp    = parseFtpNumber($row[$cols['ftp']] ?? '');
  $weight = parseFtpNumber($row[$cols['weight']] ?? '');
  if ($ftp === null || $weight === null || $weight <= 0) return null;

  $ratio = isset($cols['ratio']) ? parseFtpNumber($row[$cols['ratio']] ?? '') : null;
  if ($ratio === null) $ratio = round($ftp / $weight, 2);

  return [
    'last_name'  => $parts[0],
    'first_name' => $parts[1],
    'middle_name' => isset($parts[2]) ? implode(' ', array_slice($parts, 2)) : null,
    'metrics'    => ['FTP, Вт' => (string)$ftp, 'Вес, кг' => (string)$weight, 'Вт/кг' => number_format($ratio, 2, '.', '')],
    'ratio'      => $ratio,
  ];
}

/**
 * Колонка заголовка — итоговое время, а не отдельный круг.
 * Для раздельного старта протокол содержит «СУ 1» и «Общее»:
 * «Общее» равно времени СУ, поэтому второй колонкой его в круги не пишем.
 */
function is_total_column($name) {
  $n = mb_strtolower(trim((string)$name), 'UTF-8');
  if ($n === '') return false;
  foreach (['общее', 'итог', 'итого', 'сумма', 'всего', 'total', 'результат'] as $label) {
    if (mb_strpos($n, $label) === 0) return true;
  }
  return false;
}

try {
  $config = require __DIR__ . '/../../config/db.php';
  $pdo = new PDO(
    "mysql:host={$config['host']};port={$config['port']};dbname={$config['dbname']};charset=utf8mb4",
    $config['username'],
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
  );

  $handle = fopen($tmpConverted, 'r');
  if (!$handle) throw new Exception('Не удалось открыть файл');

  // Автоопределение разделителя (запятая или точка с запятой) по строке заголовка
  $delimiter = ',';
  $headerLine = fgets($handle);
  if ($headerLine !== false) {
    $semicolons = substr_count($headerLine, ';');
    $commas     = substr_count($headerLine, ',');
    if ($semicolons > $commas) $delimiter = ';';
  }
  rewind($handle);

  // Читаем заголовок: по нему определяем, какие колонки — круги,
  // а какие — итоговое время (в круги не входят).
  $header = fgetcsv($handle, 0, $delimiter);
  if (!is_array($header)) $header = [];

  $hasHeader = false;
  foreach ($header as $h) {
    if (trim((string)$h) !== '') { $hasHeader = true; break; }
  }

  $isFtp = $hasHeader && isFtpProtocol($header);

  // null = заголовка нет, тогда круги — все колонки начиная с 8-й
  $lapIndexes = null;
  if ($hasHeader) {
    $lapIndexes = [];
    for ($i = 8; $i < count($header); $i++) {
      if (is_total_column($header[$i] ?? '')) continue;
      $lapIndexes[] = $i;
    }
  }

  $rows = [];
  while (($line = fgetcsv($handle, 0, $delimiter)) !== false) {
    if (count($line) < ($isFtp ? 3 : 8)) continue;
    $rows[] = $line;
  }
  fclose($handle);
  unlink($tmpConverted);

  $ftpCols = null;
  if ($isFtp) {
    $ftpCols = [
      'name'   => findFtpColumn($header, ['фио', 'фамилия', 'участник', 'имя']),
      'ftp'    => findFtpColumn($header, ['ftp']),
      'weight' => findFtpColumn($header, ['вес']),
      'ratio'  => findFtpColumn($header, ['вт/кг', 'wt/kg', 'w/kg']),
    ];
    if ($ftpCols['name'] === null || $ftpCols['ftp'] === null || $ftpCols['weight'] === null) {
      throw new Exception('Не найдены обязательные колонки: ФИО, FTP, Вес');
    }
  }

  $pdo->prepare('DELETE FROM race_results WHERE race_id = ?')->execute([$raceId]);

  $stmt = $pdo->prepare("
    INSERT INTO race_results
      (race_id, place, bib_number, last_name, first_name, middle_name,
       city, birth_year, category, laps, metrics)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
  ");

  // Тест FTP: место определяется по Вт/кг по убыванию
  if ($isFtp) {
    $cols = $ftpCols;

    $parsed = [];
    foreach ($rows as $row) {
      $item = parseFtpRow($row, $cols);
      if ($item) $parsed[] = $item;
    }
    usort($parsed, function ($a, $b) { return $b['ratio'] <=> $a['ratio']; });

    $imported = 0;
    foreach ($parsed as $i => $item) {
      $stmt->execute([
        $raceId, $i + 1, null, $item['last_name'], $item['first_name'], $item['middle_name'],
        null, null, null,
        null,
        json_encode($item['metrics'], JSON_UNESCAPED_UNICODE),
      ]);
      $imported++;
    }

    echo json_encode(['success' => true, 'imported' => $imported, 'format' => 'ftp']);
    exit;
  }

  $imported = 0;
  foreach ($rows as $row) {
    $place      = (int)($row[0] ?? 0);
    $bib        = isset($row[1]) && $row[1] !== '' ? (int)$row[1] : null;
    $lastName   = trim($row[2] ?? '');
    $firstName  = trim($row[3] ?? '');
    $middleName = trim($row[4] ?? '') ?: null;
    $city       = trim($row[5] ?? '') ?: null;
    $birthYear  = isset($row[6]) && $row[6] !== '' ? (int)$row[6] : null;
    $category   = trim($row[7] ?? '') ?: null;

    $laps = [];
    if ($lapIndexes === null) {
      for ($i = 8; isset($row[$i]); $i++) {
        $v = trim($row[$i]);
        if ($v === '' || $v === '-') break;
        $laps[] = $v;
      }
    } else {
      foreach ($lapIndexes as $i) {
        if (!isset($row[$i])) continue;
        $v = trim($row[$i]);
        if ($v === '' || $v === '-') break;
        $laps[] = $v;
      }
    }

    if (!$lastName || !$firstName) continue;

    $stmt->execute([
      $raceId, $place, $bib, $lastName, $firstName, $middleName,
      $city, $birthYear, $category,
      $laps ? json_encode($laps, JSON_UNESCAPED_UNICODE) : null,
      null,
    ]);
    $imported++;
  }

  echo json_encode(['success' => true, 'imported' => $imported]);
  exit;
} catch (PDOException $e) {
  error_log('Results import error: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode(['error' => 'Ошибка базы данных']);
  exit;
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['error' => $e->getMessage()]);
  exit;
}
