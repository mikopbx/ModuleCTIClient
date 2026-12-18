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

namespace Modules\ModuleCTIClient\Setup;

use MikoPBX\Common\Models\Extensions;
use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Common\Providers\ModulesDBConnectionsProvider;
use MikoPBX\Core\System\Processes;
use MikoPBX\Core\System\System;
use MikoPBX\Core\System\Util;
use MikoPBX\Common\Models\DialplanApplications;
use MikoPBX\Modules\Setup\PbxExtensionSetupBase;
use Modules\ModuleCTIClient\Lib\AmigoDaemons;
use Modules\ModuleCTIClient\Lib\SecurityMode;
use Modules\ModuleCTIClient\Lib\ServiceSecret;
use Modules\ModuleCTIClient\Models\ModuleCTIClient;

/**
 * @property array $messages
 */
class PbxExtensionSetup extends PbxExtensionSetupBase
{

    private string $number = '000XXXX';

    /**
     * Создает структуру для хранения настроек модуля в своей модели
     * и заполняет настройки по-умолчанию если таблицы не было в системе
     * см (unInstallDB)
     *
     * Регистрирует модуль в PbxExtensionModules
     *
     * @return bool Результат установки
     */
    public function installDB(): bool
    {
        // PT-1159: признаки обновления снимаем до createSettingsTableByModelsAnnotations(), которая
        // добавляет колонку security_mode (до этой версии — со значением по умолчанию strict).
        $probe         = $this->probeExistingSettings();
        $rowExisted    = $probe['rowExisted'];
        $hadModeColumn = $probe['hadModeColumn'];

        // Создаем базу данных
        $result = $this->createSettingsTableByModelsAnnotations();


        if ($result) {
            $this->db->begin();
            $settings = ModuleCTIClient::findFirst();
            if ($settings === null) {
                $settings                     = new ModuleCTIClient();
                $settings->crm_type           = ModuleCTIClient::CRM_TYPE_1C;
                $settings->debug_mode         = '0';
                $settings->web_service_mode   = '0';
                $settings->auto_settings_mode = '1';
                $settings->setup_caller_id    = '1';
                $settings->transliterate_caller_id = '0';
            }

            // PT-1159: обновление с версии без переключателя остаётся в legacy_compatible (до upgradeForInstall).
            $settings->security_mode = SecurityMode::modeForUpgrade($rowExisted, $hadModeColumn, $settings->security_mode);

            if (empty($settings->ami_password)) {
                $settings->ami_password = hash('md5', date('Y-m-d H:i:s:u'));
            }

            if (empty($settings->nats_password)) {
                $settings->nats_password = bin2hex(random_bytes(32));
            }

            // PT-1159: независимый корень кредов ролей; слабый nats_password (md5(date) старых
            // установок) в strict меняется, действующий owner id туннеля VPS фиксируется до смены.
            if (empty($settings->service_secret)) {
                // Крон-воркер (generateNatsConf → ServiceSecret::ensure) мог сохранить свой корень
                // после findFirst() выше и уже выдать от него креды демонам: перечитываем строку
                // и берём его вместо нового, чтобы не разойтись с опубликованным nats.conf.
                $stored = ModuleCTIClient::findFirst();
                $storedSecret = $stored ? (string)$stored->service_secret : '';
                if (preg_match('/^[a-f0-9]{64}$/D', $storedSecret)) {
                    $settings->service_secret = $storedSecret;
                }
            }
            ServiceSecret::upgradeForInstall(
                $settings,
                $this->moduleUniqueID . '|' . AmigoDaemons::remoteBaseDirFromSetting($settings->remote_bin_dir)
            );

            // Приложение для авторизации внешней панели.
            $record = Extensions::findFirst('number="' . $this->number . '"');
            if ($record === null) {
                $record                    = new Extensions();
                $record->number            = $this->number;
                $record->type              = 'DIALPLAN APPLICATION';
                $record->callerid          = 'Module CTI Client auth app';
                $record->show_in_phonebook = 0;
            }
            $d_app = DialplanApplications::findFirst('extension="' . $this->number . '"');

            if ($d_app === null) {
                $d_app            = new DialplanApplications();
                $d_app->uniqid    = 'DIALPLAN-APPLICATION-' . md5(time());
                $d_app->extension = $this->number;
            }
            $logic = '1,Answer()' . "\n" .
                'n,Playback(beep)' . "\n" .
                'n,Playback(silence/1)' . "\n" .
                'n,Playback(silence/1)' . "\n" .
                'n,Hangup';


            $d_app->name             = $this->translation->_('mod_cti_AuthApp_Name');
            $d_app->description      = $this->translation->_('mod_cti_AuthApp_Description');
            // $d_app->name        = $this->locString('mod_cti_AuthApp_Name');
            // $d_app->description = $this->locString('mod_cti_AuthApp_Description');

            $d_app->applicationlogic = base64_encode($logic);
            $d_app->type             = 'plaintext';

            if ($record->save() && $d_app->save() && $settings->save()) {
                $this->db->commit();
            } else {
                $this->db->rollback();
                Util::sysLogMsg(
                    'update_system_config',
                    'Error: Failed to update table the Extensions and the DialplanApplications tables.'
                );
                $result = false;
            }
        }
        // Регаем модуль в PBX Extensions
        if ($result) {
            $result = $this->registerNewModule();
        }

        if ($result) {
            $this->transferOldSettings();
        }

        if ($result) {
            $this->migrateLegacyProxy();
        }

        if ($result) {
            $result = $this->addToSidebar();
        }

        return $result;
    }

