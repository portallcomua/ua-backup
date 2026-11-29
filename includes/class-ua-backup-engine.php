<?php
defined('ABSPATH') || exit;

class UA_Backup_Engine {
    private static $active_run_id = '';

    private const STORE_EXTENSIONS = [
        'jpg' => 1, 'jpeg' => 1, 'jpe' => 1, 'png' => 1, 'gif' => 1, 'webp' => 1,
        'avif' => 1, 'heic' => 1, 'heif' => 1, 'ico' => 1, 'tif' => 1, 'tiff' => 1, 'bmp' => 1,
        'mp4' => 1, 'm4v' => 1, 'mov' => 1, 'avi' => 1, 'wmv' => 1, 'mkv' => 1, 'webm' => 1, 'flv' => 1,
        'mp3' => 1, 'm4a' => 1, 'ogg' => 1, 'oga' => 1, 'ogv' => 1, 'wav' => 1, 'flac' => 1, 'aac' => 1, 'wma' => 1,
        'woff' => 1, 'woff2' => 1, 'eot' => 1, 'otf' => 1, 'ttf' => 1,
        'pdf' => 1, 'zip' => 1, 'gz' => 1, 'tgz' => 1, 'bz2' => 1, 'xz' => 1, '7z' => 1, 'rar' => 1, 'tar' => 1,
        'swf' => 1, 'jar' => 1, 'apk' => 1, 'exe' => 1, 'bin' => 1, 'dmg' => 1, 'iso' => 1,
    ];

    private const EXCLUDED_PREFIXES = [
        'wp-content/cache/',
        'wp-content/litespeed/',
        'wp-content/et-cache/',
        'wp-content/upgrade/',
        'wp-content/updraft/',
        'wp-content/ai1wm-backups/',
        'wp-content/wpvividbackups/',
        'wp-content/backups-dup-lite/',
        'wp-content/backups-dup-pro/',
    ];

    public static function backup_dir(): string {
        return WP_CONTENT_DIR . '/ua-backups';
    }

    public static function list_backups(): array {
        $dir = self::backup_dir();
        if (!is_dir($dir)) return [];
        $files = glob($dir . '/ua-backup-*.zip') ?: [];
        usort($files, static function ($a, $b) { return (int) filemtime($b) <=> (int) filemtime($a); });
        return array_map(static function ($file) {
            return ['name' => basename($file), 'size' => (int) filesize($file), 'time' => (int) filemtime($file)];
        }, $files);
    }

    private static function progress_file(string $runId): string {
        $clean = preg_replace('/[^a-f0-9]/i', '', $runId);
        return self::backup_dir() . '/.progress-' . ($clean !== '' ? $clean : 'default') . '.json';
    }

    private static function update_progress($percent, $message, bool $done = false, array $extra = []): void {
        $payload = array_merge([
            'run_id' => self::$active_run_id,
            'percent' => max(0, min(100, (int) $percent)),
            'message' => (string) $message,
            'done' => $done,
            'updated_at' => time(),
        ], $extra);

        $dir = self::backup_dir();
        if (self::$active_run_id !== '' && is_dir($dir) && is_writable($dir)) {
            @file_put_contents(self::progress_file(self::$active_run_id), json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
        } else {
            $key = 'uab_progress_' . (function_exists('get_current_user_id') ? get_current_user_id() : 0);
            if (function_exists('set_transient')) {
                set_transient($key, $payload, 30 * MINUTE_IN_SECONDS);
            }
        }
    }

    public static function reset_progress(string $runId = ''): void {
        self::$active_run_id = preg_replace('/[^a-f0-9]/i', '', $runId);
        self::update_progress(0, 'Підготовка резервної копії');
    }

    public static function progress(string $runId = ''): array {
        $clean = preg_replace('/[^a-f0-9]/i', '', $runId);
        if ($clean !== '') {
            $pFile = self::progress_file($clean);
            if (is_file($pFile)) {
                clearstatcache(true, $pFile);
                $raw = @file_get_contents($pFile);
                $data = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($data)) return $data;
            }
        }
        $key = 'uab_progress_' . (function_exists('get_current_user_id') ? get_current_user_id() : 0);
        $data = function_exists('get_transient') ? get_transient($key) : false;
        if (!is_array($data)) return ['run_id' => $runId, 'percent' => 0, 'message' => 'Очікування'];
        if ($runId !== '' && (!isset($data['run_id']) || !hash_equals((string) $data['run_id'], $runId))) {
            return ['run_id' => $runId, 'percent' => 0, 'message' => 'Запуск резервного копіювання'];
        }
        return $data;
    }

    private static function apply_entry_compression(ZipArchive $zip, string $entryName, string $relativePath): void {
        if (!method_exists($zip, 'setCompressionName')) return;
        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if ($ext !== '' && isset(self::STORE_EXTENSIONS[$ext])) {
            @$zip->setCompressionName($entryName, ZipArchive::CM_STORE);
        } else {
            @$zip->setCompressionName($entryName, ZipArchive::CM_DEFLATE, 1);
        }
    }

