<?php
session_start();
header("Content-Type: application/json");

if (!isset($_SESSION['admin_user'])) {
  http_response_code(401);
  echo json_encode(['success' => false, 'error' => 'Unauthorized']);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['success' => false, 'error' => 'Method not allowed']);
  exit;
}

if (!isset($_POST['race_id']) || !is_numeric($_POST['race_id'])) {
  http_response_code(400);
  echo json_encode(['success' => false, 'error' => 'Invalid race_id']);
  exit;
}

if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
  http_response_code(400);
  echo json_encode(['success' => false, 'error' => 'Файл не загружен']);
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
/**
 * Порядок показателей теста FTP: FTP, Вес, Вт/кг (зависит от порядка ключей
 * в уже сохранённом metrics, поэтому задаётся явно).
 */
function orderMetrics(array $metrics) {
  $ordered = [];
  foreach (['FTP, Вт', 'Вес, кг', 'Вт/кг'] as $label) {
    if (array_key_exists($label, $metrics)) $ordered[$label] = $metrics[$label];
  }
  foreach ($metrics as $label => $value) {
    if (!array_key_exists($label, $ordered)) $ordered[$label] = $value;
  }
  return $ordered;
}

function parseFtpNumber($value) {
  $v = trim(str_replace([',', ' '], ['.', ''], (string)$value));
  return is_numeric($v) ? (float)$v : null;
}

/**
 * Строка теста FTP → параметры INSERT в race_results.
 * ФИО одной колонкой: первое слово — фамилия, остальные — имя и отчество;
 * либо отдельные колонки «Фамилия» и «Имя».
 * Некорректные строки (нет ФИО, FTP ≤ 0, вес ≤ 0) пропускаются.
 */
function parseFtpRow(array $row, array $cols) {
  if ($cols['full'] !== null) {
    $parts = preg_split('/\s+/u', trim((string)($row[$cols['full']] ?? ''))) ?: [];
    $parts = array_values(array_filter($parts, 'strlen'));
    if (count($parts) < 2) return null;
    $last   = $parts[0];
    $first  = $parts[1];
    $middle = isset($parts[2]) ? implode(' ', array_slice($parts, 2)) : null;
  } else {
    $last   = trim((string)($row[$cols['last']] ?? ''));
    $first  = trim((string)($row[$cols['first']] ?? ''));
    $middle = null;
    if ($last === '' || $first === '') return null;
  }

  $ftp    = parseFtpNumber($row[$cols['ftp']] ?? '');
  $weight = parseFtpNumber($row[$cols['weight']] ?? '');
  if ($ftp === null || $ftp <= 0 || $weight === null || $weight <= 0) return null;

  // Вт/кг из файла используется только при положительном значении, иначе считается
  $ratio = isset($cols['ratio']) ? parseFtpNumber($row[$cols['ratio']] ?? '') : null;
  if ($ratio === null || $ratio <= 0) $ratio = round($ftp / $weight, 2);

  $metrics = json_encode(
    ['FTP, Вт' => (string)$ftp, 'Вес, кг' => (string)$weight, 'Вт/кг' => number_format($ratio, 2, '.', '')],
    JSON_UNESCAPED_UNICODE
  );
  // место ($place) проставляется после сортировки
  return ['place' => null, 'params' => [null, $last, $first, $middle, null, null, null, null, $metrics], 'ratio' => $ratio];
}

/**
 * Строка протокола с кругами → параметры INSERT в race_results (без race_id и place).
 */
function parseLapRow(array $row, $lapIndexes) {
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

  if (!$lastName || !$firstName) return null;

  return [
    'place' => (int)($row[0] ?? 0),
    'params' => [$bib, $lastName, $firstName, $middleName, $city, $birthYear, $category,
      $laps ? json_encode($laps, JSON_UNESCAPED_UNICODE) : null, null],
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

  // Автоопределение разделителя (запятая или точка с запятой) по первым двум строкам:
  // в заголовке запятых может быть столько же, сколько точек с запятой («FTP, Вт»),
  // поэтому учитываем и первую строку данных
  $delimiter = ',';
  $twoLines  = (string)fgets($handle) . (string)fgets($handle);
  if ($twoLines !== '') {
    $semicolons = substr_count($twoLines, ';');
    $commas     = substr_count($twoLines, ',');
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

  // Формат и колонки определяем до удаления старых результатов:
  // при любой ошибке в файле прежний протокол гонки остаётся на месте
  $stmt = $pdo->prepare("
    INSERT INTO race_results
      (race_id, place, bib_number, last_name, first_name, middle_name,
       city, birth_year, category, laps, metrics)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
  ");

  $records = [];
  if ($isFtp) {
    $cols = [
      'full'  => findFtpColumn($header, ['фио', 'участник']),
      'last'  => findFtpColumn($header, ['фамилия']),
      'first' => findFtpColumn($header, ['имя']),
      'ftp'   => findFtpColumn($header, ['ftp']),
      'weight' => findFtpColumn($header, ['вес']),
      'ratio' => findFtpColumn($header, ['вт/кг', 'wt/kg', 'w/kg']),
    ];
    if ($cols['ftp'] === null || $cols['weight'] === null
        || ($cols['full'] === null && ($cols['last'] === null || $cols['first'] === null || $cols['last'] === $cols['first']))) {
      throw new InvalidArgumentException('Не найдены обязательные колонки: ФИО (или Фамилия и Имя), FTP, Вес');
    }

    foreach ($rows as $row) {
      $item = parseFtpRow($row, $cols);
      if ($item) $records[] = $item;
    }
    // Тест FTP: место определяется по Вт/кг по убыванию
    usort($records, function ($a, $b) { return $b['ratio'] <=> $a['ratio']; });
    foreach ($records as $i => &$item) $item['place'] = $i + 1;
    unset($item);
    $format = 'ftp';
  } else {
    foreach ($rows as $row) {
      $item = parseLapRow($row, $lapIndexes);
      if ($item) $records[] = $item;
    }
    $format = 'laps';
  }

  $total = count($rows);
  if (!$records) {
    throw new InvalidArgumentException($total
      ? "Не удалось разобрать ни одну из $total строк файла — проверьте колонки и формат данных"
      : 'В файле нет строк с результатами');
  }

  $pdo->beginTransaction();
  $pdo->prepare('DELETE FROM race_results WHERE race_id = ?')->execute([$raceId]);

  foreach ($records as $i => $item) {
    $stmt->execute(array_merge([$raceId, $item['place']], $item['params']));
  }
  $pdo->commit();

  $response = ['success' => true, 'imported' => count($records)];
  if ($format === 'ftp') $response['format'] = 'ftp';
  echo json_encode($response, JSON_UNESCAPED_UNICODE);
  exit;
} catch (InvalidArgumentException $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  http_response_code(400);
  echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
  exit;
} catch (PDOException $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  error_log('Results import error: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode(['success' => false, 'error' => 'Ошибка базы данных']);
  exit;
} catch (Exception $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
  exit;
}
