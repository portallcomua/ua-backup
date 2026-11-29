<?php
/* UA Backup standalone installer */
@set_time_limit(0);
@ini_set('memory_limit', '512M');
if (function_exists('mysqli_report')) {
    @mysqli_report(MYSQLI_REPORT_OFF);
}
$base = __DIR__;
$privateDir = $base . '/.ua-backup-private';
$manifestFile = is_file($privateDir . '/ua-backup.json') ? $privateDir . '/ua-backup.json' : $base . '/ua-backup.json';
$databaseFile = is_file($privateDir . '/database.sql') ? $privateDir . '/database.sql' : $base . '/database.sql';
$manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : [];
$manifest = is_array($manifest) ? $manifest : [];
$message = '';
$error = '';
$tokenHash = isset($manifest['installer_token_hash']) ? (string) $manifest['installer_token_hash'] : '';
$installerToken = isset($manifest['installer_token']) ? (string) $manifest['installer_token'] : '';
if ($installerToken !== '' && $tokenHash !== '' && !hash_equals($tokenHash, hash('sha256', $installerToken))) $installerToken = '';

function uab_progress_file($token, $baseDir) {
    $hash = hash('sha256', (string) $token);
    $private = $baseDir . '/.ua-backup-private';
    if (is_dir($private) && is_writable($private)) {
        return $private . '/.uab-restore-' . $hash . '.json';
    }
    return rtrim(sys_get_temp_dir(), '/\\') . '/uab-restore-' . $hash . '.json';
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['uab_progress'])) {
    $progressToken = (string) ($_GET['token'] ?? '');
    if (!$tokenHash || !hash_equals($tokenHash, hash('sha256', $progressToken))) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['percent' => 0, 'message' => 'Невірний ключ']);
        exit;
    }
    $progressFile = uab_progress_file($progressToken, $base);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $content = is_file($progressFile) ? @file_get_contents($progressFile) : false;
    echo $content !== false ? $content : json_encode(['percent' => 0, 'message' => 'Підготовка відновлення']);
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$stage = isset($_SESSION['uab_stage']) ? (string) $_SESSION['uab_stage'] : 'start';
$tokenOk = false;

function uab_h($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }

function uab_set_progress($token, $percent, $message, $baseDir = __DIR__) {
    $file = uab_progress_file($token, $baseDir);
    @file_put_contents($file, json_encode(['percent' => max(0, min(100, (int) $percent)), 'message' => (string) $message]), LOCK_EX);
}

function uab_stop($message) { throw new RuntimeException($message); }

function uab_ident($value) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $value)) uab_stop('Некоректний префікс таблиць.');
    return chr(96) . str_replace(chr(96), chr(96) . chr(96), (string) $value) . chr(96);
}

function uab_detect_site_url() {
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') return '';
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    $scheme = $isHttps ? 'https' : 'http';
    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $scriptDir = rtrim($scriptDir, '/');
    return $scheme . '://' . $host . ($scriptDir === '' || $scriptDir === '.' ? '' : $scriptDir);
}

function uab_parse_db_host($hostInput) {
    $hostInput = trim((string) $hostInput);
    $host = $hostInput;
    $port = null;
    $socket = null;
    if ($hostInput !== '' && $hostInput[0] === '[') {
        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $hostInput, $m)) {
            $host = $m[1];
            if (!empty($m[2])) $port = (int) $m[2];
        }
    } elseif (strpos($hostInput, ':') !== false) {
        $pos = strpos($hostInput, ':');
        $left = substr($hostInput, 0, $pos);
        $right = substr($hostInput, $pos + 1);
        if ($right !== '' && ctype_digit($right)) {
            $host = $left !== '' ? $left : 'localhost';
            $port = (int) $right;
        } elseif ($right !== '' && ($right[0] === '/' || strpos($right, '.sock') !== false)) {
            $host = $left !== '' ? $left : 'localhost';
            $socket = $right;
        }
    }
    return [$host, $port, $socket];
}

function uab_mysqli_connect($hostInput, $user, $pass, $dbName) {
    list($host, $port, $socket) = uab_parse_db_host($hostInput);
    $mysqli = mysqli_init();
    if (!$mysqli) uab_stop('Не вдалося ініціалізувати клієнт MySQL (mysqli).');
    @$mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 15);
    if ($port !== null && $socket !== null) {
        $ok = @$mysqli->real_connect($host, $user, $pass, $dbName, $port, $socket);
    } elseif ($port !== null) {
        $ok = @$mysqli->real_connect($host, $user, $pass, $dbName, $port);
    } elseif ($socket !== null) {
        $ok = @$mysqli->real_connect($host, $user, $pass, $dbName, 3306, $socket);
    } else {
        $ok = @$mysqli->real_connect($host, $user, $pass, $dbName);
    }
    if (!$ok || $mysqli->connect_errno) {
        $err = $mysqli->connect_error ?: 'Невідома помилка підключення';
        @$mysqli->close();
        uab_stop('Помилка підключення до БД: ' . $err);
    }
    $mysqli->set_charset('utf8mb4');
    return $mysqli;
}

function uab_sql_statements_chunk($file, $startOffset = 0, $maxSeconds = 0.0, &$nextOffset = 0, &$reachedEof = true) {
    $fh = fopen($file, 'rb');
    if (!$fh) uab_stop('Не вдалося відкрити файл бази даних.');
    $startOffset = max(0, (int) $startOffset);
    if ($startOffset > 0 && fseek($fh, $startOffset) !== 0) {
        fclose($fh);
        uab_stop('Не вдалося перейти до позиції SQL-файлу.');
    }
    $posInFile = $startOffset;
    $buffer = '';
    $quote = '';
    $escape = false;
    $lineComment = false;
    $blockComment = false;
    $tail = '';
    $startedAt = microtime(true);
    $yielded = 0;
    $stoppedEarly = false;
    try {
        while (!feof($fh) || $tail !== '') {
            $raw = !feof($fh) ? fread($fh, 65536) : '';
            if ($raw === false) uab_stop('Помилка читання SQL-файлу.');
            $eof = feof($fh);
            $chunk = $tail . $raw;
            $len = strlen($chunk);
            $limit = $eof ? $len : max(0, $len - 2);
            $i = 0;
            for (; $i < $limit; $i++) {
                $ch = $chunk[$i];
                $next = ($i + 1 < $len) ? $chunk[$i + 1] : '';
                $next2 = ($i + 2 < $len) ? $chunk[$i + 2] : '';
                if ($lineComment) {
                    if ($ch === "\n") { $lineComment = false; $buffer .= "\n"; }
                    continue;
                }
                if ($blockComment) {
                    if ($ch === '*' && $next === '/') { $blockComment = false; $i++; }
                    continue;
                }
                if ($quote !== '') {
                    $buffer .= $ch;
                    if ($escape) { $escape = false; continue; }
                    if ($ch === chr(92)) { $escape = true; continue; }
                    if ($ch === $quote) {
                        if ($next === $quote) { $buffer .= $next; $i++; }
                        else $quote = '';
                    }
                    continue;
                }
                if ($ch === '-' && $next === '-' && ($next2 === '' || ctype_space($next2))) { $lineComment = true; $i++; continue; }
                if ($ch === '#') { $lineComment = true; continue; }
                if ($ch === '/' && $next === '*') { $blockComment = true; $i++; continue; }
                if ($ch === "'" || $ch === '"' || $ch === chr(96)) { $quote = $ch; $buffer .= $ch; continue; }
                if ($ch === ';') {
                    $statement = trim($buffer);
                    $buffer = '';
                    $nextOffset = $posInFile + $i + 1;
                    if ($statement !== '') {
                        $yielded++;
                        yield $statement;
                        if ($maxSeconds > 0.0 && $yielded >= 1 && (microtime(true) - $startedAt) >= $maxSeconds) {
                            $stoppedEarly = true;
                            $reachedEof = false;
                            return;
                        }
                    }
                    continue;
                }
                $buffer .= $ch;
            }
            $posInFile += $i;
            $tail = $eof ? '' : substr($chunk, $i);
        }
        $statement = trim($buffer);
        $nextOffset = (int) filesize($file);
        $reachedEof = true;
        if ($statement !== '') yield $statement;
    } finally {
        if (!$stoppedEarly) {
            $nextOffset = (int) filesize($file);
            $reachedEof = true;
        }
        fclose($fh);
    }
}

