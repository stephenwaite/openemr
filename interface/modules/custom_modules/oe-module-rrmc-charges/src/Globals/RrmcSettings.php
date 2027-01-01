<?php

/**
 * Reads the RRMC Charges module's settings for the current site, typed.
 *
 * Everything the module needs to know about a site comes through here, so the
 * oncology (eis) and radiology (2400) differences stay in one place.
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

use Cmsvt\OpenEMR\Modules\RrmcCharges\Billing\PlaceOfService;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\OEGlobalsBag;

final readonly class RrmcSettings
{
    private const DEFAULT_SFTP_PORT = 22;
    private const DEFAULT_AUTOSAVE_SECONDS = 15;
    private const MINIMUM_AUTOSAVE_SECONDS = 5;
    private const DEFAULT_READING_DOCTOR_CODE = '01';
    private const DEFAULT_CHARGE_FILE_PREFIX = 'radb_eisemannbilling';

    /** Under the site directory; the 7.0.2 module had the same folders under documents/oe-module-cmsvt-rri-billing/. */
    private const DOCUMENT_FOLDER = 'documents/oe-module-rrmc-charges/';

    public function __construct(
        private OEGlobalsBag $globals,
        private CryptoInterface $crypto,
    ) {
    }

    /**
     * The SFTP connection, or null when host, username or password is blank.
     *
     * The password is read as the settings page stores it: encrypted, or plain
     * when the site doesn't encrypt database values. A value saved by the 7.0.2
     * module is in the same encrypted format.
     *
     * @throws CryptoGenException when the stored password cannot be decrypted
     */
    public function sftp(): ?SftpSettings
    {
        $host = trim($this->globals->getString(RrmcGlobals::SFTP_URL));
        $username = trim($this->globals->getString(RrmcGlobals::SFTP_USERNAME));
        $stored = $this->globals->getString(RrmcGlobals::SFTP_PASSWORD);
        if ($host === '' || $username === '' || $stored === '') {
            return null;
        }
        $password = $this->crypto->decryptFromDatabase($stored);
        $port = $this->globals->getInt(RrmcGlobals::SFTP_PORT);
        $folder = trim($this->globals->getString(RrmcGlobals::SFTP_REMOTE_FOLDER));
        if ($folder !== '' && !str_ends_with($folder, '/')) {
            $folder .= '/';
        }
        return new SftpSettings(
            $host,
            $port > 0 ? $port : self::DEFAULT_SFTP_PORT,
            $folder,
            $username,
            $password,
        );
    }

    /** The name of the day's charge file on RRMC's server: prefix (blank: radb_eisemannbilling), YYMMDD, .txt. */
    public function chargeFileName(\DateTimeImmutable $day): string
    {
        return $this->chargeFilePrefix() . $day->format('ymd') . '.txt';
    }

    /** The day in a charge file's name, or null when it isn't one of this site's charge files. */
    public function chargeFileDay(string $fileName): ?\DateTimeImmutable
    {
        $prefix = $this->chargeFilePrefix();
        if (!str_starts_with($fileName, $prefix)) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!ymd', substr($fileName, strlen($prefix), 6));
        return $day !== false && $this->chargeFileName($day) === $fileName ? $day : null;
    }

    private function chargeFilePrefix(): string
    {
        $prefix = trim($this->globals->getString(RrmcGlobals::CHARGE_FILE_PREFIX));
        return $prefix === '' ? self::DEFAULT_CHARGE_FILE_PREFIX : $prefix;
    }

    public function debug(): bool
    {
        return $this->globals->getBoolean(RrmcGlobals::DEBUG);
    }

    /** The ordfile's doctor code for every charge (blank: 01). */
    public function readingDoctorCode(): string
    {
        $code = trim($this->globals->getString(RrmcGlobals::READING_DOCTOR_CODE));
        return $code === '' ? self::DEFAULT_READING_DOCTOR_CODE : substr($code, 0, 2);
    }

    /**
     * The user the reading doctor code's charges are billed under; null until
     * set (each site has its own: eis's is 5000).
     */
    public function readingDoctorUser(): ?int
    {
        $user = $this->globals->getInt(RrmcGlobals::READING_DOCTOR_USER);
        return $user > 0 ? $user : null;
    }

    /**
     * Step 6's facility for a place of service (outpatient, also emergency
     * room; or inpatient); null until set (eis's are 4 and 5).
     */
    public function facility(PlaceOfService $place): ?int
    {
        $facility = $this->globals->getInt(match ($place) {
            PlaceOfService::InpatientHospital => RrmcGlobals::INPATIENT_FACILITY,
            PlaceOfService::OutpatientHospital, PlaceOfService::EmergencyRoom => RrmcGlobals::OUTPATIENT_FACILITY,
        });
        return $facility > 0 ? $facility : null;
    }

    public function autosaveMilliseconds(): int
    {
        $seconds = $this->globals->getInt(RrmcGlobals::AUTOSAVE_INTERVAL);
        if ($seconds <= 0) {
            $seconds = self::DEFAULT_AUTOSAVE_SECONDS;
        }
        return max($seconds, self::MINIMUM_AUTOSAVE_SECONDS) * 1000;
    }

    /** The module's folder in the site's documents, ending in '/'. */
    public function documentDirectory(): string
    {
        return rtrim($this->globals->getString('OE_SITE_DIR'), '/') . '/' . self::DOCUMENT_FOLDER;
    }

    /** Charge files fetched by step 1. */
    public function chargeFileDirectory(): string
    {
        return $this->documentDirectory() . 'charges/';
    }

    /** Ordfiles written by step 3. */
    public function ordFileDirectory(): string
    {
        return $this->documentDirectory() . 'ordfiles/';
    }

    /** Error reports written by the steps. */
    public function errorFileDirectory(): string
    {
        return $this->documentDirectory() . 'errors/';
    }
}