    private static function is_excluded_relative(string $relative): bool {
        if ($relative === '' || $relative === '.maintenance' || $relative === 'installer.php' || $relative === 'ua-backup.json' || $relative === 'database.sql' || $relative === 'site-files.zip') {
            return true;
        }
        if ($relative === '.ua-backup-private' || strpos($relative, '.ua-backup-private/') === 0) {
            return true;
        }
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (strpos($relative, $prefix) === 0 || rtrim($prefix, '/') === $relative) {
                return true;
            }
        }
        return false;
    }

    private static function remove_tree(string $dir): void {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            if ($item->isDir() && !$item->isLink()) @rmdir($item->getPathname());
            else @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private static function cleanup_stale_workdirs(string $dir): void {
        $items = @glob($dir . '/.work-*') ?: [];
        $cutoff = time() - 6 * 3600;
        foreach ($items as $item) {
            if (is_dir($item) && (int) @filemtime($item) < $cutoff) {
                self::remove_tree($item);
            }
        }
        $pFiles = @glob($dir . '/.progress-*.json') ?: [];
        foreach ($pFiles as $pf) {
            if (is_file($pf) && (int) @filemtime($pf) < $cutoff) {
                @unlink($pf);
            }
        }
    }

    public static function inspect_tables(): array {
        global $wpdb;
        $baseTables = [];
        $views = [];
        if (method_exists($wpdb, 'get_results')) {
            $full = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
            if (is_array($full) && $full) {
                foreach ($full as $entry) {
                    $tName = (string) ($entry[0] ?? '');
                    $tType = strtoupper((string) ($entry[1] ?? 'BASE TABLE'));
                    if ($tName === '' || strpos($tName, "\0") !== false) continue;
                    if ($tType === 'VIEW') $views[] = $tName;
                    else $baseTables[] = $tName;
                }
            }
        }
        if (!$baseTables && !$views) {
            $tables = $wpdb->get_col('SHOW TABLES');
            if (!is_array($tables) || !$tables) throw new RuntimeException('Не вдалося отримати список таблиць БД: ' . $wpdb->last_error);
            foreach ($tables as $t) {
                $t = (string) $t;
                if ($t !== '' && strpos($t, "\0") === false) $baseTables[] = $t;
            }
        }
        return ['tables' => $baseTables, 'views' => $views];
    }

    public static function table_metadata(string $table): array {
        global $wpdb;
        $quoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $table) . chr(96);
        $insertCols = [];
        $pkCol = '';
        $pkCount = 0;
        $pkIsInt = false;
        if (method_exists($wpdb, 'get_results')) {
            $cols = $wpdb->get_results('SHOW COLUMNS FROM ' . $quoted, ARRAY_A);
            if (is_array($cols) && $cols) {
                $hasGenerated = false;
                foreach ($cols as $col) {
                    $field = (string) ($col['Field'] ?? '');
                    $extra = strtoupper((string) ($col['Extra'] ?? ''));
                    $key = strtoupper((string) ($col['Key'] ?? ''));
                    $type = (string) ($col['Type'] ?? '');
                    if ($key === 'PRI') {
                        $pkCount++;
                        $pkCol = $field;
                        $pkIsInt = (bool) preg_match('/^(?:tiny|small|medium|big)?int\b/i', $type);
                    }
                    if (strpos($extra, 'GENERATED') !== false) {
                        $hasGenerated = true;
                    } elseif ($field !== '') {
                        $insertCols[] = $field;
                    }
                }
                if (!$hasGenerated) $insertCols = [];
            }
        }
        if ($pkCount !== 1 || !$pkIsInt) {
            $pkCol = '';
        }
        $selectExpr = $insertCols
            ? implode(',', array_map(static function ($c) { return chr(96) . str_replace(chr(96), chr(96) . chr(96), $c) . chr(96); }, $insertCols))
            : '*';
        $insertHead = $insertCols
            ? 'INSERT INTO ' . $quoted . ' (' . $selectExpr . ') VALUES '
            : 'INSERT INTO ' . $quoted . ' VALUES ';
        return [
            'quoted' => $quoted,
            'select_expr' => $selectExpr,
            'insert_head' => $insertHead,
            'pk_col' => $pkCol,
        ];
    }

    public static function step_backup(string $runId, string $phase): array {
        if (!class_exists('ZipArchive')) throw new RuntimeException('На сервері не увімкнено PHP ZipArchive.');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $cleanId = preg_replace('/[^a-f0-9]/i', '', $runId);
        if (!preg_match('/^[a-f0-9]{24,64}$/', $cleanId)) {
            throw new RuntimeException('Некоректний ідентифікатор запуску.');
        }
        self::$active_run_id = $cleanId;

        $dir = self::backup_dir();
        if (!is_dir($dir) && !wp_mkdir_p($dir)) throw new RuntimeException('Не вдалося створити папку резервних копій.');
        if (!is_writable($dir)) throw new RuntimeException('Папка резервних копій недоступна для запису.');

        $workDir = $dir . '/.work-' . $cleanId;
        $stateFile = $workDir . '/state.json';

        if ($phase === 'init') {
            self::cleanup_stale_workdirs($dir);
            $lock = $dir . '/.backup.lock';
            $lockHandle = @fopen($lock, 'c');
            if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
                if (is_resource($lockHandle)) fclose($lockHandle);
                throw new RuntimeException('Створення іншої резервної копії вже виконується.');
            }
            if (is_dir($workDir)) self::remove_tree($workDir);
            if (!@mkdir($workDir, 0755, true) && !is_dir($workDir)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
                throw new RuntimeException('Не вдалося створити робочу папку резервної копії.');
            }
            @file_put_contents($workDir . '/.htaccess', "Deny from all\n");

            $stamp = gmdate('Y-m-d_H-i-s');
            $installerToken = bin2hex(random_bytes(16));
            $host = sanitize_title((string) parse_url(home_url(), PHP_URL_HOST));
            $filename = 'ua-backup-' . ($host ?: 'wordpress') . '-' . $stamp . '.zip';
            $schema = self::inspect_tables();

            $sqlPath = $workDir . '/database.sql';
            $fh = @fopen($sqlPath, 'wb');
            if (!$fh) throw new RuntimeException('Не вдалося створити SQL-файл.');
            fwrite($fh, "-- UA Backup database export\nSET NAMES utf8mb4;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n\n");
            fclose($fh);

            $state = [
                'run_id' => $cleanId,
                'filename' => $filename,
                'final_path' => $dir . '/' . $filename,
                'installer_token' => $installerToken,
                'tables' => $schema['tables'],
                'views' => $schema['views'],
                'table_idx' => 0,
                'table_started' => false,
                'pk_col' => '',
                'pk_last' => null,
                'row_offset' => 0,
                'rows_exported' => 0,
                'file_byte_offset' => 0,
                'total_files' => 0,
                'total_bytes' => 0,
                'processed_files' => 0,
                'processed_bytes' => 0,
                'part_index' => 0,
                'parts' => [],
                'phase' => 'db',
            ];
            @file_put_contents($stateFile, json_encode($state), LOCK_EX);
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);

            self::update_progress(3, 'Експорт бази даних...');
            return ['done' => false, 'phase' => 'db', 'percent' => 3, 'message' => 'Експорт бази даних...'];
        }

        if (!is_file($stateFile)) {
            throw new RuntimeException('Робочу сесію резервного копіювання не знайдено. Спробуйте ще раз.');
        }
        $state = json_decode((string) file_get_contents($stateFile), true);
        if (!is_array($state)) throw new RuntimeException('Пошкоджено стан резервного копіювання.');

        try {
            if ($phase === 'db') {
                return self::step_db($workDir, $stateFile, $state);
            }
            if ($phase === 'scan') {
                return self::step_scan($workDir, $stateFile, $state, $dir);
            }
            if ($phase === 'zip') {
                return self::step_zip($workDir, $stateFile, $state);
            }
            if ($phase === 'assemble') {
                return self::step_assemble($workDir, $dir, $state);
            }
            throw new RuntimeException('Невідомий етап резервного копіювання.');
        } catch (Throwable $e) {
            self::update_progress(0, 'Помилка: ' . $e->getMessage());
            self::remove_tree($workDir);
            throw $e;
        }
    }

    private static function step_db(string $workDir, string $stateFile, array $state): array {
        global $wpdb;
        $sqlPath = $workDir . '/database.sql';
        $fh = @fopen($sqlPath, 'ab');
        if (!$fh) throw new RuntimeException('Не вдалося відкрити SQL-файл для запису.');
        $write = static function ($line) use ($fh) {
            if (fwrite($fh, $line) === false) throw new RuntimeException('Помилка запису SQL-файлу.');
        };

        $t0 = microtime(true);
        $tables = $state['tables'];
        $totalTables = max(1, count($tables));
        $limit = 500;

        try {
            while ($state['table_idx'] < count($tables)) {
                $table = (string) $tables[$state['table_idx']];
                $meta = self::table_metadata($table);
                $quoted = $meta['quoted'];

                if (empty($state['table_started'])) {
                    $create = $wpdb->get_row('SHOW CREATE TABLE ' . $quoted, ARRAY_N);
                    if (!$create || empty($create[1])) throw new RuntimeException('Не вдалося прочитати структуру таблиці ' . $table . ': ' . $wpdb->last_error);
                    $write('DROP TABLE IF EXISTS ' . $quoted . ";\n" . $create[1] . ";\n\n");
                    $state['table_started'] = true;
                    $state['pk_col'] = $meta['pk_col'];
                    $state['pk_last'] = null;
                    $state['row_offset'] = 0;
                }

                $pkCol = (string) ($state['pk_col'] ?? '');
                $finishedTable = false;

                while (true) {
                    if ($pkCol !== '') {
                        $pkQuoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $pkCol) . chr(96);
                        if ($state['pk_last'] !== null) {
                            $sql = 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' WHERE ' . $pkQuoted . ' > ' . (int) $state['pk_last'] . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit;
                        } else {
                            $sql = 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit;
                        }
                    } else {
                        $sql = 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' LIMIT ' . (int) $state['row_offset'] . ', ' . $limit;
                    }

                    $rows = $wpdb->get_results($sql, ARRAY_A);
                    if ($rows === null || $wpdb->last_error) throw new RuntimeException('Помилка читання таблиці ' . $table . ': ' . $wpdb->last_error);

                    $batch = [];
                    $batchLen = 0;
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($row as $value) $values[] = is_null($value) ? 'NULL' : "'" . self::sql_escape((string) $value) . "'";
                        $tuple = '(' . implode(',', $values) . ')';
                        $batch[] = $tuple;
                        $batchLen += strlen($tuple) + 1;
                        if (count($batch) >= 100 || $batchLen >= 524288) {
                            $write($meta['insert_head'] . implode(',', $batch) . ";\n");
                            $batch = [];
                            $batchLen = 0;
                        }
                    }
                    if ($batch) $write($meta['insert_head'] . implode(',', $batch) . ";\n");

                    $count = count($rows);
                    $state['rows_exported'] += $count;
                    if ($pkCol !== '' && $count > 0) {
                        $lastRow = end($rows);
                        $state['pk_last'] = (int) $lastRow[$pkCol];
                    } else {
                        $state['row_offset'] += $count;
                    }

                    if ($count < $limit) {
                        $write("\n");
                        $finishedTable = true;
                        break;
                    }
                    if ((microtime(true) - $t0) >= 1.8) {
                        break;
                    }
                }

                if ($finishedTable) {
                    $state['table_idx']++;
                    $state['table_started'] = false;
                    $state['pk_col'] = '';
                    $state['pk_last'] = null;
                    $state['row_offset'] = 0;
                }

                if ((microtime(true) - $t0) >= 1.8) {
                    break;
                }
            }

            if ($state['table_idx'] >= count($tables)) {
                foreach ($state['views'] as $view) {
                    $quoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), (string) $view) . chr(96);
                    $create = $wpdb->get_row('SHOW CREATE VIEW ' . $quoted, ARRAY_N);
                    if ($create && !empty($create[1])) {
                        $viewSql = preg_replace('/\sDEFINER\s*=\s*`[^`]+`@`[^`]+`/i', '', (string) $create[1]);
                        $viewSql = preg_replace('/\sSQL\s+SECURITY\s+DEFINER/i', ' SQL SECURITY INVOKER', (string) $viewSql);
                        $write('DROP VIEW IF EXISTS ' . $quoted . ";\n" . $viewSql . ";\n\n");
                    }
                }
                $write("SET FOREIGN_KEY_CHECKS=1;\n");
                $state['phase'] = 'scan';
                @file_put_contents($stateFile, json_encode($state), LOCK_EX);
                self::update_progress(20, 'Базу даних збережено. Сканування файлів...');
                return ['done' => false, 'phase' => 'scan', 'percent' => 20, 'message' => 'Базу даних збережено. Сканування файлів...'];
            }

            @file_put_contents($stateFile, json_encode($state), LOCK_EX);
            $percent = 3 + (int) floor(16 * $state['table_idx'] / $totalTables);
            $msg = 'Експорт бази даних: ' . $state['table_idx'] . ' / ' . $totalTables . ' таблиць';
            self::update_progress($percent, $msg);
            return ['done' => false, 'phase' => 'db', 'percent' => $percent, 'message' => $msg];
        } finally {
            fclose($fh);
        }
    }

    private static function step_scan(string $workDir, string $stateFile, array $state, string $backupDir): array {
        $root = realpath(untrailingslashit(ABSPATH));
        if (!$root || !is_dir($root)) throw new RuntimeException('Не вдалося визначити кореневу папку WordPress.');
        $backupReal = realpath($backupDir);
        $listPath = $workDir . '/files.tsv';
        $fh = @fopen($listPath, 'wb');
        if (!$fh) throw new RuntimeException('Не вдалося створити список файлів.');

        $dirIterator = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filterIterator = new RecursiveCallbackFilterIterator($dirIterator, static function ($current) use ($root, $backupReal) {
            $real = $current->getRealPath();
            if ($real === false) return false;
            if ($backupReal && ($real === $backupReal || strpos($real, $backupReal . DIRECTORY_SEPARATOR) === 0)) return false;
            $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
            if ($relative === '.ua-backup-private' || strpos($relative, '.ua-backup-private/') === 0) return false;
            foreach (self::EXCLUDED_PREFIXES as $prefix) {
                if ($relative === rtrim($prefix, '/') || strpos($relative, $prefix) === 0) return false;
            }
            if ($current->isDir() && !$current->isReadable()) return false;
            return true;
        });
        $iterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::LEAVES_ONLY);

        $totalFiles = 0;
        $totalBytes = 0;
        $hasWpConfig = false;
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink() || !$file->isReadable()) continue;
            $real = $file->getRealPath();
            if (!$real || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) continue;
            $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
            if (self::is_excluded_relative($relative)) continue;
            if ($relative === 'wp-config.php') $hasWpConfig = true;
            $size = (int) $file->getSize();
            fwrite($fh, $size . "\t" . $relative . "\t" . $real . "\n");
            $totalFiles++;
            $totalBytes += $size;
        }
        if (!$hasWpConfig) {
            $parentConfig = dirname($root) . DIRECTORY_SEPARATOR . 'wp-config.php';
            if (is_file($parentConfig) && is_readable($parentConfig)) {
                $size = (int) filesize($parentConfig);
                fwrite($fh, $size . "\twp-config.php\t" . $parentConfig . "\n");
                $totalFiles++;
                $totalBytes += $size;
            }
        }
        fclose($fh);

        $state['total_files'] = $totalFiles;
        $state['total_bytes'] = max(1, $totalBytes);
        $state['phase'] = $totalFiles > 0 ? 'zip' : 'assemble';
        @file_put_contents($stateFile, json_encode($state), LOCK_EX);

        $msg = 'Знайдено файлів: ' . $totalFiles;
        self::update_progress(24, $msg);
        return ['done' => false, 'phase' => $state['phase'], 'percent' => 24, 'message' => $msg];
    }

    private static function step_zip(string $workDir, string $stateFile, array $state): array {
        $listPath = $workDir . '/files.tsv';
        $fh = @fopen($listPath, 'rb');
        if (!$fh) throw new RuntimeException('Не вдалося прочитати список файлів.');
        if ($state['file_byte_offset'] > 0) {
            fseek($fh, (int) $state['file_byte_offset']);
        }

        $partIndex = (int) $state['part_index'];
        $partName = sprintf('site-files-%04d.zip', $partIndex + 1);
        $partPath = $workDir . '/' . $partName;

        $partZip = new ZipArchive();
        if ($partZip->open($partPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            fclose($fh);
            throw new RuntimeException('Не вдалося створити частину архіву файлів.');
        }

        $t0 = microtime(true);
        $addedCount = 0;
        $addedBytes = 0;
        $maxPartBytes = 80 * 1024 * 1024;
        $maxPartFiles = 1000;
        $eof = false;

        while (true) {
            $line = fgets($fh);
            if ($line === false) {
                $eof = true;
                break;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') continue;
            $cols = explode("\t", $line, 3);
            if (count($cols) !== 3) continue;
            $fSize = (int) $cols[0];
            $relative = $cols[1];
            $real = $cols[2];
            if (!is_file($real) || !is_readable($real)) continue;
            if (!$partZip->addFile($real, $relative)) {
                $partZip->close();
                fclose($fh);
                throw new RuntimeException('Не вдалося додати файл до архіву: ' . $relative);
            }
            self::apply_entry_compression($partZip, $relative, $relative);
            $addedCount++;
            $addedBytes += $fSize;
            $state['processed_files']++;
            $state['processed_bytes'] += $fSize;

            if ($addedCount >= $maxPartFiles || $addedBytes >= $maxPartBytes || (microtime(true) - $t0) >= 1.8) {
                break;
            }
        }

        $nextOffset = ftell($fh);
        if (feof($fh)) $eof = true;
        fclose($fh);

        if ($addedCount > 0) {
            if (!$partZip->close()) {
                throw new RuntimeException('Не вдалося завершити частину архіву файлів.');
            }
            $state['parts'][] = $partName;
            $state['part_index']++;
        } else {
            @$partZip->close();
            if (is_file($partPath)) @unlink($partPath);
        }

        $state['file_byte_offset'] = (int) $nextOffset;
        if ($eof) {
            $state['phase'] = 'assemble';
        }
        @file_put_contents($stateFile, json_encode($state), LOCK_EX);

        $ratio = min(1.0, $state['processed_bytes'] / max(1, (int) $state['total_bytes']));
        $percent = $eof ? 89 : (24 + (int) floor(64 * $ratio));
        $msg = $eof
            ? 'Усі файли підготовлено. Фінальна збірка архіву...'
            : ('Архівація файлів: ' . $state['processed_files'] . ' із ' . $state['total_files']);
        self::update_progress($percent, $msg);
        return ['done' => false, 'phase' => $state['phase'], 'percent' => $percent, 'message' => $msg];
    }

    private static function step_assemble(string $workDir, string $dir, array $state): array {
        @ignore_user_abort(true);
        @set_time_limit(0);

        $lock = $dir . '/.backup.lock';
        $lockHandle = @fopen($lock, 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) fclose($lockHandle);
            throw new RuntimeException('Збірка архіву вже виконується.');
        }

        $filename = (string) $state['filename'];
        $finalPath = (string) $state['final_path'];
        $tmpZip = $dir . '/.' . $filename . '.part';
        $sqlPath = $workDir . '/database.sql';
        $installerToken = (string) $state['installer_token'];
        $parts = (array) ($state['parts'] ?? []);

        try {
            self::update_progress(90, 'Збірка фінального ZIP-архіву...');

            $partEntries = [];
            if (count($parts) === 1) {
                $partEntries[] = ['src' => $workDir . '/' . $parts[0], 'arc' => '.ua-backup-private/site-files.zip'];
            } else {
                foreach ($parts as $idx => $pName) {
                    $partEntries[] = ['src' => $workDir . '/' . $pName, 'arc' => '.ua-backup-private/' . $pName];
                }
            }

            $manifest = [
                'plugin' => 'UA Backup',
                'version' => defined('UAB_VERSION') ? UAB_VERSION : '2.2.7',
                'created_at' => gmdate('c'),
                'site_url' => site_url(),
                'home_url' => home_url(),
                'wp_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
                'table_prefix' => (string) $GLOBALS['table_prefix'],
                'archive_format' => 4,
                'file_parts' => array_column($partEntries, 'arc'),
                'installer_token_hash' => hash('sha256', $installerToken),
                'installer_token' => $installerToken,
            ];

            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Не вдалося створити фінальний ZIP-архів.');
            }
            if (!$zip->addFromString('.ua-backup-private/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n")) throw new RuntimeException('Не вдалося захистити службову папку архіву.');
            if (!$zip->addFromString('.ua-backup-private/index.php', "<?php http_response_code(404); exit;\n")) throw new RuntimeException('Не вдалося додати захист службової папки.');
            if (!$zip->addFromString('.ua-backup-private/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\"/><add accessType=\"Deny\" users=\"*\"/></authorization></security></system.webServer></configuration>")) throw new RuntimeException('Не вдалося додати захист службової папки для IIS.');
            if (!$zip->addFromString('.ua-backup-private/ua-backup.json', wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) throw new RuntimeException('Не вдалося додати опис резервної копії.');
            if (!$zip->addFile($sqlPath, '.ua-backup-private/database.sql')) throw new RuntimeException('Не вдалося додати базу даних до архіву.');
            if (method_exists($zip, 'setCompressionName')) @$zip->setCompressionName('.ua-backup-private/database.sql', ZipArchive::CM_DEFLATE, 1);
            if (!$zip->addFromString('installer.php', self::installer_code())) throw new RuntimeException('Не вдалося додати інсталятор до архіву.');

            foreach ($partEntries as $entry) {
                if (!is_file($entry['src'])) throw new RuntimeException('Відсутня частина архіву файлів.');
                if (!$zip->addFile($entry['src'], $entry['arc'])) throw new RuntimeException('Не вдалося додати архів файлів до резервної копії.');
                if (method_exists($zip, 'setCompressionName')) @$zip->setCompressionName($entry['arc'], ZipArchive::CM_STORE);
            }

            self::update_progress(94, 'Запис фінального ZIP-архіву...');
            if (!$zip->close()) throw new RuntimeException('Не вдалося завершити ZIP-архів.');

            self::update_progress(98, 'Перевірка цілісності ZIP-архіву...');
            $check = new ZipArchive();
            if ($check->open($tmpZip) !== true) throw new RuntimeException('Перевірка ZIP-архіву не пройдена.');
            $valid = $check->locateName('.ua-backup-private/ua-backup.json') !== false
                && $check->locateName('.ua-backup-private/database.sql') !== false
                && $check->locateName('installer.php') !== false;
            foreach ($partEntries as $entry) {
                if ($check->locateName($entry['arc']) === false) {
                    $valid = false;
                    break;
                }
            }
            $check->close();

            if (!$valid || !is_file($tmpZip) || filesize($tmpZip) < 100) {
                throw new RuntimeException('Архів неповний або пошкоджений.');
            }
            if (!@rename($tmpZip, $finalPath)) {
                throw new RuntimeException('Не вдалося зберегти готовий ZIP-архів.');
            }

            self::remove_tree($workDir);
            $redirect = function_exists('admin_url')
                ? add_query_arg('uab_done', '1', admin_url('tools.php?page=ua-backup'))
                : '';
            if (function_exists('set_transient') && function_exists('get_current_user_id')) {
                set_transient('uab_last_result_' . get_current_user_id(), 'Бекап створено: ' . $filename, 10 * MINUTE_IN_SECONDS);
            }
            self::update_progress(100, 'Бекап успішно створено', true, ['name' => $filename, 'redirect' => $redirect]);
            return ['done' => true, 'phase' => 'done', 'percent' => 100, 'message' => 'Бекап успішно створено', 'name' => $filename, 'redirect' => $redirect];
        } catch (Throwable $e) {
            if (is_file($tmpZip)) @unlink($tmpZip);
            if (is_file($finalPath)) @unlink($finalPath);
            self::update_progress(0, 'Помилка: ' . $e->getMessage());
            throw $e;
        } finally {
            if (is_resource($lockHandle)) { flock($lockHandle, LOCK_UN); fclose($lockHandle); }
        }
    }

    public static function create_backup(): array {
        if (!class_exists('ZipArchive')) throw new RuntimeException('На сервері не увімкнено PHP ZipArchive.');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $dir = self::backup_dir();
        if (!is_dir($dir) && !wp_mkdir_p($dir)) throw new RuntimeException('Не вдалося створити папку резервних копій.');
        if (!is_writable($dir)) throw new RuntimeException('Папка резервних копій недоступна для запису.');

        $lock = $dir . '/.backup.lock';
        $lockHandle = @fopen($lock, 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) fclose($lockHandle);
            throw new RuntimeException('Створення іншої резервної копії вже виконується.');
        }
        self::update_progress(1, 'Підготовка резервної копії');
        $tmpSql = '';
        $tmpFilesZip = '';
        $tmpZip = '';
        $finalPath = '';
        try {
            $stamp = gmdate('Y-m-d_H-i-s');
            $installerToken = bin2hex(random_bytes(16));
            $host = sanitize_title((string) parse_url(home_url(), PHP_URL_HOST));
            $filename = 'ua-backup-' . ($host ?: 'wordpress') . '-' . $stamp . '.zip';
            $finalPath = $dir . '/' . $filename;
            $tmpSql = $dir . '/.' . $filename . '.sql.tmp';
            self::update_progress(5, 'Експорт бази даних');
            self::export_database($tmpSql);
            self::update_progress(18, 'Базу даних збережено. Підготовка файлів сайту');

            $tmpZip = $dir . '/.' . $filename . '.part';
            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Не вдалося створити ZIP-архів.');
            $manifest = [
                'plugin' => 'UA Backup',
                'version' => defined('UAB_VERSION') ? UAB_VERSION : '2.2.7',
                'created_at' => gmdate('c'),
                'site_url' => site_url(),
                'home_url' => home_url(),
                'wp_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
                'table_prefix' => (string) $GLOBALS['table_prefix'],
                'archive_format' => 3,
                'installer_token_hash' => hash('sha256', $installerToken),
                'installer_token' => $installerToken,
            ];
            if (!$zip->addFromString('.ua-backup-private/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n")) throw new RuntimeException('Не вдалося захистити службову папку архіву.');
            if (!$zip->addFromString('.ua-backup-private/index.php', "<?php http_response_code(404); exit;\n")) throw new RuntimeException('Не вдалося додати захист службової папки.');
            if (!$zip->addFromString('.ua-backup-private/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\"/><add accessType=\"Deny\" users=\"*\"/></authorization></security></system.webServer></configuration>")) throw new RuntimeException('Не вдалося додати захист службової папки для IIS.');
            if (!$zip->addFromString('.ua-backup-private/ua-backup.json', wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) throw new RuntimeException('Не вдалося додати опис резервної копії.');
            if (!$zip->addFile($tmpSql, '.ua-backup-private/database.sql')) throw new RuntimeException('Не вдалося додати базу даних до архіву.');
            if (!$zip->addFromString('installer.php', self::installer_code())) throw new RuntimeException('Не вдалося додати інсталятор до архіву.');

            $tmpFilesZip = $dir . '/.' . $filename . '.files.tmp';
            $filesZip = new ZipArchive();
            if ($filesZip->open($tmpFilesZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Не вдалося створити архів файлів сайту.');

            $root = realpath(untrailingslashit(ABSPATH));
            if (!$root || !is_dir($root)) throw new RuntimeException('Не вдалося визначити кореневу папку WordPress.');
            $backupReal = realpath($dir);
            $dirIterator = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            $filterIterator = new RecursiveCallbackFilterIterator($dirIterator, static function ($current) use ($root, $backupReal) {
                $real = $current->getRealPath();
                if ($real === false) return false;
                if ($backupReal && ($real === $backupReal || strpos($real, $backupReal . DIRECTORY_SEPARATOR) === 0)) return false;
                $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
                if ($relative === '.ua-backup-private' || strpos($relative, '.ua-backup-private/') === 0) return false;
                foreach (self::EXCLUDED_PREFIXES as $prefix) {
                    if ($relative === rtrim($prefix, '/') || strpos($relative, $prefix) === 0) return false;
                }
                if ($current->isDir() && !$current->isReadable()) return false;
                return true;
            });
            $iterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::LEAVES_ONLY);
            $processedFiles = 0;
            $hasWpConfig = false;
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->isLink() || !$file->isReadable()) continue;
                $real = $file->getRealPath();
                if (!$real || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) continue;
                $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
                if (self::is_excluded_relative($relative)) continue;
                if ($relative === 'wp-config.php') $hasWpConfig = true;
                if (!$filesZip->addFile($real, $relative)) throw new RuntimeException('Не вдалося додати файл до архіву: ' . $relative);
                self::apply_entry_compression($filesZip, $relative, $relative);
                $processedFiles++;
                if ($processedFiles % 50 === 0) {
                    $percent = min(88, 18 + (int) floor(log($processedFiles + 1, 10) * 18));
                    self::update_progress($percent, 'Архівація файлів: ' . $processedFiles);
                }
            }
            if (!$hasWpConfig) {
                $parentConfig = dirname($root) . DIRECTORY_SEPARATOR . 'wp-config.php';
                if (is_file($parentConfig) && is_readable($parentConfig)) {
                    $filesZip->addFile($parentConfig, 'wp-config.php');
                }
            }
            if (!$filesZip->close()) throw new RuntimeException('Не вдалося завершити архів файлів сайту.');
            if (!$zip->addFile($tmpFilesZip, '.ua-backup-private/site-files.zip')) throw new RuntimeException('Не вдалося додати архів файлів до резервної копії.');
            if (method_exists($zip, 'setCompressionName')) @$zip->setCompressionName('.ua-backup-private/site-files.zip', ZipArchive::CM_STORE);
            self::update_progress(92, 'Перевірка цілісності ZIP-архіву');
            if (!$zip->close()) throw new RuntimeException('Не вдалося завершити ZIP-архів.');
            $check = new ZipArchive();
            if ($check->open($tmpZip) !== true) throw new RuntimeException('Перевірка ZIP-архіву не пройдена.');
            $valid = $check->locateName('.ua-backup-private/ua-backup.json') !== false && $check->locateName('.ua-backup-private/database.sql') !== false && $check->locateName('installer.php') !== false && $check->locateName('.ua-backup-private/site-files.zip') !== false;
            $check->close();
            if (!$valid || !is_file($tmpZip) || filesize($tmpZip) < 100) throw new RuntimeException('Архів неповний або пошкоджений.');
            if (!@rename($tmpZip, $finalPath)) throw new RuntimeException('Не вдалося зберегти готовий ZIP-архів.');
            self::update_progress(100, 'Бекап успішно створено', true);
            return ['name' => $filename, 'size' => (int) filesize($finalPath), 'path' => $finalPath, 'installer_token' => $installerToken];
        } catch (Throwable $e) {
            if ($tmpZip && is_file($tmpZip)) @unlink($tmpZip);
            if ($finalPath && is_file($finalPath)) @unlink($finalPath);
            self::update_progress(0, 'Помилка: ' . $e->getMessage());
            throw $e;
        } finally {
            if ($tmpSql && is_file($tmpSql)) @unlink($tmpSql);
            if ($tmpFilesZip && is_file($tmpFilesZip)) @unlink($tmpFilesZip);
            if (is_resource($lockHandle)) { flock($lockHandle, LOCK_UN); fclose($lockHandle); }
        }
    }

    private static function export_database(string $file): void {
        global $wpdb;
        $fh = @fopen($file, 'wb');
        if (!$fh) throw new RuntimeException('Не вдалося відкрити тимчасовий SQL-файл.');
        $write = static function ($line) use ($fh) {
            if (fwrite($fh, $line) === false) throw new RuntimeException('Помилка запису SQL-файлу.');
        };
        try {
            $write("-- UA Backup database export\nSET NAMES utf8mb4;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n\n");
            $schema = self::inspect_tables();

            foreach ($schema['tables'] as $table) {
                $meta = self::table_metadata($table);
                $quoted = $meta['quoted'];
                $create = $wpdb->get_row('SHOW CREATE TABLE ' . $quoted, ARRAY_N);
                if (!$create || empty($create[1])) throw new RuntimeException('Не вдалося прочитати структуру таблиці ' . $table . ': ' . $wpdb->last_error);
                $write('DROP TABLE IF EXISTS ' . $quoted . ";\n" . $create[1] . ";\n\n");

                $pkCol = $meta['pk_col'];
                $pkLast = null;
                $offset = 0;
                $limit = 500;
                do {
                    if ($pkCol !== '') {
                        $pkQuoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $pkCol) . chr(96);
                        $sql = $pkLast !== null
                            ? 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' WHERE ' . $pkQuoted . ' > ' . (int) $pkLast . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit
                            : 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit;
                    } else {
                        $sql = 'SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' LIMIT ' . (int) $offset . ', ' . $limit;
                    }
                    $rows = $wpdb->get_results($sql, ARRAY_A);
                    if ($rows === null || $wpdb->last_error) throw new RuntimeException('Помилка читання таблиці ' . $table . ': ' . $wpdb->last_error);
                    $batch = [];
                    $batchLen = 0;
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($row as $value) $values[] = is_null($value) ? 'NULL' : "'" . self::sql_escape((string) $value) . "'";
                        $tuple = '(' . implode(',', $values) . ')';
                        $batch[] = $tuple;
                        $batchLen += strlen($tuple) + 1;
                        if (count($batch) >= 100 || $batchLen >= 524288) {
                            $write($meta['insert_head'] . implode(',', $batch) . ";\n");
                            $batch = [];
                            $batchLen = 0;
                        }
                    }
                    if ($batch) $write($meta['insert_head'] . implode(',', $batch) . ";\n");
                    $count = count($rows);
                    if ($pkCol !== '' && $count > 0) {
                        $lastRow = end($rows);
                        $pkLast = (int) $lastRow[$pkCol];
                    } else {
                        $offset += $count;
                    }
                } while ($count === $limit);
                $write("\n");
            }

            foreach ($schema['views'] as $view) {
                $quoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $view) . chr(96);
                $create = $wpdb->get_row('SHOW CREATE VIEW ' . $quoted, ARRAY_N);
                if ($create && !empty($create[1])) {
                    $viewSql = preg_replace('/\sDEFINER\s*=\s*`[^`]+`@`[^`]+`/i', '', (string) $create[1]);
                    $viewSql = preg_replace('/\sSQL\s+SECURITY\s+DEFINER/i', ' SQL SECURITY INVOKER', (string) $viewSql);
                    $write('DROP VIEW IF EXISTS ' . $quoted . ";\n" . $viewSql . ";\n\n");
                }
            }

            $write("SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($fh);
        }
    }

    public static function sql_escape(string $value): string {
        return str_replace(["\\", "\0", "\n", "\r", "'", '"', "\x1a"], ["\\\\", "\\0", "\\n", "\\r", "\\'", '\\"', "\\Z"], $value);
    }

    public static function delete(string $name): bool {
        $name = basename($name);
        if (!preg_match('/^ua-backup-[a-zA-Z0-9._-]+\.zip$/', $name)) return false;
        $path = self::backup_dir() . '/' . $name;
        return is_file($path) ? @unlink($path) : false;
    }

    public static function file_path(string $name): string {
        $name = basename($name);
        if (!preg_match('/^ua-backup-[a-zA-Z0-9._-]+\.zip$/', $name)) return '';
        $path = self::backup_dir() . '/' . $name;
        return is_file($path) && is_readable($path) ? $path : '';
    }

    private static function installer_code(): string {
        $path = UAB_DIR . 'includes/installer-template.php';
        return is_file($path) ? (string) file_get_contents($path) : '<?php http_response_code(404); exit;';
    }
}
