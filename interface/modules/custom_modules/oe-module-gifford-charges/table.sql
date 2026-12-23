-- Gifford charge import tables, created when the module is installed (Module Manager).
-- Every statement is guarded so installing again changes nothing.

-- One row per charge file seen in the drop directory. A file is recognised again by
-- the SHA-256 of its bytes, so a re-sent identical file is not staged twice.
CREATE TABLE IF NOT EXISTS `gifford_charge_batch` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `file_name` VARCHAR(255) NOT NULL COMMENT 'name in the drop directory when it was read',
    `file_sha256` CHAR(64) NOT NULL,
    `received_at` DATETIME NOT NULL COMMENT 'when the import read the file',
    `status` VARCHAR(16) NOT NULL COMMENT 'staged: lines saved; failed: the file could not be read',
    `failure` TEXT NULL COMMENT 'why the file could not be read (no patient data)',
    `line_count` INT NOT NULL DEFAULT 0,
    `held_count` INT NOT NULL DEFAULT 0 COMMENT 'lines with problems, not to be posted',
    PRIMARY KEY (`id`),
    UNIQUE KEY `file_sha256` (`file_sha256`)
) ENGINE=InnoDB;

-- One row per charge line of a staged file. The raw row is kept so a later run can
-- parse it again under updated rules; the key fields are copied out for lookups.
CREATE TABLE IF NOT EXISTS `gifford_charge_line` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `batch_id` INT NOT NULL,
    `line_number` INT NOT NULL COMMENT 'row in the file; the header is row 1',
    `visit_number` VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'encounter_num',
    `mrn` VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'pat_mrn',
    `accession` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'chg_accession',
    `date_of_service` DATE NULL COMMENT 'chg_dos, when it parsed',
    `code` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'chg_cpt or chg_hcpcs',
    `unique_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'chg_unique_id: the id the Gifford extract gives the charge; empty for a file sent without one',
    `raw_json` MEDIUMTEXT NOT NULL COMMENT 'the row as read: column name => value',
    `problems_json` TEXT NOT NULL COMMENT 'JSON list of problems; empty list when none',
    `status` VARCHAR(16) NOT NULL COMMENT 'staged: ready to post; held: has problems; posted; duplicate: already posted from an earlier file; skipped: a person chose not to post it; reversed: a charge Gifford reversed; reversal: a reversal row, done; addendum: an addendum row, done',
    `released` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: a person chose to post a line held as a corrected re-send or a repeat procedure',
    `added_modifier` VARCHAR(2) NOT NULL DEFAULT '' COMMENT 'repeat procedure modifier (76 or 77) a person chose to post the line with',
    `changed_code` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'the code a person chose to post the line with in place of the one Gifford sent, which stays in raw_json',
    `pid` BIGINT NULL COMMENT 'patient_data.pid, once posted',
    `encounter` BIGINT NULL COMMENT 'form_encounter.encounter, once posted',
    `billing_id` INT NULL COMMENT 'billing.id of the procedure line, once posted',
    `posted_at` DATETIME NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `batch_id` (`batch_id`),
    KEY `visit_number` (`visit_number`),
    KEY `accession` (`accession`),
    KEY `status` (`status`),
    KEY `unique_id` (`unique_id`),
    KEY `billing_id` (`billing_id`)
) ENGINE=InnoDB;

#IfMissingColumn gifford_charge_line added_modifier
ALTER TABLE `gifford_charge_line` ADD COLUMN `added_modifier` VARCHAR(2) NOT NULL DEFAULT '' COMMENT 'repeat procedure modifier (76 or 77) a person chose to post the line with' AFTER `released`;
#EndIf

#IfMissingColumn gifford_charge_line changed_code
ALTER TABLE `gifford_charge_line` ADD COLUMN `changed_code` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'the code a person chose to post the line with in place of the one Gifford sent, which stays in raw_json' AFTER `added_modifier`;
#EndIf

#IfMissingColumn gifford_charge_line unique_id
ALTER TABLE `gifford_charge_line` ADD COLUMN `unique_id` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'chg_unique_id: the id the Gifford extract gives the charge; empty for a file sent without one' AFTER `code`, ADD KEY `unique_id` (`unique_id`);
#EndIf

-- The 837 looks each service line's Gifford row up by billing_id (Billing\PostedLineReferrers).
#IfNotIndex gifford_charge_line billing_id
ALTER TABLE `gifford_charge_line` ADD KEY `billing_id` (`billing_id`);
#EndIf

-- Which insurance company each Gifford payer mnemonic (ins1_mnemonic ...) is billed to.
-- Filled by `bin/console gifford:payer-import` from the payer crosswalk CSV.
CREATE TABLE IF NOT EXISTS `gifford_payer_map` (
    `mnemonic` VARCHAR(32) NOT NULL COMMENT 'Gifford payer mnemonic, upper case',
    `insurance_company_id` INT NOT NULL COMMENT 'insurance_companies.id',
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`mnemonic`)
) ENGINE=InnoDB;

-- The hourly import, run by the site's background services cron. Inactive until the
-- module is enabled (ModuleManagerListener turns it on and off). The function is
-- namespaced; CHAR(92) is the backslash, whatever the server's SQL mode.
#IfNotRow background_services name Gifford_Charge_Import
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES
('Gifford_Charge_Import', 'Gifford Charge Import', 0, 0, current_timestamp(), 60,
 CONCAT_WS(CHAR(92 USING utf8mb4), 'Cmsvt', 'OpenEMR', 'Modules', 'GiffordCharges', 'runBackgroundService'),
 '/interface/modules/custom_modules/oe-module-gifford-charges/public/background_service.php', 100);
#EndIf

-- A charge line that needs the coder's quality measure answers (Fees > Quality Measures)
-- before it posts. The line is held until answered or released; the answers go with it
-- when it posts (G-codes on the claim, registry answers to the ACR export).
CREATE TABLE IF NOT EXISTS `gifford_measure` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `line_id` INT NOT NULL COMMENT 'gifford_charge_line.id',
    `measures` VARCHAR(32) NOT NULL COMMENT 'comma list: QMM26, 364, 405, 406',
    `answers_json` TEXT NOT NULL COMMENT 'measure => the option chosen',
    `status` VARCHAR(16) NOT NULL COMMENT 'pending; answered; released: let go with no answer',
    `created_at` DATETIME NOT NULL,
    `answered_at` DATETIME NULL,
    `answered_by` INT NULL COMMENT 'users.id',
    `pid` BIGINT NULL COMMENT 'once posted',
    `encounter` BIGINT NULL COMMENT 'once posted',
    `billing_id` INT NULL COMMENT 'billing.id of the charge, once posted',
    `posted_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `line_id` (`line_id`),
    KEY `status` (`status`)
) ENGINE=InnoDB;

