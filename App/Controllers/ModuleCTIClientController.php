<?php

/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2023 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleCTIClient\App\Controllers;

use MikoPBX\AdminCabinet\Controllers\BaseController;
use MikoPBX\Common\Models\Extensions;
use MikoPBX\Common\Models\ExternalPhones;
use MikoPBX\Common\Models\LanInterfaces;
use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Common\Models\Providers;
use MikoPBX\Common\Models\Sip;
use MikoPBX\Common\Models\Users;
use MikoPBX\Common\Providers\LanguageProvider;
use MikoPBX\Modules\PbxExtensionUtils;
use Modules\ModuleCTIClient\App\Forms\ModuleCTIClientForm;
use Modules\ModuleCTIClient\Lib\AmigoDaemons;
use Modules\ModuleCTIClient\Lib\MessengerProvisioning;
use Modules\ModuleCTIClient\Lib\MikoPBXVersion;
use Modules\ModuleCTIClient\Lib\UserListFilter;
use Modules\ModuleCTIClient\Models\ModuleCTIClient;
use Phalcon\Mvc\Model\Resultset;
use Phalcon\Mvc\View;

use function MikoPBX\Common\Config\appPath;

class ModuleCTIClientController extends BaseController
{
    /** Собственный ответ: BaseController иначе заменяет PEM/JSON данными view при AJAX. */
    private $tlsCertificateResponse = false;

    public function afterExecuteRoute(\Phalcon\Mvc\Dispatcher $dispatcher): \Phalcon\Http\ResponseInterface
    {
        if ($this->tlsCertificateResponse) {
            return $this->response->send();
        }
        return parent::afterExecuteRoute($dispatcher);
    }

    /** Только живая GUI-сессия + ACL модуля; localhost и integration/API token не являются администратором. */
    private function tlsAdminPrincipal($action)
    {
        $role = null;
        $principal = null;
        if ($this->di->has('jwt')) {
            if (!$this->cookies->has('refreshToken')) {
                return null;
            }
            try {
                $token = $this->cookies->get('refreshToken')->getValue();
                $jwt = $this->di->getShared('jwt');
                $role = $jwt->extractRoleFromRefreshToken($token);
                $user = $jwt->extractUserIdFromRefreshToken($token);
                if (!is_string($user) || $user === '' || !is_string($token) || $token === '') {
                    return null;
                }
                $principal = hash('sha256', $token);
            } catch (\Throwable $e) {
                return null;
            }
        } else {
            $auth = $this->session->get(\MikoPBX\AdminCabinet\Controllers\SessionController::SESSION_ID);
            if (!is_array($auth) || !isset($auth['role'])) {
                return null;
            }
            $role = $auth['role'];
            $principal = hash('sha256', json_encode($auth));
        }
        if (!is_string($role) || $role === '' || $role === 'guests') {
            return null;
        }
        $acl = $this->di->get(\MikoPBX\Common\Providers\AclProvider::SERVICE_NAME);
        if (!$acl->isAllowed($role, self::class, 'index') || !$acl->isAllowed($role, self::class, $action)) {
            return null;
        }
        return $principal;
    }

    private function tlsCertificateJson($code, $data): void
    {
        $this->tlsCertificateResponse = true;
        $this->view->disable();
        $this->response->setStatusCode($code);
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $this->response->setJsonContent($data);
    }

    private function tlsCertificateError($code, $error): void
    {
        $this->tlsCertificateJson($code, ['ok' => false, 'errorCode' => $error]);
    }

    /** The saved CTI address via the ordinary model read (no narrow projection before schema metadata is usable). */
    private function tlsCertificateContext(): array
    {
        $settings = ModuleCTIClient::findFirst();
        $address = $settings === null ? '' : (string)($settings->cti_tls_hostname ?? '');
        return [new \Modules\ModuleCTIClient\Lib\CtiTlsStatus('/etc/custom_modules/ModuleCTIClient',
            PbxExtensionUtils::getModuleDir($this->moduleUniqueID)), $address];
    }

    public function tlsCertificateInfoAction(): void
    {
        if ($this->tlsAdminPrincipal('tlsCertificateInfo') === null) { $this->tlsCertificateError(403, 'admin_required'); return; }
        if (!$this->request->isGet()) { $this->tlsCertificateError(405, 'method_not_allowed'); return; }
        list($status, $address) = $this->tlsCertificateContext();
        $this->tlsCertificateJson(200, ['ok' => true, 'certificateStatus' => $status->read($address)]);
    }