    /**
     * PT-1159: что было в БД модуля до установки — строка настроек и колонка security_mode.
     * Подключение к БД модуля регистрируется только в recreateModulesDBConnections() (идемпотентно,
     * создаёт db/module.db при отсутствии), а на новой установке до createSettingsTableByModelsAnnotations()
     * его в DI ещё нет. Ошибка пробы не должна ломать установку: считаем её новой (strict).
     *
     * @return array{rowExisted: bool, hadModeColumn: bool}
     */
    private function probeExistingSettings(): array
    {
        try {
            ModulesDBConnectionsProvider::recreateModulesDBConnections();
            $model         = new ModuleCTIClient();
            $connection    = $model->getReadConnection();
            $source        = $model->getSource();
            $hadModeColumn = false;
            if (!$connection->tableExists($source)) {
                return ['rowExisted' => false, 'hadModeColumn' => false];
            }
            foreach ($connection->describeColumns($source) as $column) {
                if ($column->getName() === 'security_mode') {
                    $hadModeColumn = true;
                    break;
                }
            }
            // Строку ищем сырым запросом: findFirst() модели выбирает security_mode явно и упал бы на старой схеме.
            $rowExisted = !empty($connection->fetchOne('SELECT 1 FROM ' . $connection->escapeIdentifier($source) . ' LIMIT 1'));
            return ['rowExisted' => $rowExisted, 'hadModeColumn' => $hadModeColumn];
        } catch (\Throwable $e) {
            Util::sysLogMsg('update_system_config', 'ModuleCTIClient: schema probe failed, treated as fresh install: ' . $e->getMessage());
            // Оператор должен видеть, что схему определить не удалось и применён режим strict по умолчанию.
            $this->messages[] = 'ModuleCTIClient: schema detection failed, default strict security mode applied: ' . $e->getMessage();
            return ['rowExisted' => false, 'hadModeColumn' => false];
        }
    }

    /**
     * One-time migration of the legacy single proxy setting. Older installs
     * configured one `chats_proxy_address`; it was replaced by per-messenger
     * fields and the runtime fallback was deliberately removed (a stale legacy
     * value could otherwise override an intentionally cleared per-service field,
     * see AmigoDaemons::getMessengerProxyAddress). To avoid silently dropping a
     * working proxy on upgrade, seed each EMPTY per-service field from the legacy
     * value, then CLEAR the legacy field so this runs exactly once and never
     * re-seeds a field the operator later clears on purpose.
     */
    protected function migrateLegacyProxy(): void
    {
        $settings = ModuleCTIClient::findFirst();
        if ($settings === null) {
            return;
        }
        $legacy = trim((string)($settings->chats_proxy_address ?? ''));
        if ($legacy === '') {
            return;
        }
        foreach (['whatsapp_proxy_address', 'telegram_proxy_address', 'max_proxy_address'] as $field) {
            if (trim((string)($settings->$field ?? '')) === '') {
                $settings->$field = $legacy;
            }
        }
        $settings->chats_proxy_address = '';
        if (!$settings->save()) {
            $this->messages[] = 'ModuleCTIClient: failed to migrate legacy proxy setting';
        }
    }