function uab_prepare_sql_statement($sql, $supportsUtf8mb4_0900) {
    if (!$supportsUtf8mb4_0900 && stripos($sql, 'CREATE TABLE') === 0) {
        $sql = str_ireplace(
            ['utf8mb4_0900_ai_ci', 'utf8mb4_0900_as_cs', 'utf8mb4_0900_as_ci', 'utf8mb4_uca1400_ai_ci'],
            'utf8mb4_unicode_ci',
            $sql
        );
    }
    if (preg_match('/^\s*CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=|DEFINER\s*=|SQL\s+SECURITY|VIEW|TRIGGER|PROCEDURE|FUNCTION)/i', $sql)) {
        $sql = preg_replace('/\sDEFINER\s*=\s*(?:`[^`]+`|\'[^\']+\'|[^\s@]+)@(?:`[^`]+`|\'[^\']+\'|[^\s]+)/i', '', $sql);
        $sql = preg_replace('/\sSQL\s+SECURITY\s+DEFINER/i', ' SQL SECURITY INVOKER', $sql);
    }
    return $sql;
}

function uab_import_sql_step($mysqli, $file, $token, $startOffset = 0, $maxSeconds = 0.0, $baseDir = __DIR__) {
    $fileSize = max(1, (int) @filesize($file));
    $supports0900 = false;
    $collRes = @$mysqli->query("SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'");
    if ($collRes) {
        $supports0900 = $collRes->num_rows > 0;
        $collRes->free();
    }

    @$mysqli->query("SET NAMES utf8mb4");
    @$mysqli->query("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'");
    @$mysqli->query("SET FOREIGN_KEY_CHECKS=0");
    @$mysqli->query("SET UNIQUE_CHECKS=0");
    @$mysqli->query("SET AUTOCOMMIT=0");

    $count = 0;
    $nextOffset = $startOffset;
    $reachedEof = true;
    $lastProgressAt = 0;
    try {
        foreach (uab_sql_statements_chunk($file, $startOffset, $maxSeconds, $nextOffset, $reachedEof) as $sql) {
            if (stripos($sql, 'SET NAMES') === 0 || stripos($sql, 'SET FOREIGN_KEY_CHECKS') === 0 || stripos($sql, 'SET SESSION sql_mode') === 0) {
                if (!$mysqli->query($sql)) uab_stop('Помилка SQL: ' . $mysqli->error);
                continue;
            }
            $preparedSql = uab_prepare_sql_statement($sql, $supports0900);
            if (!$mysqli->query($preparedSql)) {
                uab_stop('Помилка імпорту бази даних: ' . $mysqli->error);
            }
            $count++;
            if ($count % 250 === 0) {
                @$mysqli->query('COMMIT');
            }
            if ($maxSeconds <= 0.0 && ($count - $lastProgressAt >= 25 || $nextOffset >= $fileSize)) {
                $lastProgressAt = $count;
                $ratio = min(1.0, max(0.0, $nextOffset / $fileSize));
                $percent = 5 + (int) floor(68 * $ratio);
                uab_set_progress($token, $percent, 'Імпорт бази даних: ' . $count . ' SQL-команд (' . (int) floor($ratio * 100) . '%)', $baseDir);
            }
        }
        @$mysqli->query('COMMIT');
    } finally {
        @$mysqli->query('SET AUTOCOMMIT=1');
        @$mysqli->query('SET UNIQUE_CHECKS=1');
        @$mysqli->query('SET FOREIGN_KEY_CHECKS=1');
    }

    $ratio = min(1.0, max(0.0, $nextOffset / $fileSize));
    $percent = $reachedEof ? 74 : (5 + (int) floor(68 * $ratio));
    uab_set_progress($token, $percent, $reachedEof ? 'Базу даних імпортовано' : ('Імпорт бази даних: ' . (int) floor($ratio * 100) . '%'), $baseDir);
    return ['next_offset' => $nextOffset, 'file_size' => $fileSize, 'done' => $reachedEof, 'count' => $count, 'percent' => $percent];
}

function uab_import_sql($mysqli, $file, $token, $baseDir = __DIR__) {
    uab_set_progress($token, 3, 'Підготовка імпорту бази даних', $baseDir);
    $res = uab_import_sql_step($mysqli, $file, $token, 0, 0.0, $baseDir);
    if ($res['count'] < 1) uab_stop('Файл бази даних порожній або не містить команд.');
}

function uab_replace_recursive($value, $old, $new) {
    if (is_string($value)) return str_replace($old, $new, $value);
    if (is_array($value)) { foreach ($value as $k => $v) $value[$k] = uab_replace_recursive($v, $old, $new); return $value; }
    if (is_object($value)) { foreach ($value as $k => $v) $value->$k = uab_replace_recursive($v, $old, $new); return $value; }
    return $value;
}