-- NCCI procedure-to-procedure edits, loaded by `bin/console gifford:cci-import` from the
-- billing system's unloaded CCIFILE. Posting adds modifier 59 to the column 2 code of a
-- pair billed for one patient on one day when the indicator allows it.
CREATE TABLE IF NOT EXISTS `gifford_cci_edit` (
    `column1` CHAR(5) NOT NULL COMMENT 'the comprehensive code',
    `column2` CHAR(5) NOT NULL COMMENT 'the component code, which carries the modifier',
    `indicator` CHAR(1) NOT NULL COMMENT '0: not billed together; 1: billed together with modifier 59; 9: edit deleted',
    PRIMARY KEY (`column1`, `column2`),
    KEY `column2` (`column2`)
) ENGINE=InnoDB;

-- The diagnoses each accession posts with (Dx\DxRepository). The suggestion is read from the
-- radiologist's report; it posts as it is when DxRule finds no reason for a coder to look
-- (agreed), and otherwise waits for the coder on Fees > Gifford Diagnoses (pending, then
-- confirmed). A coder can confirm an accession that has no suggestion.
CREATE TABLE IF NOT EXISTS `gifford_dx` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `accession` VARCHAR(64) NOT NULL COMMENT 'chg_accession',
    `suggested_json` MEDIUMTEXT NOT NULL COMMENT 'JSON list in claim order: code, confidence, rationale',
    `reasons_json` TEXT NOT NULL COMMENT 'JSON list: why a coder confirms; empty when agreed',
    `status` VARCHAR(16) NOT NULL COMMENT 'pending: waits for a coder; agreed: the suggestion posts as it is; confirmed: a coder chose the codes',
    `codes` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'comma list in claim order, once agreed or confirmed',
    `source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'where the suggestion came from',
    `created_at` DATETIME NOT NULL,
    `confirmed_at` DATETIME NULL,
    `confirmed_by` INT NULL COMMENT 'users.id',
    PRIMARY KEY (`id`),
    UNIQUE KEY `accession` (`accession`),
    KEY `status` (`status`)
) ENGINE=InnoDB;

-- The measure answers read from an accession's report, loaded by
-- `bin/console gifford:measure-import`. A sure "no finding" answers the question by itself;
-- anything else is shown to the coder on Fees > Quality Measures beside the question.
CREATE TABLE IF NOT EXISTS `gifford_measure_suggestion` (
    `accession` VARCHAR(64) NOT NULL COMMENT 'chg_accession',
    `answers_json` MEDIUMTEXT NOT NULL COMMENT 'measure => answer, confidence, evidence, rationale',
    `source` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'where the answers came from',
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`accession`)
) ENGINE=InnoDB;

-- The insurance company a person chose for a patient's policy that Gifford sends under a
-- generic payer (GENCOMM, GENWORKCOM, GENMCD, GENMCRADV: a mnemonic with no payer name or
-- address behind it). A visit with such a policy is held on Fees > Gifford Charges until the
-- choice is made; later visits with the same policy use it.
CREATE TABLE IF NOT EXISTS `gifford_patient_payer` (
    `mrn` VARCHAR(32) NOT NULL COMMENT 'pat_mrn',
    `mnemonic` VARCHAR(32) NOT NULL COMMENT 'the generic Gifford payer mnemonic, upper case',
    `member_id` VARCHAR(255) NOT NULL COMMENT 'insN_member_id as Gifford sends it',
    `insurance_company_id` INT NOT NULL COMMENT 'insurance_companies.id the policy is billed to',
    `chosen_by` INT NULL COMMENT 'users.id',
    `chosen_at` DATETIME NOT NULL,
    PRIMARY KEY (`mrn`, `mnemonic`, `member_id`)
) ENGINE=InnoDB;

-- The coders' lists the diagnoses read from the reports are checked against and prompted
-- with (Dx\ExamLists; Fees > Gifford Dx Lists). They started as the coders' workbook
-- (RadiologyDiags.ods, through gifford-dx-lists.py); `bin/console gifford:dx-lists-export`
-- writes them back out as the lists file the suggestion runs read.
-- An exam is one Medicare coverage list: the CPT codes it is for, the diagnoses that support
-- the exam, and the coders' notes that go to the model with a request for it.
CREATE TABLE IF NOT EXISTS `gifford_dx_exam` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(64) NOT NULL COMMENT 'what the coders call the list (the workbook tab)',
    `cpts` VARCHAR(255) NOT NULL COMMENT 'comma list of the CPT codes the list is for',
    `requires` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'comma list of codes (no dot) a charge needs, every one of them',
    `requires_one_of` VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'comma list of codes (no dot) a charge needs at least one of',
    `once_per_lifetime` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: Medicare pays one of the exam per patient, ever',
    `not_enforced` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: the list is guidance only, Medicare pays without it: no charge waits for it',
    `updated_by` INT NULL COMMENT 'users.id',
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gifford_dx_exam_code` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `exam_id` INT NOT NULL COMMENT 'gifford_dx_exam.id',
    `code` VARCHAR(8) NOT NULL COMMENT 'ICD-10-CM code without the dot; the first code of a range',
    `code_to` VARCHAR(8) NOT NULL DEFAULT '' COMMENT 'the last code of a range, empty for a single code',
    `only_cpts` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'comma list of the exam''s CPT codes the code supports; empty: all of them',
    `added_by` INT NULL COMMENT 'users.id',
    `added_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `exam_code` (`exam_id`, `code`, `code_to`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `gifford_dx_exam_note` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `exam_id` INT NOT NULL COMMENT 'gifford_dx_exam.id',
    `note` VARCHAR(500) NOT NULL COMMENT 'sent to the model with each request for the exam',
    `added_by` INT NULL COMMENT 'users.id',
    `added_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `exam_id` (`exam_id`)
) ENGINE=InnoDB;

