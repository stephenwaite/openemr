<?php

/**
 * The RRMC Charges module's settings (Admin > Config > RRMC Charges), per site.
 *
 * The 7.0.2 module's keys began with cmsvt_rri_; a site moved from it has them
 * renamed to rrmc_charges_ at the move, which keeps its values. A setting
 * nobody has saved reads as blank/0/false, so every default
 * here must also be what an unsaved value means.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2024-2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Globals;

use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Services\Globals\GlobalSetting;

final class RrmcGlobals
{
    public const SECTION = 'RRMC Charges';

    public const SFTP_URL = 'rrmc_charges_sftp_url';
    public const SFTP_PORT = 'rrmc_charges_sftp_port';
    public const SFTP_REMOTE_FOLDER = 'rrmc_charges_sftp_remote_folder';
    public const SFTP_USERNAME = 'rrmc_charges_sftp_username';
    public const SFTP_PASSWORD = 'rrmc_charges_sftp_password';
    public const CHARGE_FILE_PREFIX = 'rrmc_charges_charge_file_prefix';
    public const DEBUG = 'rrmc_charges_debug';
    public const AUTOSAVE_INTERVAL = 'rrmc_charges_autosave_interval';
    public const READING_DOCTOR_CODE = 'rrmc_charges_reading_doctor_code';
    public const READING_DOCTOR_USER = 'rrmc_charges_reading_doctor_user';
    public const OUTPATIENT_FACILITY = 'rrmc_charges_outpatient_facility';
    public const INPATIENT_FACILITY = 'rrmc_charges_inpatient_facility';

    public function register(GlobalsInitializedEvent $event): void
    {
        $service = $event->getGlobalsService();
        $section = xl(self::SECTION);
        $service->createSection($section);

        $service->appendToSection($section, self::SFTP_URL, new GlobalSetting(
            xl('Charge File SFTP Host'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Host name of the SFTP server RRMC puts the daily charge file on. Blank: step 1 cannot fetch files.')
        ));
        $service->appendToSection($section, self::SFTP_PORT, new GlobalSetting(
            xl('Charge File SFTP Port'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Port of the SFTP server. 0 means 22.')
        ));
        $service->appendToSection($section, self::SFTP_REMOTE_FOLDER, new GlobalSetting(
            xl('Charge File SFTP Folder'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Folder on the SFTP server that holds the charge files, e.g. prod/. Blank: the login folder.')
        ));
        $service->appendToSection($section, self::SFTP_USERNAME, new GlobalSetting(
            xl('Charge File SFTP Username'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('SFTP login name.')
        ));
        $service->appendToSection($section, self::SFTP_PASSWORD, new GlobalSetting(
            xl('Charge File SFTP Password'),
            GlobalSetting::DATA_TYPE_ENCRYPTED,
            '',
            xl('SFTP password, stored encrypted.')
        ));
        $service->appendToSection($section, self::CHARGE_FILE_PREFIX, new GlobalSetting(
            xl('Charge File Name Prefix'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Start of the daily charge file\'s name, before its YYMMDD date and .txt. Blank means radb_eisemannbilling.')
        ));
        $service->appendToSection($section, self::DEBUG, new GlobalSetting(
            xl('Debug Output'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Show extra detail on the RRMC coding page and in the console steps.')
        ));
        $service->appendToSection($section, self::READING_DOCTOR_CODE, new GlobalSetting(
            xl('Reading Doctor Code'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Two-character doctor code step 3 puts on every ordfile charge (docp). Blank means 01, the single reading doctor.')
        ));
        $service->appendToSection($section, self::READING_DOCTOR_USER, new GlobalSetting(
            xl('Reading Doctor User ID'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Users id step 6 bills the reading doctor code\'s charges under, as their encounter provider. Step 6 won\'t run until it is set.')
        ));
        $service->appendToSection($section, self::OUTPATIENT_FACILITY, new GlobalSetting(
            xl('Outpatient Facility ID'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Facility id of step 6\'s outpatient and emergency room encounters. Step 6 won\'t run until it is set.')
        ));
        $service->appendToSection($section, self::INPATIENT_FACILITY, new GlobalSetting(
            xl('Inpatient Facility ID'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Facility id of step 6\'s inpatient encounters. Step 6 won\'t run until it is set.')
        ));
        $service->appendToSection($section, self::AUTOSAVE_INTERVAL, new GlobalSetting(
            xl('Coding Page Auto-Save Seconds'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('How often the RRMC coding page saves on its own, in seconds (at least 5). 0 means 15.')
        ));
    }
}