    /**
     *  Transfer settings from db to own module database
     */
    protected function transferOldSettings(): void
    {
        if ( ! $this->db->tableExists('m_ModuleCTIClient')) {
            return;
        }
        $oldSettings = $this->db->fetchOne('Select * from m_ModuleCTIClient', \Phalcon\Db\Enum::FETCH_ASSOC);
        // Пустая остаточная таблица (fetchOne вернул false/[]) — это новая установка, а не обновление:
        // удаляем её без слияния, иначе (array)false = [false] принудительно включил бы legacy_compatible.
        if (empty($oldSettings)) {
            $this->db->dropTable('m_ModuleCTIClient');
            return;
        }

        $settings = ModuleCTIClient::findFirst();
        if ( ! $settings) {
            $settings = new ModuleCTIClient();
        }
        // PT-1159: копирование старой строки не должно откатывать ротацию nats_password из installDB
        // (старый md5 вернул бы слабый мастер-пароль в strict): после копирования upgrade применяется заново.
        ServiceSecret::mergeOldSettings(
            $settings,
            (array)$oldSettings,
            function ($merged) {
                return $this->moduleUniqueID . '|' . AmigoDaemons::remoteBaseDirFromSetting($merged->remote_bin_dir);
            }
        );
        if ($settings->save()) {
            $this->db->dropTable('m_ModuleCTIClient');
        } else {
            $this->messges[] = 'Error on transfer old settings for ModuleCTIClient';
        }
    }

    /**
     * Выполняет копирование необходимых файлов, в папки системы
     *
     * @return bool Результат установки
     */
    public function installFiles(): bool
    {
        $this->moveModuleCDRToDBFolder();

        // Create database folders
        Util::mwMkdir($this->moduleDir . '/db/chats/');
        Util::mwMkdir($this->moduleDir . '/db/tg/');
        Util::mwMkdir($this->moduleDir . '/db/max/');
        Util::mwMkdir($this->moduleDir . '/db/auth/');

        parent::installFiles();

        return true;
    }

    /**
     * Move CDR to DB folder
     */
    protected function moveModuleCDRToDBFolder(): void
    {
        $new_database_path = $this->moduleDir . '/db/cdr/';
        Util::mwMkdir($new_database_path);

        $very_old_path_history = System::getLogDir() . '/history.db';
        if (file_exists($very_old_path_history)) {
            Processes::mwExec("/bin/busybox mv {$very_old_path_history} {$new_database_path}");
        }

        $old_path_history = System::getLogDir() . "/{$this->moduleUniqueID}/history.db";
        if (file_exists($old_path_history)) {
            Processes::mwExec("/bin/busybox mv {$old_path_history} {$new_database_path}");
        }
    }

    /**
     * Удаляет запись о модуле из PbxExtensionModules.
     * Удаляет свою модель
     *
     * @param  $keepSettings string Оставляет таблицу с данными своей модели
     *
     * @return bool Результат очистки
     */
    public function unInstallDB($keepSettings = false): bool
    {
        $result = true;
        // Удалим запись Extension для модуля
        $record = Extensions::findFirst('number="' . $this->number . '"');
        if ($record) {
            $result = $result && $record->delete();
        }
        parent::unInstallDB($keepSettings);

        return $result;
    }

