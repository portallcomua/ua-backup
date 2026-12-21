<?php
defined('ABSPATH') || exit;

class UA_Backup_Sync {
    const OPT_KEY = 'uab_sync_key';
    const OPT_ENABLED = 'uab_sync_enabled';

    private const PROTECTED_FILES = [
        'wp-config.php' => 1,
        '.htaccess' => 1,
        'web.config' => 1,
        '.user.ini' => 1,
        'php.ini' => 1,
        'installer.php' => 1,
        'ua-backup.json' => 1,
        'database.sql' => 1,
        'site-files.zip' => 1,
        '.maintenance' => 1,
    ];

    private const EXCLUDED_PREFIXES = [
        '.git/',
        '.ua-backup-private/',
        'wp-content/ua-backups/',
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

    public function __construct() {
        if (!class_exists('UA_Backup_Pro_License') || !UA_Backup_Pro_License::is_active()) return;
        add_action('wp_ajax_uab_sync_regenerate_key', [$this, 'ajax_regenerate_key']);
        add_action('wp_ajax_uab_sync_toggle', [$this, 'ajax_toggle']);
        add_action('wp_ajax_uab_sync_analyze', [$this, 'ajax_analyze']);
        add_action('wp_ajax_uab_sync_snapshot', [$this, 'ajax_snapshot']);
        add_action('wp_ajax_uab_sync_push_files', [$this, 'ajax_push_files']);
        add_action('wp_ajax_uab_sync_push_table_chunk', [$this, 'ajax_push_table_chunk']);
        add_action('wp_ajax_uab_sync_finish', [$this, 'ajax_finish']);

        add_action('wp_ajax_uab_sync_remote', [$this, 'ajax_remote']);
        add_action('wp_ajax_nopriv_uab_sync_remote', [$this, 'ajax_remote']);
    }

    public static function ensure_sync_key(): string {
        $key = (string) get_option(self::OPT_KEY, '');
        if (strlen($key) < 32) {
            $key = bin2hex(random_bytes(32));
            update_option(self::OPT_KEY, $key, false);
        }
        if (get_option(self::OPT_ENABLED, null) === null) {
            update_option(self::OPT_ENABLED, '1', false);
        }
        return $key;
    }

    public static function is_sync_enabled(): bool {
        if (!class_exists('UA_Backup_Pro_License') || !UA_Backup_Pro_License::is_active()) return false;
        self::ensure_sync_key();
        return get_option(self::OPT_ENABLED, '1') === '1';
    }

    private static function clean_json_success($data): void {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        wp_send_json_success($data);
    }

    private static function clean_json_error(string $message, int $code = 400): void {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        wp_send_json_error(['message' => $message], $code);
    }

    public function ajax_regenerate_key(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);
        $key = bin2hex(random_bytes(32));
        update_option(self::OPT_KEY, $key, false);
        self::clean_json_success(['key' => $key]);
    }