    /** The one existing action: public PEM only (self-signed leaf, or the CA that signed it); never a key. */
    public function downloadTlsCertificateAction(): void
    {
        if ($this->tlsAdminPrincipal('downloadTlsCertificate') === null) {
            $this->tlsCertificateError(403, 'admin_required'); return;
        }
        if (!$this->request->isGet()) { $this->tlsCertificateError(405, 'method_not_allowed'); return; }
        $kind = $this->request->getQuery('kind');
        $sha = $this->request->getQuery('leafSHA');
        if (!in_array($kind, ['server', 'intermediates', 'root'], true)
            || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)) {
            $this->tlsCertificateError(400, 'invalid_certificate_request'); return;
        }
        list($status, $address) = $this->tlsCertificateContext();
        try {
            $pem = \Modules\ModuleCTIClient\Lib\TlsCertificateInspector::exportPublic($status->download($kind, $sha, $address));
            if ($pem === '') { throw new \RuntimeException('certificate_unavailable'); }
        } catch (\RuntimeException $e) {
            $this->tlsCertificateError(409, 'certificate_conflict');
            return;
        }
        $this->tlsCertificateResponse = true;
        $this->view->disable();
        $this->response->setContentType('application/x-pem-file');
        $extension = $kind === 'intermediates' ? '.pem' : '.cer';
        $this->response->setHeader('Content-Disposition', 'attachment; filename="cti-' . $kind . '-' . $sha . $extension . '"');
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $this->response->setHeader('X-Content-Type-Options', 'nosniff');
        $this->response->setContent($pem);
    }

    private const SECRET_MASK = '******';

    // Ring duration (seconds) for calling the responsible employee. The UI and DB
    // hold seconds; AmigoDaemons converts to the milliseconds the amid daemon wants.
    private const INTERCEPTION_TIMEOUT_MIN_SEC = 10;
    private const INTERCEPTION_TIMEOUT_MAX_SEC = 600;

    /**
     * Hidden marker submitted only by the full settings Volt form. Partial/automation
     * POSTs (e.g. the 1C setup wizard hitting /pbx/setup -> save with a curated subset
     * of fields) never include it. Used to scope the "absent checkbox => '0'" rule to
     * the full form, so a partial POST cannot silently zero toggles it did not send.
     */
    private const FULL_FORM_MARKER = 'cti_full_form';

    /**
     * Поля мастера автонастройки 1С, которые может записать ключ интеграции
     * (запрос с X-CTI-Setup-Source: integration). Остальные поля такого POST молча отбрасываются.
     */
    private const INTEGRATION_SETUP_FIELDS = [
        'auto_settings_mode',
        'web_service_mode',
        'server1chost',
        'server1cport',
        'server1c_scheme',
        'database',
        'login',
        'secret',
    ];
    private const INTEGRATION_SETUP_SOURCE = 'integration';

    private const REMOTE_TOGGLE_FIELDS = ['remote_whatsapp', 'remote_telegram', 'remote_max'];
    private const REMOTE_CONNECTION_FIELDS = [
        'remote_host',
        'remote_ssh_port',
        'remote_ssh_login',
        'remote_ssh_key',
        'remote_bin_dir',
    ];

    private $moduleUniqueID = 'ModuleCTIClient';
    private $moduleDir;

    /**
     * Initializes the module by setting the module directory, logo image path, and submit mode.
     * It also calls the parent's initialize method.
     */
    public function initialize(): void
    {
        $this->moduleDir = PbxExtensionUtils::getModuleDir($this->moduleUniqueID);

        // Set the logo image path using the module's unique ID
        $this->view->logoImagePath = "{$this->url->get()}assets/img/cache/{$this->moduleUniqueID}/logo.png";

        // Set the submit mode to null
        $this->view->submitMode = null;

        // Call the initialize method of the parent class
        parent::initialize();
    }


    /**
     * The index action of the module.
     * Adds JavaScript files to the footer collection, retrieves module settings,
     * initializes the view variables, and sets the view template.
     */
    public function indexAction(): void
    {
        // Get the footer collection for JavaScript files
        $footerCollection = $this->assets->collection('footerJS');

        // Add necessary JavaScript files to the footer collection
        $footerCollection->addJs('js/pbx/main/form.js', true);
        $footerCollection->addJs("js/cache/{$this->moduleUniqueID}/module-cti-client-status-worker.js", true);
        $footerCollection->addJs("js/cache/{$this->moduleUniqueID}/module-cti-client-index.js", true);

        // Retrieve module settings
        $settings = ModuleCTIClient::findFirst();

        // If no settings found, create a new instance
        if ($settings === null) {
            $settings = new ModuleCTIClient();
        }

        // Статус gnatsd читается под ролью module (Basic из service_secret). Корень читается
        // до maskSecretFields: маска заменяет его в модели, отдаваемой форме.
        $serviceSecret = (string)($settings->service_secret ?? '');
        $reportedSecurity = \Modules\ModuleCTIClient\Lib\SecurityStatus::readLocal($serviceSecret);
        $this->view->securityApplyStatus = \Modules\ModuleCTIClient\Lib\SecurityStatus::evaluate(
            $settings->security_mode ?? null, $reportedSecurity
        );
        $this->view->securityAppliedMode = $reportedSecurity['mode'] ?? 'unknown';
        // S-15: телеметрия legacy-клиентов из /varz gnatsd (может отсутствовать
        // на старом бинарнике — тогда переменная null и строка в UI скрыта).
        $this->view->legacyTelemetry = \Modules\ModuleCTIClient\Lib\SecurityStatus::readTelemetry(null, $serviceSecret);
        // Креды интеграции 1С для отображения администратору (из service_secret, null без корня).
        $integration = \Modules\ModuleCTIClient\Lib\ServiceRoleCredentials::integration($serviceSecret);
        $this->view->integrationCredentials = $integration;
        $this->view->autoSettingsValue = $this->autoSettingsValue($settings, $integration);

        // Mask secrets before passing to form
        $this->maskSecretFields($settings);
        $this->view->form = new ModuleCTIClientForm($settings);

        // Client screenshots gallery on the CTI tab: 'ru' screenshots for the
        // Russian UI, 'en' for every other language. A folder without images
        // falls back to the other one; an empty list hides the gallery.
        $screenshotLang = $this->di->getShared(LanguageProvider::SERVICE_NAME) === 'ru' ? 'ru' : 'en';
        $screenshotNames = $this->scanClientScreenshots($screenshotLang);
        if ($screenshotNames === []) {
            $screenshotLang = $screenshotLang === 'ru' ? 'en' : 'ru';
            $screenshotNames = $this->scanClientScreenshots($screenshotLang);
        }
        // Chats are only available with the 1C CRM type — the gallery visibility
        // for that screenshot is toggled on the client side in crmTypeToggle()
        $this->view->clientScreenshots = $screenshotNames;
        $this->view->clientImgPath = "{$this->url->get()}assets/img/cache/{$this->moduleUniqueID}/cti-client/{$screenshotLang}";

        // Set the view template
        $this->view->pick("{$this->moduleDir}/App/Views/index");
    }

    /**
     * Base names (without extension) of the client screenshots in the given
     * language folder. A screenshot is a <name>.png with a <name>-thumb.png
     * thumbnail next to it.
     */
    private function scanClientScreenshots(string $lang): array
    {
        $dir = "{$this->moduleDir}/public/assets/img/cti-client/{$lang}";
        $names = [];
        foreach (glob($dir . '/*-thumb.png') ?: [] as $thumbFile) {
            $name = basename($thumbFile, '-thumb.png');
            if (file_exists($dir . '/' . $name . '.png')) {
                $names[] = $name;
            }
        }
        sort($names, SORT_NATURAL);
        return $names;
    }

    /**
     * Masks sensitive data in settings before sending to the browser.
     * Replaces password inside proxy URL and mt_proxy_secret with a mask.
     *
     * @param ModuleCTIClient $settings
     */
    private function maskSecretFields(ModuleCTIClient $settings): void
    {
        // Mask password inside proxy URL: socks5://user:password@host:port -> socks5://user:******@host:port
        // Covers the legacy single field plus the per-messenger proxy fields —
        // each accepts a user:password URL and would otherwise echo the
        // password back to the web form in clear text.
        $proxyFields = [
            'chats_proxy_address',
            'whatsapp_proxy_address',
            'telegram_proxy_address',
            'max_proxy_address',
        ];
        foreach ($proxyFields as $field) {
            if (empty($settings->$field)) {
                continue;
            }
            $parsed = parse_url($settings->$field);
            if (isset($parsed['pass'])) {
                $settings->$field = str_replace(
                    ':' . $parsed['pass'] . '@',
                    ':' . self::SECRET_MASK . '@',
                    $settings->$field
                );
            }
        }

        // Mask MT Proxy secret
        if (!empty($settings->mt_proxy_secret)) {
            $settings->mt_proxy_secret = self::SECRET_MASK;
        }

        // Mask the remote VPS SSH private key — never echo it back to the web UI.
        if (!empty($settings->remote_ssh_key)) {
            $settings->remote_ssh_key = self::SECRET_MASK;
        }

        // PT-1159: серверный пароль gnatsd и корень кредов ролей не покидают АТС.
        foreach (['nats_password', 'service_secret'] as $field) {
            if (!empty($settings->$field)) {
                $settings->$field = self::SECRET_MASK;
            }
        }
    }

    /**
     * Код автонастройки для страницы. Без корня service_secret (до первой генерации
     * конфигов) код не строится — неполный код без кредов 1С не применит.
     */
    private function autoSettingsValue(ModuleCTIClient $dataSet, ?array $integration): string
    {
        return $integration === null ? '' : $this->generateAutoSettingsString($dataSet, $integration);
    }

    /**
     * Generates the connections JSON and packs it into BASE64 format.
     *
     * @param ModuleCTIClient $dataSet The ModuleCTIClient data set.
     * @param array $integration ServiceRoleCredentials::integration() для непустого корня.
     *
     * @return string The generated BASE64 string.
     */
    private function generateAutoSettingsString(ModuleCTIClient $dataSet, array $integration): string
    {
        $ipAddresses = [];
        $ipAddresses[] = $this->request->getServerAddress();
        $internetInterfaces = LanInterfaces::find(['hydration' => Resultset::HYDRATE_ARRAYS]);

        $possibleAttributes = [
            'ipaddr',
            'extipaddr',
            'exthostname',
            'hostname',
        ];
        foreach ($internetInterfaces as $interface) {
            foreach ($interface as $key => $value) {
                if (
                    in_array($key, $possibleAttributes)
                    && !empty($value)
                    && !in_array($value, $ipAddresses)
                ) {
                    // Игнорируем порты, если они присутствуют в значении "exthostname"
                    $parsedUrl = parse_url($value);
                    $host = $parsedUrl['host'] ?? $value;
                    $ipAddresses[] = $host;
                }
            }
        }

        // Серверные nats_password и service_secret не покидают АТС. Выдаём только креды
        // интеграции 1С (узкий ACL), чтобы автонастройка работала и в strict.
        $resArray = [
            'nats_login' => $integration['nats_user'],
            'nats_pass' => $integration['nats_pass'],
            'http_key' => $integration['http_key'],
            'ipset' => $ipAddresses,
            'pbx' => 'mikopbx',
        ];
        if (\Modules\ModuleCTIClient\Lib\SecurityMode::allowsLegacy($dataSet->security_mode ?? null)) {
            // Старый 1С читает это имя и отправляет X-Password; значение — scoped HTTP-ключ, не master.
            $resArray['nats_password'] = $resArray['http_key'];
        }

        return base64_encode(json_encode($resArray));
    }

    /**
     * Normalizes MTProxy form input before it is persisted.
     *
     * The Go telegram daemon expects mt_proxy_address as "host:port" and
     * mt_proxy_secret as a HEX string (it runs hex.DecodeString on it).
     * Operators, however, usually copy a ready-made proxy link
     * (tg://proxy?server=..&port=..&secret=.. or https://t.me/proxy?...) and
     * the secret is frequently distributed in base64url form. Without this
     * step those inputs decode to garbage and the daemon silently falls back
     * to a direct (blocked) connection. Here we extract host/port/secret from
     * a pasted link and re-encode the secret to HEX so the proxy is actually
     * used.
     *
     * The masked placeholder is left untouched so an unchanged secret is not
     * overwritten with the mask.
     *
     * @param array $data POST data.
     *
     * @return array Normalized POST data.
     */
    private function normalizeMtProxySettings(array $data): array
    {
        $hasAddress = array_key_exists('mt_proxy_address', $data);
        $hasSecret = array_key_exists('mt_proxy_secret', $data);
        if (!$hasAddress && !$hasSecret) {
            return $data;
        }

        $address = trim($data['mt_proxy_address'] ?? '');
        $secret = trim($data['mt_proxy_secret'] ?? '');

        // A full proxy link may be pasted into either field. Use the first
        // field that holds one to fill in server/port/secret.
        foreach ([$address, $secret] as $candidate) {
            $parsed = $this->parseMtProxyLink($candidate);
            if ($parsed === null) {
                continue;
            }
            $address = $parsed['address'];
            if ($parsed['secret'] !== '') {
                $secret = $parsed['secret'];
            }
            break;
        }

        // Re-encode the secret to lower-case HEX unless it is the mask.
        if ($secret !== '' && strpos($secret, self::SECRET_MASK) === false) {
            $secret = $this->normalizeMtProxySecret($secret);
        }

        if ($hasAddress) {
            $data['mt_proxy_address'] = $address;
        }
        if ($hasSecret) {
            $data['mt_proxy_secret'] = $secret;
        }

        return $data;
    }

    /**
     * Parses a tg://proxy or https://t.me/proxy link into address + secret.
     *
     * @param string $value Candidate value (any form field may hold the link).
     *
     * @return array|null ['address' => 'host:port', 'secret' => '<raw secret>'] or null when not a proxy link.
     */
    private function parseMtProxyLink(string $value): ?array
    {
        if ($value === '' || stripos($value, 'proxy') === false || strpos($value, '?') === false) {
            return null;
        }

        $query = parse_url($value, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return null;
        }

        $params = [];
        parse_str($query, $params);
        // parse_str() yields arrays for repeated keys (e.g. server[]=a&server[]=b);
        // guard against non-string values so trim() does not throw a TypeError.
        $server = $params['server'] ?? '';
        $port = $params['port'] ?? '';
        $secret = $params['secret'] ?? '';
        if (!is_string($server) || !is_string($port) || !is_string($secret)) {
            return null;
        }
        $server = trim($server);
        $port = trim($port);
        if ($server === '' || !ctype_digit($port)) {
            return null;
        }

        return [
            'address' => $server . ':' . $port,
            'secret' => trim($secret),
        ];
    }

    /**
     * Converts an MTProxy secret to the lower-case HEX form the Go daemon decodes.
     *
     * Accepts a HEX secret (passed through, lower-cased) or a base64/base64url
     * secret (decoded and re-encoded as HEX). Anything else is returned as-is
     * so the operator's input is never silently destroyed.
     *
     * @param string $secret Raw secret from the form or a proxy link.
     *
     * @return string Normalized secret.
     */
    private function normalizeMtProxySecret(string $secret): string
    {
        // Already valid HEX: keep it (lower-cased for stable storage).
        if (strlen($secret) % 2 === 0 && ctype_xdigit($secret)) {
            return strtolower($secret);
        }

        // Telegram often distributes fake-TLS secrets in base64url form.
        $b64 = strtr($secret, '-_', '+/');
        $remainder = strlen($b64) % 4;
        if ($remainder > 0) {
            $b64 .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($b64, true);
        if (is_string($decoded) && $decoded !== '') {
            return bin2hex($decoded);
        }

        return $secret;
    }

    /**
     * Saves the module settings based on the submitted form data.
     * If the request method is not POST, the function returns early.
     * Retrieves the form data, finds or creates a ModuleCTIClient record,
     * and updates the record with the form data. Finally, saves the record
     * and handles success or error messages.
     */
    public function saveAction(): void
    {
        // If the request method is not POST, return early
        if (!$this->request->isPost()) {
            return;
        }
        // Retrieve the form data
        $data = $this->request->getPost();

        // /pbx/setup по ключу интеграции 1С — только поля мастера; security_mode,
        // allow_legacy_clients, remote_*, crm_type, cti_full_form и прочее игнорируются без ошибки
        // (совместимость со старым мастером). Допущение доверия: заголовок ставит только
        // gnatsd после проверки ключа (клиентский X-CTI-Setup-Source он не копирует) и сам сужает
        // Тело; интеграция 1С достаёт save только через gnatsd. Подделка заголовка
        // В обход gnatsd лишь сужает запись и прав не даёт.
        if ($this->request->getServer('HTTP_X_CTI_SETUP_SOURCE') === self::INTEGRATION_SETUP_SOURCE) {
            $data = array_intersect_key($data, array_flip(self::INTEGRATION_SETUP_FIELDS));
        }

        // Normalize MTProxy input (proxy links / base64 secret) into the
        // "host:port" + HEX shape the Go telegram daemon expects.
        $data = $this->normalizeMtProxySettings($data);

        // The CTI address is a DNS name or a bare IP (stored in binary-canonical form). Administrative input permits
        // exactly one DNS root-dot, not whitespace/URLs/zones/ports/Host inference.
        // Empty is saved deliberately: apply reports the missing address (not a partial wizard POST).
        if (array_key_exists('cti_tls_hostname', $data)) {
            $hostname = $data['cti_tls_hostname'];
            if ($hostname !== '') {
                $hostname = \Modules\ModuleCTIClient\Lib\TlsCertificateInspector::normalizeEndpoint($hostname, true);
            }
            if ($hostname === null) {
                $this->flash->error('invalid_hostname');
                $this->view->success = false;
                return;
            }
            $data['cti_tls_hostname'] = $hostname;
        }

        $messengerLegacyIps = null;
        // /pbx/setup может вызывать save без GUI-сессии, в том числе со старым серверным ключом.
        if (array_key_exists('messenger_legacy_ips', $data) && $this->tlsAdminPrincipal('save') !== null) {
            $messengerLegacyIps = MessengerProvisioning::normalize($data['messenger_legacy_ips']);
            if ($messengerLegacyIps === null) {
                $this->flash->error($this->translation->_('mod_cti_MessengerLegacyIpsInvalid'));
                $this->view->success = false;
                return;
            }
        }

        // Find or create a ModuleCTIClient record
        $record = ModuleCTIClient::findFirst();
        if (!$record) {
            $record = new ModuleCTIClient();
        }

        // The full settings form always submits the hidden marker; partial/automation
        // POSTs (1C wizard) do not. Only the full form may turn checkboxes OFF by omission.
        $isFullForm = array_key_exists(self::FULL_FORM_MARKER, $data);

        $amigoDaemons = new AmigoDaemons();
        if (!empty($amigoDaemons->getActiveRemoteMigrationServices())
            && $this->hasProtectedRemoteChanges($data, $record, $isFullForm)
        ) {
            $message = $this->translation->_('mod_cti_RemoteMigrationLockedSaveError');
            $this->flash->error($message);
            $this->view->success = false;

            return;
        }

        // Выключать CRM можно только при полностью свёрнутом offload: иначе
        // каналы продолжат работать на VPS (их держит удалённый monitord), а
        // вкладки «Мессенджеры» и «Remote» скроются — управлять ими и сделать
        // failback будет невозможно. Активная миграция тоже блокирует
        // переключение. Offload оцениваем по ЭФФЕКТИВНОМУ состоянию
        // (сохранённое + переопределения из текущего POST, с той же
        // нормализацией, что и при записи ниже): иначе один POST «Не использую
        // CRM» + включённый чекбокс выноса обходит защиту.
        $effective = $record->toArray();
        foreach (self::REMOTE_TOGGLE_FIELDS as $toggleKey) {
            // isset, не array_key_exists: зеркало цикла записи ниже, иначе
            // partial POST с toggle-ом без значения гвард считает выключенным,
            // а запись сохранит старое значение.
            if (isset($data[$toggleKey])) {
                $effective[$toggleKey] = ($data[$toggleKey] === 'on') ? '1' : '0';
            } elseif ($isFullForm) {
                $effective[$toggleKey] = '0';
            }
        }
        if (array_key_exists('remote_host', $data) && is_string($data['remote_host'])) {
            // Зеркало default-ветки свича записи: raw string, без trim.
            $effective['remote_host'] = $data['remote_host'];
        }
        $oldCrmNone = !ModuleCTIClient::isCrm1cType($record->crm_type);
        $effectiveCrmNone = array_key_exists('crm_type', $data)
            ? $data['crm_type'] === ModuleCTIClient::CRM_TYPE_NONE
            : $oldCrmNone;
        $oldRemoteServices = $amigoDaemons->getRemoteServices();
        $effectiveRemoteServices = $effectiveCrmNone
            ? $amigoDaemons->getRemoteServicesFromSettings($effective)
            : [];
        $newlyEnabledServices = array_diff($effectiveRemoteServices, $oldRemoteServices);

        // (а) Переход «CRM была включена» → «CRM выключена».
        if (!$oldCrmNone && $effectiveCrmNone
            && (
                !empty($effectiveRemoteServices)
                || !empty($amigoDaemons->getActiveRemoteMigrationServices())
                || !empty($amigoDaemons->getRoutedRemoteServices())
            )
        ) {
            $message = $this->translation->_('mod_cti_CrmNoneBlockedByRemoteOffload');
            $this->flash->error($message);
            $this->view->success = false;

            return;
        }

        // (б) CRM уже выключена: не даём включить вынос даже hand-crafted POST-ом.
        // Блокируем только РОСТ множества сервисов: нарушенное состояние могло
        // остаться в БД с прежних сборок, и сливать его обратно должно быть можно.
        if ($oldCrmNone && $effectiveCrmNone
            && !empty($newlyEnabledServices)
        ) {
            $message = $this->translation->_('mod_cti_CrmNoneBlockOffloadEnable');
            $this->flash->error($message);
            $this->view->success = false;

            return;
        }

        $oldSecurityMode = $record->security_mode ?? null;
        $record->security_mode = \Modules\ModuleCTIClient\Lib\SecurityMode::fromSubmission(
            $oldSecurityMode, $data, $isFullForm
        );
        // PT-1159: legacy_compatible → strict отзывает nats_password, известный старым клиентам.
        // Перегенерацию nats.conf и конфигов демонов запускает modelsEventChangeData после save().
        // Действующий owner id туннеля считается по сохранённым значениям: цикл записи формы ниже.
        if (\Modules\ModuleCTIClient\Lib\ServiceSecret::shouldRotateOnSave($oldSecurityMode, $record->security_mode)) {
            \Modules\ModuleCTIClient\Lib\ServiceSecret::applyRotation(
                $record,
                \Modules\ModuleCTIClient\Lib\ServiceSecret::currentTunnelOwnerId(
                    (string)($record->tunnel_owner_id ?? ''),
                    (string)($record->nats_password ?? ''),
                    $this->moduleUniqueID . '|' . AmigoDaemons::remoteBaseDirFromSetting($record->remote_bin_dir ?? '')
                )
            );
        }

        // An omitted hostname is never cleared, even when the full-form marker is present.
        if (array_key_exists('cti_tls_hostname', $data)) {
            $record->cti_tls_hostname = $data['cti_tls_hostname'];
        }

        if ($messengerLegacyIps !== null) {
            $record->messenger_legacy_ips = $messengerLegacyIps;
        }

        // Update the record with the form data
        foreach ($record as $key => $value) {
            switch ($key) {
                case 'id':
                case 'ami_password':
                case 'nats_password':
                case 'service_secret':
                case 'tunnel_owner_id':
                    break;
                case 'cti_tls_hostname':
                case 'messenger_legacy_ips':
                    // Canonicalized and assigned explicitly above; never pass through the generic writer.
                    break;
                case 'security_mode':
                    // Отображение checkbox выполнено выше, не переопределять partial POST.
                    break;
                case 'crm_type':
                    // Радио всегда отправляет одно из значений; частичный POST мастера 1С
                    // поля не содержит — хранимое значение не трогаем.
                    if (array_key_exists($key, $data)) {
                        $record->$key = ($data[$key] === ModuleCTIClient::CRM_TYPE_NONE)
                            ? ModuleCTIClient::CRM_TYPE_NONE
                            : ModuleCTIClient::CRM_TYPE_1C;
                    }
                    break;
                case 'debug_mode':
                case 'web_service_mode':
                case 'auto_settings_mode':
                case 'setup_caller_id':
                case 'transliterate_caller_id':
                case 'remote_whatsapp':
                case 'remote_telegram':
                case 'remote_max':
                    // On the full form an unchecked toggle is absent from the POST, so an
                    // absent key means "switch OFF". For a partial POST (no full-form marker)
                    // an absent key just means "not submitted" — leave the stored value alone,
                    // otherwise a wizard POST would silently zero every toggle it never sent.
                    if (isset($data[$key])) {
                        $record->$key = ($data[$key] === 'on') ? '1' : '0';
                    } elseif ($isFullForm) {
                        $record->$key = '0';
                    }
                    break;
                case 'interception_timeout':
                    // Ring duration (seconds) for the responsible employee.
                    // Clamp defensively — the UI enforces the same bounds, but a
                    // hand-crafted POST must never write an out-of-range value.
                    if (array_key_exists($key, $data)) {
                        $seconds = (int)$data[$key];
                        if ($seconds < self::INTERCEPTION_TIMEOUT_MIN_SEC) {
                            $seconds = self::INTERCEPTION_TIMEOUT_MIN_SEC;
                        } elseif ($seconds > self::INTERCEPTION_TIMEOUT_MAX_SEC) {
                            $seconds = self::INTERCEPTION_TIMEOUT_MAX_SEC;
                        }
                        $record->$key = (string)$seconds;
                    }
                    break;
                default:
                    if (array_key_exists($key, $data)
                        && is_string($data[$key])
                        && strpos($data[$key], self::SECRET_MASK) === false
                    ) {
                        $record->$key = $data[$key];
                    }
            }
        }

        // Save the record
        if ($record->save() === false) {
            // Handle errors if saving fails
            $errors = $record->getMessages();
            $this->flash->error(implode('<br>', $errors));
            $this->view->success = false;

            return;
        }

        // Handle success if saving is successful
        $this->flash->success($this->translation->_('ms_SuccessfulSaved'));
        $this->view->success = true;
    }

    /**
     * Check whether submitted data changes remote/offload settings protected
     * while a messenger migration is active.
     *
     * @param array<string,mixed> $data
     * @param ModuleCTIClient $record
     * @param bool $isFullForm Whether the POST carries the full-form marker.
     * @return bool
     */
    private function hasProtectedRemoteChanges(array $data, ModuleCTIClient $record, bool $isFullForm): bool
    {
        foreach (self::REMOTE_TOGGLE_FIELDS as $field) {
            if (!isset($data[$field]) && !$isFullForm) {
                // Mirror saveAction: a partial POST never writes an absent toggle, so it
                // cannot constitute a protected change — don't block the wizard spuriously.
                continue;
            }
            $newValue = (isset($data[$field]) && $data[$field] === 'on') ? '1' : '0';
            if ((string)($record->$field ?? '0') !== $newValue) {
                return true;
            }
        }

        foreach (self::REMOTE_CONNECTION_FIELDS as $field) {
            if (!array_key_exists($field, $data) || !is_string($data[$field])) {
                continue; // absent, or a malformed array POST — never written on save either.
            }
            $newValue = (string)$data[$field];
            if ($field === 'remote_ssh_key' && strpos($newValue, self::SECRET_MASK) !== false) {
                continue;
            }
            if ((string)($record->$field ?? '') !== $newValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retrieves a list of PBX extensions with numbers and avatars in JSON format.
     *
     * Example:
     * curl "http://127.0.0.1/admin-cabinet/module-c-t-i-client/getExtensions"
     */
    public function getExtensionsAction(): void
    {
        $extensionTable = [];
        $resultTable = [];
        $pjsipPort = PbxSettings::getValueByKey('SIPPort');
        $tlsPort = PbxSettings::getValueByKey('TLS_PORT');

        // АТС за NAT: клиент, подключившийся по внешнему адресу, должен
        // использовать внешние SIP-порты из настроек сети MikoPBX.
        $isExternalClient = $this->isExternalClientHost();
        $externalSipPort = (string)PbxSettings::getValueByKey('externalSIPPort');
        $externalTlsPort = (string)PbxSettings::getValueByKey('externalTLSPort');
        $plainPort = ($isExternalClient && $externalSipPort !== '') ? $externalSipPort : $pjsipPort;
        $securePort = ($isExternalClient && $externalTlsPort !== '') ? $externalTlsPort : $tlsPort;

        // Текущий транспорт клиента: если он разрешён сотруднику — сохраним выбор.
        $clientTransport = strtolower(trim((string)$this->request->getHeader('X-Client-Transport')));

        // Логин для TLS-регистрации: ядро ≥ 2026.2.118 генерирует параллельный
        // эндпоинт [<номер>-TLS] (только при наличии сертификатов), на старых
        // ядрах его нет и REGISTER от <номер>-TLS даёт 401/404 — там клиент
        // регистрируется голым номером, как раньше.
        $tlsLoginSuffix = $this->hasTlsEndpoints() ? '-TLS' : '';

        $parameters = [
            'models' => [
                'Extensions' => Extensions::class,
            ],
            'conditions' => 'Extensions.is_general_user_number = 1',
            'columns' => [
                'userid' => 'Extensions.userid',
                'username' => 'Users.username',
                'secret' => 'Sip.secret',
                'transport' => 'Sip.transport',
                'dtmfmode' => 'Sip.dtmfmode',
                'number' => 'Extensions.number',
                'type' => 'Extensions.type',
                'avatar' => 'Users.avatar',
                'email' => 'Users.email',

            ],
            'order' => 'number',
            'joins' => [
                'Sip' => [
                    0 => Sip::class,
                    1 => 'Sip.extension=Extensions.number',
                    2 => 'Sip',
                    3 => 'LEFT',
                ],
                'Users' => [
                    0 => Users::class,
                    1 => 'Users.id = Extensions.userid',
                    2 => 'Users',
                    3 => 'INNER',
                ],
            ],
        ];
        $query = $this->di->get('modelsManager')->createBuilder($parameters)->getQuery();
        $extensions = $query->execute();
        foreach ($extensions as $extension) {
            switch ($extension->type) {
                case 'SIP':
                    $extensionTable[$extension->userid]['userid'] = $extension->userid;
                    $extensionTable[$extension->userid]['secret'] = $extension->secret;
                    $extensionTable[$extension->userid]['number'] = $extension->number;
                    $extensionTable[$extension->userid]['username'] = $extension->username;
                    $extensionTable[$extension->userid]['email'] = $extension->email;
                    // Без X-Client-Transport (старый клиент) отдаём Sip.transport как есть:
                    // прежние клиенты сами разбирают список "udp,tcp" и поднимают UDP,
                    // нормализация здесь молча переводила бы их на TCP.
                    $transport = $clientTransport !== ''
                        ? $this->normalizeTransport((string)$extension->transport, $clientTransport)
                        : (string)$extension->transport;
                    // Порт — по нормализованному значению: сырая строка может прийти в любом регистре.
                    $extensionTable[$extension->userid]['port'] = (strtolower(trim($transport)) === 'tls') ? $securePort : $plainPort;
                    $extensionTable[$extension->userid]['transport'] = $transport;
                    $extensionTable[$extension->userid]['dtmfmode'] = $extension->dtmfmode;
                    if (!empty($extension->avatar)) {
                        $parsed = $this->parseAvatarData($extension->avatar);
                        $extensionTable[$extension->userid]['avatar'] = $parsed['hash'];
                    } else {
                        $extensionTable[$extension->userid]['avatar'] = '';
                    }
                    if (!key_exists('mobile', $extensionTable[$extension->userid])) {
                        $extensionTable[$extension->userid]['mobile'] = '';
                    }

                    break;
                case 'EXTERNAL':
                    $extensionTable[$extension->userid]['mobile'] = $extension->number;
                    break;
                default:
            }
        }

        // Transform into an array with the same structure
        foreach ($extensionTable as $extension) {
            $resultTable[] = [
                'userid' => $extension['userid'],
                'number' => $extension['number'],
                // SIP-запись может отсутствовать (LEFT JOIN) — null в base64_encode
                // на PHP 8 даёт Deprecated прямо в JSON-ответ
                'secret' => base64_encode((string)($extension['secret'] ?? '')),
                'username' => $extension['username'],
                'mobile' => $extension['mobile'],
                'avatar' => $extension['avatar'],
                'email' => $extension['email'],
                'port' => $extension['port'],
                'transport' => $extension['transport'],
                'dtmfmode' => $extension['dtmfmode'],
                // Пусто — регистрироваться по TLS голым номером (старое ядро).
                'tls_login' => $tlsLoginSuffix !== '' ? $extension['number'] . $tlsLoginSuffix : '',
            ];
        }


        // Личность устанавливает только локальный проверяющий gnatsd, не сам клиент.
        // Без личности (включая integration-v2) доступны только справочные поля.
        $ctiUser = '';
        if (UserListFilter::trustedRemote((string)$this->request->getServer('REMOTE_ADDR'))) {
            $ctiUser = (string)$this->request->getHeader('X-CTI-User');
        }
        $resultTable = UserListFilter::apply($resultTable, $ctiUser);

        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');
        $data = json_encode($resultTable);
        $this->response->setContent($data);
    }

    /** Проверяет точный form id до обращения к любой ветке записи. */
    private function authorizedProfileUserId(): ?string
    {
        $id = $this->request->getPost('id');
        $raw = $this->request->getRawBody();
        $type = strtolower(trim(explode(';', (string)$this->request->getHeader('Content-Type'))[0]));
        $valid = is_string($id) && preg_match('/^[0-9]{1,32}$/D', $id) === 1
            && is_string($raw) && $type === 'application/x-www-form-urlencoded';
        $count = 0;
        if ($valid) {
            // PHP скрывает duplicate/array id при getPost; проверяем исходные пары.
            foreach (preg_split('/[&;]/', $raw) as $pair) {
                $parsed = [];
                parse_str($pair, $parsed);
                if (!array_key_exists('id', $parsed)) { continue; }
                $parts = explode('=', $pair, 2);
                $count++;
                if (urldecode($parts[0]) !== 'id' || !isset($parts[1])
                    || !is_string($parsed['id']) || $parsed['id'] !== $id) {
                    $valid = false;
                }
            }
        }
        if (!$valid || $count !== 1 || !$this->isVerifiedOwner($id)) {
            $this->response->setStatusCode(403);
            $this->response->setContent(json_encode(['error' => 'not owner']));
            return null;
        }
        return $id;
    }

    private function isVerifiedOwner(string $userId): bool
    {
        if (!UserListFilter::trustedRemote((string)$this->request->getServer('REMOTE_ADDR'))) {
            return false;
        }
        $ctiUser = (string)$this->request->getHeader('X-CTI-User');
        if (preg_match('/^[0-9]{1,32}$/D', $ctiUser) !== 1) {
            return false;
        }
        // id — Users.id, не добавочный; доверенный ext сопоставляем через БД.
        $extension = Extensions::findFirst([
            'conditions' => 'type = "SIP" AND is_general_user_number = 1 AND number = :number:',
            'bind' => ['number' => $ctiUser],
        ]);
        return $extension && (string)$extension->userid === $userId;
    }

    /**
     * Генерирует ли ядро эндпоинты [<номер>-TLS]. Метод SIPConf::hasCertificates()
     * появился в том же коммите, что и сами эндпоинты (2026.2.118) — на старых
     * ядрах его нет, и это надёжнее сравнения версий. Сам метод НЕ вызываем:
     * он идёт в SslCertificateService::prepareAsteriskCertificates(), который
     * может сгенерировать сертификат и при каждом вызове пишет файлы в
     * /etc/asterisk/ssl — из веб-запроса такого делать нельзя. Ядро при
     * генерации pjsip.conf кладёт сертификат по константам сервиса — проверяем
     * его наличие только чтением.
     */
    private function hasTlsEndpoints(): bool
    {
        if (!is_callable(['\\MikoPBX\\Core\\Asterisk\\Configs\\SIPConf', 'hasCertificates'])) {
            return false;
        }
        $ssl = '\\MikoPBX\\Core\\System\\SslCertificateService';
        $certFile = defined("$ssl::ASTERISK_CERT_FILE") ? constant("$ssl::ASTERISK_CERT_FILE") : '/etc/asterisk/ssl/asterisk.crt';
        $keyFile = defined("$ssl::ASTERISK_KEY_FILE") ? constant("$ssl::ASTERISK_KEY_FILE") : '/etc/asterisk/ssl/asterisk.key';
        return is_file($certFile) && is_file($keyFile);
    }

    /**
     * Клиент подключился по внешнему адресу АТС («АТС за NAT»)?
     * Сравнивает X-Client-Host с extipaddr/exthostname сетевых интерфейсов
     * (точное совпадание, без DNS-резолва). Нет заголовка или совпадения — false.
     */
    private function isExternalClientHost(): bool
    {
        $clientHost = $this->extractHost((string)$this->request->getHeader('X-Client-Host'));
        if ($clientHost === '') {
            return false;
        }
        $interfaces = LanInterfaces::find(['hydration' => Resultset::HYDRATE_ARRAYS]);
        foreach ($interfaces as $interface) {
            foreach (['extipaddr', 'exthostname'] as $field) {
                $value = $this->extractHost((string)($interface[$field] ?? ''));
                if ($value !== '' && $value === $clientHost) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Нормализует адрес/домен для сравнения: снимает схему, порт и квадратные
     * скобки IPv6, приводит к нижнему регистру. Голый IPv6 без скобок parse_url
     * не разбирает — возвращаем его как есть (порта в такой записи не бывает).
     */
    private function extractHost(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, ']') === false && strpos($raw, '/') === false && substr_count($raw, ':') > 1) {
            return strtolower($raw);
        }
        // parse_url достаёт host только при наличии "//" или схемы.
        if (strpos($raw, '//') !== 0 && strpos($raw, '://') === false) {
            $raw = '//' . $raw;
        }
        $parsedUrl = parse_url($raw);
        // IPv6 от parse_url приходит в квадратных скобках.
        return strtolower(trim((string)($parsedUrl['host'] ?? ''), '[]'));
    }

    /**
     * Sip.transport сотрудника хранит список разрешённых транспортов ("udp,tcp"),
     * софтфон понимает одиночное значение. Приоритет tls > tcp > udp;
     * если текущий транспорт клиента разрешён — возвращаем его.
     */
    private function normalizeTransport(string $raw, string $preferred = ''): string
    {
        $list = [];
        foreach (explode(',', $raw) as $item) {
            $item = strtolower(trim($item));
            if (in_array($item, ['udp', 'tcp', 'tls'], true)) {
                $list[] = $item;
            }
        }
        if (empty($list)) {
            return 'udp';
        }
        if ($preferred !== '' && in_array($preferred, $list, true)) {
            return $preferred;
        }
        foreach (['tls', 'tcp'] as $candidate) {
            if (in_array($candidate, $list, true)) {
                return $candidate;
            }
        }

        return $list[0];
    }

    /**
     * Retrieves a list of queues and applications with human-readable names in JSON format.
     *
     * Example:
     * curl "http://127.0.0.1/admin-cabinet/module-c-t-i-client/getIdMatchNamesList"
     */
    /**
     * Проверка логина/пароля SIP-учётной записи для входа клиента в strict-
     * режиме. Вызывается только gnatsd (маршрут /pbx/sipauth, loopback).
     * Пароль сверяется с секретом расширения на сервере; профиль (в том
     * числе секрет) возвращается только после успешной проверки.
     */
    public function checkSipAuthAction(): void
    {
        $this->view->disable();
        // Только прямой запрос локального gnatsd; forwarded-заголовки не доверены.
        if (!in_array((string)$this->request->getServer('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)) {
            $this->response->setStatusCode(403);
            return;
        }
        $login = (string)$this->request->getPost('login');
        $password = (string)$this->request->getPost('password');

        $answer = ['ok' => false];
        if ($login === '' || strlen($login) > 32 || $password === '') {
            echo json_encode($answer);
            return;
        }

        $parameters = [
            'models' => ['Extensions' => Extensions::class],
            'conditions' => 'Extensions.number = :number: AND Extensions.is_general_user_number = 1',
            'bind' => ['number' => $login],
            'columns' => [
                'userid' => 'Extensions.userid',
                'username' => 'Users.username',
                'secret' => 'Sip.secret',
                'transport' => 'Sip.transport',
                'number' => 'Extensions.number',
                'type' => 'Extensions.type',
                'email' => 'Users.email',
            ],
            'joins' => [
                'Sip' => [
                    0 => Sip::class,
                    1 => 'Sip.extension=Extensions.number',
                    2 => 'Sip',
                    3 => 'LEFT',
                ],
                'Users' => [
                    0 => Users::class,
                    1 => 'Users.id = Extensions.userid',
                    2 => 'Users',
                    3 => 'INNER',
                ],
            ],
        ];
        $query = $this->di->get('modelsManager')->createBuilder($parameters)->getQuery();
        $rows = $query->execute()->toArray();
        $row = null;
        foreach ($rows as $candidate) {
            if ((string)($candidate['type'] ?? '') === 'SIP') {
                $row = $candidate;
                break;
            }
        }
        if ($row === null || !hash_equals((string)($row['secret'] ?? ''), $password)) {
            echo json_encode($answer);
            return;
        }

        // Порты SIP — те же правила, что в getExtensionsAction (АТС за NAT,
        // выбор транспорта клиента).
        $pjsipPort = PbxSettings::getValueByKey('SIPPort');
        $isExternalClient = $this->isExternalClientHost();
        $externalSipPort = (string)PbxSettings::getValueByKey('externalSIPPort');
        $plainPort = ($isExternalClient && $externalSipPort !== '') ? $externalSipPort : $pjsipPort;

        $clientTransport = strtolower(trim((string)$this->request->getHeader('X-Client-Transport')));
        $transport = $clientTransport !== ''
            ? $this->normalizeTransport((string)$row['transport'], $clientTransport)
            : (string)$row['transport'];

        $tlsPort = (string)PbxSettings::getValueByKey('TLS_PORT');
        $externalTlsPort = (string)PbxSettings::getValueByKey('externalTLSPort');
        $securePort = ($isExternalClient && $externalTlsPort !== '') ? $externalTlsPort : $tlsPort;
        $transport = $this->normalizeTransport($transport, $clientTransport);
        $port = $transport === 'tls' ? $securePort : $plainPort;
        $tlsLogin = $transport === 'tls' && $this->hasTlsEndpoints() ? $login . '-TLS' : '';
        $answer = [
            'ok' => true,
            'userid' => (string)$row['userid'],
            'number' => (string)$row['number'],
            'username' => (string)$row['username'],
            'port' => $port,
            'transport' => $transport,
            'tls_login' => $tlsLogin,
        ];
        echo json_encode($answer);
    }

    public function getIdMatchNamesListAction(): void
    {
        $extensionTable = [];

        $parameters = [
            'conditions' => 'userid IS NULL',
            'order' => 'number',
        ];

        $extensions = Extensions::find($parameters);
        foreach ($extensions as $extension) {
            switch (strtoupper($extension->type)) {
                case Extensions::TYPE_CONFERENCE:
                    $extensionTable[] =
                        [
                            'name' => $extension->ConferenceRooms->name,
                            'number' => $extension->number,
                            'type' => $extension->type,
                            'uniqid' => $extension->ConferenceRooms->uniqid,
                        ];
                    break;
                case Extensions::TYPE_QUEUE:
                    $extensionTable[] =
                        [
                            'name' => $extension->CallQueues->name,
                            'number' => $extension->number,
                            'type' => $extension->type,
                            'uniqid' => $extension->CallQueues->uniqid,
                        ];
                    break;
                case Extensions::TYPE_DIALPLAN_APPLICATION:
                    $extensionTable[] =
                        [
                            'name' => $extension->DialplanApplications->name,
                            'number' => $extension->number,
                            'type' => $extension->type,
                            'uniqid' => $extension->DialplanApplications->uniqid,
                        ];
                    break;
                case Extensions::TYPE_IVR_MENU:
                    $extensionTable[] =
                        [
                            'name' => $extension->IvrMenu->name,
                            'number' => $extension->number,
                            'type' => $extension->type,
                            'uniqid' => $extension->IvrMenu->uniqid,
                        ];
                    break;
                case Extensions::TYPE_MODULES:
                    $extensionTable[] =
                        [
                            'name' => $extension->callerid,
                            'number' => $extension->number,
                            'type' => $extension->type,
                            'uniqid' => '',
                        ];
                    break;
                default:
            }
        }

        // Add the list of providers
        $providers = Providers::find();
        foreach ($providers as $provider) {
            $modelType = ucfirst($provider->type);
            $provByType = $provider->$modelType;
            $extensionTable[] = [
                'uniqid' => $provByType->uniqid,
                'name' => $provByType->description,
                'type' => 'PROVIDER',
                'number' => '',
            ];
        }

        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');
        $data = json_encode($extensionTable);
        $this->response->setContent($data);
    }

    /**
     * Updates the user's avatar image.
     *
     * HTTP POST request with parameters 'id' and 'img' to the address:
     * http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserAvatar
     *
     * - id: The user's identifier.
     * - img: The user's avatar image encoded as base64.
     *
     * Example:
     * curl -X "POST" "http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserAvatar" \
     *  -H 'Content-Type: application/x-www-form-urlencoded; charset=utf-8' \
     * --data-urlencode "id=110" \
     * --data-urlencode "img=data:image/png;base64,SDFGDSFGSDG"
     */
    public function updateUserAvatarAction()
    {
        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');
        if (!$this->request->isPost()) {
            $data = json_encode(['error' => 'Only post requests accepted']);
            $this->response->setContent($data);

            return;
        }
        $userId = $this->authorizedProfileUserId();
        if ($userId === null) { return; }

        if (MikoPBXVersion::isPhalcon512Version()) {
            $restAnswer = $this->di->get('restAPIClient', [
                '/pbxcore/api/v3/employees/' . $userId,
                'PATCH',
                ['user_avatar' => $this->request->getPost('img')],
                ['Content-Type' => 'application/json'],
            ]);
            $this->response->setContent(
                json_encode($this->transformRestApiResponse($restAnswer))
            );

            return;
        }

        $user = Users::findFirstById($userId);
        if ($user !== null) {
            $user->avatar = $this->request->getPost('img');
            if ($user->save() === false) {
                $errors = $user->getMessages();
                $data = json_encode(['error' => $errors]);
                $this->response->setContent($data);
            } else {
                $data = json_encode(['result' => 'ok']);
                $this->response->setContent($data);
            }
        } else {
            $data = json_encode(['error' => "Unknown user with id={$userId}"]);
            $this->response->setContent($data);
        }
    }

    /**
     * Updates the user's mobile phone number.
     *
     * HTTP POST request with parameters 'id' and 'newMobile' to the address:
     * http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserMobile
     *
     * - id: The user's identifier.
     * - newMobile: The new mobile phone number for the user.
     *
     * Example:
     * curl -X "POST" "http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserMobile" \
     *  -H 'Content-Type: application/x-www-form-urlencoded; charset=utf-8' \
     * --data-urlencode "id=110" \
     * --data-urlencode "newMobile=79265244742"
     */
    public function updateUserMobileAction(): void
    {
        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');
        if (!$this->request->isPost()) {
            $data = json_encode(['error' => 'Only post requests accepted']);
            $this->response->setContent($data);

            return;
        }

        $userId = $this->authorizedProfileUserId();
        if ($userId === null) { return; }
        $newMobile = preg_replace('/[^0-9]/', '', $this->request->getPost('newMobile'));

        if (MikoPBXVersion::isPhalcon512Version()) {
            $restAnswer = $this->di->get('restAPIClient', [
                '/pbxcore/api/v3/employees/' . $userId,
                'PATCH',
                ['mobile_number' => $newMobile, 'mobile_dialstring' => $newMobile],
                ['Content-Type' => 'application/json'],
            ]);
            $this->response->setContent(
                json_encode($this->transformRestApiResponse($restAnswer))
            );

            return;
        }

        $user = Users::findFirstById($userId);
        if ($user === null) {
            $data = json_encode(['error' => "Unknown user with id={$userId}"]);
            $this->response->setContent($data);

            return;
        }
        $parameters = [
            'conditions' => 'type = "EXTERNAL" AND is_general_user_number = 1 AND userid=:userid:',
            'bind' => [
                'userid' => $userId,
            ],
        ];
        $externalExtension = Extensions::findFirst($parameters);
        if (!$externalExtension) {
            $externalExtension = new Extensions();
            $externalExtension->userid = $userId;
            $externalExtension->type = 'EXTERNAL';
            $externalExtension->is_general_user_number = 1;
            $externalExtension->show_in_phonebook = 0;
            $externalExtension->public_access = 0;

            $externalExtension->ExternalPhones = new ExternalPhones();
            $externalExtension->ExternalPhones->uniqid = strtoupper('EXTERNAL-' . md5(time()));
            $externalExtension->ExternalPhones->disabled = 0;

            $parameters = [
                'conditions' => 'type = "SIP" AND is_general_user_number = 1 AND userid=:userid:',
                'bind' => [
                    'userid' => $userId,
                ],
            ];
            $internalExtension = Extensions::findFirst($parameters);
            if ($internalExtension) {
                $externalExtension->callerid = $internalExtension->callerid;
            }
        }
        $externalExtension->ExternalPhones->extension = $newMobile;
        $externalExtension->ExternalPhones->dialstring = $newMobile;
        $externalExtension->number = $newMobile;

        $this->db->begin();
        $errors = false;
        if (!$externalExtension->save()) {
            $errors = $externalExtension->getMessages();
        }

        if (!$errors && $externalExtension && !$externalExtension->ExternalPhones->save()) {
            $errors = $externalExtension->ExternalPhones->getMessages();
        }

        if ($errors) {
            $this->db->rollback();
            $data = json_encode(['error' => $errors]);
            $this->response->setContent($data);
        } else {
            $this->db->commit();
            $data = json_encode(['result' => 'ok']);
            $this->response->setContent($data);
        }
    }

    /**
     * Retrieves the image in Base64 format based on the provided image hash.
     *
     * Example:
     * curl "http://127.0.0.1/admin-cabinet/module-c-t-i-client/getUserAvatar/0e6c772f5c977666aa03207927be1781"
     *
     * @param string $imgHash The image hash.
     */
    public function getUserAvatarAction(string $imgHash)
    {
        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');

        if (MikoPBXVersion::isPhalcon512Version()) {
            // New version: avatar is a file path like /avatars/user_1.jpg
            // md5 of the path string is used as hash identifier
            $users = Users::find();
            foreach ($users as $user) {
                $parsed = $this->parseAvatarData($user->avatar ?? '');
                if (!empty($parsed['hash']) && $parsed['hash'] === $imgHash) {
                    $mediaDir = \MikoPBX\Core\System\Directories::getDir(
                        \MikoPBX\Core\System\Directories::AST_MEDIA_DIR
                    );
                    $filePath = $mediaDir . $parsed['path'];
                    if (file_exists($filePath)) {
                        $base64 = 'data:image/jpeg;base64,' . base64_encode(file_get_contents($filePath));
                        $this->response->setContent(json_encode(['img' => $base64]));

                        return;
                    }
                }
            }
            $this->response->setContent(json_encode(['error' => 'Image not found']));

            return;
        }

        // Legacy: avatar is base64 blob stored directly in database
        $imgCacheDir = appPath('sites/admin-cabinet/assets/img/cache');
        $imgFile = "{$imgCacheDir}/$imgHash.jpg";
        if (!file_exists($imgFile)) {
            $users = Users::find();
            foreach ($users as $user) {
                if (md5($user->avatar) === $imgHash) {
                    $this->base64ToJpeg($user->avatar, $imgFile);
                    break;
                }
            }
        }
        if (file_exists($imgFile)) {
            $base64 = 'data:image/png;base64,' . base64_encode(file_get_contents($imgFile));
            $data = json_encode(['img' => $base64]);
            $this->response->setContent($data);
        } else {
            $data = json_encode(['error' => 'Image not found']);
            $this->response->setContent($data);
        }
    }

    /**
     * Creates a JPEG file from the provided base64 image string.
     *
     * @param string $base64_string The base64 image string.
     * @param string $output_file The output file path.
     *
     * @return string The output file path.
     */
    private function base64ToJpeg($base64_string, $output_file)
    {
        // Open the output file for writing
        $ifp = fopen($output_file, 'wb');

        // Split the string on commas
        // $data[0] == "data:image/png;base64"
        // $data[1] == <actual base64 string>
        $data = explode(',', $base64_string);

        // We could add validation here to ensure count($data) > 1

        // Write the base64-decoded image data to the file
        fwrite($ifp, base64_decode($data[1]));

        // Clean up the file resource
        fclose($ifp);

        return $output_file;
    }

    /**
     * Parses avatar data supporting multiple formats: JSON, path-only, and legacy base64.
     *
     * @param string $avatarData Raw avatar data from the database.
     * @return array{path: string, hash: string}
     */
    private function parseAvatarData(string $avatarData): array
    {
        if (empty($avatarData)) {
            return ['path' => '', 'hash' => ''];
        }

        // New JSON format: {"path": "/avatars/user_1.jpg", "hash": "md5..."}
        if ($avatarData[0] === '{') {
            $decoded = json_decode($avatarData, true);
            if (is_array($decoded) && isset($decoded['path'], $decoded['hash'])) {
                return ['path' => $decoded['path'], 'hash' => $decoded['hash']];
            }
        }

        // Legacy base64 blob
        if (strpos($avatarData, 'data:image') === 0) {
            return ['path' => '', 'hash' => md5($avatarData)];
        }

        // Old path-only format
        return ['path' => $avatarData, 'hash' => md5($avatarData)];
    }

    /**
     * Transforms REST API v3 response to the legacy CTI client format.
     *
     * @param object $restAnswer PBXApiResult from restAPIClient
     * @return array ['result' => 'ok'] on success or ['error' => '...'] on failure
     */
    private function transformRestApiResponse($restAnswer): array
    {
        if ($restAnswer->success) {
            return ['result' => 'ok'];
        }
        $errorMessages = $restAnswer->messages['error'] ?? ['Unknown error'];
        return ['error' => implode('; ', $errorMessages)];
    }

    /**
     * Updates the email of a user.
     *
     * HTTP POST request with parameters 'id' and 'email' to the address:
     * http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserEmail
     *
     * - id: The user's identifier.
     * - email: The new email for the user.
     *
     * Example:
     * curl -X "POST" "http://127.0.0.1/admin-cabinet/module-c-t-i-client/updateUserEmail" \
     *  -H 'Content-Type: application/x-www-form-urlencoded; charset=utf-8' \
     * --data-urlencode "id=110" \
     * --data-urlencode "email=nb@mikopbx.com"
     */
    public function updateUserEmailAction()
    {
        $this->view->setRenderLevel(View::LEVEL_NO_RENDER);
        $this->response->setContentType('application/json', 'UTF-8');
        if (!$this->request->isPost()) {
            $data = json_encode(['error' => 'Only post requests accepted']);
            $this->response->setContent($data);

            return;
        }
        $userId = $this->authorizedProfileUserId();
        if ($userId === null) { return; }

        if (MikoPBXVersion::isPhalcon512Version()) {
            $restAnswer = $this->di->get('restAPIClient', [
                '/pbxcore/api/v3/employees/' . $userId,
                'PATCH',
                ['user_email' => $this->request->getPost('email')],
                ['Content-Type' => 'application/json'],
            ]);
            $this->response->setContent(
                json_encode($this->transformRestApiResponse($restAnswer))
            );

            return;
        }

        $user = Users::findFirstById($userId);
        if ($user !== null) {
            $user->email = $this->request->getPost('email');
            if ($user->save() === false) {
                $errors = $user->getMessages();
                $data = json_encode(['error' => $errors]);
                $this->response->setContent($data);
            } else {
                $data = json_encode(['result' => 'ok']);
                $this->response->setContent($data);
            }
        } else {
            $data = json_encode(['error' => "Unknown user with id={$userId}"]);
            $this->response->setContent($data);
        }
    }

}
