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
        add_menu_page($this->t('page_title'), $this->t('page_title'), 'manage_options', 'ua-backup', [$this, 'page'], 'dashicons-database', 58);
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
            'doneRedirect' => add_query_arg('uab_done', '1', admin_url('admin.php?page=ua-backup')),
        ];
        ?>
        <div class="wrap" style="max-width:1100px">
            <h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap"><?php echo esc_html($tr('page_title')); ?><span style="font-size:13px;font-weight:500;background:#eaf2f8;color:#31536c;padding:5px 10px;border-radius:20px"><?php echo esc_html($tr('version')); ?> <?php echo esc_html(UAB_VERSION); ?></span></h1>
            <?php if ($notice): ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
            <p><?php echo esc_html($tr('description')); ?></p>
            <?php if (class_exists('UA_Backup_Pro_License') && !UA_Backup_Pro_License::is_active()) { UA_Backup_Pro_License::render_upgrade_box(); } ?>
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

            <?php if (class_exists('UA_Backup_Pro_License') && UA_Backup_Pro_License::is_active()) : ?>
            <?php
            $syncKey = class_exists('UA_Backup_Sync') ? UA_Backup_Sync::ensure_sync_key() : '';
            $syncEnabled = class_exists('UA_Backup_Sync') ? UA_Backup_Sync::is_sync_enabled() : false;
            ?>
            <section id="uab-install" style="background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:22px 24px;margin:20px 0">
                <h2 style="margin-top:0">🔄 Оновлення існуючого сайту (Локалка → Хостинг без видалення)</h2>
                <p style="color:#50575e">Працюєте на локальній копії? Введіть адресу та ключ синхронізації хостингу нижче — плагін порівняє файли й таблиці БД, пропустить усе, що співпадає, та оновить на хостингу лише новіші файли й вибрані таблиці.</p>

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;margin-top:16px">
                    <div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:16px">
                        <h3 style="margin-top:0">1. Ключ цього сайту (якщо сюди вливаються зміни)</h3>
                        <p style="font-size:13px;color:#50575e">Скопіюйте цей ключ на хостингу та вставте на локальному сайті.</p>
                        <p style="margin:8px 0"><strong>Адреса цього сайту:</strong> <code><?php echo esc_html(home_url()); ?></code></p>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                            <input type="password" id="uab-own-sync-key" readonly value="<?php echo esc_attr($syncKey); ?>" style="flex:1;min-width:180px;font-family:monospace">
                            <button type="button" class="button" id="uab-toggle-own-key">Показати</button>
                            <button type="button" class="button" id="uab-copy-own-key">Копіювати</button>
                            <button type="button" class="button" id="uab-regen-own-key">Новий ключ</button>
                        </div>
                        <label style="display:inline-flex;align-items:center;gap:6px;margin-top:10px">
                            <input type="checkbox" id="uab-sync-enabled" <?php checked($syncEnabled); ?>>
                            Дозволити прийом оновлень на цей сайт
                        </label>
                        <span id="uab-own-key-status" style="margin-left:10px;font-size:12px;color:#007017"></span>
                    </div>

                    <div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:16px">
                        <h3 style="margin-top:0">2. Оновити інший сайт із поточного (напр. Локалка → Хостинг)</h3>
                        <div style="display:grid;gap:10px">
                            <div>
                                <label for="uab-target-url" style="display:block;font-weight:600;margin-bottom:4px">Адреса цільового сайту (хостингу)</label>
                                <input type="url" id="uab-target-url" class="regular-text" style="width:100%" placeholder="https://example.com">
                            </div>
                            <div>
                                <label for="uab-target-key" style="display:block;font-weight:600;margin-bottom:4px">Ключ синхронізації з хостингу</label>
                                <div style="display:flex;gap:6px">
                                    <input type="password" id="uab-target-key" class="regular-text" style="flex:1" placeholder="Вставте ключ синхронізації хостингу">
                                    <button type="button" class="button" id="uab-toggle-target-key">👁</button>
                                </div>
                            </div>
                            <label style="display:inline-flex;align-items:center;gap:6px">
                                <input type="checkbox" id="uab-sync-only-newer" checked>
                                Оновлювати файл лише якщо він новіший або відсутній на хостингу
                            </label>
                            <label style="display:inline-flex;align-items:center;gap:6px">
                                <input type="checkbox" id="uab-sync-snapshot" checked>
                                Зберегти резервну копію замінених файлів і таблиць на хостингу перед оновленням
                            </label>
                            <div>
                                <button type="button" class="button button-primary" id="uab-sync-analyze-btn">🔍 Проаналізувати зміни (файли та БД)</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="uab-sync-status" style="display:none;margin-top:16px;padding:12px 16px;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:4px"></div>
                <div id="uab-sync-progress-wrap" style="display:none;margin-top:12px">
                    <div style="height:16px;background:#e5e7eb;border-radius:20px;overflow:hidden"><div id="uab-sync-progress-bar" style="height:100%;width:0;background:#00a32a;transition:width .25s"></div></div>
                    <p id="uab-sync-progress-text" style="margin:6px 0 0;font-weight:600"></p>
                </div>

                <div id="uab-sync-results" style="display:none;margin-top:18px;border-top:1px solid #dcdcde;padding-top:16px">
                    <div id="uab-sync-summary" style="margin-bottom:14px"></div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
                        <div>
                            <h4 style="margin:0 0 8px">Файли для оновлення (<span id="uab-sync-files-count">0</span>)</h4>
                            <label style="display:inline-flex;align-items:center;gap:6px;margin-bottom:8px">
                                <input type="checkbox" id="uab-sync-apply-files" checked> Оновити змінені та нові файли
                            </label>
                            <div id="uab-sync-files-list" style="max-height:240px;overflow:auto;border:1px solid #dcdcde;border-radius:6px;padding:8px;background:#fafafa;font-family:monospace;font-size:12px"></div>
                        </div>
                        <div>
                            <h4 style="margin:0 0 8px">Таблиці бази даних (авто-заміна URL локалки → хостинг)</h4>
                            <div id="uab-sync-tables-list" style="max-height:280px;overflow:auto;border:1px solid #dcdcde;border-radius:6px;background:#fff"></div>
                        </div>
                    </div>
                    <div style="margin-top:16px">
                        <button type="button" class="button button-primary button-large" id="uab-sync-apply-btn">⚡ Оновити вибране на хостингу</button>
                    </div>
                </div>
            </section>
            <?php endif; ?>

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

            // Sync UI handlers
            const ownKeyInput=document.getElementById('uab-own-sync-key');
            const toggleOwnBtn=document.getElementById('uab-toggle-own-key');
            const copyOwnBtn=document.getElementById('uab-copy-own-key');
            const regenOwnBtn=document.getElementById('uab-regen-own-key');
            const syncEnabledCb=document.getElementById('uab-sync-enabled');
            const ownStatus=document.getElementById('uab-own-key-status');
            if(toggleOwnBtn&&ownKeyInput){
                toggleOwnBtn.addEventListener('click',()=>{
                    const show=ownKeyInput.type==='password';
                    ownKeyInput.type=show?'text':'password';
                    toggleOwnBtn.textContent=show?'Сховати':'Показати';
                });
            }
            if(copyOwnBtn&&ownKeyInput){
                copyOwnBtn.addEventListener('click',async()=>{
                    try{
                        await navigator.clipboard.writeText(ownKeyInput.value);
                        ownStatus.textContent='Скопійовано!';
                        setTimeout(()=>{ownStatus.textContent='';},2000);
                    }catch(e){
                        ownKeyInput.type='text';ownKeyInput.select();document.execCommand('copy');
                        ownStatus.textContent='Скопійовано!';
                    }
                });
            }
            if(regenOwnBtn&&ownKeyInput){
                regenOwnBtn.addEventListener('click',async()=>{
                    if(!confirm('Згенерувати новий ключ? Старий ключ перестане працювати.'))return;
                    const {data}=await postJsonSafe({action:'uab_sync_regenerate_key',nonce:nonce});
                    if(data&&data.success&&data.data.key){
                        ownKeyInput.value=data.data.key;
                        ownStatus.textContent='Ключ оновлено';
                        setTimeout(()=>{ownStatus.textContent='';},2500);
                    }
                });
            }
            if(syncEnabledCb){
                syncEnabledCb.addEventListener('change',async()=>{
                    const {data}=await postJsonSafe({action:'uab_sync_toggle',nonce:nonce,enabled:syncEnabledCb.checked?'1':'0'});
                    if(data&&data.success){
                        ownStatus.textContent=syncEnabledCb.checked?'Прийом увімкнено':'Прийом вимкнено';
                        setTimeout(()=>{ownStatus.textContent='';},2000);
                    }
                });
            }

            const targetKeyInput=document.getElementById('uab-target-key');
            const toggleTargetKey=document.getElementById('uab-toggle-target-key');
            if(toggleTargetKey&&targetKeyInput){
                toggleTargetKey.addEventListener('click',()=>{
                    targetKeyInput.type=targetKeyInput.type==='password'?'text':'password';
                });
            }

            const analyzeBtn=document.getElementById('uab-sync-analyze-btn');
            const syncStatus=document.getElementById('uab-sync-status');
            const syncResults=document.getElementById('uab-sync-results');
            const syncSummary=document.getElementById('uab-sync-summary');
            const filesCountEl=document.getElementById('uab-sync-files-count');
            const filesListEl=document.getElementById('uab-sync-files-list');
            const tablesListEl=document.getElementById('uab-sync-tables-list');
            const applyBtn=document.getElementById('uab-sync-apply-btn');
            const syncProgWrap=document.getElementById('uab-sync-progress-wrap');
            const syncProgBar=document.getElementById('uab-sync-progress-bar');
            const syncProgText=document.getElementById('uab-sync-progress-text');
            let currentPlan=null;

            function esc(s){const d=document.createElement('div');d.textContent=String(s||'');return d.innerHTML;}
            function showSyncStatus(msg,isErr){
                syncStatus.style.display='block';
                syncStatus.style.background=isErr?'#fff0f0':'#f0f6fc';
                syncStatus.style.borderLeftColor=isErr?'#d63638':'#2271b1';
                syncStatus.textContent=msg;
            }

            if(analyzeBtn){
                analyzeBtn.addEventListener('click',async()=>{
                    const targetUrl=document.getElementById('uab-target-url').value.trim();
                    const syncKey=targetKeyInput.value.trim();
                    const onlyNewer=document.getElementById('uab-sync-only-newer').checked?'1':'0';
                    if(!targetUrl||!syncKey){showSyncStatus('Вкажіть адресу хостингу та ключ синхронізації.',true);return;}
                    analyzeBtn.disabled=true;syncResults.style.display='none';
                    showSyncStatus('Аналіз файлів і таблиць БД на локальному сайті та на хостингу...',false);
                    try{
                        const {res,raw,data}=await postJsonSafe({action:'uab_sync_analyze',nonce:nonce,target_url:targetUrl,sync_key:syncKey,only_newer:onlyNewer});
                        if(!data)throw new Error(describeHtmlError(res?res.status:0,raw));
                        if(!data.success)throw new Error((data.data&&data.data.message)||'Помилка аналізу.');
                        currentPlan=data.data;
                        const fs=currentPlan.files_summary;
                        syncSummary.innerHTML='<strong>Хостинг:</strong> '+esc(currentPlan.remote.home_url)+' (WP '+esc(currentPlan.remote.wp_version)+', PHP '+esc(currentPlan.remote.php_version)+', префікс <code>'+esc(currentPlan.remote.table_prefix)+'</code>)<br>'
                            +'<strong>Файли:</strong> нових <b>'+fs.new+'</b>, новіших до оновлення <b>'+fs.update+'</b>, співпадає (без змін) <b>'+fs.matched+'</b>, пропущено старіших <b>'+fs.older_skipped+'</b>.';
                        filesCountEl.textContent=String(fs.total_upload);
                        if(currentPlan.files_preview.length===0){
                            filesListEl.innerHTML='<em>Усі файли на хостингу вже актуальні та співпадають.</em>';
                        }else{
                            filesListEl.innerHTML=currentPlan.files_preview.map(f=>'<div>['+(f.status==='new'?'НОВИЙ':'ОНОВ.')+'] '+esc(f.path)+'</div>').join('')
                                +(fs.total_upload>currentPlan.files_preview.length?'<div>...та ще '+(fs.total_upload-currentPlan.files_preview.length)+' файлів</div>':'');
                        }
                        let th='<table class="widefat striped"><thead><tr><th></th><th>Таблиця</th><th>Стан</th><th>Рядки (лок / хост)</th></tr></thead><tbody>';
                        currentPlan.tables.forEach((t,idx)=>{
                            const badge=t.status==='same'
                                ?'<span style="color:#007017">Співпадає</span>'
                                :(t.status==='new'?'<span style="color:#2271b1;font-weight:600">Нова</span>':'<span style="color:#b26200;font-weight:600">Відрізняється</span>');
                            const warn=t.sensitive?' <span style="font-size:11px;color:#8c5200">(живі дані)</span>':'';
                            const rRows=t.remote_rows===null?'—':t.remote_rows;
                            th+='<tr><td><input type="checkbox" class="uab-sync-table-cb" data-idx="'+idx+'" '+(t.recommended?'checked':'')+'></td>'
                                +'<td><code>'+esc(t.remote_table)+'</code>'+warn+'</td>'
                                +'<td>'+badge+'</td>'
                                +'<td>'+t.local_rows+' / '+rRows+'</td></tr>';
                        });
                        th+='</tbody></table>';
                        tablesListEl.innerHTML=th;
                        syncResults.style.display='block';
                        showSyncStatus('Аналіз завершено. Перевірте список змін і натисніть «Оновити вибране на хостингу».',false);
                    }catch(err){
                        showSyncStatus('Помилка: '+(err&&err.message?err.message:'невідома'),true);
                    }finally{
                        analyzeBtn.disabled=false;
                    }
                });
            }

            if(applyBtn){
                applyBtn.addEventListener('click',async()=>{
                    if(!currentPlan)return;
                    const applyFiles=document.getElementById('uab-sync-apply-files').checked && currentPlan.files_summary.total_upload>0;
                    const snapshot=document.getElementById('uab-sync-snapshot').checked?'1':'0';
                    const selectedTables=[];
                    document.querySelectorAll('.uab-sync-table-cb:checked').forEach(cb=>{
                        const t=currentPlan.tables[Number(cb.getAttribute('data-idx'))];
                        if(t)selectedTables.push(t);
                    });
                    if(!applyFiles&&selectedTables.length===0){
                        showSyncStatus('Нічого не вибрано для оновлення.',true);return;
                    }
                    if(!confirm('Оновити '+(applyFiles?currentPlan.files_summary.total_upload+' файлів':'0 файлів')+' та '+selectedTables.length+' таблиць БД на хостингу?'))return;

                    applyBtn.disabled=true;analyzeBtn.disabled=true;
                    syncProgWrap.style.display='block';
                    const setProg=(p,m)=>{syncProgBar.style.width=p+'%';syncProgText.textContent=p+'% — '+m;};
                    try{
                        if(snapshot==='1'&&selectedTables.length>0){
                            setProg(5,'Створення резервного знімка таблиць на хостингу...');
                            const {data:snap}=await postJsonSafe({action:'uab_sync_snapshot',nonce:nonce,sync_id:currentPlan.sync_id,tables:JSON.stringify(selectedTables.map(t=>t.remote_table))});
                            if(!snap||!snap.success)throw new Error((snap&&snap.data&&snap.data.message)||'Не вдалося створити знімок БД.');
                        }
                        if(applyFiles){
                            let offset=0,total=currentPlan.files_summary.total_upload,done=false;
                            while(!done){
                                setProg(10+Math.floor(45*(offset/Math.max(1,total))),'Передача змінених файлів: '+offset+' / '+total);
                                const {res,raw,data}=await postJsonSafe({action:'uab_sync_push_files',nonce:nonce,sync_id:currentPlan.sync_id,offset:String(offset),snapshot:snapshot});
                                if(!data)throw new Error(describeHtmlError(res?res.status:0,raw));
                                if(!data.success)throw new Error((data.data&&data.data.message)||'Помилка передачі файлів.');
                                offset=data.data.next;done=Boolean(data.data.done);
                            }
                        }
                        for(let ti=0;ti<selectedTables.length;ti++){
                            const t=selectedTables[ti];
                            let offset=0,pkLast='',done=false;
                            while(!done){
                                setProg(55+Math.floor(40*(ti/Math.max(1,selectedTables.length))),'Оновлення таблиці '+t.remote_table+' ('+(ti+1)+'/'+selectedTables.length+')...');
                                const {res,raw,data}=await postJsonSafe({action:'uab_sync_push_table_chunk',nonce:nonce,sync_id:currentPlan.sync_id,local_table:t.local_table,remote_table:t.remote_table,offset:String(offset),pk_last:pkLast===null?'':String(pkLast)});
                                if(!data)throw new Error(describeHtmlError(res?res.status:0,raw));
                                if(!data.success)throw new Error((data.data&&data.data.message)||'Помилка оновлення таблиці.');
                                offset=data.data.next_offset;pkLast=data.data.pk_last;done=Boolean(data.data.done);
                            }
                        }
                        setProg(98,'Очищення кешу та оновлення правил ЧПУ на хостингу...');
                        await postJsonSafe({action:'uab_sync_finish',nonce:nonce,sync_id:currentPlan.sync_id});
                        setProg(100,'Оновлення хостингу успішно завершено!');
                        showSyncStatus('Готово! Оновлено файлів: '+(applyFiles?currentPlan.files_summary.total_upload:0)+', таблиць БД: '+selectedTables.length+'. Усі співпадаючі дані залишилися без змін.',false);
                    }catch(err){
                        showSyncStatus('Помилка оновлення: '+(err&&err.message?err.message:'невідома'),true);
                    }finally{
                        applyBtn.disabled=false;analyzeBtn.disabled=false;
                    }
                });
            }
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
            $this->clean_json_success(['message' => $this->t('backup_created'), 'redirect' => add_query_arg('uab_done', '1', admin_url('admin.php?page=ua-backup'))]);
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
        wp_safe_redirect(add_query_arg('uab_done', '1', admin_url('admin.php?page=ua-backup'))); exit;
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
        wp_safe_redirect(add_query_arg('uab_notice', rawurlencode($message), admin_url('admin.php?page=ua-backup'))); exit;
    }
}