    public function ajax_toggle(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);
        $enabled = !empty($_POST['enabled']) && $_POST['enabled'] !== '0' ? '1' : '0';
        update_option(self::OPT_ENABLED, $enabled, false);
        self::clean_json_success(['enabled' => $enabled === '1']);
    }

    private static function is_excluded_sync_path(string $relative): bool {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || isset(self::PROTECTED_FILES[$relative])) return true;
        if (strpos($relative, '..') !== false || strpos($relative, "\0") !== false) return true;
        $baseName = basename($relative);
        if ($baseName === '.DS_Store' || $baseName === 'Thumbs.db') return true;
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if ($relative === rtrim($prefix, '/') || strpos($relative, $prefix) === 0) return true;
        }
        return false;
    }

    private static function fast_file_hash(string $path, int $size): string {
        if ($size <= 10485760) {
            $h = @sha1_file($path);
            return is_string($h) ? $h : '';
        }
        $fh = @fopen($path, 'rb');
        if (!$fh) return '';
        $head = fread($fh, 65536);
        fseek($fh, max(0, $size - 65536));
        $tail = fread($fh, 65536);
        fclose($fh);
        return 'fast:' . $size . ':' . sha1((string) $head . (string) $tail);
    }

    private static function scan_local_files(): array {
        $root = realpath(untrailingslashit(ABSPATH));
        if (!$root || !is_dir($root)) {
            throw new RuntimeException('Не вдалося визначити кореневу папку WordPress.');
        }
        $files = [];
        $dirIt = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filterIt = new RecursiveCallbackFilterIterator($dirIt, static function ($current) use ($root) {
            $real = $current->getRealPath();
            if ($real === false || $current->isLink()) return false;
            $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
            if ($relative === '') return true;
            foreach (self::EXCLUDED_PREFIXES as $prefix) {
                if ($relative === rtrim($prefix, '/') || strpos($relative, $prefix) === 0) return false;
            }
            if ($current->isDir() && !$current->isReadable()) return false;
            return true;
        });
        $it = new RecursiveIteratorIterator($filterIt, RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($it as $item) {
            if (!$item->isFile() || $item->isLink() || !$item->isReadable()) continue;
            $real = $item->getRealPath();
            if (!$real || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) continue;
            $relative = ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
            if (self::is_excluded_sync_path($relative)) continue;
            $size = (int) $item->getSize();
            $mtime = (int) $item->getMTime();
            $hash = self::fast_file_hash($real, $size);
            if ($hash === '') continue;
            $files[$relative] = [
                'size' => $size,
                'mtime' => $mtime,
                'hash' => $hash,
            ];
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    private static function normalize_value_for_hash(string $val, array $urlTokens, string $prefix): string {
        foreach ($urlTokens as $tok) {
            if ($tok !== '') {
                $val = str_replace($tok, '{{UAB_URL}}', $val);
            }
        }
        if ($prefix !== '' && strpos($val, $prefix) === 0) {
            $val = '{{UAB_PFX}}' . substr($val, strlen($prefix));
        }
        return $val;
    }

    private static function table_fingerprints(): array {
        global $wpdb;
        $prefix = (string) $GLOBALS['table_prefix'];
        $schema = UA_Backup_Engine::inspect_tables();
        $siteUrl = rtrim((string) site_url(), '/');
        $homeUrl = rtrim((string) home_url(), '/');
        $urlTokens = array_unique(array_filter([
            $siteUrl,
            $homeUrl,
            str_replace('/', '\\/', $siteUrl),
            str_replace('/', '\\/', $homeUrl),
        ]));
        usort($urlTokens, static function ($a, $b) { return strlen($b) <=> strlen($a); });

        $statusMap = [];
        $statusRows = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
        if (is_array($statusRows)) {
            foreach ($statusRows as $sr) {
                $name = (string) ($sr['Name'] ?? '');
                if ($name !== '') $statusMap[$name] = $sr;
            }
        }

        $result = [];
        foreach ($schema['tables'] as $table) {
            $quoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $table) . chr(96);
            $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $quoted);
            $dataLen = (int) ($statusMap[$table]['Data_length'] ?? 0);
            $suffix = ($prefix !== '' && strpos($table, $prefix) === 0) ? substr($table, strlen($prefix)) : $table;
            $hashMode = 'meta';
            $normHash = '';

            if ($count <= 4000 && $dataLen <= 16 * 1024 * 1024) {
                $meta = UA_Backup_Engine::table_metadata($table);
                $pkCol = $meta['pk_col'];
                $orderExpr = $pkCol !== '' ? (' ORDER BY ' . chr(96) . str_replace(chr(96), chr(96) . chr(96), $pkCol) . chr(96) . ' ASC') : '';
                $ctx = hash_init('sha256');
                $isOptions = ($suffix === 'options');
                $isUsermeta = ($suffix === 'usermeta');
                $offset = 0;
                $batch = 500;
                while (true) {
                    $rows = $wpdb->get_results('SELECT * FROM ' . $quoted . $orderExpr . ' LIMIT ' . $offset . ', ' . $batch, ARRAY_A);
                    if (!is_array($rows) || !$rows) break;
                    foreach ($rows as $row) {
                        if ($isOptions) {
                            $optName = (string) ($row['option_name'] ?? '');
                            if ($optName === 'cron'
                                || $optName === self::OPT_KEY
                                || $optName === self::OPT_ENABLED
                                || strpos($optName, 'uab_') === 0
                                || strpos($optName, '_transient_') === 0
                                || strpos($optName, '_site_transient_') === 0) {
                                continue;
                            }
                        }
                        $parts = [];
                        foreach ($row as $colName => $colVal) {
                            if (($isOptions && $colName === 'option_id') || ($isUsermeta && $colName === 'umeta_id')) {
                                continue;
                            }
                            if ($colVal === null) {
                                $parts[] = 'N';
                            } else {
                                $normVal = self::normalize_value_for_hash((string) $colVal, $urlTokens, ($isOptions || $isUsermeta) ? $prefix : '');
                                $parts[] = strlen($normVal) . ':' . $normVal;
                            }
                        }
                        hash_update($ctx, implode('|', $parts) . "\n");
                    }
                    $offset += count($rows);
                    if (count($rows) < $batch) break;
                }
                $normHash = hash_final($ctx);
                $hashMode = 'content';
            } else {
                $chkRow = $wpdb->get_row('CHECKSUM TABLE ' . $quoted, ARRAY_A);
                $chk = (string) ($chkRow['Checksum'] ?? '');
                $maxMod = '';
                if ($suffix === 'posts') {
                    $maxMod = (string) $wpdb->get_var('SELECT MAX(post_modified_gmt) FROM ' . $quoted);
                }
                $normHash = sha1($count . '|' . $chk . '|' . $maxMod . '|' . $dataLen);
            }

            $result[$table] = [
                'table' => $table,
                'suffix' => $suffix,
                'rows' => $count,
                'data_length' => $dataLen,
                'update_time' => (string) ($statusMap[$table]['Update_time'] ?? ''),
                'hash' => $normHash,
                'mode' => $hashMode,
            ];
        }
        return $result;
    }

    private static function remote_endpoint_url(string $siteUrl): string {
        $clean = rtrim(trim($siteUrl), '/');
        if (preg_match('#/wp-admin/admin-ajax\.php$#i', $clean)) return $clean;
        return $clean . '/wp-admin/admin-ajax.php';
    }

    private static function is_local_url(string $url): bool {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') return true;
        return (bool) preg_match('/\.(?:local|test|localhost|internal)$/i', $host);
    }

    private static function call_remote(string $siteUrl, string $syncKey, string $op, array $payload = [], int $timeout = 45): array {
        $endpoint = self::remote_endpoint_url($siteUrl);
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $payloadJson = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payloadJson)) {
            throw new RuntimeException('Не вдалося сформувати пакет синхронізації.');
        }
        $sig = hash_hmac('sha256', $op . '|' . $ts . '|' . $nonce . '|' . hash('sha256', $payloadJson), $syncKey);

        $response = wp_remote_post($endpoint, [
            'timeout' => $timeout,
            'redirection' => 2,
            'sslverify' => !self::is_local_url($endpoint),
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'UA-Backup-Sync/' . (defined('UAB_VERSION') ? UAB_VERSION : '2.2.8'),
            ],
            'body' => [
                'action' => 'uab_sync_remote',
                'op' => $op,
                'ts' => $ts,
                'nonce' => $nonce,
                'sig' => $sig,
                'payload' => $payloadJson,
            ],
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException('Не вдалося з’єднатися з цільовим сайтом: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $rawBody = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            $snippet = trim(strip_tags(substr($rawBody, 0, 260)));
            throw new RuntimeException('Цільовий сайт повернув не-JSON відповідь (HTTP ' . $code . ')' . ($snippet !== '' ? ': ' . $snippet : ''));
        }
        if ($code >= 400 || empty($decoded['success'])) {
            $errMsg = (string) ($decoded['data']['message'] ?? ('Помилка віддаленого сервера (HTTP ' . $code . ')'));
            throw new RuntimeException($errMsg);
        }
        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    public function ajax_analyze(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);

        try {
            $targetUrl = trim((string) wp_unslash($_POST['target_url'] ?? ''));
            $syncKey = trim((string) wp_unslash($_POST['sync_key'] ?? ''));
            $onlyNewer = !isset($_POST['only_newer']) || $_POST['only_newer'] !== '0';

            if (!filter_var($targetUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $targetUrl)) {
                throw new RuntimeException('Вкажіть коректну адресу цільового сайту (https://...).');
            }
            if (strlen($syncKey) < 16) {
                throw new RuntimeException('Вкажіть коректний ключ синхронізації цільового сайту.');
            }
            $localSelf = rtrim((string) home_url(), '/');
            if (rtrim($targetUrl, '/') === $localSelf) {
                throw new RuntimeException('Адреса цільового сайту збігається з поточним сайтом.');
            }

            $remote = self::call_remote($targetUrl, $syncKey, 'manifest', [], 60);
            $remoteFiles = (array) ($remote['files'] ?? []);
            $remoteTables = (array) ($remote['tables'] ?? []);
            $remotePrefix = (string) ($remote['table_prefix'] ?? 'wp_');
            $remoteUrl = rtrim((string) ($remote['home_url'] ?? $targetUrl), '/');

            $localFiles = self::scan_local_files();
            $toAdd = [];
            $toUpdate = [];
            $matchedCount = 0;
            $olderSkipped = [];

            foreach ($localFiles as $rel => $lf) {
                if (!isset($remoteFiles[$rel])) {
                    $toAdd[] = ['path' => $rel, 'size' => $lf['size'], 'mtime' => $lf['mtime'], 'status' => 'new'];
                } else {
                    $rf = $remoteFiles[$rel];
                    if ((string) ($rf['hash'] ?? '') === $lf['hash'] && (int) ($rf['size'] ?? -1) === $lf['size']) {
                        $matchedCount++;
                    } elseif ($onlyNewer && $lf['mtime'] < ((int) ($rf['mtime'] ?? 0) - 2)) {
                        $olderSkipped[] = ['path' => $rel, 'size' => $lf['size'], 'mtime' => $lf['mtime'], 'remote_mtime' => (int) ($rf['mtime'] ?? 0)];
                    } else {
                        $toUpdate[] = ['path' => $rel, 'size' => $lf['size'], 'mtime' => $lf['mtime'], 'status' => 'update'];
                    }
                }
            }

            $localTables = self::table_fingerprints();
            $localPrefix = (string) $GLOBALS['table_prefix'];
            $remoteBySuffix = [];
            foreach ($remoteTables as $rt) {
                $suf = (string) ($rt['suffix'] ?? '');
                if ($suf !== '') $remoteBySuffix[$suf] = $rt;
            }

            $sensitiveSuffixes = ['users', 'usermeta', 'comments', 'commentmeta', 'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'woocommerce_sessions', 'actionscheduler_actions', 'actionscheduler_logs'];
            $tableDiff = [];
            foreach ($localTables as $lt) {
                $suf = $lt['suffix'];
                $rt = $remoteBySuffix[$suf] ?? null;
                $targetName = ($localPrefix !== '' && strpos($lt['table'], $localPrefix) === 0)
                    ? ($remotePrefix . $suf)
                    : $lt['table'];
                $isSensitive = in_array($suf, $sensitiveSuffixes, true);
                if (!$rt) {
                    $status = 'new';
                } elseif ($lt['mode'] === 'content' && ($rt['mode'] ?? '') === 'content' && $lt['hash'] === ($rt['hash'] ?? '')) {
                    $status = 'same';
                } elseif ($lt['mode'] === 'meta' && (int) $lt['rows'] === (int) ($rt['rows'] ?? -1) && $lt['hash'] === ($rt['hash'] ?? '')) {
                    $status = 'same';
                } else {
                    $status = 'changed';
                }
                $tableDiff[] = [
                    'local_table' => $lt['table'],
                    'remote_table' => $targetName,
                    'suffix' => $suf,
                    'local_rows' => $lt['rows'],
                    'remote_rows' => $rt ? (int) ($rt['rows'] ?? 0) : null,
                    'status' => $status,
                    'mode' => $lt['mode'],
                    'sensitive' => $isSensitive,
                    'recommended' => ($status !== 'same' && !$isSensitive),
                ];
            }

            $uploadFiles = array_merge($toAdd, $toUpdate);
            $syncId = bin2hex(random_bytes(12));
            set_transient('uab_sync_plan_' . $syncId, [
                'target_url' => $targetUrl,
                'sync_key' => $syncKey,
                'remote_prefix' => $remotePrefix,
                'remote_home' => $remoteUrl,
                'remote_site' => rtrim((string) ($remote['site_url'] ?? $remoteUrl), '/'),
                'files' => array_column($uploadFiles, 'path'),
            ], HOUR_IN_SECONDS);

            self::clean_json_success([
                'sync_id' => $syncId,
                'remote' => [
                    'home_url' => $remoteUrl,
                    'wp_version' => (string) ($remote['wp_version'] ?? ''),
                    'php_version' => (string) ($remote['php_version'] ?? ''),
                    'table_prefix' => $remotePrefix,
                ],
                'files_summary' => [
                    'new' => count($toAdd),
                    'update' => count($toUpdate),
                    'matched' => $matchedCount,
                    'older_skipped' => count($olderSkipped),
                    'total_upload' => count($uploadFiles),
                ],
                'files_preview' => array_slice($uploadFiles, 0, 120),
                'tables' => $tableDiff,
            ]);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    public function ajax_snapshot(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        @set_time_limit(0);
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);
        try {
            $syncId = sanitize_key((string) wp_unslash($_POST['sync_id'] ?? ''));
            $plan = get_transient('uab_sync_plan_' . $syncId);
            if (!is_array($plan)) throw new RuntimeException('Сесію аналізу синхронізації втрачено. Повторіть аналіз.');
            $tables = isset($_POST['tables']) ? (array) json_decode((string) wp_unslash($_POST['tables']), true) : [];
            $res = self::call_remote($plan['target_url'], $plan['sync_key'], 'snapshot_tables', ['tables' => $tables], 60);
            self::clean_json_success($res);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    public function ajax_push_files(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);

        try {
            $syncId = sanitize_key((string) wp_unslash($_POST['sync_id'] ?? ''));
            $plan = get_transient('uab_sync_plan_' . $syncId);
            if (!is_array($plan)) throw new RuntimeException('Сесію аналізу синхронізації втрачено. Повторіть аналіз.');

            $offset = max(0, (int) ($_POST['offset'] ?? 0));
            $snapshot = !empty($_POST['snapshot']) && $_POST['snapshot'] !== '0';
            $list = (array) ($plan['files'] ?? []);
            $total = count($list);
            if ($offset >= $total) {
                self::clean_json_success(['done' => true, 'next' => $total, 'total' => $total, 'uploaded' => 0]);
            }

            $root = realpath(untrailingslashit(ABSPATH));
            $batch = [];
            $batchBytes = 0;
            $maxBatchBytes = 1500000;
            $maxBatchCount = 20;
            $idx = $offset;

            while ($idx < $total && count($batch) < $maxBatchCount) {
                $rel = (string) $list[$idx];
                $idx++;
                if (self::is_excluded_sync_path($rel)) continue;
                $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (!is_file($full) || is_link($full) || !is_readable($full)) continue;
                $size = (int) filesize($full);
                if ($batch && ($batchBytes + $size) > $maxBatchBytes) {
                    $idx--;
                    break;
                }
                $raw = @file_get_contents($full);
                if (!is_string($raw)) continue;
                $batch[] = [
                    'path' => $rel,
                    'mtime' => (int) filemtime($full),
                    'sha1' => sha1($raw),
                    'content_b64' => base64_encode($raw),
                ];
                $batchBytes += $size;
                if ($size >= $maxBatchBytes) break;
            }

            if ($batch) {
                self::call_remote($plan['target_url'], $plan['sync_key'], 'upload_files', [
                    'sync_id' => $syncId,
                    'snapshot' => $snapshot,
                    'files' => $batch,
                ], 60);
            }

            self::clean_json_success([
                'done' => $idx >= $total,
                'next' => $idx,
                'total' => $total,
                'uploaded' => count($batch),
            ]);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    private static function replace_serialized_string_safe(string $raw, string $oldUrl, string $newUrl): string {
        $hasObject = (bool) preg_match('/(?:^|[{;])(?:O|C):\d+:"/', $raw);
        if (!$hasObject) {
            $value = @unserialize($raw, ['allowed_classes' => false]);
            if ($value !== false || $raw === 'b:0;') {
                $replaced = self::replace_recursive_safe($value, $oldUrl, $newUrl);
                return serialize($replaced);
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

    private static function replace_recursive_safe($value, string $old, string $new) {
        if (is_string($value)) return str_replace($old, $new, $value);
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::replace_recursive_safe($v, $old, $new);
            }
            return $value;
        }
        if (is_object($value)) {
            foreach ($value as $k => $v) {
                $value->$k = self::replace_recursive_safe($v, $old, $new);
            }
            return $value;
        }
        return $value;
    }

    private static function rewrite_field_urls(string $val, array $pairs): string {
        if ($val === '' || !$pairs) return $val;
        $hasMatch = false;
        foreach ($pairs as $old => $new) {
            if (strpos($val, $old) !== false) {
                $hasMatch = true;
                break;
            }
        }
        if (!$hasMatch) return $val;
        $out = $val;
        foreach ($pairs as $old => $new) {
            $out = self::replace_serialized_string_safe($out, $old, $new);
        }
        return $out;
    }

    public function ajax_push_table_chunk(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);

        global $wpdb;
        try {
            $syncId = sanitize_key((string) wp_unslash($_POST['sync_id'] ?? ''));
            $plan = get_transient('uab_sync_plan_' . $syncId);
            if (!is_array($plan)) throw new RuntimeException('Сесію аналізу синхронізації втрачено. Повторіть аналіз.');

            $localTable = sanitize_text_field((string) wp_unslash($_POST['local_table'] ?? ''));
            $remoteTable = sanitize_text_field((string) wp_unslash($_POST['remote_table'] ?? ''));
            $offset = max(0, (int) ($_POST['offset'] ?? 0));
            $pkLast = isset($_POST['pk_last']) && $_POST['pk_last'] !== '' ? (int) $_POST['pk_last'] : null;

            $schema = UA_Backup_Engine::inspect_tables();
            if (!in_array($localTable, $schema['tables'], true)) {
                throw new RuntimeException('Невідома локальна таблиця: ' . $localTable);
            }

            $localPrefix = (string) $GLOBALS['table_prefix'];
            $remotePrefix = (string) ($plan['remote_prefix'] ?? $localPrefix);
            $suffix = ($localPrefix !== '' && strpos($localTable, $localPrefix) === 0)
                ? substr($localTable, strlen($localPrefix))
                : $localTable;

            $localUrls = array_unique(array_filter([rtrim((string) home_url(), '/'), rtrim((string) site_url(), '/')]));
            $remoteHome = rtrim((string) ($plan['remote_home'] ?? ''), '/');
            $pairs = [];
            foreach ($localUrls as $lu) {
                if ($lu !== '' && $remoteHome !== '' && $lu !== $remoteHome) {
                    $pairs[$lu] = $remoteHome;
                    $escOld = str_replace('/', '\\/', $lu);
                    $escNew = str_replace('/', '\\/', $remoteHome);
                    if ($escOld !== $lu) $pairs[$escOld] = $escNew;
                }
            }
            uksort($pairs, static function ($a, $b) { return strlen($b) <=> strlen($a); });

            $meta = UA_Backup_Engine::table_metadata($localTable);
            $localQuoted = $meta['quoted'];
            $remoteQuoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $remoteTable) . chr(96);

            $statements = [];
            if ($offset === 0 && $pkLast === null) {
                $create = $wpdb->get_row('SHOW CREATE TABLE ' . $localQuoted, ARRAY_N);
                if (!$create || empty($create[1])) {
                    throw new RuntimeException('Не вдалося прочитати структуру таблиці ' . $localTable);
                }
                $createSql = (string) $create[1];
                if ($localTable !== $remoteTable) {
                    $createSql = preg_replace('/^CREATE\s+TABLE\s+`[^`]+`/i', 'CREATE TABLE ' . $remoteQuoted, $createSql, 1);
                }
                $statements[] = 'DROP TABLE IF EXISTS ' . $remoteQuoted;
                $statements[] = $createSql;
            }

            $pkCol = $meta['pk_col'];
            $limit = 300;
            if ($pkCol !== '') {
                $pkQuoted = chr(96) . str_replace(chr(96), chr(96) . chr(96), $pkCol) . chr(96);
                $sql = $pkLast !== null
                    ? 'SELECT ' . $meta['select_expr'] . ' FROM ' . $localQuoted . ' WHERE ' . $pkQuoted . ' > ' . $pkLast . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit
                    : 'SELECT ' . $meta['select_expr'] . ' FROM ' . $localQuoted . ' ORDER BY ' . $pkQuoted . ' ASC LIMIT ' . $limit;
            } else {
                $sql = 'SELECT ' . $meta['select_expr'] . ' FROM ' . $localQuoted . ' LIMIT ' . $offset . ', ' . $limit;
            }

            $rows = $wpdb->get_results($sql, ARRAY_A);
            if ($rows === null || $wpdb->last_error) {
                throw new RuntimeException('Помилка читання таблиці ' . $localTable . ': ' . $wpdb->last_error);
            }

            $insertHead = $meta['insert_head'];
            if ($localTable !== $remoteTable) {
                $insertHead = preg_replace('/^INSERT INTO `[^`]+`/i', 'INSERT INTO ' . $remoteQuoted, $insertHead, 1);
            }

            $isOptions = ($suffix === 'options');
            $isUsermeta = ($suffix === 'usermeta');
            $batch = [];
            $batchLen = 0;

            foreach ($rows as $row) {
                if ($isOptions) {
                    $optName = (string) ($row['option_name'] ?? '');
                    if ($optName === self::OPT_KEY || $optName === self::OPT_ENABLED) {
                        continue;
                    }
                    if ($localPrefix !== $remotePrefix && $optName === $localPrefix . 'user_roles') {
                        $row['option_name'] = $remotePrefix . 'user_roles';
                    }
                }
                if ($isUsermeta && $localPrefix !== $remotePrefix) {
                    $mKey = (string) ($row['meta_key'] ?? '');
                    if (strpos($mKey, $localPrefix) === 0) {
                        $row['meta_key'] = $remotePrefix . substr($mKey, strlen($localPrefix));
                    }
                }

                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $rewritten = self::rewrite_field_urls((string) $value, $pairs);
                        $values[] = "'" . UA_Backup_Engine::sql_escape($rewritten) . "'";
                    }
                }
                $tuple = '(' . implode(',', $values) . ')';
                $batch[] = $tuple;
                $batchLen += strlen($tuple) + 1;
                if (count($batch) >= 80 || $batchLen >= 393216) {
                    $statements[] = $insertHead . implode(',', $batch);
                    $batch = [];
                    $batchLen = 0;
                }
            }
            if ($batch) {
                $statements[] = $insertHead . implode(',', $batch);
            }

            $count = count($rows);
            $done = ($count < $limit);
            $nextPk = ($pkCol !== '' && $count > 0) ? (int) end($rows)[$pkCol] : $pkLast;
            $nextOffset = $offset + $count;

            if ($statements) {
                self::call_remote($plan['target_url'], $plan['sync_key'], 'apply_sql', [
                    'table' => $remoteTable,
                    'preserve_sync_options' => $isOptions && $done,
                    'statements' => $statements,
                ], 60);
            }

            self::clean_json_success([
                'done' => $done,
                'next_offset' => $nextOffset,
                'pk_last' => $nextPk,
                'rows' => $count,
            ]);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    public function ajax_finish(): void {
        if (!UA_Backup_Pro_License::is_active()) self::clean_json_error('Для цієї операції потрібна активна ліцензія UA Backup PRO.', 403);
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) self::clean_json_error('Недостатньо прав.', 403);

        try {
            $syncId = sanitize_key((string) wp_unslash($_POST['sync_id'] ?? ''));
            $plan = get_transient('uab_sync_plan_' . $syncId);
            if (!is_array($plan)) throw new RuntimeException('Сесію аналізу синхронізації втрачено.');
            $res = self::call_remote($plan['target_url'], $plan['sync_key'], 'finish', [], 30);
            delete_transient('uab_sync_plan_' . $syncId);
            self::clean_json_success($res);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    public function ajax_remote(): void {
        @ini_set('display_errors', '0');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ob_start();

        try {
            if (!self::is_sync_enabled()) {
                self::clean_json_error('Вхідну синхронізацію вимкнено на цільовому сайті.', 403);
            }
            $key = self::ensure_sync_key();
            $op = sanitize_key((string) wp_unslash($_POST['op'] ?? ''));
            $ts = (string) wp_unslash($_POST['ts'] ?? '');
            $nonce = (string) wp_unslash($_POST['nonce'] ?? '');
            $sig = (string) wp_unslash($_POST['sig'] ?? '');
            $payloadRaw = (string) wp_unslash($_POST['payload'] ?? '{}');

            if ($op === '' || !ctype_digit($ts) || !preg_match('/^[a-f0-9]{16,64}$/i', $nonce) || !preg_match('/^[a-f0-9]{64}$/i', $sig)) {
                self::clean_json_error('Некоректний формат запиту синхронізації.', 400);
            }
            if (abs(time() - (int) $ts) > 300) {
                self::clean_json_error('Термін дії підпису запиту минув. Перевірте системний час серверів.', 403);
            }
            $expectedSig = hash_hmac('sha256', $op . '|' . $ts . '|' . $nonce . '|' . hash('sha256', $payloadRaw), $key);
            if (!hash_equals($expectedSig, strtolower($sig))) {
                self::clean_json_error('Невірний ключ синхронізації.', 403);
            }
            $replayKey = 'uab_sn_' . hash('sha256', $nonce . '|' . $ts);
            if (get_transient($replayKey)) {
                self::clean_json_error('Повторний запит відхилено.', 403);
            }
            set_transient($replayKey, 1, 360);

            $payload = json_decode($payloadRaw, true);
            if (!is_array($payload)) $payload = [];

            if ($op === 'manifest') {
                self::clean_json_success([
                    'home_url' => rtrim((string) home_url(), '/'),
                    'site_url' => rtrim((string) site_url(), '/'),
                    'wp_version' => (string) get_bloginfo('version'),
                    'php_version' => PHP_VERSION,
                    'table_prefix' => (string) $GLOBALS['table_prefix'],
                    'files' => self::scan_local_files(),
                    'tables' => self::table_fingerprints(),
                ]);
            }

            if ($op === 'snapshot_tables') {
                $tables = array_filter(array_map('strval', (array) ($payload['tables'] ?? [])));
                $saved = self::create_remote_db_snapshot($tables);
                self::clean_json_success(['snapshot' => $saved]);
            }

            if ($op === 'upload_files') {
                $files = (array) ($payload['files'] ?? []);
                $snapshot = !empty($payload['snapshot']);
                $syncId = sanitize_key((string) ($payload['sync_id'] ?? 'sync'));
                $written = self::apply_remote_files($files, $snapshot, $syncId);
                self::clean_json_success(['written' => $written]);
            }

            if ($op === 'apply_sql') {
                $statements = (array) ($payload['statements'] ?? []);
                $preserveSync = !empty($payload['preserve_sync_options']);
                self::apply_remote_sql($statements, $preserveSync, $key);
                self::clean_json_success(['applied' => count($statements)]);
            }

            if ($op === 'finish') {
                if (function_exists('wp_cache_flush')) @wp_cache_flush();
                if (function_exists('flush_rewrite_rules')) @flush_rewrite_rules(false);
                if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager)) {
                    @\Elementor\Plugin::$instance->files_manager->clear_cache();
                }
                self::clean_json_success(['ok' => true]);
            }

            self::clean_json_error('Невідома операція синхронізації.', 400);
        } catch (Throwable $e) {
            self::clean_json_error($e->getMessage(), 500);
        }
    }

    private static function create_remote_db_snapshot(array $tables): string {
        global $wpdb;
        if (!$tables) return '';
        $dir = UA_Backup_Engine::backup_dir();
        if (!is_dir($dir)) wp_mkdir_p($dir);
        if (!is_dir($dir) || !is_writable($dir)) return '';
        $filename = 'pre-sync-db-' . gmdate('Y-m-d_H-i-s') . '.sql';
        $path = $dir . '/' . $filename;
        $fh = @fopen($path, 'wb');
        if (!$fh) return '';

        $schema = UA_Backup_Engine::inspect_tables();
        fwrite($fh, "-- UA Backup pre-sync snapshot\nSET NAMES utf8mb4;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        foreach ($tables as $t) {
            if (!in_array($t, $schema['tables'], true)) continue;
            $meta = UA_Backup_Engine::table_metadata($t);
            $quoted = $meta['quoted'];
            $create = $wpdb->get_row('SHOW CREATE TABLE ' . $quoted, ARRAY_N);
            if (!$create || empty($create[1])) continue;
            fwrite($fh, 'DROP TABLE IF EXISTS ' . $quoted . ";\n" . $create[1] . ";\n\n");
            $offset = 0;
            $limit = 400;
            while (true) {
                $rows = $wpdb->get_results('SELECT ' . $meta['select_expr'] . ' FROM ' . $quoted . ' LIMIT ' . $offset . ', ' . $limit, ARRAY_A);
                if (!is_array($rows) || !$rows) break;
                $batch = [];
                foreach ($rows as $row) {
                    $vals = [];
                    foreach ($row as $v) $vals[] = $v === null ? 'NULL' : "'" . UA_Backup_Engine::sql_escape((string) $v) . "'";
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= 80) {
                        fwrite($fh, $meta['insert_head'] . implode(',', $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch) fwrite($fh, $meta['insert_head'] . implode(',', $batch) . ";\n");
                $offset += count($rows);
                if (count($rows) < $limit) break;
            }
            fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return $filename;
    }

    private static function apply_remote_files(array $files, bool $snapshot, string $syncId): int {
        $root = realpath(untrailingslashit(ABSPATH));
        if (!$root || !is_dir($root)) {
            throw new RuntimeException('Не вдалося визначити кореневу папку цільового сайту.');
        }
        $snapBase = '';
        if ($snapshot) {
            $bDir = UA_Backup_Engine::backup_dir();
            if (is_dir($bDir) && is_writable($bDir)) {
                $snapBase = $bDir . '/pre-sync-files-' . ($syncId !== '' ? $syncId : gmdate('Ymd-His'));
            }
        }

        $written = 0;
        foreach ($files as $item) {
            if (!is_array($item)) continue;
            $rel = ltrim(str_replace('\\', '/', (string) ($item['path'] ?? '')), '/');
            if (self::is_excluded_sync_path($rel) || preg_match('/^[A-Za-z]:/', $rel)) continue;
            $raw = base64_decode((string) ($item['content_b64'] ?? ''), true);
            if (!is_string($raw)) {
                throw new RuntimeException('Некоректні дані файлу: ' . $rel);
            }
            $expectedSha1 = (string) ($item['sha1'] ?? '');
            if ($expectedSha1 !== '' && !hash_equals($expectedSha1, sha1($raw))) {
                throw new RuntimeException('Контрольна сума файлу не збігається: ' . $rel);
            }
            $dest = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_link($dest)) {
                throw new RuntimeException('Заборонено запис у символічне посилання: ' . $rel);
            }
            $parent = dirname($dest);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new RuntimeException('Не вдалося створити папку: ' . dirname($rel));
            }
            if ($snapBase !== '' && is_file($dest)) {
                $snapFile = $snapBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (!is_dir(dirname($snapFile))) @mkdir(dirname($snapFile), 0755, true);
                @copy($dest, $snapFile);
            }
            if (is_file($dest) && !is_writable($dest)) {
                @chmod($dest, 0644);
            }
            $tmp = $dest . '.uab-sync-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $raw, LOCK_EX) === false || !@rename($tmp, $dest)) {
                @unlink($tmp);
                throw new RuntimeException('Не вдалося записати файл: ' . $rel);
            }
            @chmod($dest, 0644);
            $mtime = (int) ($item['mtime'] ?? 0);
            if ($mtime > 0) {
                @touch($dest, $mtime);
            }
            $written++;
        }
        return $written;
    }

    private static function apply_remote_sql(array $statements, bool $preserveSync, string $syncKey): void {
        global $wpdb;
        if (!$statements) return;

        $supports0900 = false;
        $collRes = @$wpdb->get_results("SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'", ARRAY_A);
        if (is_array($collRes) && count($collRes) > 0) {
            $supports0900 = true;
        }

        $wpdb->query("SET NAMES utf8mb4");
        $wpdb->query("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'");
        $wpdb->query("SET FOREIGN_KEY_CHECKS=0");

        try {
            foreach ($statements as $sql) {
                $sql = (string) $sql;
                if (trim($sql) === '') continue;
                if (!$supports0900 && stripos($sql, 'CREATE TABLE') === 0) {
                    $sql = str_ireplace(
                        ['utf8mb4_0900_ai_ci', 'utf8mb4_0900_as_cs', 'utf8mb4_0900_as_ci', 'utf8mb4_uca1400_ai_ci'],
                        'utf8mb4_unicode_ci',
                        $sql
                    );
                }
                $ok = $wpdb->query($sql);
                if ($ok === false) {
                    throw new RuntimeException('Помилка SQL на цільовому сайті: ' . $wpdb->last_error);
                }
            }
            if ($preserveSync) {
                update_option(self::OPT_KEY, $syncKey, false);
                update_option(self::OPT_ENABLED, '1', false);
            }
        } finally {
            $wpdb->query("SET FOREIGN_KEY_CHECKS=1");
        }
    }
}