    /**
     * Выполняет удаление своих файлов с остановкой процессов
     * при необходимости
     *
     * @return bool Результат удаления
     */
    public function unInstallFiles($keepSettings = false): bool
    {
        Processes::killbyname(AmigoDaemons::SERVICE_MONITOR);
        Processes::killbyname(AmigoDaemons::SERVICE_AMI);
        Processes::killbyname(AmigoDaemons::SERVICE_CRM);
        Processes::killbyname(AmigoDaemons::SERVICE_AUTH);
        Processes::killbyname(AmigoDaemons::SERVICE_SPEECH);
        Processes::killbyname(AmigoDaemons::SERVICE_GNATS);
        Processes::killbyname(AmigoDaemons::SERVICE_PROXY);

        // Resolve the REAL spool dir before the rm's below. Its path is
        // {core.tempDir}/ModuleCTIClient — NOT the old hardcoded
        // /var/spool/custom_modules/ModuleCTIClient literal, which pointed at a
        // nonexistent dir and so left remote_state.json behind, resurrecting a
        // dead migration after a reinstall. Resolving via AmigoDaemons keeps it in
        // lockstep with the path the running code actually uses (single source of
        // truth). The constructor re-mkdir's the module dirs (incl. confDir), so
        // we capture the path FIRST and then remove every dir AFTER — nothing the
        // constructor recreates is left dangling.
        $spoolDir = (new AmigoDaemons())->getSpoolDir();

        // confDir
        $confDir = '/etc/custom_modules/ModuleCTIClient';
        Processes::mwExec("rm -rf {$confDir}");

        // spoolDir — escaped: unlike the other hardcoded literals this path comes
        // from core.tempDir and could in principle contain spaces/metacharacters.
        //
        // GUARDED by $keepSettings. A module UPGRADE installs the new version over
        // the old one by first calling uninstallModule(keepSettings=TRUE) (see
        // ModuleInstallationBase::install -> UninstallModuleAction(..., true)).
        // Unlike confDir/logDir/pidDir (pure generated/transient state, rebuilt on
        // enable), the spoolDir holds IRREPLACEABLE operational state that nothing
        // regenerates:
        //   - custom_config.json  — Go's area registry / routing truth (the only
        //                            record that a messenger area exists; without
        //                            it the reconcile loop has nothing to act on,
        //                            so a remote channel's route is lost forever),
        //   - remote_state.json   — the migration cursor,
        //   - sessions/, remote/  — local messenger session DBs + warm-standby
        //                            mirror (WhatsApp/Telegram auth — wiping forces
        //                            a re-QR / re-login).
        // Wiping these on every upgrade left freshly-updated stations amnesiac:
        // offloaded channels kept running on the VPS but the PBX could no longer
        // route /chats ops to them and dropped them from the status page. So on an
        // upgrade (keepSettings) we PRESERVE the spoolDir; only a real uninstall
        // (keepSettings=false) clears it — which is still required so a
        // from-scratch reinstall does not resurrect a dead migration.
        if (!$keepSettings) {
            Processes::mwExec('rm -rf ' . escapeshellarg($spoolDir));
        }

        // logDir
        $logDir = System::getLogDir();
        $logDir = "{$logDir}/ModuleCTIClient";
        Processes::mwExec("rm -rf {$logDir}");

        // pid
        $pidDir = '/var/run/custom_modules/ModuleCTIClient';
        Processes::mwExec("rm -rf {$pidDir}");


        return parent::unInstallFiles($keepSettings);
    }

    /**
     * Adds the module to the sidebar menu.
     * @see https://docs.mikopbx.com/mikopbx-development/module-developement/module-installer#addtosidebar
     *
     * @return bool The result of the addition process.
     */
    public function addToSidebar(): bool
    {
        $menuSettingsKey           = "AdditionalMenuItem{$this->moduleUniqueID}";
        $menuSettings              = PbxSettings::findFirstByKey($menuSettingsKey);
        if ($menuSettings === null) {
            $menuSettings      = new PbxSettings();
            $menuSettings->key = $menuSettingsKey;
        }
        $value               = [
            'uniqid'        => $this->moduleUniqueID,
            'group'         => 'integrations',
            'iconClass'     => 'puzzle',
            'caption'       => "Breadcrumb{$this->moduleUniqueID}",
            'showAtSidebar' => true,
        ];
        $menuSettings->value = json_encode($value);

        return $menuSettings->save();
    }


}