function uab_replace_serialized_string($raw, $oldUrl, $newUrl) {
    $hasObject = (bool) preg_match('/(?:^|[{;])(?:O|C):\d+:"/', $raw);
    if (!$hasObject) {
        $value = @unserialize($raw, ['allowed_classes' => false]);
        if ($value !== false || $raw === 'b:0;') {
            return serialize(uab_replace_recursive($value, $oldUrl, $newUrl));
        }
    }
    if (preg_match('/^(?:a|O|C|s|i|d|b|N):/', $raw)) {
        $out = '';
        $pos = 0;
        $totalLen = strlen($raw);
        while ($pos < $totalLen && preg_match('/s:(\d+):"/', $raw, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $matchStart = $m[0][1];
            $valStart = $matchStart + strlen($m[0][0]);
            $byteLen = (int) $m[1][0];
            if ($valStart + $byteLen + 2 <= $totalLen && substr($raw, $valStart + $byteLen, 2) === '";') {
                $out .= substr($raw, $pos, $matchStart - $pos);
                $inner = substr($raw, $valStart, $byteLen);
                $newInner = str_replace($oldUrl, $newUrl, $inner);
                $out .= 's:' . strlen($newInner) . ':"' . $newInner . '";';
                $pos = $valStart + $byteLen + 2;
            } else {
                $out .= substr($raw, $pos, $valStart - $pos);
                $pos = $valStart;
            }
        }
        $out .= substr($raw, $pos);
        if ($out !== $raw) return $out;
    }
    return str_replace($oldUrl, $newUrl, $raw);
}

function uab_replace_serialized_column($mysqli, $table, $idColumn, $valueColumn, $oldUrl, $newUrl) {
    if (!$oldUrl || !$newUrl || $oldUrl === $newUrl) return;
    $old = $mysqli->real_escape_string($oldUrl);
    $result = @$mysqli->query("SELECT " . $idColumn . ", " . $valueColumn . " FROM " . $table . " WHERE " . $valueColumn . " LIKE '%" . $old . "%'");
    if (!$result) return;
    $stmt = @$mysqli->prepare("UPDATE " . $table . " SET " . $valueColumn . "=? WHERE " . $idColumn . "=?");
    if (!$stmt) { $result->free(); return; }
    while ($row = $result->fetch_assoc()) {
        $raw = (string) $row[$valueColumn];
        $updated = uab_replace_serialized_string($raw, $oldUrl, $newUrl);
        if ($updated !== $raw) {
            $id = (int) $row[$idColumn];
            $stmt->bind_param('si', $updated, $id);
            $stmt->execute();
        }
    }
    $stmt->close();
    $result->free();
}

function uab_table_exists($mysqli, $tableName) {
    $esc = $mysqli->real_escape_string($tableName);
    $res = @$mysqli->query("SHOW TABLES LIKE '" . $esc . "'");
    if (!$res) return false;
    $exists = $res->num_rows > 0;
    $res->free();
    return $exists;
}

function uab_rewrite_urls($mysqli, $prefix, $oldUrls, $newUrl) {
    $newUrl = rtrim((string) $newUrl, '/');
    if ($newUrl === '') return;
    $pairs = [];
    foreach ((array) $oldUrls as $candidate) {
        $candidate = rtrim((string) $candidate, '/');
        if ($candidate !== '' && $candidate !== $newUrl) {
            $pairs[$candidate] = $newUrl;
            $escapedOld = str_replace('/', '\\/', $candidate);
            $escapedNew = str_replace('/', '\\/', $newUrl);
            if ($escapedOld !== $candidate) {
                $pairs[$escapedOld] = $escapedNew;
            }
        }
    }
    if (!$pairs) return;
    uksort($pairs, static function ($a, $b) { return strlen($b) <=> strlen($a); });

    $options = uab_ident($prefix . 'options');
    $posts = uab_ident($prefix . 'posts');
    $meta = uab_ident($prefix . 'postmeta');
    $newEsc = $mysqli->real_escape_string($newUrl);
    if (uab_table_exists($mysqli, $prefix . 'options')) {
        @$mysqli->query("UPDATE " . $options . " SET option_value='" . $newEsc . "' WHERE option_name IN ('siteurl','home')");
    }

    foreach ($pairs as $oldVal => $newVal) {
        $oldEsc = $mysqli->real_escape_string($oldVal);
        $newValEsc = $mysqli->real_escape_string($newVal);
        if (uab_table_exists($mysqli, $prefix . 'posts')) {
            @$mysqli->query("UPDATE " . $posts . " SET post_content=REPLACE(post_content,'" . $oldEsc . "','" . $newValEsc . "'), guid=REPLACE(guid,'" . $oldEsc . "','" . $newValEsc . "')");
        }
        if (uab_table_exists($mysqli, $prefix . 'comments')) {
            $comments = uab_ident($prefix . 'comments');
            @$mysqli->query("UPDATE " . $comments . " SET comment_author_url=REPLACE(comment_author_url,'" . $oldEsc . "','" . $newValEsc . "'), comment_content=REPLACE(comment_content,'" . $oldEsc . "','" . $newValEsc . "')");
        }
        if (uab_table_exists($mysqli, $prefix . 'options')) {
            uab_replace_serialized_column($mysqli, $options, 'option_id', 'option_value', $oldVal, $newVal);
        }
        if (uab_table_exists($mysqli, $prefix . 'postmeta')) {
            uab_replace_serialized_column($mysqli, $meta, 'meta_id', 'meta_value', $oldVal, $newVal);
        }
        if (uab_table_exists($mysqli, $prefix . 'termmeta')) {
            uab_replace_serialized_column($mysqli, uab_ident($prefix . 'termmeta'), 'meta_id', 'meta_value', $oldVal, $newVal);
        }
        if (uab_table_exists($mysqli, $prefix . 'usermeta')) {
            uab_replace_serialized_column($mysqli, uab_ident($prefix . 'usermeta'), 'umeta_id', 'meta_value', $oldVal, $newVal);
        }
        if (uab_table_exists($mysqli, $prefix . 'commentmeta')) {
            uab_replace_serialized_column($mysqli, uab_ident($prefix . 'commentmeta'), 'meta_id', 'meta_value', $oldVal, $newVal);
        }
    }
}

function uab_remove_tree($dir) {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        if ($item->isDir() && !$item->isLink()) @rmdir($item->getPathname());
        else @unlink($item->getPathname());
    }
    @rmdir($dir);
}

function uab_find_file_archives($base, $manifest = []) {
    $archives = [];
    if (!empty($manifest['file_parts']) && is_array($manifest['file_parts'])) {
        foreach ($manifest['file_parts'] as $part) {
            $rel = ltrim(str_replace('\\', '/', (string) $part), '/');
            if ($rel !== '' && strpos($rel, '..') === false && is_file($base . '/' . $rel)) {
                $archives[] = $base . '/' . $rel;
            }
        }
    }
    if ($archives) return $archives;

    $multi = @glob($base . '/.ua-backup-private/site-files-*.zip') ?: [];
    if ($multi) {
        sort($multi, SORT_STRING);
        return $multi;
    }
    $privateNestedZip = $base . '/.ua-backup-private/site-files.zip';
    if (is_file($privateNestedZip)) return [$privateNestedZip];
    $rootNestedZip = $base . '/site-files.zip';
    if (is_file($rootNestedZip)) return [$rootNestedZip];
    return [];
}

function uab_validate_zip_entry($name, $zip, $index) {
    $name = str_replace(chr(92), '/', (string) $name);
    $trimmed = trim($name, '/');
    $parts = explode('/', $trimmed);
    if ($name === '' || $name[0] === '/' || preg_match('/^[A-Za-z]:/', $name) || strpos($name, "\0") !== false || in_array('..', $parts, true)) {
        $zip->close();
        uab_stop('У резервній копії виявлено небезпечний шлях.');
    }
    $opsys = 0;
    $attributes = 0;
    if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
        $type = ($attributes >> 16) & 0170000;
        if ($type === 0120000) {
            $zip->close();
            uab_stop('Резервна копія містить символічне посилання. Відновлення зупинено.');
        }
    }
    return $name;
}

function uab_should_skip_restore_entry($relative) {
    $norm = ltrim(str_replace(chr(92), '/', (string) $relative), '/');
    return $norm === '' || $norm === 'installer.php' || $norm === '.ua-backup-private' || strpos($norm, '.ua-backup-private/') === 0;
}

function uab_extract_zip_direct($zipPath, $target, $token, $start = 0, $maxItems = 0, $maxSeconds = 0.0) {
    if (!class_exists('ZipArchive')) uab_stop('На сервері не увімкнено PHP ZipArchive.');
    $targetReal = realpath($target);
    if (!$targetReal || !is_dir($targetReal)) uab_stop('Не вдалося визначити папку відновлення.');

    $zip = new ZipArchive();
    $flags = ($start === 0 && defined('ZipArchive::CHECKCONS')) ? ZipArchive::CHECKCONS : 0;
    if ($zip->open($zipPath, $flags) !== true) uab_stop('Внутрішній архів файлів пошкоджений.');

    $total = $zip->numFiles;
    if ($start === 0) {
        for ($i = 0; $i < $total; $i++) {
            uab_validate_zip_entry((string) $zip->getNameIndex($i), $zip, $i);
        }
    }

    $startedAt = microtime(true);
    $processed = 0;
    $i = max(0, (int) $start);
    for (; $i < $total; $i++) {
        $rawName = (string) $zip->getNameIndex($i);
        $name = str_replace(chr(92), '/', $rawName);
        if (uab_should_skip_restore_entry($name)) {
            $processed++;
            continue;
        }
        $isDir = substr($name, -1) === '/';
        $relative = trim($name, '/');
        if ($relative === '') {
            $processed++;
            continue;
        }
        $dest = $targetReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($isDir) {
            if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) {
                $zip->close();
                uab_stop('Не вдалося створити папку: ' . $relative);
            }
        } else {
            $parent = dirname($dest);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                $zip->close();
                uab_stop('Не вдалося створити папку для файлу: ' . $relative);
            }
            if (is_file($dest) && !is_writable($dest)) {
                @chmod($dest, 0644);
            }
            $stream = $zip->getStream($rawName);
            if (!$stream) {
                $zip->close();
                uab_stop('Не вдалося прочитати файл з архіву: ' . $relative);
            }
            $out = @fopen($dest, 'wb');
            if (!$out) {
                fclose($stream);
                $zip->close();
                uab_stop('Не вдалося відновити файл: ' . $relative);
            }
            while (!feof($stream)) {
                $buf = fread($stream, 65536);
                if ($buf === false) {
                    fclose($out);
                    fclose($stream);
                    $zip->close();
                    uab_stop('Помилка читання файлу з архіву: ' . $relative);
                }
                if ($buf !== '' && fwrite($out, $buf) === false) {
                    fclose($out);
                    fclose($stream);
                    $zip->close();
                    uab_stop('Помилка запису файлу: ' . $relative);
                }
            }
            fclose($out);
            fclose($stream);
        }
        $processed++;
        if ($processed % 25 === 0 || $i + 1 === $total) {
            $percent = $total > 0 ? 78 + (int) floor(18 * ($i + 1) / $total) : 96;
            uab_set_progress($token, $percent, 'Відновлення файлів: ' . ($i + 1) . ' із ' . $total, $targetReal);
        }
        if ($maxItems > 0 && $processed >= $maxItems) {
            $i++;
            break;
        }
        if ($maxSeconds > 0.0 && (microtime(true) - $startedAt) >= $maxSeconds) {
            $i++;
            break;
        }
    }
    $zip->close();
    return ['next' => $i, 'total' => $total, 'done' => $i >= $total];
}

