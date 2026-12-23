<?php
defined('ABSPATH') || exit;

/**
 * UA Backup PRO licensing bridge for UA Project Manager / Pay Box.
 * All product, Freemius and Privat Konvert settings remain on the central Pay Box.
 */
final class UA_Backup_Pro_License {
    private const API_BASE = 'https://uaserver.pp.ua/wp-json/upb/v1';
    private const SERVICE = 'ua-backup';

    public function __construct() {
        add_action('wp_ajax_uab_pro_refresh', [$this, 'ajax_refresh']);
        add_action('wp_ajax_uab_priv_request', [$this, 'ajax_priv_request']);
    }

    private static function buyer_email(): string {
        $email = sanitize_email((string) get_option('admin_email', ''));
        return is_email($email) ? $email : '';
    }

    private static function site_domain(): string {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return strtolower(preg_replace('/^www\\./i', '', rtrim((string) $host, '.')));
    }

    private static function get_json(string $path, array $query = []): array {
        $url = add_query_arg($query, self::API_BASE . '/' . ltrim($path, '/'));
        $response = wp_remote_get($url, [
            'timeout' => 12,
            'redirection' => 2,
            'headers' => ['Accept' => 'application/json', 'User-Agent' => 'UA-Backup-PRO/2.4.3'],
        ]);
        if (is_wp_error($response)) {
            return ['error' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            return ['error' => is_array($data) && !empty($data['message']) ? sanitize_text_field($data['message']) : 'Pay Box не відповідає або послугу не налаштовано.'];
        }
        return $data;
    }

    /**
     * Return only previously cached Pay Box service data.
     * Never contact the remote API while rendering ordinary WordPress pages.
     */
    public static function service_data(): array {
        $email = self::buyer_email();
        $locale = determine_locale();
        $key = 'uab_pro_service_' . md5($email . '|' . $locale);
        $cached = get_transient($key);
        $has_offer = is_array($cached) && (
            !empty($cached['checkout_url']) ||
            !empty($cached['url']) ||
            !empty($cached['privat_enabled'])
        );
        $ttl = $has_offer ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS;
        if (is_array($cached) && !empty($cached['_checked']) && (time() - (int) $cached['_checked']) < $ttl) {
            return $cached;
        }

        // Fetch the service on the PRO admin screen; retry quickly while it is not configured.
        $data = self::get_json('service', [
            'service' => self::SERVICE,
            'locale' => $locale,
        ]);
        $data['_checked'] = time();
        $has_offer = !empty($data['enabled']) && (
            !empty($data['checkout_url']) ||
            !empty($data['url']) ||
            !empty($data['privat_enabled'])
        );
        set_transient($key, $data, $has_offer ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
        return $data;
    }

    /**
     * Status checks are opt-in only. Normal page loads and feature checks read
     * the local cache and never make HTTP requests.
     */
    public static function status_data(bool $refresh = false): array {
        $email = self::buyer_email();
        $domain = self::site_domain();
        $key = 'uab_pro_status_' . md5($email . '|' . $domain);

        $cached = get_transient($key);
        if (!$refresh) {
            return is_array($cached) ? $cached : ['unchecked' => true];
        }

        // A remote request is allowed only after an explicit administrator action.
        $lock = $key . '_lock';
        if (!add_option($lock, time(), '', false)) {
            $started = (int) get_option($lock, 0);
            if ($started && (time() - $started) > 30) {
                delete_option($lock);
                add_option($lock, time(), '', false);
            } else {
                return is_array($cached) ? $cached : ['error' => 'Перевірка вже виконується.'];
            }
        }

        try {
            $data = self::get_json('license/status', [
                'service' => self::SERVICE,
                'email' => $email,
                'domain' => $domain,
            ]);
            // Persist successful and failed results to avoid repeated requests.
            set_transient($key, $data, empty($data['error']) ? DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS);
            return $data;
        } finally {
            delete_option($lock);
        }
    }

    private static function status_is_active(array $status): bool {
        // UA Project Manager returns valid/status/environment (not premium/state).
        // Keep compatibility with older responses while accepting explicit whitelist.
        $environment = strtolower((string) ($status['environment'] ?? 'production'));
        $allowed = ['', '0', 'production', 'live', 'whitelist', 'manual', 'gift', 'privat_konvert', 'privat'];
        if (!in_array($environment, $allowed, true)) return false;
        $state = strtolower((string) ($status['status'] ?? $status['state'] ?? ''));
        if (in_array($state, ['revoked', 'expired', 'inactive', 'not_found', 'unverified', 'sandbox'], true)) return false;
        if (array_key_exists('valid', $status)) return !empty($status['valid']);
        return !empty($status['premium']) && in_array($state, ['active', 'unlimited', 'valid', 'paid', 'premium', 'whitelist', 'manual', 'gift', 'privat_konvert'], true);
    }

    public static function is_active(): bool {
        // Read local cached entitlement only; this method is safe for feature guards.
        return self::status_is_active(self::status_data(false));
    }

    private static function checkout_url(): string {
        $service = self::service_data();
        $url = (string) ($service['checkout_url'] ?? $service['url'] ?? '');
        if (stripos($url, 'https://') !== 0) return '';
        return esc_url_raw(add_query_arg([
            'user_email' => self::buyer_email(),
            'readonly_user' => 'true',
            'cancel_url' => admin_url('admin.php?page=ua-backup'),
        ], $url));
    }

    public static function render_upgrade_box(): void {
        static $rendered = false;
        if ($rendered || !current_user_can('manage_options')) return;
        $rendered = true;
        $service = self::service_data();
        $email = self::buyer_email();
        $active = self::is_active();
        $checkoutUrl = self::checkout_url();
        $nonce = wp_create_nonce('uab_pro_payment');
        ?>
        <section style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;border-radius:8px;padding:18px 22px;margin:20px 0">
            <h2 style="margin-top:0">UA Backup PRO</h2>
            <p>PRO відкриває наявну функцію оновлення сайту на хостингу з локальної копії. Створення ZIP та відновлення з архіву залишаються доступними у Free.</p>
            <p>Перевірка ліцензії виконується лише після натискання кнопки та за email адміністратора і доменом цього сайту: <code><?php echo esc_html(self::site_domain()); ?></code>.</p>
            <p><button type="button" class="button" id="uab-pro-check">Перевірити активацію</button></p>
            <div id="uab-pro-message" role="status" aria-live="polite" style="margin:8px 0"></div>
            <?php if (!empty($service['enabled']) && !empty($checkoutUrl)): ?>
                <p><a class="button button-primary" href="<?php echo esc_url($checkoutUrl); ?>" target="_blank" rel="noopener noreferrer">Придбати PRO через Freemius</a></p>
            <?php endif; ?>
            <?php if (!empty($service['enabled']) && !empty($service['privat_enabled'])): ?>
                <hr>
                <h3>Оплата через Приват Конверт</h3>
                <?php if (($service['privat_identity'] ?? 'email') === 'domain'): ?>
                    <p><label for="uab-priv-identity">Домен для активації</label><br><input type="text" id="uab-priv-identity" class="regular-text" value="<?php echo esc_attr(self::site_domain()); ?>"></p>
                <?php else: ?>
                    <p><label for="uab-priv-identity">Email для активації</label><br><input type="email" id="uab-priv-identity" class="regular-text" value="<?php echo esc_attr($email ?: get_option('admin_email')); ?>"></p>
                <?php endif; ?>
                <?php if (!empty($service['privat_block_russian'])): ?>
                    <p><label for="uab-priv-crimea">Підтвердіть відповідь на контрольне запитання</label><br><input type="text" id="uab-priv-crimea" class="regular-text" autocomplete="off" placeholder="Ваша відповідь"></p>
                <?php endif; ?>
                <p><button type="button" class="button" id="uab-priv-request">Підготувати оплату через Приват Конверт</button></p>
                <div id="uab-priv-result" aria-live="polite"></div>
            <?php endif; ?>
            <?php if (!empty($service['error'])): ?>
                <p class="notice notice-warning inline"><strong>Оплата тимчасово недоступна:</strong> <?php echo esc_html($service['error']); ?></p>
            <?php elseif (empty($service['enabled'])): ?>
                <p class="notice notice-warning inline">Послуга UA Backup вимкнена в Pay Box. Увімкніть її в налаштуваннях послуги.</p>
            <?php elseif (empty($service['checkout_url']) && empty($service['privat_enabled'])): ?>
                <p class="notice notice-warning inline">Для UA Backup ще не ввімкнено жодного способу оплати.</p>
            <?php endif; ?>
        </section>
        <script>
        (function(){
            const nonce=<?php echo wp_json_encode($nonce); ?>;
            const message=document.getElementById('uab-pro-message');
            async function post(data){
                const body=new URLSearchParams(Object.assign({nonce:nonce},data));
                const response=await fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString(),credentials:'same-origin'});
                return response.json();
            }
            const check=document.getElementById('uab-pro-check');
            if(check)check.addEventListener('click',async function(){
                check.disabled=true;message.textContent='Перевіряємо ліцензію...';
                try{
                    const result=await post({action:'uab_pro_refresh'});
                    if(!result.success)throw new Error(result.data&&result.data.message?result.data.message:'Не вдалося перевірити ліцензію.');
                    message.textContent=result.data.active?'PRO активовано. Оновлюємо сторінку...':(result.data.message||'Активну ліцензію не знайдено.');
                    if(result.data.active)window.location.reload();
                }catch(error){message.textContent=error.message||'Помилка з’єднання з Pay Box.';}
                finally{check.disabled=false;}
            });
            const privat=document.getElementById('uab-priv-request');
            if(privat)privat.addEventListener('click',async function(){
                const resultBox=document.getElementById('uab-priv-result');
                privat.disabled=true;resultBox.textContent='Створюємо заявку...';
                try{
                    const result=await post({
                        action:'uab_priv_request',
                        identity:document.getElementById('uab-priv-identity').value,
                        email:'',
                        crimea:(document.getElementById('uab-priv-crimea')||{}).value||''
                    });
                    if(!result.success)throw new Error(result.data&&result.data.message?result.data.message:'Не вдалося створити заявку.');
                    const d=result.data;
                    resultBox.textContent=d.notice||'Заявку створено.';
                    if(d.payee){const p=document.createElement('p');p.textContent='Отримувач: '+d.payee;resultBox.appendChild(p);}
                    if(d.details){const p=document.createElement('p');p.textContent=d.details;resultBox.appendChild(p);}
                    if(d.comment){const p=document.createElement('p');p.textContent='Коментар до платежу: ';const code=document.createElement('code');code.textContent=d.comment;p.appendChild(code);resultBox.appendChild(p);const copy=document.createElement('button');copy.type='button';copy.className='button';copy.textContent='Скопіювати коментар';copy.addEventListener('click',()=>navigator.clipboard.writeText(d.comment));resultBox.appendChild(copy);}
                    if(d.payment_url){const p=document.createElement('p');const a=document.createElement('a');a.href=d.payment_url;a.target='_blank';a.rel='noopener noreferrer';a.className='button button-primary';a.textContent='Відкрити Приват Конверт';p.appendChild(a);resultBox.appendChild(p);}
                }catch(error){resultBox.textContent=error.message||'Помилка з’єднання з Pay Box.';}
                finally{privat.disabled=false;}
            });
        })();
        </script>
        <?php
    }

