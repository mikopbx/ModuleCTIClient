<form class="ui large grey segment form disability" id="module-cti-client-form">
    <input type="hidden" name="dirrty" id="dirrty"/>
    {# Marks this POST as the full settings form so saveAction may turn absent checkboxes OFF. #}
    <input type="hidden" name="cti_full_form" value="1"/>
    {# top menu #}
    <div class="ui top attached tabular menu" id="module-cti-client-tabs">
        <a class="item active" data-tab="status">{{ t._('mod_cti_tab_Status') }}</a>
        <a class="item" data-tab="settings">{{ t._('mod_cti_tab_Settings') }}</a>
        <a class="item" data-tab="client">{{ t._('mod_cti_tab_Client') }}</a>
        <a class="item" data-tab="messengers">{{ t._('mod_cti_tab_Messengers') }}</a>
        <a class="item" data-tab="remote">{{ t._('mod_cti_tab_Remote') }}</a>
        <a class="item" data-tab="debug">{{ t._('mod_cti_tab_debug') }}</a>
    </div>
    <style>
        {# Fomantic даёт пунктам меню flex: 0 0 auto — меню не сжимается и на узком экране выезжает за форму.
           Разрешаем сжатие без переноса строки: вкладки остаются в один ряд, длинные подписи
           обрезаются многоточием. display: block нужен потому, что у пунктов этого билда Fomantic
           display: flex, а text-overflow во flex-контейнере с текстовым узлом не работает. #}
        #module-cti-client-tabs .item {
            display: block;
            flex: 0 1 auto;
            min-width: 0;
            padding-left: 0.75em;
            padding-right: 0.75em;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
    </style>

    {# general tab #}
    <div class="ui bottom attached tab segment" data-tab="settings">
        <h4 class="ui top attached header">{{ t._('mod_cti_CrmGroupHeader') }}</h4>
        <div class="ui attached segment">
            <div class="field">
                <label>{{ t._('mod_cti_CrmSelectHeader') }}</label>
                <div class="grouped fields">
                    <div class="field">
                        <div class="ui radio checkbox crm-type-radio">
                            {{ form.render('crm_type_none') }}
                            <label for="crm_type_none">{{ t._('mod_cti_CrmNone') }}</label>
                        </div>
                    </div>
                    <div class="field">
                        <div class="ui radio checkbox crm-type-radio" id="crm-type-1c-toggle">
                            {{ form.render('crm_type_1c') }}
                            <label for="crm_type_1c">{{ t._('mod_cti_Crm1C') }}</label>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="ui hidden divider"></div>
        <div id="cti-tls-panel" data-state="unknown" data-missing-address="{{ t._('mod_cti_TlsMissingDomain') }}"
             data-save-to-apply="{{ t._('mod_cti_TlsSaveToApply') }}">
            <div class="ui top attached header cti-tls-header">
                <h4 class="cti-tls-title">{{ t._('mod_cti_TlsTitle') }}</h4>
                <div class="cti-tls-status">
                    <span class="cti-tls-status-dot" aria-hidden="true"></span>
                    <span id="cti-tls-summary" role="status" aria-live="polite">{{ t._('mod_cti_TlsLoading') }}</span>
                </div>
            </div>
            <div class="ui attached segment">
                <div class="field">
                    <label for="cti_tls_hostname">{{ t._('mod_cti_TlsHostname') }}</label>
                    {{ form.render('cti_tls_hostname') }}
                    <small>{{ t._('mod_cti_TlsHostnameHint') }}</small>
                </div>
                <p id="cti-tls-next-step" style="display:none;"></p>
                <button type="button" id="cti-tls-server" class="ui basic button" style="display:none;">
                    <i class="download icon" aria-hidden="true"></i>
                    {{ t._('mod_cti_TlsServer') }}
                </button>
                {# Дополнительные сведения остаются нативным раскрывающимся блоком. #}
                <details id="cti-tls-more" style="display:none;">
                    <summary>{{ t._('mod_cti_TlsMore') }}</summary>
                    <div id="cti-tls-details" style="white-space:pre-line;overflow-wrap:anywhere;"></div>
                    <div id="cti-tls-trust" class="ui info message" style="display:none;"></div>
                    <div id="cti-tls-manual-block" class="ui warning message" style="display:none;">
                        <p id="cti-tls-manual" style="white-space:pre-wrap;"></p>
                    </div>
                    <button type="button" id="cti-tls-refresh" class="ui basic button" style="display:none;">{{ t._('mod_cti_TlsRefresh') }}</button>
                    <button type="button" id="cti-tls-intermediates" class="ui basic button" style="display:none;">{{ t._('mod_cti_TlsIntermediates') }}</button>
                    <button type="button" id="cti-tls-root" class="ui basic button" style="display:none;">{{ t._('mod_cti_TlsRoot') }}</button>
                </details>
            </div>
        </div>
        <style>
            #cti-tls-panel > .cti-tls-header {
                display: flex;
                align-items: center;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 0.4em 1.25em;
            }
            .cti-tls-title { margin: 0; font-size: inherit; }
            .cti-tls-status {
                display: flex;
                align-items: center;
                gap: 0.55em;
                font-size: 0.9em;
                font-weight: normal;
            }
            .cti-tls-status-dot {
                flex: 0 0 auto;
                width: 0.65em;
                height: 0.65em;
                border-radius: 50%;
                background: #767676;
            }
            #cti-tls-panel[data-state="running"] .cti-tls-status-dot { background: #21ba45; }
            #cti-tls-panel[data-state="pending"] .cti-tls-status-dot,
            #cti-tls-panel[data-state="mixed"] .cti-tls-status-dot,
            #cti-tls-panel[data-state="error"] .cti-tls-status-dot { background: #fbbd08; }
            #cti-tls-more { margin-top: 0.75em; }
            #cti-tls-more > summary { color: #2185d0; cursor: pointer; }
            #cti-tls-details:not(:empty) { margin-top: 0.5em; }
        </style>
        <div class="ui hidden divider"></div>
        <div id="crm-1c-settings-block">
        <h4 class="ui top attached header">{{ t._('mod_cti_Crm1C') }}</h4>
        <div class="ui attached segment">
        <div class="field">
            <div class="ui icon message">
                <i class="wrench icon"></i>
                <div class="content">
                    <div class="header">{{ t._('mod_cti_OdinEsSetupHeaderMessage') }}</div>
                    <ul class="list">
                        <li>{{ t._('mod_cti_OdinEsSetupMessageStep1') }}</li>
                        <li>{{ t._('mod_cti_OdinEsSetupMessageStep2') }}</li>
                        <li>{{ t._('mod_cti_OdinEsSetupMessageStep3') }}</li>
                        <li>{{ t._('mod_cti_OdinEsSetupMessageStep4') }}</li>
                    </ul>
                </div>
            </div>
        </div>
        <div class="ui hidden divider"></div>
        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox" id="allow-legacy-clients-toggle">
                    {{ form.render('allow_legacy_clients') }}
                    <label for="allow_legacy_clients">{{ t._('mod_cti_AllowLegacyClients') }}</label>
                </div>
                <div class="ui info message">
                    {{ t._('mod_cti_SecurityModeHint') }}
                </div>
                {% if securityApplyStatus == 'pending' %}
                <div class="ui warning message">
                    {{ t._('mod_cti_SecurityStatusPending') }}
                </div>
                {% elseif securityApplyStatus != 'applied' %}
                <div class="ui warning message">
                    {{ t._('mod_cti_SecurityStatusUnavailable') }}
                </div>
                {% endif %}
                <div class="ui warning message">
                    {{ t._('mod_cti_LegacyClientsWarning') }}
                </div>
                <div class="field">
                    <label for="messenger_legacy_ips">{{ t._('mod_cti_MessengerLegacyIps') }}</label>
                    {{ form.render('messenger_legacy_ips') }}
                    <small>{{ t._('mod_cti_MessengerLegacyIpsHint') }}</small>
                </div>
                {% if integrationCredentials is not null %}
                <div class="ui info message" id="integration-credentials">
                    <b>{{ t._('mod_cti_Integration1cTitle') }}</b>
                    <div class="ui hidden divider"></div>
                    {{ t._('mod_cti_Integration1cHint') }}
                    <div class="ui hidden divider"></div>
                    <div style="font-family:monospace; word-break:break-all;">
                        {{ t._('mod_cti_Integration1cLogin') }}: {{ integrationCredentials['nats_user'] }}<br>
                        {{ t._('mod_cti_Integration1cPassword') }}: {{ integrationCredentials['nats_pass'] }}<br>
                        {{ t._('mod_cti_Integration1cHttpKey') }}: {{ integrationCredentials['http_key'] }}
                    </div>
                </div>
                {% endif %}
                {% if legacyTelemetry is not null and legacyTelemetry['legacy_connects_total'] is defined %}
                <div class="ui info message" id="legacy-telemetry">
                    {{ t._('mod_cti_LegacyClientsCount') }}:
                    {{ legacyTelemetry['legacy_connects_total']|escape }}
                    ({{ t._('mod_cti_LegacyClientsActive') }}: {{ legacyTelemetry['legacy_connections']|escape }})
                </div>
                {% endif %}
            </div>
        </div>
        <div class="ui hidden divider"></div>
        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox" id="auto-settings-mode-toggle">
                    {{ form.render('auto_settings_mode') }}
                    <label for="auto_settings_mode">{{ t._('mod_cti_UseAutoSettings') }}</label>
                </div>
            </div>
        </div>

        {# PT-1159: без корня кредов код автонастройки пуст — блок целиком не показываем #}
        {% if autoSettingsValue != '' %}
        <div class="field only-auto-settings">
            <label for="auto_settings_value">{{ t._('mod_cti_AutoSettingsData') }}</label>
            <textarea  name="auto_settings_value" readonly style="overflow: hidden; overflow-wrap: break-word; resize: horizontal; height: 134px;" spellcheck="false">{{ autoSettingsValue }}</textarea>
        </div>
        {% endif %}


        <div class="grouped fields only-manual-settings">
            <label>{{ t._('mod_cti_PublicationOverHeader') }}</label>
            <div class="field">
                <div class="ui radio checkbox web-service-radio">
                    {{ form.render('web_service_mode_off') }}
                    <label for="web_service_mode_off">{{ t._('mod_cti_PublicationOverLongPool') }}</label>
                </div>
            </div>
            <div class="field">
                <div class="ui radio checkbox web-service-radio" id="web-service-mode-toggle">
                    {{ form.render('web_service_mode_on') }}
                    <label for="web_service_mode_on">{{ t._('mod_cti_PublicationOverWebServices') }}</label>
                </div>
            </div>
        </div>

        <div class="field ws-only disabled only-manual-settings">
            <label>{{ t._('mod_cti_Server1CHostPort') }}</label>
            <div class="twelve wide inline fields">
                <div class="twelve wide field">
                    <div class="ui left labeled input">
                        <div class="ui dropdown label server1c_scheme">
                            <div class="text">http://</div>
                            <i class="dropdown icon"></i>
                            {{ form.render('server1c_scheme') }}
                        </div>
                        {{ form.render('server1chost') }}
                    </div>
                </div>
                <div class="four wide field">
                    {{ form.render('server1cport') }}
                </div>
            </div>
        </div>
        <div class="field ws-only disabled only-manual-settings">
            <label for="database">{{ t._('mod_cti_PublicationName') }}</label>
            <div class="five wide field">
                {{ form.render('database') }}
            </div>
        </div>
        <div class="field ws-only disabled only-manual-settings">
            <label for="publish_name_with_auth">{{ t._('mod_cti_PublicationNameForAuth') }}</label>
            <div class="five wide field">
                {{ form.render('publish_name_with_auth') }}
            </div>
        </div>
        <div class="field ws-only disabled only-manual-settings">
            <label for="login">{{ t._('mod_cti_Login') }}</label>
            <div class="five wide field">
                {{ form.render('login') }}
            </div>
        </div>
        <div class="field ws-only disabled only-manual-settings">
            <label for="secret">{{ t._('mod_cti_Password') }}</label>
            <div class="five wide field">
                {{ form.render('secret') }}
            </div>
        </div>

        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox " id="setup-caller-id-toggle">
                    {{ form.render('setup_caller_id') }}
                    <label for="setup_caller_id">{{ t._('mod_cti_EnableSetCallerID') }}</label>
                </div>
            </div>
        </div>
        <div class="field" id="transliterate-caller-id-toggle-block">
            <div class="ui segment">
                <div class="ui toggle checkbox " id="transliterate-caller-id-toggle">
                    {{ form.render('transliterate_caller_id') }}
                    <label for="transliterate_caller_id">{{ t._('mod_cti_TransliterateCallerID') }}</label>
                </div>
            </div>
        </div>

        <div class="field">
            <label for="interception_timeout">{{ t._('mod_cti_InterceptionTimeout') }}</label>
            <div class="five wide field">
                {{ form.render('interception_timeout') }}
            </div>
            <div class="ui small grey text">{{ t._('mod_cti_InterceptionTimeoutHint') }}</div>
        </div>
        </div>
        </div>

        <div class="ui hidden divider"></div>

        <h4 class="ui top attached header">{{ t._('mod_cti_GroupOther') }}</h4>
        <div class="ui attached segment">
            <div class="field">
                <div class="ui toggle checkbox " id="debug-mode-toggle">
                    {{ form.render('debug_mode') }}
                    <label for="debug_mode">{{ t._('mod_cti_EnableDebugMode') }}</label>
                </div>
            </div>
        </div>

    </div>

    {# CTI client tab: download links + screenshots gallery #}
    <div class="ui bottom attached tab segment" data-tab="client">
        <div class="field">
            <div class="ui icon message cti-download-message">
                <i class="desktop icon"></i>
                <div class="content">
                    <div class="header">{{ t._('mod_cti_DownloadClientHeader') }}</div>
                    <p>{{ t._('mod_cti_DownloadClientMessage') }}</p>
                </div>
                {# Download links for the Miko CTI desktop client. Permanent URLs, they #}
                {# answer with a 302 redirect to the latest release file on the CDN.    #}
                <div class="cti-download-button">
                    <div class="ui basic button dropdown" id="cti-download-client">
                        <i class="download icon"></i>
                        <div class="text">{{ t._('mod_cti_DownloadClientButton') }}</div>
                        <div class="menu">
                            <a class="item" href="https://releases.mikopbx.com/releases/v1/cti/downloadLatest/PT40_nightbird" target="_blank" rel="noopener"><i class="windows icon"></i>&nbsp;Windows</a>
                            <a class="item" href="https://releases.mikopbx.com/releases/v1/cti/downloadLatest/PT40_nightbird_osx?arch=x64" target="_blank" rel="noopener"><i class="apple icon"></i>&nbsp;macOS (Intel)</a>
                            <a class="item" href="https://releases.mikopbx.com/releases/v1/cti/downloadLatest/PT40_nightbird_osx?arch=arm64" target="_blank" rel="noopener"><i class="apple icon"></i>&nbsp;macOS (Apple Silicon / ARM)</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {# Screenshots gallery: big preview + horizontal thumbnails, click a thumb to switch #}
        {% if clientScreenshots %}
        <div class="field" id="cti-client-screenshots">
            <img id="cti-screenshot-preview"
                 src="{{ clientImgPath }}/{{ clientScreenshots[0] }}.png"
                 alt="{{ t._('mod_cti_ClientScreenshotAlt') }}"
                 class="ui rounded image">
            <div class="cti-screenshot-thumbs">
                {% for name in clientScreenshots %}
                <img class="cti-screenshot-thumb{% if loop.first %} active{% endif %}"
                     src="{{ clientImgPath }}/{{ name }}-thumb.png"
                     data-full="{{ clientImgPath }}/{{ name }}.png"
                     alt="{{ t._('mod_cti_ClientScreenshotAlt') }}">
                {% endfor %}
            </div>
        </div>
        {% endif %}
        <style>
            /* download block: text left, download button right */
            .cti-download-message {
                display: flex;
                align-items: center;
                flex-wrap: wrap;
            }
            .cti-download-message > .content {
                padding: 6px 12px;
            }
            .cti-download-message > .cti-download-button {
                flex: 0 0 auto;
                margin-left: auto;
                padding: 6px 12px;
            }
            /* в большой форме Semantic увеличивает шрифт dropdown до 1.12rem,
               как у полей ввода; возвращаем кнопке размер обычных кнопок */
            #cti-download-client {
                font-size: 1rem;
            }
            /* client screenshots gallery */
            #cti-screenshot-preview {
                display: block;
                width: 100%;
                max-width: 960px;
                margin: 0 auto;
            }
            .cti-screenshot-thumbs {
                display: flex;
                justify-content: center;
                gap: 8px;
                margin-top: 10px;
                flex-wrap: wrap;
            }
            .cti-screenshot-thumbs .cti-screenshot-thumb {
                width: 132px;
                border: 2px solid #e0e1e2;
                border-radius: 6px;
                cursor: pointer;
                opacity: .75;
            }
            .cti-screenshot-thumbs .cti-screenshot-thumb.active {
                border-color: #2185d0;
                opacity: 1;
            }
        </style>
    </div>

    {# messengers tab #}
    <div class="ui bottom attached tab segment" data-tab="messengers">
        <p style="color:#666;margin-bottom:1.2em;">{{ t._('mod_cti_ProxyIntro') }}</p>

        <div class="field">
            <label>{{ t._('mod_cti_WhatsappProxyHeader') }}</label>
            {{ form.render('whatsapp_proxy_address') }}
        </div>
        <div class="field">
            <label>{{ t._('mod_cti_TelegramProxyHeader') }}</label>
            {{ form.render('telegram_proxy_address') }}
        </div>
        <div class="field">
            <label>{{ t._('mod_cti_MaxProxyHeader') }}</label>
            {{ form.render('max_proxy_address') }}
        </div>

        <h5 class="ui dividing header" style="margin-top:1.5em;">{{ t._('mod_cti_MtProxyHeader') }}</h5>
        <div class="two fields">
            <div class="field">
                <label>{{ t._('mod_cti_MtProxyAddress') }}</label>
                {{ form.render('mt_proxy_address') }}
            </div>
            <div class="field">
                <label>{{ t._('mod_cti_MtProxySecret') }}</label>
                {{ form.render('mt_proxy_secret') }}
            </div>
        </div>
        <div class="ui small text" style="color:#666;">{{ t._('mod_cti_MtProxyHint') }}</div>

        <div style="display:none;">{{ form.render('chats_proxy_address') }}</div>
    </div>

    {# remote messenger server tab #}
    <div class="ui bottom attached tab segment" data-tab="remote">
        <div class="ui icon message">
            <i class="server icon"></i>
            <div class="content">
                <div class="header">{{ t._('mod_cti_RemoteHeader') }}</div>
                <p>{{ t._('mod_cti_RemoteIntro') }}</p>
            </div>
        </div>
        <div class="ui warning icon message" id="cti-remote-migration-lock-message" style="display:none;">
            <i class="lock icon"></i>
            <div class="content">
                <div class="header">{{ t._('mod_cti_RemoteMigrationLockedHeader') }}</div>
                <p>{{ t._('mod_cti_RemoteMigrationLocked') }}</p>
            </div>
        </div>

        <h4 class="ui dividing header">{{ t._('mod_cti_RemoteConnectionHeader') }}</h4>
        <div class="two fields">
            <div class="field">
                <label for="remote_host">{{ t._('mod_cti_RemoteHost') }}</label>
                {{ form.render('remote_host') }}
            </div>
            <div class="field">
                <label for="remote_ssh_port">{{ t._('mod_cti_RemoteSshPort') }}</label>
                {{ form.render('remote_ssh_port') }}
            </div>
        </div>
        <div class="two fields">
            <div class="field">
                <label for="remote_ssh_login">{{ t._('mod_cti_RemoteSshLogin') }}</label>
                {{ form.render('remote_ssh_login') }}
            </div>
            <div class="field">
                <label for="remote_bin_dir">{{ t._('mod_cti_RemoteBinDir') }}</label>
                {{ form.render('remote_bin_dir') }}
            </div>
        </div>
        <div class="field">
            <label for="remote_ssh_key">{{ t._('mod_cti_RemoteSshKey') }}</label>
            {{ form.render('remote_ssh_key') }}
            <div class="ui small text" style="color:#666;">{{ t._('mod_cti_RemoteSshKeyHint') }}</div>
        </div>
        <div class="field">
            <button type="button" class="ui basic button" id="cti-test-remote-conn">
                <i class="plug icon"></i>
                <span id="cti-test-remote-conn-label">{{ t._('mod_cti_RemoteTestConnection') }}</span>
            </button>
            <span id="cti-test-remote-conn-result" class="ui small text" style="margin-left:1em;"></span>
        </div>

        <h4 class="ui dividing header">{{ t._('mod_cti_RemoteServicesHeader') }}</h4>
        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox">
                    {{ form.render('remote_whatsapp') }}
                    <label for="remote_whatsapp">{{ t._('mod_cti_RemoteWhatsApp') }}</label>
                </div>
            </div>
        </div>
        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox">
                    {{ form.render('remote_telegram') }}
                    <label for="remote_telegram">{{ t._('mod_cti_RemoteTelegram') }}</label>
                </div>
            </div>
        </div>
        <div class="field">
            <div class="ui segment">
                <div class="ui toggle checkbox">
                    {{ form.render('remote_max') }}
                    <label for="remote_max">{{ t._('mod_cti_RemoteMax') }}</label>
                </div>
            </div>
        </div>
    </div>

    {# services status tab #}
    <div class="ui bottom attached tab segment active" data-tab="status">
        {# Overall module status — single calm summary line; replaces the old
           top-right corner badge that rolled everything into one misleading dot.
           Driven by changeStatus() in module-cti-client-status-worker.js. #}
        <div id="cti-status-summary" class="cti-status-summary cti-summary-grey">
            <span class="cti-summary-led unknown"></span>
            <span class="cti-summary-text"><i class="spinner loading icon"></i>{{ t._("mod_cti_UpdateStatus") }}</span>
        </div>
        <div id="cti-services-status" class="cti-services-status">
            <div id="cti-services-status-rows"></div>
            <div class="ui basic segment" id="cti-services-status-placeholder">
                <div class="ui active inline loader"></div>
                <span>&nbsp;{{ t._('mod_cti_StatusLoading') }}</span>
            </div>
        </div>
        <style>
            /* overall module status summary line */
            .cti-status-summary {
                display: flex;
                align-items: center;
                gap: 8px;
                margin-bottom: 12px;
                padding: 10px 14px;
                border-radius: 6px;
                font-weight: 600;
                border: 1px solid transparent;
            }
            .cti-status-summary .cti-summary-led {
                display: inline-block;
                width: 10px;
                height: 10px;
                border-radius: 50%;
                flex: 0 0 auto;
                background-color: #aaaaaa;
            }
            .cti-status-summary .cti-summary-text .icon { margin-right: 4px; }
            .cti-summary-grey   { background: #f3f4f5; color: #767676; border-color: #e0e1e2; }
            .cti-summary-grey   .cti-summary-led { background: #aaaaaa; }
            .cti-summary-green  { background: #e6f7ec; color: #1a7e3a; border-color: #b7e1c3; }
            .cti-summary-green  .cti-summary-led { background: #21ba45; box-shadow: 0 0 6px rgba(33,186,69,.55); }
            .cti-summary-yellow { background: #fff8e1; color: #8d6f12; border-color: #f3e2b3; }
            .cti-summary-yellow .cti-summary-led { background: #fbbd08; box-shadow: 0 0 6px rgba(251,189,8,.55); }
            .cti-summary-red    { background: #fdeaea; color: #c0392b; border-color: #f0c0bd; }
            .cti-summary-red    .cti-summary-led { background: #db2828; box-shadow: 0 0 6px rgba(219,40,40,.55); }
            .cti-remote-field-locked {
                opacity: .65;
            }
            .cti-remote-field-locked input,
            .cti-remote-field-locked textarea,
            .cti-remote-field-locked .ui.checkbox {
                pointer-events: none;
            }
            #cti-services-status {
                position: relative;
            }
            #cti-services-status-placeholder {
                /* В потоке (не overlay): пока таблица пуста — задаёт высоту
                   контейнеру сам; при отрисовке строк JS его скрывает, и высота
                   определяется таблицей без остаточной пустоты снизу. */
                min-height: 200px;
                display: flex;
                align-items: center;
                justify-content: center;
                background: rgba(255,255,255,.85);
            }
            /* status table */
            .cti-status-table { margin-top: 0 !important; }
            .cti-status-table thead th {
                background: #f9fafb;
                font-size: 0.85em;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                color: #767676;
                white-space: nowrap;
            }
            .cti-status-table td { vertical-align: middle; }
            .cti-status-table .cti-col-status   { width: 1%; white-space: nowrap; }
            .cti-status-table .cti-col-loc      { width: 1%; white-space: nowrap; text-align: center; }
            .cti-status-table .cti-col-uptime,
            .cti-status-table .cti-col-version  { width: 1%; white-space: nowrap; color: #555; }
            /* LED indicator + state text */
            .cti-status-table .cti-svc-led {
                display: inline-block;
                width: 10px;
                height: 10px;
                border-radius: 50%;
                margin-right: 8px;
                background-color: #767676;
                box-shadow: 0 0 0 2px rgba(0,0,0,.06) inset;
                vertical-align: middle;
            }
            .cti-status-table .cti-svc-led.ok      { background-color: #21ba45; box-shadow: 0 0 6px rgba(33,186,69,.55); }
            .cti-status-table .cti-svc-led.warn    { background-color: #fbbd08; box-shadow: 0 0 6px rgba(251,189,8,.55); }
            .cti-status-table .cti-svc-led.error   { background-color: #db2828; box-shadow: 0 0 6px rgba(219,40,40,.55); }
            .cti-status-table .cti-svc-led.unknown { background-color: #aaaaaa; }
            .cti-status-table .cti-svc-state { vertical-align: middle; }
            .cti-status-table .cti-svc-name  { font-weight: 600; }
            .cti-status-table .cti-svc-name .icon { color: #aaa; margin-right: 4px; }
            /* channel (area) sub-rows under a messenger group */
            .cti-status-table .cti-svc-channel {
                font-weight: 500;
                font-family: monospace;
                color: #555;
            }
            .cti-status-table .cti-svc-subrow td.cti-col-name { padding-left: 2.2em; }
            /* group header row for multi-instance messenger services */
            .cti-status-table tr.cti-svc-group td {
                background: #f3f4f5;
                font-weight: 700;
                color: #333;
            }
            .cti-status-table tr.cti-svc-group .icon { color: #2185d0; margin-right: 6px; }
            .cti-status-table tr.cti-svc-group .cti-svc-count {
                display: inline-block;
                margin-left: 8px;
                padding: 0 7px;
                border-radius: 9px;
                background: #d4d8db;
                color: #444;
                font-size: 0.8em;
                font-weight: 700;
            }
            /* location badges */
            .cti-status-table .cti-loc-badge { font-size: 0.78em !important; }
            .cti-status-table .cti-loc-local { color: #999; font-size: 0.85em; white-space: nowrap; }
            .cti-status-table .cti-loc-local .icon { margin-right: 2px; }
            .cti-status-table .cti-dim { color: #ccc; }
            /* inline error sub-row */
            .cti-status-table tr.cti-svc-error-row td {
                padding-top: 2px;
                border-top: none !important;
                color: #db2828;
                font-size: 0.85em;
            }
            .cti-status-table tr.cti-svc-error-row .icon { color: #db2828; }
        </style>
    </div>

    {# debug tab #}
    <div class="ui bottom attached tab segment" data-tab="debug">
        <span id="debug-info"></span>
    </div>

    {# submit button #}
    {{ partial("partials/submitbutton",['indexurl':'pbx-extension-modules/index/']) }}
</form>