function uab_copy_legacy_site_files($source, $target, $token) {
    $sourceReal = realpath($source);
    $targetReal = realpath($target);
    if (!$sourceReal || !$targetReal) uab_stop('Не вдалося визначити папки відновлення.');
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceReal, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    $copiedFiles = 0;
    foreach ($it as $item) {
        if ($item->isLink()) continue;
        $relative = str_replace(chr(92), '/', substr($item->getPathname(), strlen($sourceReal) + 1));
        $parts = explode('/', $relative);
        if (in_array('..', $parts, true) || $relative === '') uab_stop('Виявлено небезпечний шлях у резервній копії.');
        if (uab_should_skip_restore_entry($relative)) continue;
        $dest = $targetReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($item->isDir()) {
            if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) uab_stop('Не вдалося створити папку: ' . $relative);
        } else {
            if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true) && !is_dir(dirname($dest))) uab_stop('Не вдалося створити папку для файлу.');
            if (is_file($dest) && !is_writable($dest)) @chmod($dest, 0644);
            if (!@copy($item->getPathname(), $dest)) uab_stop('Не вдалося відновити файл: ' . $relative);
            $copiedFiles++;
            if ($copiedFiles % 25 === 0) {
                uab_set_progress($token, 88, 'Відновлення файлів: ' . $copiedFiles, $targetReal);
            }
        }
    }
}

function uab_update_config($file, $dbName, $dbUser, $dbPass, $dbHost, $prefix, $siteUrl) {
    if (!is_file($file)) {
        $sample = dirname($file) . '/wp-config-sample.php';
        if (is_file($sample) && !@copy($sample, $file)) {
            uab_stop('Файл wp-config.php відсутній і не вдалося створити його зі зразка.');
        }
    }
    if (!is_file($file)) uab_stop('Файл wp-config.php відсутній.');
    if (!is_writable($file)) @chmod($file, 0644);
    if (!is_writable($file)) uab_stop('Файл wp-config.php недоступний для запису.');

    $config = (string) file_get_contents($file);
    $map = ['DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASSWORD' => $dbPass, 'DB_HOST' => $dbHost];
    foreach ($map as $key => $value) {
        $pattern = '/^[ \t]*define\s*\(\s*([\'"])' . preg_quote($key, '/') . '\1\s*,.*?\)\s*;/ms';
        $replacement = "define(" . var_export($key, true) . ", " . var_export($value, true) . ");";
        $replacements = 0;
        $changed = preg_replace_callback($pattern, static function () use ($replacement) {
            return $replacement;
        }, $config, 1, $replacements);
        if ($replacements < 1 || !is_string($changed)) {
            $fallbackPattern = '/define\s*\(\s*([\'"])' . preg_quote($key, '/') . '\1\s*,.*?\)\s*;/s';
            $changed = preg_replace_callback($fallbackPattern, static function () use ($replacement) {
                return $replacement;
            }, $config, 1, $replacements);
            if ($replacements < 1 || !is_string($changed)) {
                uab_stop('Не вдалося оновити параметр ' . $key . ' у wp-config.php.');
            }
        }
        $config = $changed;
    }

    $prefixPattern = '/^[ \t]*\$table_prefix\s*=\s*([\'"])[^\'"]*\1\s*;/m';
    $prefixReplacement = '$table_prefix = ' . var_export($prefix, true) . ';';
    $replacements = 0;
    $config = preg_replace_callback($prefixPattern, static function () use ($prefixReplacement) {
        return $prefixReplacement;
    }, $config, 1, $replacements);
    if ($replacements < 1) uab_stop('Не вдалося оновити префікс таблиць у wp-config.php.');

    $normalizedUrl = rtrim((string) $siteUrl, '/');
    foreach (['WP_HOME', 'WP_SITEURL'] as $constant) {
        $pattern = '/^[ \t]*define\s*\(\s*([\'"])' . preg_quote($constant, '/') . '\1\s*,[^;\r\n]*\)\s*;/mi';
        $replacement = "define(" . var_export($constant, true) . ", " . var_export($normalizedUrl, true) . ");";
        $config = preg_replace_callback($pattern, static function () use ($replacement) {
            return $replacement;
        }, $config, 1);
    }

    $cookiePattern = '/^[ \t]*define\s*\(\s*([\'"])COOKIE_DOMAIN\1\s*,[^;\r\n]*\)\s*;/mi';
    $config = preg_replace_callback($cookiePattern, static function () {
        return "define('COOKIE_DOMAIN', '');";
    }, $config, 1);

    if (strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME)) === 'http') {
        foreach (['FORCE_SSL_ADMIN', 'FORCE_SSL_LOGIN'] as $sslConst) {
            $forceSslPattern = '/^[ \t]*define\s*\(\s*([\'"])' . preg_quote($sslConst, '/') . '\1\s*,\s*[\'"]?(?:true|1)[\'"]?\s*\)\s*;/mi';
            $config = preg_replace_callback($forceSslPattern, static function () use ($sslConst) {
                return "define('" . $sslConst . "', false);";
            }, $config, 1);
        }
    }

    $tmp = $file . '.uab-tmp';
    if (file_put_contents($tmp, $config, LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        uab_stop('Не вдалося безпечно зберегти wp-config.php.');
    }
}

function uab_update_htaccess($base, $siteUrl) {
    $file = $base . '/.htaccess';
    if (!is_file($file)) return;
    if (!is_writable($file)) @chmod($file, 0644);
    if (!is_writable($file)) return;
    $rules = file_get_contents($file);
    if (!is_string($rules) || $rules === '') return;

    if (strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME)) === 'http') {
        $rules = preg_replace(
            '/^[ \t]*RewriteCond[^\r\n]*(?:%\{HTTPS\}|%\{HTTP:X-Forwarded-Proto\})[^\r\n]*(?:\r?\n[ \t]*RewriteCond[^\r\n]*)*\r?\n[ \t]*RewriteRule[^\r\n]*https:\/\/[^\r\n]*(?:\r?\n)?/im',
            '',
            $rules
        );
        $rules = preg_replace('/^[ \t]*RewriteRule[^\r\n]*https:\/\/[^\r\n]*(?:\r?\n)?/im', '', $rules);
        $rules = preg_replace('/^[ \t]*Redirect(?:Permanent|Temp|Match)?[ \t]+(?:30[1278][ \t]+)?[^\r\n]*https:\/\/[^\r\n]*(?:\r?\n)?/im', '', $rules);
    }

    $path = (string) parse_url($siteUrl, PHP_URL_PATH);
    $rewriteBase = '/' . trim($path, '/');
    if ($rewriteBase !== '/') $rewriteBase .= '/';

    $rules = preg_replace_callback('/(# BEGIN WordPress\b.*?# END WordPress)/is', static function ($m) use ($rewriteBase) {
        $block = preg_replace('/^([ \t]*RewriteBase[ \t]+)[^\r\n]+/im', '$1' . $rewriteBase, $m[1]);
        $block = preg_replace('/^([ \t]*RewriteRule[ \t]+\.[ \t]+)[^\r\n]*index\.php([ \t]+\[L\])/im', '$1' . $rewriteBase . 'index.php$2', $block);
        return $block;
    }, $rules);

    $tmp = $file . '.uab-tmp';
    if (file_put_contents($tmp, $rules, LOCK_EX) !== false) {
        if (!rename($tmp, $file)) @unlink($tmp);
    } else {
        @unlink($tmp);
    }
}