    public function ajax_refresh(): void {
        check_ajax_referer('uab_pro_payment', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Недостатньо прав.'], 403);
        $email = self::buyer_email();
        delete_transient('uab_pro_status_' . md5($email . '|' . self::site_domain()));
        $status = self::status_data(true);
        wp_send_json_success([
            'active' => !empty($status['premium']) && in_array((string) ($status['state'] ?? ''), ['active', 'unlimited'], true),
            'message' => !empty($status['error']) ? $status['error'] : 'Перевірку завершено.',
        ]);
    }

    public function ajax_priv_request(): void {
        check_ajax_referer('uab_pro_payment', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Недостатньо прав.'], 403);
        $identity = sanitize_text_field(wp_unslash($_POST['identity'] ?? ''));
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $crimea = sanitize_text_field(wp_unslash($_POST['crimea'] ?? ''));
        if ($email && !is_email($email)) wp_send_json_error(['message' => 'Вкажіть коректний email.'], 400);
        $response = wp_remote_post(self::API_BASE . '/privat/request', [
            'timeout' => 15,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'User-Agent' => 'UA-Backup-PRO/2.4.3'],
            'body' => wp_json_encode([
                'service' => self::SERVICE,
                'identity' => $identity,
                'email' => $email,
                'crimea' => $crimea,
            ]),
        ]);
        if (is_wp_error($response)) wp_send_json_error(['message' => $response->get_error_message()], 502);
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['ok'])) {
            $message = is_array($data) && !empty($data['message']) ? sanitize_text_field($data['message']) : 'Pay Box не зміг створити заявку.';
            wp_send_json_error(['message' => $message], $code >= 400 ? $code : 502);
        }
        wp_send_json_success($data);
    }
}
