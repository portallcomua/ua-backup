<?php
defined('ABSPATH') || exit;

class UA_Backup_Admin {
    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_uab_create', [$this, 'create']);
        add_action('wp_ajax_uab_create_ajax', [$this, 'create_ajax']);
        add_action('wp_ajax_uab_step_ajax', [$this, 'step_ajax']);
        add_action('wp_ajax_uab_progress', [$this, 'progress_ajax']);
        add_action('admin_post_uab_download', [$this, 'download']);
        add_action('admin_post_uab_delete', [$this, 'delete']);
    }

    private function t(string $key): string {
        return class_exists('UA_Backup_I18n') ? UA_Backup_I18n::t($key) : $key;
    }

    public function menu(): void {
        add_management_page($this->t('page_title'), $this->t('page_title'), 'manage_options', 'ua-backup', [$this, 'page']);
    }

    public function page(): void {
        if (!current_user_can('manage_options')) return;
        $backups = UA_Backup_Engine::list_backups();
        $notice = '';
        if (isset($_GET['uab_done'])) {
            $notice = (string) get_transient('uab_last_result_' . get_current_user_id());
            delete_transient('uab_last_result_' . get_current_user_id());
        }
        if (!$notice && isset($_GET['uab_notice'])) $notice = sanitize_text_field(wp_unslash($_GET['uab_notice']));
        $tr = function (string $key): string { return $this->t($key); };
        $js = [
            'creating' => $tr('creating'),
            'tryAgain' => $tr('try_again'),
            'preparing' => $tr('preparing'),
            'starting' => $tr('starting'),
            'finishing' => $tr('finishing'),
            'ready' => $tr('ready'),
            'connectionError' => $tr('connection_error'),
            'genericError' => $tr('generic_error'),
            'errorPrefix' => $tr('error_prefix'),
            'doneRedirect' => add_query_arg('uab_done', '1', admin_url('tools.php?page=ua-backup')),
        ];
        ?>
        <div class="wrap" style="max-width:1100px">
            <h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap"><?php echo esc_html($tr('page_title')); ?><span style="font-size:13px;font-weight:500;background:#eaf2f8;color:#31536c;padding:5px 10px;border-radius:20px"><?php echo esc_html($tr('version')); ?> <?php echo esc_html(UAB_VERSION); ?></span></h1>
            <?php if ($notice): ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
            <p><?php echo esc_html($tr('description')); ?></p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:18px;margin:24px 0">
                <div style="background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:25px;text-align:center">
                    <div style="font-size:42px">🗄️</div><h2><?php echo esc_html($tr('create_title')); ?></h2>
                    <p><?php echo esc_html($tr('create_desc')); ?></p>
                    <form id="uab-create-form">
                        <input type="hidden" name="action" value="uab_step_ajax">
                        <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('uab_ajax')); ?>">
                        <button type="submit" class="button button-primary button-large" id="uab-create-button" style="font-size:18px;padding:12px 26px;height:auto"><?php echo esc_html($tr('create_button')); ?></button>
                    </form>
                    <div id="uab-progress" style="display:none;margin-top:18px;text-align:left">
                        <div style="height:18px;background:#e5e7eb;border-radius:20px;overflow:hidden"><div id="uab-progress-bar" style="height:100%;width:0;background:#2271b1;transition:width .25s"></div></div>
                        <p id="uab-progress-text" style="margin:8px 0 0"><?php echo esc_html($tr('preparing')); ?></p>
                    </div>
                </div>
                <div style="background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:25px;text-align:center">
                    <div style="font-size:42px">🚀</div><h2><?php echo esc_html($tr('install_title')); ?></h2>
                    <p><?php echo esc_html($tr('install_desc')); ?></p>
                    <a class="button button-secondary button-large" href="#uab-install" style="font-size:18px;padding:12px 26px;height:auto"><?php echo esc_html($tr('install_button')); ?></a>
                </div>
            </div>



            <section style="background:#f6f7f7;border-left:4px solid #2271b1;padding:16px 22px;margin:20px 0">
                <h2><?php echo esc_html($tr('restore_title')); ?> (через ZIP та installer.php)</h2>
                <ol>
                    <li><?php echo esc_html($tr('step1')); ?></li>
                    <li><?php echo esc_html($tr('step2')); ?></li>
                    <li><?php echo esc_html($tr('step3')); ?></li>
                    <li><?php echo esc_html($tr('step4')); ?></li>
                </ol>
                <p><strong><?php echo esc_html($tr('installer_note')); ?></strong></p>
            </section>
            <h2><?php echo esc_html($tr('backups_title')); ?></h2>
            <table class="widefat striped"><thead><tr><th><?php echo esc_html($tr('archive')); ?></th><th><?php echo esc_html($tr('date')); ?></th><th><?php echo esc_html($tr('size')); ?></th><th><?php echo esc_html($tr('actions')); ?></th></tr></thead><tbody>
            <?php if (!$backups): ?><tr><td colspan="4"><?php echo esc_html($tr('no_backups')); ?></td></tr><?php endif; ?>
            <?php foreach ($backups as $backup): ?><tr>
                <td><code><?php echo esc_html($backup['name']); ?></code></td>
                <td><?php echo esc_html(wp_date('d.m.Y H:i', $backup['time'])); ?></td>
                <td><?php echo esc_html(size_format($backup['size'], 2)); ?></td><td>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uab_download&file=' . rawurlencode($backup['name'])), 'uab_download_' . $backup['name'])); ?>"><?php echo esc_html($tr('download')); ?></a>
                <a class="button button-link-delete" onclick="return confirm(<?php echo esc_attr(wp_json_encode($tr('confirm_delete'))); ?>)" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uab_delete&file=' . rawurlencode($backup['name'])), 'uab_delete_' . $backup['name'])); ?>"><?php echo esc_html($tr('delete')); ?></a>
                </td></tr><?php endforeach; ?>
            </tbody></table>
            <p style="margin-top:18px;color:#646970"><?php echo esc_html($tr('author')); ?> <a href="https://uaserver.pp.ua" target="_blank" rel="noopener">UAServer</a> · <a href="https://uaserver.pp.ua/uabackup" target="_blank" rel="noopener">uaserver.pp.ua/uabackup</a></p>
        </div>
        <script>
        (function(){
            const form=document.getElementById('uab-create-form');
            if(!form)return;
            const button=document.getElementById('uab-create-button');
            const panel=document.getElementById('uab-progress');
            const bar=document.getElementById('uab-progress-bar');
            const label=document.getElementById('uab-progress-text');
            const nonce=form.querySelector('[name="nonce"]').value;
            const i18n=<?php echo wp_json_encode($js); ?>;

            function makeRunId(){
                if(window.crypto&&window.crypto.getRandomValues){
                    return Array.from(window.crypto.getRandomValues(new Uint8Array(16))).map(v=>v.toString(16).padStart(2,'0')).join('');
                }
                return (Date.now().toString(16)+Math.random().toString(16).slice(2)).slice(0,32);
            }

            function renderProgress(percent,message){
                const p=Math.max(0,Math.min(100,Number(percent)||0));
                bar.style.width=p+'%';
                label.textContent=p+'% — '+(message||i18n.creating);
            }

            async function postJsonSafe(paramsObj){
                const body=new URLSearchParams(paramsObj);
                const res=await fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString(),cache:'no-store'});
                const raw=await res.text();
                let parsed=null;
                try{ parsed=JSON.parse(raw); }catch(e){}
                return {res,raw,data:parsed};
            }

            function describeHtmlError(status,raw){
                const titleMatch=String(raw||'').match(/<title[^>]*>([^<]+)<\/title>/i);
                const title=titleMatch?titleMatch[1].trim():'';
                if(status===403)return 'HTTP 403 (блокування WAF / Cloudflare / ModSecurity'+(title?': '+title:'')+')';
                if(status===502||status===504||status===524)return 'HTTP '+status+' (таймаут проксі/сервера'+(title?': '+title:'')+')';
                if(status>=500)return 'HTTP '+status+' (критична помилка PHP або таймаут на сервері'+(title?': '+title:'')+')';
                return 'Сервер повернув HTML замість JSON (HTTP '+(status||'?')+(title?': '+title:'')+')';
            }

            async function waitForBackgroundFinish(runId){
                for(let attempt=0;attempt<400;attempt++){
                    await new Promise(resolve=>setTimeout(resolve,1500));
                    try{
                        const {data}=await postJsonSafe({action:'uab_progress',nonce:nonce,run_id:runId});
                        if(!data||!data.success||!data.data)continue;
                        const p=data.data;
                        renderProgress(p.percent,p.message);
                        if(p.done&&Number(p.percent)>=100){
                            renderProgress(100,i18n.ready);
                            window.location.replace(p.redirect||i18n.doneRedirect);
                            return true;
                        }
                        if(Number(p.percent)===0&&p.message&&p.message.indexOf('Помилка:')===0){
                            throw new Error(p.message);
                        }
                    }catch(err){
                        if(err&&err.message&&err.message.indexOf('Помилка:')===0)throw err;
                    }
                }
                return false;
            }

            form.addEventListener('submit',async function(event){
                event.preventDefault();
                if(button.disabled)return;
                const runId=makeRunId();
                button.disabled=true;button.textContent=i18n.creating;panel.style.display='block';
                renderProgress(1,i18n.starting);

                let phase='init';
                let polling=false;
                let retries=0;
                async function pollAssemble(){
                    while(polling){
                        try{
                            const {data:d}=await postJsonSafe({action:'uab_progress',nonce:nonce,run_id:runId});
                            if(d&&d.success&&d.data&&Number(d.data.percent)>=90&&Number(d.data.percent)<100){
                                renderProgress(d.data.percent,d.data.message);
                            }
                        }catch(e){}
                        await new Promise(resolve=>setTimeout(resolve,1000));
                    }
                }

                try{
                    await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
                    while(true){
                        if(phase==='assemble'){
                            polling=true;
                            pollAssemble();
                        }
                        let res,raw,data;
                        try{
                            const out=await postJsonSafe({action:'uab_step_ajax',nonce:nonce,run_id:runId,phase:phase});
                            res=out.res;raw=out.raw;data=out.data;
                        }catch(fetchErr){
                            if(phase==='assemble'){
                                polling=false;
                                const finished=await waitForBackgroundFinish(runId);
                                if(finished)return;
                            }
                            if((phase==='db'||phase==='zip')&&retries<3){
                                retries++;
                                await new Promise(r=>setTimeout(r,2000));
                                continue;
                            }
                            throw fetchErr;
                        }
                        polling=false;
                        if(!data){
                            if(phase==='assemble'&&res&&res.status>=500){
                                const finished=await waitForBackgroundFinish(runId);
                                if(finished)return;
                            }
                            if((phase==='db'||phase==='zip')&&res&&res.status>=502&&retries<3){
                                retries++;
                                await new Promise(r=>setTimeout(r,2000));
                                continue;
                            }
                            throw new Error(describeHtmlError(res?res.status:0,raw));
                        }
                        if(!res.ok||!data.success){
                            if(phase==='assemble'&&res&&res.status>=502){
                                const finished=await waitForBackgroundFinish(runId);
                                if(finished)return;
                            }
                            const msg=(data&&data.data&&data.data.message)?data.data.message:i18n.genericError;
                            throw new Error(msg);
                        }
                        retries=0;
                        const step=data.data;
                        renderProgress(step.percent,step.message);
                        if(step.done){
                            renderProgress(100,i18n.ready);
                            requestAnimationFrame(function(){requestAnimationFrame(function(){window.location.replace(step.redirect||i18n.doneRedirect);});});
                            return;
                        }
                        phase=step.phase;
                    }
                }catch(e){
                    polling=false;
                    label.textContent=(e&&e.message&&e.message!=='Failed to fetch')?(i18n.errorPrefix+' '+e.message):i18n.connectionError;
                    button.disabled=false;button.textContent=i18n.tryAgain;
                }
            });

        })();
        </script><?php
    }

    private function clean_json_success($data): void {
        while (ob_get_level() > 0) @ob_end_clean();
        wp_send_json_success($data);
    }

    private function clean_json_error(string $message, int $code = 400): void {
        while (ob_get_level() > 0) @ob_end_clean();
        wp_send_json_error(['message' => $message], $code);
    }

    public function progress_ajax(): void {
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) $this->clean_json_error($this->t('permission_error'), 403);
        $runId = isset($_POST['run_id']) ? strtolower(sanitize_text_field(wp_unslash($_POST['run_id']))) : '';
        $this->clean_json_success(UA_Backup_Engine::progress($runId));
    }

    public function step_ajax(): void {
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) $this->clean_json_error($this->t('permission_error'), 403);
        $runId = isset($_POST['run_id']) ? strtolower(sanitize_text_field(wp_unslash($_POST['run_id']))) : '';
        $phase = isset($_POST['phase']) ? strtolower(sanitize_key(wp_unslash($_POST['phase']))) : 'init';
        if (!preg_match('/^[a-f0-9]{24,64}$/', $runId)) $this->clean_json_error($this->t('generic_error'), 400);
        try {
            $result = UA_Backup_Engine::step_backup($runId, $phase);
            $this->clean_json_success($result);
        } catch (Throwable $e) {
            $this->clean_json_error($e->getMessage(), 500);
        }
    }

    public function create_ajax(): void {
        @ini_set('display_errors', '0');
        ob_start();
        check_ajax_referer('uab_ajax', 'nonce');
        if (!current_user_can('manage_options')) $this->clean_json_error($this->t('permission_error'), 403);
        $runId = isset($_POST['run_id']) ? strtolower(sanitize_text_field(wp_unslash($_POST['run_id']))) : '';
        if (!preg_match('/^[a-f0-9]{24,64}$/', $runId)) $this->clean_json_error($this->t('generic_error'), 400);
        try {
            UA_Backup_Engine::reset_progress($runId);
            $result = UA_Backup_Engine::create_backup();
            clearstatcache(true, $result['path']);
            if (empty($result['path']) || !is_file($result['path']) || (int) filesize($result['path']) < 100) {
                throw new RuntimeException($this->t('generic_error'));
            }
            $message = 'Бекап створено: ' . $result['name'];
            set_transient('uab_last_result_' . get_current_user_id(), $message, 10 * MINUTE_IN_SECONDS);
            $this->clean_json_success(['message' => $this->t('backup_created'), 'redirect' => add_query_arg('uab_done', '1', admin_url('tools.php?page=ua-backup'))]);
        } catch (Throwable $e) {
            $this->clean_json_error($e->getMessage(), 500);
        }
    }

    public function create(): void {
        if (!current_user_can('manage_options')) wp_die($this->t('permission_error'));
        check_admin_referer('uab_create');
        try { $result=UA_Backup_Engine::create_backup(); $message='Бекап створено: '.$result['name']; }
        catch (Throwable $e) { $message='Помилка створення: '.$e->getMessage(); }
        set_transient('uab_last_result_' . get_current_user_id(), $message, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg('uab_done', '1', admin_url('tools.php?page=ua-backup'))); exit;
    }

    public function download(): void {
        if (!current_user_can('manage_options')) wp_die($this->t('permission_error'));
        $name=isset($_GET['file'])?basename(wp_unslash($_GET['file'])):'';
        check_admin_referer('uab_download_'.$name); $path=UA_Backup_Engine::file_path($name);
        if (!$path) wp_die($this->t('file_missing'));
        nocache_headers(); header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="'.rawurlencode($name).'"');
        header('Content-Length: '.filesize($path)); readfile($path); exit;
    }

    public function delete(): void {
        if (!current_user_can('manage_options')) wp_die($this->t('permission_error'));
        $name=isset($_GET['file'])?basename(wp_unslash($_GET['file'])):'';
        check_admin_referer('uab_delete_'.$name);
        $message=UA_Backup_Engine::delete($name)?$this->t('delete_done'):$this->t('delete_error');
        wp_safe_redirect(add_query_arg('uab_notice', rawurlencode($message), admin_url('tools.php?page=ua-backup'))); exit;
    }
}