#IfMissingColumn gifford_dx_exam requires
ALTER TABLE `gifford_dx_exam` ADD COLUMN `requires` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'comma list of codes (no dot) a charge needs, every one of them' AFTER `cpts`;
#EndIf

#IfMissingColumn gifford_dx_exam requires_one_of
ALTER TABLE `gifford_dx_exam` ADD COLUMN `requires_one_of` VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'comma list of codes (no dot) a charge needs at least one of' AFTER `requires`;
#EndIf

#IfMissingColumn gifford_dx_exam once_per_lifetime
ALTER TABLE `gifford_dx_exam` ADD COLUMN `once_per_lifetime` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: Medicare pays one of the exam per patient, ever' AFTER `requires_one_of`;
#EndIf

#IfMissingColumn gifford_dx_exam not_enforced
ALTER TABLE `gifford_dx_exam` ADD COLUMN `not_enforced` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: the list is guidance only, Medicare pays without it: no charge waits for it' AFTER `once_per_lifetime`;
#EndIf

#IfMissingColumn gifford_dx_exam_code only_cpts
ALTER TABLE `gifford_dx_exam_code` ADD COLUMN `only_cpts` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'comma list of the exam''s CPT codes the code supports; empty: all of them' AFTER `code_to`;
#EndIf

-- The workbook's asterisk, loaded as a flag before the rules above took its place.
#IfColumn gifford_dx_exam_code conditional
ALTER TABLE `gifford_dx_exam_code` DROP COLUMN `conditional`;
#EndIf

-- The parts of the lists file nobody edits by hand, kept as they were loaded: VT Medicaid's
-- cannot-be-primary and unspecified codes, and the coders' quick-pick list.
CREATE TABLE IF NOT EXISTS `gifford_dx_list_part` (
    `name` VARCHAR(32) NOT NULL COMMENT 'not_primary, unspecified or quick_pick',
    `json` MEDIUMTEXT NOT NULL COMMENT 'the part as it is in the lists file',
    `source` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'the file it was loaded from',
    `loaded_at` DATETIME NOT NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB;