function uab_wp_hash_password($password) {
    $itoa64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $random = random_bytes(6);
    $countLog2 = 8;
    $setting = '$P$' . $itoa64[min($countLog2 + 5, 30)];
    $output = '';
    $i = 0;
    do {
        $value = ord($random[$i++]);
        $output .= $itoa64[$value & 0x3f];
        if ($i < 6) $value |= ord($random[$i]) << 8;
        $output .= $itoa64[($value >> 6) & 0x3f];
        if ($i++ >= 6) break;
        if ($i < 6) $value |= ord($random[$i]) << 16;
        $output .= $itoa64[($value >> 12) & 0x3f];
        if ($i++ >= 6) break;
        $output .= $itoa64[($value >> 18) & 0x3f];
    } while ($i < 6);
    $setting .= $output;

    $count = 1 << $countLog2;
    $salt = substr($setting, 4, 8);
    $hash = md5($salt . $password, true);
    do {
        $hash = md5($hash . $password, true);
    } while (--$count);

    $encoded = $setting;
    $i = 0;
    do {
        $value = ord($hash[$i++]);
        $encoded .= $itoa64[$value & 0x3f];
        if ($i < 16) $value |= ord($hash[$i]) << 8;
        $encoded .= $itoa64[($value >> 6) & 0x3f];
        if ($i++ >= 16) break;
        if ($i < 16) $value |= ord($hash[$i]) << 16;
        $encoded .= $itoa64[($value >> 12) & 0x3f];
        if ($i++ >= 16) break;
        $encoded .= $itoa64[($value >> 18) & 0x3f];
    } while ($i < 16);
    return $encoded;
}

function uab_admins($mysqli, $prefix) {
    $users = uab_ident($prefix . 'users');
    $meta = uab_ident($prefix . 'usermeta');
    $key = $mysqli->real_escape_string($prefix . 'capabilities');
    $sql = "SELECT u.ID,u.user_login,u.user_email FROM " . $users . " u INNER JOIN " . $meta . " m ON m.user_id=u.ID WHERE m.meta_key='" . $key . "' AND m.meta_value LIKE '%administrator%' ORDER BY u.ID";
    $result = $mysqli->query($sql);
    if (!$result) uab_stop('Не вдалося отримати адміністраторів: ' . $mysqli->error);
    $items = [];
    while ($row = $result->fetch_assoc()) $items[] = $row;
    $result->free();
    return $items;
}

function uab_cleanup($base, $token) {
    $pFile = uab_progress_file($token, $base);
    if (is_file($pFile)) @unlink($pFile);
    foreach (['installer.php', 'database.sql', 'ua-backup.json', 'site-files.zip'] as $name) {
        if (is_file($base . '/' . $name)) @unlink($base . '/' . $name);
    }
    $parts = @glob($base . '/site-files-*.zip') ?: [];
    foreach ($parts as $p) if (is_file($p)) @unlink($p);
    uab_remove_tree($base . '/site-files');
    uab_remove_tree($base . '/.ua-backup-private');
    uab_remove_tree(sys_get_temp_dir() . '/uab-files-' . hash('sha256', $token));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['uab_action'] ?? '');
    if ($action === 'import_chunk') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $token = (string) ($_POST['installer_token'] ?? '');
            if (!$tokenHash || $installerToken === '' || !hash_equals($tokenHash, hash('sha256', $token)) || !hash_equals($tokenHash, hash('sha256', $installerToken))) {
                uab_stop('Невірний ключ інсталятора.');
            }
            $prevDb = $_SESSION['uab_db'] ?? null;
            $postedPass = (string) ($_POST['db_pass'] ?? '');
            $db = [
                'host' => trim((string) ($_POST['db_host'] ?? 'localhost')),
                'name' => trim((string) ($_POST['db_name'] ?? '')),
                'user' => trim((string) ($_POST['db_user'] ?? '')),
                'pass' => $postedPass,
                'prefix' => trim((string) ($_POST['db_prefix'] ?? ($manifest['table_prefix'] ?? 'wp_'))),
                'url' => rtrim(trim((string) ($_POST['site_url'] ?? '')), '/'),
            ];
            if ($postedPass === '' && is_array($prevDb)
                && ($prevDb['host'] ?? '') === $db['host']
                && ($prevDb['name'] ?? '') === $db['name']
                && ($prevDb['user'] ?? '') === $db['user']
                && ($prevDb['pass'] ?? '') !== '') {
                $db['pass'] = (string) $prevDb['pass'];
            }
            if (!is_file($databaseFile)) uab_stop('Не знайдено файл бази даних. Спочатку розпакуйте повний ZIP-архів.');
            session_write_close();
            $mysqli = uab_mysqli_connect($db['host'], $db['user'], $db['pass'], $db['name']);
            $offset = max(0, (int) ($_POST['offset'] ?? 0));
            if ($offset === 0) {
                $tables = $mysqli->query('SHOW TABLES');
                if ($tables && $tables->num_rows > 0) {
                    $mysqli->close();
                    uab_stop('База даних не порожня. Зупинено, щоб не перезаписати чужі таблиці.');
                }
            }
            $res = uab_import_sql_step($mysqli, $databaseFile, $token, $offset, 2.5, $base);
            $mysqli->close();
            $pct = $res['done'] ? 74 : $res['percent'];
            echo json_encode([
                'ok' => true,
                'next_offset' => $res['next_offset'],
                'file_size' => $res['file_size'],
                'done' => $res['done'],
                'percent' => $pct,
                'message' => $res['done']
                    ? 'Базу даних імпортовано'
                    : ('Імпорт бази даних: ' . (int) floor(100 * $res['next_offset'] / max(1, $res['file_size'])) . '%'),
            ]);
            exit;
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }
    if ($action === 'extract_chunk') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $token = (string) ($_POST['installer_token'] ?? '');
            if (!$tokenHash || $installerToken === '' || !hash_equals($tokenHash, hash('sha256', $token)) || !hash_equals($tokenHash, hash('sha256', $installerToken))) {
                uab_stop('Невірний ключ інсталятора.');
            }
            $db = $_SESSION['uab_db'] ?? null;
            if (!is_array($db) || ($_SESSION['uab_stage'] ?? '') !== 'admins') {
                uab_stop('Сесію відновлення втрачено.');
            }
            session_write_close();
            $archives = uab_find_file_archives($base, $manifest);
            if (!$archives) {
                if (is_dir($base . '/site-files')) {
                    uab_copy_legacy_site_files($base . '/site-files', $base, $token);
                    echo json_encode(['ok' => true, 'part' => 0, 'next' => 1, 'total' => 1, 'done' => true, 'percent' => 96, 'message' => 'Файли скопійовано']);
                    exit;
                }
                uab_stop('В архіві відсутній внутрішній архів файлів сайту.');
            }
            $partIdx = max(0, (int) ($_POST['part'] ?? 0));
            $offset = max(0, (int) ($_POST['offset'] ?? 0));
            $totalParts = count($archives);
            if ($partIdx >= $totalParts) {
                echo json_encode(['ok' => true, 'part' => $partIdx, 'next' => 0, 'total' => 0, 'done' => true, 'percent' => 96, 'message' => 'Файли відновлено']);
                exit;
            }
            $res = uab_extract_zip_direct($archives[$partIdx], $base, $token, $offset, 350, 2.5);
            $partDone = $res['done'];
            $nextPart = $partDone ? ($partIdx + 1) : $partIdx;
            $nextOffset = $partDone ? 0 : $res['next'];
            $allDone = $partDone && ($nextPart >= $totalParts);
            $partFrac = $res['total'] > 0 ? ($res['next'] / $res['total']) : 1.0;
            $overallFrac = min(1.0, ($partIdx + $partFrac) / max(1, $totalParts));
            $percent = 78 + (int) floor(18 * $overallFrac);
            echo json_encode([
                'ok' => true,
                'part' => $nextPart,
                'next' => $nextOffset,
                'total' => $res['total'],
                'done' => $allDone,
                'percent' => $percent,
                'message' => 'Відновлення файлів (частина ' . ($partIdx + 1) . '/' . $totalParts . ': ' . $res['next'] . ' із ' . $res['total'] . ')',
            ]);
            exit;
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    try {
        $token = (string) ($_POST['installer_token'] ?? '');
        if (!$tokenHash || $installerToken === '' || !hash_equals($tokenHash, hash('sha256', $token)) || !hash_equals($tokenHash, hash('sha256', $installerToken))) {
            uab_stop('Не вдалося автоматично перевірити службові дані архіву. Переконайтеся, що розпаковано повний ZIP UA Backup.');
        }
        $tokenOk = true;
        if ($action === 'test' || $action === 'import') {
            $prevDb = $_SESSION['uab_db'] ?? null;
            $postedPass = (string) ($_POST['db_pass'] ?? '');
            $db = [
                'host' => trim((string) ($_POST['db_host'] ?? 'localhost')),
                'name' => trim((string) ($_POST['db_name'] ?? '')),
                'user' => trim((string) ($_POST['db_user'] ?? '')),
                'pass' => $postedPass,
                'prefix' => trim((string) ($_POST['db_prefix'] ?? ($manifest['table_prefix'] ?? 'wp_'))),
                'url' => rtrim(trim((string) ($_POST['site_url'] ?? '')), '/'),
            ];
            if ($action === 'import' && $postedPass === '' && is_array($prevDb)
                && ($prevDb['host'] ?? '') === $db['host']
                && ($prevDb['name'] ?? '') === $db['name']
                && ($prevDb['user'] ?? '') === $db['user']
                && ($prevDb['pass'] ?? '') !== '') {
                $db['pass'] = (string) $prevDb['pass'];
            }
            if ($db['host'] === '' || $db['name'] === '' || $db['user'] === '' || $db['url'] === '') uab_stop('Неправильно вказані дані або не всі поля заповнені.');
            uab_ident($db['prefix']);
            if (!filter_var($db['url'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $db['url'])) uab_stop('Вкажіть коректну адресу сайту з http:// або https://.');

            $mysqli = uab_mysqli_connect($db['host'], $db['user'], $db['pass'], $db['name']);
            if ($action === 'test') {
                $tables = $mysqli->query('SHOW TABLES');
                if ($tables && $tables->num_rows > 0) uab_stop('У вибраній базі вже є таблиці. Для безпечного відновлення використайте порожню базу даних.');
                $_SESSION['uab_db'] = $db;
                $_SESSION['uab_stage'] = 'tested';
                $stage = 'tested';
                $message = 'Підключення успішне. База даних порожня та готова до відновлення.';
            } else {
                if ((string) ($_POST['uab_db_imported'] ?? '') !== '1') {
                    if (!is_file($databaseFile)) uab_stop('Не знайдено файл бази даних. Спочатку розпакуйте повний ZIP-архів.');
                    $tables = $mysqli->query('SHOW TABLES');
                    if ($tables && $tables->num_rows > 0) uab_stop('База даних не порожня. Зупинено, щоб не перезаписати чужі таблиці.');
                    try {
                        session_write_close();
                        uab_import_sql($mysqli, $databaseFile, $token, $base);
                    } catch (Throwable $importError) {
                        $cleanupPrefixes = array_unique([(string) ($manifest['table_prefix'] ?? 'wp_'), $db['prefix']]);
                        $existing = $mysqli->query('SHOW TABLES');
                        if ($existing) {
                            while ($tableRow = $existing->fetch_array(MYSQLI_NUM)) {
                                $tableName = (string) $tableRow[0];
                                foreach ($cleanupPrefixes as $cleanupPrefix) {
                                    if ($cleanupPrefix !== '' && strpos($tableName, $cleanupPrefix) === 0) {
                                        $mysqli->query('DROP TABLE IF EXISTS ' . uab_ident($tableName));
                                        break;
                                    }
                                }
                            }
                        }
                        throw $importError;
                    }
                }
                $oldPrefix = (string) ($manifest['table_prefix'] ?? 'wp_');
                if ($oldPrefix !== $db['prefix']) {
                    @$mysqli->query('SET FOREIGN_KEY_CHECKS=0');
                    $res = $mysqli->query('SHOW TABLES');
                    $renames = [];
                    while ($row = $res->fetch_array(MYSQLI_NUM)) {
                        $oldName = (string) $row[0];
                        if (strpos($oldName, $oldPrefix) === 0) {
                            $newName = $db['prefix'] . substr($oldName, strlen($oldPrefix));
                            $renames[] = uab_ident($oldName) . ' TO ' . uab_ident($newName);
                        }
                    }
                    if ($renames && !$mysqli->query('RENAME TABLE ' . implode(', ', $renames))) uab_stop('Не вдалося змінити префікс таблиць: ' . $mysqli->error);
                    $metaTable = uab_ident($db['prefix'] . 'usermeta');
                    $oldPrefixEsc = $mysqli->real_escape_string($oldPrefix);
                    $newPrefixEsc = $mysqli->real_escape_string($db['prefix']);
                    $prefixLength = strlen($oldPrefix);
                    $metaUpdate = "UPDATE " . $metaTable . " SET meta_key=CONCAT('" . $newPrefixEsc . "',SUBSTRING(meta_key," . ($prefixLength + 1) . ")) WHERE LEFT(meta_key," . $prefixLength . ")='" . $oldPrefixEsc . "'";
                    if (!$mysqli->query($metaUpdate)) uab_stop('Не вдалося оновити ключі прав користувачів: ' . $mysqli->error);
                    $optionsTable = uab_ident($db['prefix'] . 'options');
                    $oldRoles = $mysqli->real_escape_string($oldPrefix . 'user_roles');
                    $newRoles = $mysqli->real_escape_string($db['prefix'] . 'user_roles');
                    if (!$mysqli->query("UPDATE " . $optionsTable . " SET option_name='" . $newRoles . "' WHERE option_name='" . $oldRoles . "'")) uab_stop('Не вдалося оновити налаштування ролей: ' . $mysqli->error);
                    @$mysqli->query('SET FOREIGN_KEY_CHECKS=1');
                }
                if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
                $_SESSION['uab_db'] = $db;
                $_SESSION['uab_stage'] = 'admins';
                $stage = 'admins';
                $message = 'Базу даних відновлено. Тепер виберіть адміністратора сайту.';
            }
            $mysqli->close();
        } elseif ($action === 'finish') {
            $db = $_SESSION['uab_db'] ?? null;
            if (!is_array($db) || ($_SESSION['uab_stage'] ?? '') !== 'admins') uab_stop('Сесію відновлення втрачено. Почніть встановлення знову.');
            session_write_close();

            $mysqli = uab_mysqli_connect($db['host'], $db['user'], $db['pass'], $db['name']);
            $admins = uab_admins($mysqli, $db['prefix']);
            $selected = (int) ($_POST['admin_id'] ?? 0);
            $newLogin = preg_replace('/[^a-zA-Z0-9_.@-]/', '', trim((string) ($_POST['new_admin_login'] ?? '')));
            $newPass = (string) ($_POST['new_admin_pass'] ?? '');
            $createNewAdmin = !$admins || (string) ($_POST['create_new_admin'] ?? '') === '1';
            $newPassForOld = (string) ($_POST['existing_admin_pass'] ?? '');

            if ($createNewAdmin) {
                if ($newLogin === '' || strlen($newPass) < 8) uab_stop('Для створення нового адміністратора вкажіть логін і пароль не коротший за 8 символів.');
                $users = uab_ident($db['prefix'] . 'users');
                $loginEsc = $mysqli->real_escape_string($newLogin);
                $exists = $mysqli->query("SELECT ID FROM " . $users . " WHERE user_login='" . $loginEsc . "' LIMIT 1");
                if ($exists && $exists->num_rows) uab_stop('Такий логін уже існує. Виберіть іншого.');
            } else {
                $valid = false;
                foreach ($admins as $admin) if ((int) $admin['ID'] === $selected) $valid = true;
                if (!$valid) uab_stop('Виберіть адміністратора зі списку або створіть нового.');
                if ($newPassForOld !== '' && strlen($newPassForOld) < 8) uab_stop('Новий пароль має містити щонайменше 8 символів.');
            }

            if ((string) ($_POST['uab_files_extracted'] ?? '') !== '1') {
                uab_set_progress($token, 78, 'Розпакування файлів сайту', $base);
                $archives = uab_find_file_archives($base, $manifest);
                if ($archives) {
                    foreach ($archives as $archivePath) {
                        uab_extract_zip_direct($archivePath, $base, $token, 0, 0, 0.0);
                    }
                } elseif (is_dir($base . '/site-files')) {
                    uab_copy_legacy_site_files($base . '/site-files', $base, $token);
                } else {
                    uab_stop('В архіві відсутній внутрішній архів файлів сайту.');
                }
            }

            uab_set_progress($token, 97, 'Оновлення конфігурації WordPress', $base);
            uab_update_config($base . '/wp-config.php', $db['name'], $db['user'], $db['pass'], $db['host'], $db['prefix'], $db['url']);
            uab_update_htaccess($base, $db['url']);

            uab_set_progress($token, 98, 'Оновлення адрес та адміністратора', $base);
            if ($createNewAdmin) {
                $users = uab_ident($db['prefix'] . 'users');
                $meta = uab_ident($db['prefix'] . 'usermeta');
                $email = 'admin-' . substr(hash('sha256', $newLogin), 0, 12) . '@example.invalid';
                $hash = uab_wp_hash_password($newPass);
                $stmt = $mysqli->prepare("INSERT INTO " . $users . " (user_login,user_pass,user_nicename,user_email,user_registered,display_name) VALUES (?,?,?,?,NOW(),?)");
                $nice = $newLogin; $display = $newLogin;
                $stmt->bind_param('sssss', $newLogin, $hash, $nice, $email, $display);
                if (!$stmt->execute()) uab_stop('Не вдалося створити адміністратора: ' . $stmt->error);
                $newId = $stmt->insert_id; $stmt->close();
                $capKey = $db['prefix'] . 'capabilities'; $capValue = serialize(['administrator' => true]);
                $levelKey = $db['prefix'] . 'user_level'; $levelValue = '10';
                $stmt = $mysqli->prepare("INSERT INTO " . $meta . " (user_id,meta_key,meta_value) VALUES (?,?,?),(?,?,?)");
                $stmt->bind_param('ississ', $newId, $capKey, $capValue, $newId, $levelKey, $levelValue);
                if (!$stmt->execute()) uab_stop('Не вдалося призначити права адміністратора: ' . $stmt->error);
                $stmt->close();
            } elseif ($newPassForOld !== '') {
                $users = uab_ident($db['prefix'] . 'users');
                $hash = uab_wp_hash_password($newPassForOld);
                $stmt = $mysqli->prepare("UPDATE " . $users . " SET user_pass=? WHERE ID=?");
                $stmt->bind_param('si', $hash, $selected);
                if (!$stmt->execute()) uab_stop('Не вдалося змінити пароль адміністратора.');
                $stmt->close();
            }

            uab_rewrite_urls(
                $mysqli,
                $db['prefix'],
                [(string) ($manifest['home_url'] ?? ''), (string) ($manifest['site_url'] ?? '')],
                $db['url']
            );
            $mysqli->close();

            if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
            unset($_SESSION['uab_db'], $_SESSION['uab_stage']);
            $_SESSION['uab_done_url'] = $db['url'];
            uab_set_progress($token, 100, 'Відновлення завершено успішно', $base);
            uab_cleanup($base, $token);
            $stage = 'done';
            $message = 'Готово! Сайт відновлено. Службові файли інсталятора очищено.';
        } else {
            uab_stop('Невідома дія інсталятора.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (!empty($token)) {
            uab_set_progress($token, 0, 'Помилка: ' . $error, $base);
        }
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
        $stage = isset($_SESSION['uab_stage']) ? (string) $_SESSION['uab_stage'] : $stage;
    }
}

$detectedUrl = uab_detect_site_url();
$dbForm = $_SESSION['uab_db'] ?? [
    'host' => 'localhost', 'name' => '', 'user' => 'root', 'pass' => '',
    'prefix' => (string) ($manifest['table_prefix'] ?? 'wp_'), 'url' => $detectedUrl,
];
if (empty($dbForm['url']) && $detectedUrl !== '') {
    $dbForm['url'] = $detectedUrl;
}
$hasSavedPass = is_array($_SESSION['uab_db'] ?? null) && ((string) ($_SESSION['uab_db']['pass'] ?? '')) !== '';
$adminList = [];
if ($stage === 'admins' && isset($_SESSION['uab_db'])) {
    $d = $_SESSION['uab_db'];
    try {
        $m = uab_mysqli_connect($d['host'], $d['user'], $d['pass'], $d['name']);
        $adminList = uab_admins($m, $d['prefix']);
        $m->close();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>UA Backup — встановлення</title>
<style>
*{box-sizing:border-box}body{font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#f3f6fa;margin:0;padding:24px;color:#172033}.box{max-width:720px;margin:25px auto;background:#fff;padding:28px;border-radius:16px;box-shadow:0 8px 35px #15294b12}h1{margin-top:0}label{display:block;font-weight:600;margin:14px 0 6px}input,select{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.button{display:inline-block;margin-top:20px;padding:13px 20px;border:0;border-radius:8px;background:#1769d2;color:#fff;font-size:16px;font-weight:700;cursor:pointer}.msg,.err{padding:13px;border-radius:8px;margin:15px 0}.msg{background:#e9f7ef;color:#17633a}.err{background:#fff0f0;color:#a11b1b}.hint{color:#64748b;font-size:14px}.admin{padding:12px;border:1px solid #e2e8f0;border-radius:9px;margin:8px 0}.admin input{width:auto}.admin-create{margin-top:22px;padding:16px;border:1px solid #e2e8f0;border-radius:10px}.admin-create-heading{display:flex;align-items:center;justify-content:space-between;gap:12px}.plus-toggle{width:38px;height:38px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;color:#172033;font-size:24px;line-height:1;cursor:pointer}.password-field{display:flex;gap:8px;align-items:center}.password-field input{flex:1;min-width:0}.toggle-password{padding:10px 13px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;color:#172033;font:inherit;cursor:pointer}.done a{display:inline-block;margin:8px 8px 0 0}
@media(max-width:600px){.grid{grid-template-columns:1fr}.box{padding:20px;margin:0}}
</style></head><body><main class="box"><h1>UA Backup — встановлення сайту</h1>
<?php if ($message): ?><div class="msg"><?php echo uab_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="err"><?php echo uab_h($error); ?></div><?php endif; ?>
<?php if ($stage !== 'done'): ?>
<div id="uab-restore-progress" style="display:none;margin:18px 0;padding:14px;background:#f1f5f9;border-radius:10px">
<div style="height:18px;background:#dbe3ee;border-radius:20px;overflow:hidden"><div id="uab-restore-bar" style="height:100%;width:0;background:#1769d2;transition:width .25s"></div></div>
<p id="uab-restore-label" class="hint">Підготовка відновлення...</p></div>
<form method="post">
<input type="hidden" name="installer_token" value="<?php echo uab_h($installerToken); ?>">
<?php if ($stage !== 'admins'): ?>
<h2>Підключення до бази даних</h2><p class="hint">Спочатку перевіряється підключення. Відновлення дозволене лише в порожню базу даних, щоб не пошкодити наявний сайт. Підтримуються як домени хостингу, так і <code>localhost</code> / <code>127.0.0.1</code> із нестандартним портом (напр. <code>localhost:8889</code>).</p>
<div class="grid"><div><label>Хост БД</label><input name="db_host" value="<?php echo uab_h($dbForm['host']); ?>" placeholder="localhost або localhost:3306" required></div><div><label>Назва БД</label><input name="db_name" value="<?php echo uab_h($dbForm['name']); ?>" required></div><div><label>Користувач БД</label><input name="db_user" value="<?php echo uab_h($dbForm['user']); ?>" required></div><div><label>Пароль БД</label><input type="password" name="db_pass" value="" placeholder="<?php echo $stage === 'tested' && $hasSavedPass ? 'Збережено після перевірки (необов’язково)' : ''; ?>" autocomplete="new-password" autocapitalize="off" spellcheck="false"></div><div><label>Префікс таблиць</label><input name="db_prefix" value="<?php echo uab_h($dbForm['prefix']); ?>" required></div><div><label>Нова адреса сайту</label><input name="site_url" value="<?php echo uab_h($dbForm['url']); ?>" placeholder="https://example.com або http://localhost/site" required></div></div>
<button class="button" name="uab_action" value="test">Перевірити підключення</button>
<?php if ($stage === 'tested'): ?><button class="button" name="uab_action" value="import" onclick="return confirm('Почати відновлення бази даних?')">Відновити базу даних</button><?php endif; ?>
<?php else: ?>
<h2>Адміністратор сайта</h2><p class="hint">За замовчуванням буде використано адміністратора з резервної копії. Зміну пароля та створення додаткового адміністратора можна пропустити.</p>
<?php if ($adminList): ?>
<p class="hint">Виберіть наявного адміністратора. Якщо залишити пароль нижче порожнім, його старий пароль збережеться.</p>
<?php foreach ($adminList as $index => $admin): ?><label class="admin"><input type="radio" name="admin_id" value="<?php echo (int) $admin['ID']; ?>" <?php echo $index === 0 ? 'checked' : ''; ?> required> <?php echo uab_h($admin['user_login'] . ' — ' . $admin['user_email']); ?></label><?php endforeach; ?>
<label for="existing_admin_pass">Змінити пароль вибраного адміністратора (необов’язково)</label><div class="password-field"><input id="existing_admin_pass" type="password" name="existing_admin_pass" minlength="8" autocomplete="new-password"><button type="button" class="toggle-password" aria-label="Показати пароль" aria-pressed="false">👁</button></div>
<?php else: ?><p class="hint">У резервній копії адміністраторів не знайдено. Для входу потрібно створити нового адміністратора.</p><?php endif; ?>
<div class="admin-create">
<div class="admin-create-heading"><strong>Створити нового адміністратора</strong><button type="button" id="toggle-new-admin" class="plus-toggle" aria-expanded="<?php echo $adminList ? 'false' : 'true'; ?>" aria-controls="new-admin-fields"><?php echo $adminList ? '+' : '−'; ?></button></div>
<input type="hidden" id="create_new_admin" name="create_new_admin" value="<?php echo $adminList ? '0' : '1'; ?>">
<div id="new-admin-fields" <?php echo $adminList ? 'hidden' : ''; ?>>
<p class="hint">Заповніть ці поля лише якщо потрібен окремий обліковий запис адміністратора.</p>
<label for="new_admin_login">Логін нового адміністратора</label><input id="new_admin_login" name="new_admin_login" autocomplete="off" <?php echo $adminList ? 'disabled' : 'required'; ?>>
<label for="new_admin_pass">Пароль нового адміністратора (мінімум 8 символів)</label><div class="password-field"><input id="new_admin_pass" type="password" name="new_admin_pass" minlength="8" autocomplete="new-password" <?php echo $adminList ? 'disabled' : 'required'; ?>><button type="button" class="toggle-password" aria-label="Показати пароль" aria-pressed="false">👁</button></div>
</div></div>
<button class="button" name="uab_action" value="finish" onclick="return confirm('Завершити відновлення сайту?')">Завершити встановлення</button>
<?php endif; ?></form>
<?php else: ?><div class="done"><h2>Сайт відновлено</h2><p>Відкрийте сайт або увійдіть до панелі керування.</p><a class="button" href="<?php echo uab_h($_SESSION['uab_done_url'] ?? '/'); ?>">Перейти на сайт</a><a class="button" href="<?php echo uab_h(rtrim((string) ($_SESSION['uab_done_url'] ?? ''), '/') . '/wp-admin/'); ?>">Відкрити адмінку</a></div><?php endif; ?>
</main>
<script>
(function(){
 const form=document.querySelector('form');
 if(!form)return;
 const createToggle=document.getElementById('create_new_admin');
 const newFields=document.getElementById('new-admin-fields');
 const toggleNewAdmin=document.getElementById('toggle-new-admin');
 const newLogin=document.getElementById('new_admin_login');
 const newPass=document.getElementById('new_admin_pass');
 if(createToggle&&newFields&&toggleNewAdmin){
  toggleNewAdmin.addEventListener('click',()=>{
   const enabled=createToggle.value!=='1';
   createToggle.value=enabled?'1':'0';
   newFields.hidden=!enabled;
   toggleNewAdmin.textContent=enabled?'−':'+';
   toggleNewAdmin.setAttribute('aria-expanded',enabled?'true':'false');
   if(newLogin){newLogin.disabled=!enabled;newLogin.required=enabled;}
   if(newPass){newPass.disabled=!enabled;newPass.required=enabled;}
  });
 }
 form.querySelectorAll('.toggle-password').forEach(button=>{
  button.addEventListener('click',()=>{
   const input=button.parentElement.querySelector('input');
   if(!input)return;
   const show=input.type==='password';
   input.type=show?'text':'password';
   button.textContent=show?'🙈':'👁';
   button.setAttribute('aria-label',show?'Приховати пароль':'Показати пароль');
   button.setAttribute('aria-pressed',show?'true':'false');
  });
 });
 form.addEventListener('submit',async function(event){
  const action=event.submitter?event.submitter.value:'';
  if(action!=='import'&&action!=='finish')return;
  event.preventDefault();
  const token=form.querySelector('[name="installer_token"]').value;
  const panel=document.getElementById('uab-restore-progress');
  const bar=document.getElementById('uab-restore-bar');
  const label=document.getElementById('uab-restore-label');
  panel.style.display='block';
  const buttons=form.querySelectorAll('button[type="submit"], button:not([type])');
  buttons.forEach(b=>{b.disabled=true;});

  try{
   const payload=new FormData(form);
   if(event.submitter && event.submitter.name){
    payload.set(event.submitter.name,event.submitter.value);
   }
   if(action==='import'){
    let offset=0;
    let done=false;
    while(!done){
     const sqlBody=new FormData(form);
     sqlBody.set('uab_action','import_chunk');
     sqlBody.set('offset',String(offset));
     const sqlRes=await fetch(location.href,{method:'POST',body:sqlBody});
     const sqlData=await sqlRes.json();
     if(!sqlRes.ok||!sqlData.ok){
      throw new Error((sqlData&&sqlData.message)?sqlData.message:'Помилка імпорту бази даних.');
     }
     bar.style.width=(sqlData.percent||10)+'%';
     label.textContent=(sqlData.percent||10)+'% — '+(sqlData.message||'Імпорт бази даних...');
     offset=sqlData.next_offset||0;
     done=Boolean(sqlData.done);
    }
    payload.set('uab_db_imported','1');
    bar.style.width='75%';
    label.textContent='75% — Завершення імпорту бази даних...';
   }
   if(action==='finish'){
    let part=0;
    let offset=0;
    let done=false;
    while(!done){
     const chunkBody=new URLSearchParams({
      uab_action:'extract_chunk',
      installer_token:token,
      part:String(part),
      offset:String(offset)
     });
     const chunkRes=await fetch(location.href,{method:'POST',body:chunkBody});
     const chunkData=await chunkRes.json();
     if(!chunkRes.ok||!chunkData.ok){
      throw new Error((chunkData&&chunkData.message)?chunkData.message:'Помилка розпакування файлів.');
     }
     bar.style.width=(chunkData.percent||80)+'%';
     label.textContent=(chunkData.percent||80)+'% — '+(chunkData.message||'Розпакування файлів...');
     part=chunkData.part||0;
     offset=chunkData.next||0;
     done=Boolean(chunkData.done);
    }
    payload.set('uab_files_extracted','1');
    bar.style.width='97%';
    label.textContent='97% — Завершення налаштування WordPress...';
   }
   const response=await fetch(location.href,{method:'POST',body:payload});
   const html=await response.text();
   document.open();document.write(html);document.close();
  }catch(e){
   buttons.forEach(b=>{b.disabled=false;});
   label.textContent=(e&&e.message&&e.message!=='Failed to fetch')?('Помилка: '+e.message):'Помилка з’єднання. Перевірте стан бази даних перед повторною спробою.';
  }
 });
})();
</script></body></html>
