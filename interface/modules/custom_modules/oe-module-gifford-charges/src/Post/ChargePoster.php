<?php

/**
 * Posts staged Gifford charge lines: patient, policies, encounter and billing lines,
 * holding every line that can't be posted yet with the reason.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Cci\CciEdits;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Cci\CciIndicator;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRule;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\ExamLists;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\Measure;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureAnswers;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureRules;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\ChargeRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\EncounterRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\ParsedRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PatientRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PolicyRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PatientPayers;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMap;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Clock\ClockInterface;

/**
 * Every run reads all lines not yet finished, staged or held, and parses their raw rows
 * again, so a hold clears by itself once its cause is fixed (a payer mapped, a provider
 * or price added). Lines are posted in groups of one patient, visit and date of
 * service, each group in one transaction as one encounter.
 *
 * A visit shares the encounter of another visit of the patient that day when both agree
 * in what a claim carries once (place of service, payers and member ids, authorization
 * number, work comp, accident date), the encounter has not been billed, and the visit's
 * referring provider is an NPI: the day's charges then go on one claim. Otherwise it gets
 * its own encounter. The encounter keeps the first visit's number and referring provider;
 * the 837P names another visit's referring provider on that visit's service lines
 * (GiffordClaimRules). A paper claim cannot, so visits with different referring
 * providers share an encounter only when the primary payer is billed electronically;
 * a later payer's claim on paper then names the encounter's referring provider.
 *
 * A line is held when:
 * - the file's row has problems (the parser's);
 * - a payer mnemonic isn't mapped to an insurance company, the rendering NPI isn't a
 *   provider on the site, the visit's lines disagree on place of service (or with the
 *   encounter already posted), or the visit number is too long for the encounter;
 * - it has no price;
 * - its code is on the Hold These Codes setting (HoldCodes), until the code is taken off
 *   the list: a person cannot release it. A line whose code a person changed is checked by
 *   its new code;
 * - the visit has no encounter yet and the file names no referring provider (prov_ref_npi
 *   is not a 10-digit NPI): the claim would go out without the ordering provider, which
 *   Medicare requires on a diagnostic exam. Until a person releases it, to post without one
 *   and add the provider on the encounter, or skips it;
 * - its primary payer is Medicare, its exam is one Medicare pays once per patient (Fees >
 *   Gifford Dx Lists) and the patient already has one on another day;
 * - its payer is VA Community Care, the visit has no authorization number and no insurance
 *   company has the payer ID such a visit is billed to (VaCommunityCare);
 * - its primary payer is a BCBSVT plan, its code is on BCBSVT's prior approval list for an
 *   outpatient (BcbsvtPriorApproval) and the visit has no authorization number, from the
 *   file or on the encounter already posted: until a person releases it, to post without
 *   one (what primary care ordered needs none, by Vermont's Act 111) or to put the number
 *   on the encounter, or skips it;
 * - an earlier file already posted its accession as a different charge (a corrected
 *   re-send), until a person releases it;
 * - the patient already has the same code that day (posted from this file, or from another
 *   file on another accession, or posting in this run) on the same body site, and the line
 *   has no 76 or 77: a possible repeat procedure, until a person posts it with 76 or 77 or
 *   skips it. The same code RT and LT (or on two fingers) is two procedures, not a repeat;
 * - it is an add-on code (AddOnCodes) and none of its primary codes is billed for the
 *   patient that day, posted or posting with it.
 * A line identical to a charge posted from an earlier file on the same accession (the file
 * sent again) is marked duplicate.
 *
 * Gifford's reversal and addendum rows are settled before any visit is read (Corrections):
 * a charge reversed before it posts never does, and a reversal or addendum that needs a
 * person (the charge is posted or billed) is held with what to do. While a reversal waits,
 * the same charge sent again is held with it instead of being marked duplicate.
 *
 * A charge that needs quality measure answers (MeasureRules) is held until the coder
 * answers, or releases it, on Fees > Quality Measures; it then posts with the claims
 * measures' G-codes beside it.
 *
 * A visit posts whole: while any of its lines is held, its other lines wait with a
 * "visit held:" problem, so the claim never goes out without part of the visit (Stephen
 * Waite, 2026-12-21: Medicare doesn't count a quality code sent after its procedure).
 * A skipped line no longer holds the visit, and a waiting line a person releases posts
 * anyway. A row held before it is read (a reversal or addendum, a row that doesn't
 * parse) doesn't hold its visit.
 *
 * With a DxRepository (the Code Diagnoses From the Report setting), a charge posts with its
 * accession's diagnoses, read from the report and agreed or confirmed (DxRule), not with
 * the visit's diagnoses Gifford sent; it is held until they are settled on Fees > Gifford
 * Diagnoses, and a line Gifford sent with no diagnosis is no longer a problem.
 *
 * A policy Gifford sends as Medicare posts under Railroad Medicare when that is the patient's
 * policy of its rank on file with the same member id (RailroadMedicare): Gifford registers
 * railroad retirees as plain Medicare, and the policy a person corrected stays.
 *
 * The patient's address, phone, email, guarantor and employer follow the file whose date of
 * service is the newest posted for them (PatientDetailsWriter).
 */
final readonly class ChargePoster
{
    /** form_encounter.external_id's width. */
    private const VISIT_NUMBER_MAX = 20;

    /** PolicyRecord::$rank of the primary policy. */
    private const PRIMARY_RANK = 1;

    /** Inpatient hospital: the claim needs the admission date. */
    private const INPATIENT = '21';

    /** The start of the problem an NCCI edit holds a line with. */
    public const CCI_PREFIX = 'NCCI:';

    /**
     * The start of the problem the column 2 code of a pair that allows a modifier is held
     * with, until a person says it was a distinct service (it then posts with 59) or skips it.
     */
    public const CCI_PAIR_PREFIX = 'NCCI pair:';

    /**
     * The start of the problem a Medicare patient's second exam of a kind Medicare pays once
     * per patient (Fees > Gifford Dx Lists) is held with.
     */
    public const LIFETIME_PREFIX = 'once per patient:';

    /** Starts the problem on a lung screening CT whose nicotine code does not say cigarettes. */
    public const SMOKING_PREFIX = 'smoking status:';

    /** The start of the problem a missing referring provider holds a line with. */
    public const REFERRER_PREFIX = 'no referring provider:';

    /** The start of the problem a payer whose insurance company has no address holds a line with. */
    public const ADDRESS_PREFIX = 'no payer address:';

    /** The start of the problem an accident claim missing its date or state holds a line with. */
    public const ACCIDENT_PREFIX = 'accident claim:';

    /** The start of the problem a line waits with while another line of its visit is held. */
    public const VISIT_PREFIX = 'visit held:';

    /** The modifier added to the column 2 code of an NCCI pair that allows one. */
    private const DISTINCT_SERVICE = '59';

    /** Modifiers that already say a service was distinct: 59 and its four subsets. */
    private const DISTINCT_MODIFIERS = ['59', 'XE', 'XS', 'XP', 'XU'];

    /** billing.modifier holds this many characters. */
    private const MODIFIER_MAX = 12;

    /** Modifiers that say where on the body a procedure was done (50, both sides, is RT + LT). */
    private const SITE_MODIFIERS = [
        'RT', 'LT', 'E1', 'E2', 'E3', 'E4', 'LC', 'LD', 'LM', 'RC', 'RI',
        'FA', 'F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'F8', 'F9',
        'TA', 'T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9',
    ];

    public function __construct(
        private ChargeLineRepository $lines,
        private ChargeRowParser $parser,
        private PayerMap $payers,
        private PriceBook $prices,
        private SiteWriter $site,
        private ClockInterface $clock,
        private PatientDetailsWriter $details = new PatientDetailsWriter(),
        private AddOnCodes $addOns = new AddOnCodes(),
        private MeasureRules $rules = new MeasureRules(),
        private MeasureRepository $measures = new MeasureRepository(),
        private CciEdits $cci = new CciEdits(),
        private ?DxRepository $dx = null,
        private ?HoldCodes $holdCodes = null,
        private PatientPayers $patientPayers = new PatientPayers(),
        private ExamLists $examLists = new ExamLists(),
        private Corrections $corrections = new Corrections(),
    ) {
    }

    /**
     * The poster as the site is set up: with the diagnoses read from the report when
     * $confirmDiagnoses (the Code Diagnoses From the Report setting) is on, holding the
     * codes in $holdCodes (the Hold These Codes setting's text).
     */
    public static function forSite(ClockInterface $clock, bool $confirmDiagnoses, string $holdCodes = ''): self
    {
        return new self(
            new ChargeLineRepository(),
            new ChargeRowParser(),
            new PayerMap(),
            new PriceBook(),
            new SiteWriter(),
            $clock,
            dx: $confirmDiagnoses ? new DxRepository() : null,
            holdCodes: HoldCodes::fromSetting($holdCodes),
        );
    }

    public function run(PostSettings $settings): PostResult
    {
        $result = new PostResult();
        $now = $this->clock->now();
        // A screening mammogram's diagnosis comes from the exam: no read, no coder.
        $this->dx?->settleByExam($now);

        /** @var array<string, list<array{line: PendingLine, parsed: ParsedRow}>> $groups */
        $groups = [];
        // Every pending line's code by patient and day, whatever the visit: an NCCI pair
        // counts even while its other code waits (for measure answers, say).
        /** @var array<string, array<int, string>> $pendingCodes line id => code */
        $pendingCodes = [];
        // Reversal and addendum rows first: a charge reversed before it posted never does.
        $settled = $this->corrections->apply($this->lines->pendingLines(), $now, $result);
        $awaitingReversal = $settled['awaiting'];
        foreach ($settled['lines'] as $line) {
            $parsed = $this->parser->parse($line->row);
            if ($this->dx !== null) {
                $parsed = $parsed->without(ChargeRowParser::NO_DIAGNOSES);
            }
            if (!$parsed->isImportable() || $parsed->charge === null || $parsed->patient === null || $parsed->encounter === null) {
                $this->lines->hold($line->id, $parsed->problems, $now);
                $result->held++;
                continue;
            }
            $key = implode("\x1F", [$parsed->patient->mrn, $parsed->encounter->visitNumber, $parsed->charge->dateOfService->format('Y-m-d')]);
            $groups[$key][] = ['line' => $line, 'parsed' => $parsed];
            $pendingCodes[self::dayKey($parsed->patient->mrn, $parsed->charge->dateOfService)][$line->id] = strtoupper($parsed->charge->code);
        }

        $checkCci = $this->cci->count() > 0;
        foreach ($groups as $group) {
            $first = $group[0]['parsed'];
            $day = $first->patient === null || $first->charge === null ? '' : self::dayKey($first->patient->mrn, $first->charge->dateOfService);
            $this->postGroup($group, $settings, $now, $result, $checkCci ? ($pendingCodes[$day] ?? []) : null, $awaitingReversal);
        }

        return $result;
    }

    /**
     * @param list<array{line: PendingLine, parsed: ParsedRow}> $group
     * @param ?array<int, string> $pendingCodes the patient's pending codes that day by line id; null: no NCCI check
     * @param array<int, int> $awaitingReversal posted lines whose reversal waits for a person, by line id => the reversal's
     */
    private function postGroup(
        array $group,
        PostSettings $settings,
        \DateTimeImmutable $now,
        PostResult $result,
        ?array $pendingCodes = null,
        array $awaitingReversal = [],
    ): void
    {
        if ($group === []) {
            return;
        }
        $first = $group[0]['parsed'];
        // Lines of this visit held in this run: the rest wait with them.
        $heldHere = 0;
        $patient = self::patientOf($first);
        $visit = self::encounterOf($first);
        $dateOfService = self::chargeOf($first)->dateOfService;

        $pid = $this->site->findPatientByMrn($patient->mrn);
        $existing = $pid === null ? null : $this->site->findEncounter($pid, $visit->visitNumber, $dateOfService);
        // No encounter of its own: the one its earlier lines went on.
        $posted = [];
        if ($pid !== null && $existing === null) {
            $posted = $this->lines->postedVisits($patient->mrn, $dateOfService);
            $existing = $this->followedEncounter($pid, $visit, $dateOfService, $posted);
        }
        // The file's authorization number, or one a person put on the visit's encounter.
        $visitAuthorized = PriorAuthorization::forForm($visit->authorizationNumber) !== ''
            || ($pid !== null && $existing !== null && $this->site->hasPriorAuthorization($pid, $existing['encounter']));

        // A Medicare supplement sent as the primary: a line a person posted anyway posts with
        // Medicare first.
        $policies = $first->policies;
        $isMedicare = function (PolicyRecord $p): bool {
            $companyId = $this->payers->insuranceCompanyId($p->payerMnemonic);
            return $companyId !== null && $this->site->isMedicare($companyId);
        };
        $supplementFirst = SupplementFirst::problem($policies, $isMedicare);
        if ($supplementFirst !== null && array_filter($group, static fn (array $g): bool => $g['line']->released) !== []) {
            $policies = SupplementFirst::medicareFirst($policies, $isMedicare);
        }

        // Problems that hold every line of the visit.
        $visitProblems = [];
        $companies = [];
        $primaryIsMedicare = array_filter($policies, static fn (PolicyRecord $p): bool => $p->rank === self::PRIMARY_RANK && $isMedicare($p)) !== [];
        foreach ($policies as $policy) {
            $companyId = $this->payers->insuranceCompanyId($policy->payerMnemonic);
            // The catch-all commercial payer behind Medicare posts under its own company,
            // which has no address, and Medicare crosses the claim over.
            $crossover = false;
            if (GenericPayers::holds($policy->payerMnemonic)) {
                // Whatever the mnemonic is mapped to: the company a person chose for this policy.
                $chosen = $this->patientPayers->find($patient->mrn, $policy->payerMnemonic, $policy->memberId);
                $crossover = $chosen === null && GenericPayers::crossesOver($policy->payerMnemonic, $policy->rank, $primaryIsMedicare);
                $companyId = $crossover ? $companyId : $chosen;
                if ($companyId === null && !$crossover) {
                    $visitProblems[] = GenericPayers::problem($policy->payerMnemonic, $policy->payerName);
                    continue;
                }
            }
            if ($companyId === null) {
                $visitProblems[] = sprintf('payer %s (%s) is not mapped to an insurance company', $policy->payerMnemonic, $policy->payerName);
                continue;
            }
            if (VaCommunityCare::billsOtherPayer($this->site->payerId($companyId), $visitAuthorized)) {
                $companyId = $this->site->companyWithPayerId(VaCommunityCare::UNAUTHORIZED_PAYER_ID);
                if ($companyId === null) {
                    $visitProblems[] = VaCommunityCare::problem($policy->payerMnemonic, $policy->payerName);
                    continue;
                }
            }
            // Medicare for a patient a person moved to Railroad Medicare: it stays (RailroadMedicare).
            if ($pid !== null && $this->site->isMedicare($companyId)) {
                $onFile = $this->site->policyInForce($pid, $policy->rank, $dateOfService);
                if ($onFile !== null && $onFile['provider'] !== $companyId && RailroadMedicare::keeps($this->site->payerId($onFile['provider']), $onFile['member'], $policy->memberId)) {
                    $companyId = $onFile['provider'];
                }
            }
            if (!$crossover && !$this->site->companyHasAddress($companyId)) {
                $visitProblems[] = sprintf(
                    '%s payer %s (%s): insurance company %d has no address; it posts once the address is added under Admin > Practice > Insurance Companies',
                    self::ADDRESS_PREFIX,
                    $policy->payerMnemonic,
                    $policy->payerName,
                    $companyId
                );
            }
            $companies[$policy->rank] = $companyId;
        }
        if (strlen($visit->visitNumber) > self::VISIT_NUMBER_MAX) {
            $visitProblems[] = sprintf('encounter_num is longer than %d characters', self::VISIT_NUMBER_MAX);
        }
        $places = array_values(array_unique(array_filter(
            array_map(static fn (array $g): ?string => self::encounterOf($g['parsed'])->placeOfService, $group),
            static fn (?string $pos): bool => $pos !== null
        )));
        if (count($places) > 1) {
            $visitProblems[] = 'the visit\'s lines have different places of service: ' . implode(', ', $places);
        }
        $placeOfService = $places[0] ?? null;

        // Still no encounter: another visit's that day that it can share, so the day's
        // charges go on one claim.
        $joins = false;
        if ($pid !== null && $existing === null) {
            $existing = $this->sharableEncounter($pid, $first, $placeOfService, $posted, $companies[self::PRIMARY_RANK] ?? null);
            $joins = $existing !== null;
        }
        if ($existing !== null && $placeOfService !== null && $existing['pos_code'] !== $placeOfService) {
            $visitProblems[] = sprintf('place of service %s differs from the encounter already posted (%s)', $placeOfService, $existing['pos_code'] ?? 'none');
        }

        // Each line's own checks.
        $medicare = isset($companies[1]) && $this->site->isMedicare($companies[1]);
        $primaryClaimType = isset($companies[1]) ? $this->site->claimType($companies[1]) : '';
        $age = MeasureRules::ageOn($patient->dateOfBirth, $dateOfService);
        $primaryMnemonic = '';
        $primaryMemberId = '';
        foreach ($policies as $policy) {
            if ($policy->rank === 1) {
                $primaryMnemonic = $policy->payerMnemonic;
                $primaryMemberId = $policy->memberId;
            }
        }
        $authorized = $pid !== null && $existing !== null && $this->site->hasPriorAuthorization($pid, $existing['encounter']);
        $lifetime = null;
        $ready = [];
        foreach ($group as ['line' => $line, 'parsed' => $parsed]) {
            $charge = self::chargeOf($parsed);
            $problems = $visitProblems;
            $providerId = $this->site->findRenderingProvider(self::encounterOf($parsed)->renderingNpi);
            if ($providerId === null) {
                $problems[] = sprintf('rendering NPI %s is not a provider on this site', self::encounterOf($parsed)->renderingNpi);
            }
            if ($supplementFirst !== null && !$line->released) {
                $problems[] = $supplementFirst;
            }
            // The referring provider is set when the encounter is created, from the file.
            if ($existing === null && !$line->released && !self::isNpi($visit->referringNpi)) {
                $problems[] = sprintf(
                    '%s prov_ref_npi "%s" is not a 10-digit NPI; post it anyway and add the referring provider on the encounter, or skip it',
                    self::REFERRER_PREFIX,
                    $visit->referringNpi
                );
            }
            // An accident claim the file leaves incomplete: a person posts it, then adds what is
            // missing on the form the encounter gets.
            $missing = $existing === null && !$line->released
                ? AccidentOptions::forVisit($visit, $primaryClaimType)?->missing()
                : null;
            if ($missing !== null) {
                $problems[] = sprintf(
                    '%s Gifford did not send %s; post it anyway and add it on the encounter\'s Misc Billing Options, or skip it',
                    self::ACCIDENT_PREFIX,
                    $missing
                );
            }
            // Gifford sending a file again: the same charge on the same accession, posted
            // from an earlier file. Lines of one file are checked as repeats below.
            $duplicateOf = null;
            $postedAs = [];
            foreach ($this->lines->postedEarlier($charge->accession, $line->batchId, $line->row->line) as $posted) {
                if ($posted['same_file']) {
                    continue;
                }
                $earlier = $this->parser->parse(new RawRow(0, $posted['raw']))->charge;
                if ($earlier === null) {
                    continue;
                }
                // A line posted with a code a person changed is the same charge whether
                // Gifford sends it again as it was or corrected.
                $corrected = $posted['posted'] === $posted['raw'] ? null : $this->parser->parse(new RawRow(0, $posted['posted']))->charge;
                if (self::sameCharge($earlier, $charge) || ($corrected !== null && self::sameCharge($corrected, $charge))) {
                    $duplicateOf = $posted['line_id'];
                    break;
                }
                $earlier = $corrected ?? $earlier;
                $postedAs[] = sprintf('%s%s x%d', $earlier->code, $earlier->modifiers === [] ? '' : '-' . implode(':', $earlier->modifiers), $earlier->units);
            }
            // The same charge again while Gifford's reversal of the posted one waits: a charge
            // reversed and sent again (moved to another visit, say), not a duplicate.
            if ($duplicateOf !== null && isset($awaitingReversal[$duplicateOf])) {
                $problems[] = sprintf(
                    '%s the same charge as line id %d, whose reversal (line id %d) waits for a person; this line posts once that clears',
                    Corrections::REVERSAL_PREFIX,
                    $duplicateOf,
                    $awaitingReversal[$duplicateOf]
                );
                $duplicateOf = null;
            }
            if ($duplicateOf !== null) {
                $this->lines->markDuplicate($line->id, $duplicateOf, $now);
                $result->duplicates++;
                continue;
            }
            if ($postedAs !== [] && !$line->released) {
                $problems[] = sprintf(
                    'corrected re-send? accession %s was posted from an earlier file as %s; post this line too, or skip it',
                    $charge->accession,
                    implode(', ', $postedAs)
                );
            }
            // BCBSVT's prior approval list: the claim needs the number Gifford got for the exam,
            // or, when Gifford says Act 111 covers it, the ordering provider on its lines.
            $sentAuthorization = self::encounterOf($parsed)->authorizationNumber;
            $act111 = PriorAuthorization::isAct111($sentAuthorization)
                && BcbsvtPriorApproval::namesOrderingProvider($primaryMnemonic, $charge->code);
            if (
                !$line->released
                && BcbsvtPriorApproval::applies($primaryMnemonic, $primaryMemberId, $placeOfService, $charge->code)
                && PriorAuthorization::forForm($sentAuthorization) === ''
                && !$act111
                && !$authorized
            ) {
                $problems[] = BcbsvtPriorApproval::problem($primaryMnemonic, $charge->codeType, $charge->code);
            }
            if ($this->holdCodes?->holds($charge->code) === true) {
                $problems[] = HoldCodes::problem($charge->codeType, $charge->code);
            }
            // An exam Medicare pays once per patient (the AAA screen): an earlier one on
            // another day is a person's to look at.
            if (!$line->released && $medicare && $pid !== null) {
                $lifetime ??= $this->examLists->oncePerLifetime();
                foreach ($lifetime as $exam) {
                    if (!in_array(strtoupper($charge->code), $exam['cpts'], true)) {
                        continue;
                    }
                    $earlier = $this->site->chargeOnAnotherDay($pid, $exam['cpts'], $charge->dateOfService);
                    if ($earlier !== null) {
                        $problems[] = sprintf(
                            '%s Medicare pays one %s (%s) per patient, and this patient has %s on %s; post it anyway, or skip it',
                            self::LIFETIME_PREFIX,
                            $charge->code,
                            $exam['name'],
                            $earlier['code'],
                            $earlier['date']
                        );
                    }
                    break;
                }
            }

            // The same procedure again for the patient that day, posted or posting now: a
            // repeat needs modifier 76 or 77, which only a person can tell from a duplicate.
            $repeatOf = $this->repeatOf($line, $charge, $ready, self::patientOf($parsed)->mrn);
            if ($repeatOf !== []) {
                $problems[] = sprintf(
                    'repeat procedure? %s %s is also on accession %s for this patient on %s; post it with modifier 76 (same physician) or 77 (another physician), or skip it if it is a duplicate',
                    $charge->codeType,
                    $charge->code,
                    implode(', ', $repeatOf),
                    $charge->dateOfService->format('Y-m-d')
                );
            }
            if ($line->addedModifier !== '') {
                $charge = new ChargeRecord(
                    $charge->dateOfService,
                    $charge->codeType,
                    $charge->code,
                    [...$charge->modifiers, $line->addedModifier],
                    $charge->units,
                    $charge->accession,
                    $charge->department,
                    $charge->clinicalNote,
                    $charge->comment,
                );
            }

            $priced = null;
            try {
                $priced = $this->prices->price($charge, $line->released);
            } catch (PostProblem $e) {
                $problems[] = $e->getMessage();
            }
            // Quality measures: held until the coder answers from the report.
            $needed = $charge->codeType === 'CPT4' ? $this->rules->measuresFor(strtoupper($charge->code), $age, $medicare) : [];
            $answers = $needed === [] ? null : $this->measures->ensurePending($line->id, $needed, $now);
            if ($answers?->pending() === true) {
                $problems[] = MeasureRepository::PROBLEM;
                $result->measures++;
            }
            // The diagnoses: Gifford's for the visit, or the accession's own once settled.
            // The coders put two on a charge at most, so the visit's stop there as well.
            $diagnoses = array_slice($visit->diagnoses, 0, DxRepository::MAX_CODES);
            if ($this->dx !== null) {
                $diagnoses = $this->dx->codesFor($charge->accession);
                if ($diagnoses === null) {
                    $problems[] = DxRepository::PROBLEM;
                    $result->diagnoses++;
                }
            }
            // A lung screening CT carries the smoking status Medicare looks for.
            if ($diagnoses !== null) {
                $diagnoses = DxRule::withSmokingStatus($charge->code, $diagnoses, $visit->diagnoses);
                $nicotine = $line->released ? null : DxRule::unclearSmokingStatus($charge->code, $diagnoses, $visit->diagnoses);
                if ($nicotine !== null) {
                    $problems[] = sprintf(
                        '%s %s needs F17.21- (cigarettes) or Z87.891 (former smoker), and Gifford sent %s; '
                        . 'find out which, then post it and correct the fee sheet before billing, or skip it',
                        self::SMOKING_PREFIX,
                        $charge->code,
                        $nicotine
                    );
                }
            }
            if ($problems !== [] || $priced === null || $providerId === null || $diagnoses === null) {
                $this->lines->hold($line->id, $problems, $now);
                $result->held++;
                $heldHere++;
                continue;
            }
            $ready[] = ['line' => $line, 'charge' => $charge, 'priced' => $priced, 'providerId' => $providerId, 'measures' => $needed, 'answers' => $answers, 'diagnoses' => $diagnoses];
        }

        // An add-on is billed only beside its primary procedure: hold one until a parent is
        // posted for the patient that day, or posts with it now.
        $readyCodes = array_map(static fn (array $r): string => strtoupper($r['charge']->code), $ready);
        foreach ($ready as $i => $r) {
            $parents = $this->addOns->parentsOf($r['charge']->code);
            if ($parents === [] || array_intersect($parents, $readyCodes) !== [] || $this->lines->hasPostedCode($patient->mrn, $dateOfService, $parents)) {
                continue;
            }
            $this->lines->hold($r['line']->id, [sprintf(
                'add-on code %s is billed with %s, which is not billed for this patient on %s; it posts once that is, or skip it',
                $r['charge']->code,
                implode(' or ', $parents),
                $dateOfService->format('Y-m-d')
            )], $now);
            $result->held++;
            $heldHere++;
            unset($ready[$i]);
        }
        $ready = array_values($ready);

        // NCCI: the column 2 code of a pair billed that day takes 59 when the edit allows a
        // modifier; a pair that allows none, or a posted column 2 code missing its 59, holds
        // the line for a person.
        $checked = [];
        foreach ($ready as $r) {
            if ($pendingCodes === null) {
                $checked[] = $r;
                continue;
            }
            $others = $pendingCodes;
            unset($others[$r['line']->id]);
            [$priced, $cciProblems] = $this->cciCheck($r['line'], $r['charge'], $r['priced'], array_values($others), $patient->mrn);
            if ($cciProblems !== []) {
                $this->lines->hold($r['line']->id, $cciProblems, $now);
                $result->held++;
                $heldHere++;
                continue;
            }
            $checked[] = ['line' => $r['line'], 'charge' => $r['charge'], 'priced' => $priced, 'providerId' => $r['providerId'], 'measures' => $r['measures'], 'answers' => $r['answers'], 'diagnoses' => $r['diagnoses']];
        }
        $ready = $checked;
        if ($ready === []) {
            return;
        }
        // A visit posts whole: a claim must carry all of it, the quality codes with their
        // procedure above all (Medicare doesn't count one sent after the procedure). While a
        // line is held, the visit's other lines wait; they post together once it clears or a
        // person skips it.
        if ($heldHere > 0) {
            $waiting = array_values(array_filter($ready, static fn (array $r): bool => !$r['line']->released));
            foreach ($waiting as $r) {
                $this->lines->hold($r['line']->id, [sprintf(
                    '%s %d other line%s of this visit %s held; this one posts with %s (release it to post it now)',
                    self::VISIT_PREFIX,
                    $heldHere,
                    $heldHere === 1 ? '' : 's',
                    $heldHere === 1 ? 'is' : 'are',
                    $heldHere === 1 ? 'it' : 'them'
                )], $now);
                $result->held++;
            }
            $ready = array_values(array_filter($ready, static fn (array $r): bool => $r['line']->released));
            if ($ready === []) {
                return;
            }
        }
        // Only the newest visit's file speaks for the patient's details; an older file
        // arriving late doesn't undo them.
        $latest = $pid === null ? null : $this->lines->latestPostedDate($patient->mrn);
        $newest = $latest === null || $dateOfService >= $latest;

        QueryUtils::inTransaction(function () use ($ready, $first, $policies, $patient, $visit, $dateOfService, $companies, $pid, $existing, $placeOfService, $settings, $now, $result, $newest, $primaryMnemonic, $authorized, $joins): void {
            if ($pid === null) {
                $pid = $this->site->createPatient($patient);
                $result->patientsCreated++;
            }
            if ($newest) {
                $this->details->update($pid, $patient, $first->guarantor, $first->employer);
            }
            $primaryClaimType = isset($companies[1]) ? $this->site->claimType($companies[1]) : '';
            $accident = AccidentOptions::forVisit($visit, $primaryClaimType);
            foreach ($policies as $policy) {
                $this->site->ensurePolicy($pid, $policy, $companies[$policy->rank], $patient, $dateOfService);
                // Medicare behind another payer: the claim must say why it is not primary.
                if ($policy->rank > 1 && SecondaryMedicareType::isMedicare($this->site->claimType($companies[$policy->rank]))) {
                    $this->site->fillSecondaryMedicareType($pid, $policy->rank, $dateOfService, SecondaryMedicareType::behind($primaryClaimType, $accident));
                }
            }
            $encounter = $existing['encounter'] ?? null;
            if ($joins) {
                // The claim names this visit's referring provider on its own lines (the
                // encounter keeps the first visit's), so the address book needs the entry.
                $this->site->referringProvider($visit->referringNpi, $visit->referringName);
                $result->visitsJoined++;
            }
            if ($encounter === null) {
                $referrer = self::isNpi($visit->referringNpi)
                    ? $this->site->referringProvider($visit->referringNpi, $visit->referringName)
                    : 0;
                $encounter = $this->site->createEncounter($pid, $visit, $dateOfService, $ready[0]['providerId'], $referrer, $placeOfService, $settings);
                $result->encountersCreated++;
                // An accident claim needs its cause and accident date on the claim, an
                // inpatient claim its admission date, and any claim the prior authorization
                // number Gifford sent.
                $priorAuthorization = PriorAuthorization::forForm($visit->authorizationNumber);
                $inpatient = $placeOfService === self::INPATIENT;
                if ($accident !== null || $priorAuthorization !== '' || $inpatient) {
                    $this->site->addBillingOptions(
                        $pid,
                        $encounter,
                        $accident,
                        $priorAuthorization,
                        $inpatient ? $visit->admitDate : null,
                    );
                }
            }
            foreach ($ready as $r) {
                $this->site->addDiagnoses($pid, $encounter, $r['diagnoses'], $r['providerId']);
                $billingId = $this->site->addCharge($pid, $encounter, $r['charge'], $r['priced'], $r['providerId'], $r['diagnoses']);
                $this->lines->markPosted($r['line']->id, $pid, $encounter, $billingId, $now);
                $result->posted++;
                if ($r['answers'] !== null) {
                    foreach ($r['answers']->claimCodes($r['measures']) as $code) {
                        $this->site->addMeasureCode($pid, $encounter, $code, $r['providerId'], $r['diagnoses'], $r['answers']->userId);
                    }
                    $this->measures->markPosted($r['line']->id, $pid, $encounter, $billingId, $now);
                }
            }
            // Vermont's Act 111: a BCBSVT claim for a code on the prior approval list that goes
            // without a number names the ordering provider on its lines instead.
            if (!$authorized && PriorAuthorization::forForm($visit->authorizationNumber) === '') {
                foreach ($ready as $r) {
                    if (BcbsvtPriorApproval::namesOrderingProvider($primaryMnemonic, $r['charge']->code)) {
                        $this->site->orderingProviderFromReferrer($pid, $encounter);
                        break;
                    }
                }
            }
            // A visit Gifford marked self pay has no claim to send: its charges are
            // done, and must not wait in the Billing Manager's unbilled list. Unless the
            // patient has insurance that day from another visit: then a person decides.
            if ($first->selfPay && !$this->site->hasInsuranceOn($pid, $dateOfService)) {
                $this->site->markBilledWithoutClaim($pid, $encounter);
            }
        });
    }

    /**
     * The encounter this visit's earlier lines went on, when it is another visit's: the
     * rest of the visit follows them there.
     *
     * @param list<array{encounter: int, visit_number: string, raw: array<string, string>}> $posted the patient's posted visits that day
     * @return ?array{encounter: int, pos_code: ?string}
     */
    private function followedEncounter(int $pid, EncounterRecord $visit, \DateTimeImmutable $dateOfService, array $posted): ?array
    {
        foreach ($posted as $other) {
            if ($other['visit_number'] !== $visit->visitNumber) {
                continue;
            }
            $encounter = $this->site->encounterOn($pid, $other['encounter'], $dateOfService);
            if ($encounter !== null) {
                return $encounter;
            }
        }

        return null;
    }

    /**
     * An encounter of the patient's other visits that day this visit's charges can go on:
     * every visit on it matches this one in what a claim carries once (place of service,
     * payers and member ids, authorization number, work comp, accident date), and none
     * of its charges has been billed. The referring provider may differ when the primary
     * payer is billed electronically: the 837P names it on the charge's own service line,
     * and a paper claim has room for one. The later payers are not asked: their claim
     * names the encounter's referring provider when it is printed. A visit whose
     * referring provider is not an NPI shares none, so it is held on its own as before.
     *
     * @param list<array{encounter: int, visit_number: string, raw: array<string, string>}> $posted the patient's posted visits that day
     * @param ?int $primaryCompany the insurance company of the visit's primary policy
     * @return ?array{encounter: int, pos_code: ?string}
     */
    private function sharableEncounter(int $pid, ParsedRow $first, ?string $placeOfService, array $posted, ?int $primaryCompany): ?array
    {
        $visit = self::encounterOf($first);
        if ($placeOfService === null || !self::isNpi($visit->referringNpi)) {
            return null;
        }
        $onPaper = $primaryCompany !== null && !$this->site->isElectronic($primaryCompany);
        $rows = [];
        foreach ($posted as $other) {
            $rows[$other['encounter']][] = $other['raw'];
        }
        foreach ($rows as $encounterId => $visits) {
            foreach ($visits as $raw) {
                $other = $this->parser->parse(new RawRow(0, $raw));
                if (!self::sameClaim($first, $other) || ($onPaper && $other->encounter?->referringNpi !== $visit->referringNpi)) {
                    continue 2;
                }
            }
            $encounter = $this->site->encounterOn($pid, $encounterId, self::chargeOf($first)->dateOfService);
            if ($encounter !== null && $encounter['pos_code'] === $placeOfService && !$this->site->isBilled($pid, $encounterId)) {
                return $encounter;
            }
        }

        return null;
    }

    /**
     * Whether two visits agree in everything a claim carries once.
     */
    public static function sameClaim(ParsedRow $a, ParsedRow $b): bool
    {
        if ($a->encounter === null || $b->encounter === null) {
            return false;
        }
        $once = static fn (ParsedRow $row, EncounterRecord $visit): array => [
            $visit->placeOfService,
            PriorAuthorization::forForm($visit->authorizationNumber),
            $visit->workersComp,
            $visit->accidentDate?->format('Y-m-d'),
            $row->selfPay,
            array_map(
                static fn (PolicyRecord $policy): array => [$policy->rank, strtoupper($policy->payerMnemonic), strtoupper($policy->memberId)],
                $row->policies
            ),
        ];

        return $once($a, $a->encounter) === $once($b, $b->encounter);
    }

    /**
     * The NCCI edits between this charge and the patient's other codes that day, pending
     * or posted. Returns the price to post with and the problems that hold the line instead.
     * The column 2 code of a pair that allows a modifier is held unless Gifford sent it with
     * one of 59, XE, XS, XP, XU: whether the two were distinct services (two sessions, two
     * sites) is for a person who can read the reports, and 59 added to every such pair said
     * they always were. Released by that person, it posts with 59. A released line is never
     * held here.
     *
     * @param list<string> $pendingCodes the patient's other pending codes that day
     * @return array{PricedCharge, list<string>}
     */
    private function cciCheck(PendingLine $line, ChargeRecord $charge, PricedCharge $priced, array $pendingCodes, string $mrn): array
    {
        $code = strtoupper($charge->code);
        $date = $charge->dateOfService->format('Y-m-d');
        $modifiers = array_values(array_filter(explode(':', strtoupper($priced->modifier)), static fn (string $m): bool => $m !== ''));
        $distinct = array_intersect(self::DISTINCT_MODIFIERS, $modifiers) !== [];
        $needs59 = false;
        $problems = [];

        $others = [];
        foreach ($pendingCodes as $other) {
            $others[$other] ??= null;
        }
        foreach ($this->lines->postedThatDay($mrn, $charge->dateOfService, $line->id) as $posted) {
            // Posted wins over pending for the same code: its modifiers are on a claim line.
            $others[$posted['code']] = array_merge($others[$posted['code']] ?? [], $posted['modifiers']);
        }
        unset($others[$code]);

        foreach ($others as $other => $postedModifiers) {
            $other = (string) $other;
            $edit = $this->cci->between($code, $other);
            if ($edit === null || $edit->indicator === CciIndicator::NotApplicable) {
                continue;
            }
            $isColumn2 = $edit->column2 === $code;
            if ($edit->indicator === CciIndicator::NotAllowed) {
                // Column 1 is the code that is paid: it posts while the other is only pending,
                // and the column 2 line is the one held.
                if ($isColumn2) {
                    $problems[] = sprintf('%s %s is not billed with %s for this patient on %s (no modifier allowed); post it anyway, or skip it', self::CCI_PREFIX, $code, $other, $date);
                } elseif ($postedModifiers !== null) {
                    $problems[] = sprintf('%s %s, already posted for this patient on %s, is not billed with %s (no modifier allowed); post this line anyway, or skip it', self::CCI_PREFIX, $other, $date, $code);
                }
                continue;
            }
            if ($isColumn2) {
                $needs59 = true;
                if (!$distinct) {
                    $problems[] = sprintf(
                        '%s %s and %s for this patient on %s: one exam or two? Post it with 59 when it was a distinct service (another session or site), or skip it',
                        self::CCI_PAIR_PREFIX,
                        $code,
                        $other,
                        $date
                    );
                }
            } elseif ($postedModifiers !== null && array_intersect(self::DISTINCT_MODIFIERS, $postedModifiers) === []) {
                $problems[] = sprintf(
                    '%s %s, already posted for this patient on %s, needs modifier 59 to be billed with %s; add it in the fee sheet and this line posts on the next run, or post it anyway, or skip it',
                    self::CCI_PREFIX,
                    $other,
                    $date,
                    $code
                );
            }
        }

        if ($line->released) {
            $problems = [];
        }
        if ($needs59 && !$distinct) {
            $modifier = $priced->modifier === '' ? self::DISTINCT_SERVICE : $priced->modifier . ':' . self::DISTINCT_SERVICE;
            if (strlen($modifier) > self::MODIFIER_MAX) {
                $problems[] = 'too many modifiers: ' . $modifier;
            } else {
                $priced = new PricedCharge($modifier, $priced->unitFeeCents, $priced->codeText);
            }
        }

        return [$priced, $problems];
    }

    public static function isNpi(string $value): bool
    {
        return preg_match('/^\d{10}$/', $value) === 1;
    }

    private static function dayKey(string $mrn, \DateTimeImmutable $dateOfService): string
    {
        return $mrn . "\x1F" . $dateOfService->format('Y-m-d');
    }

    /**
     * Accessions of the patient's other lines with this code on this date and body site,
     * posted (from this file, or from another file on another accession) or ready in this
     * run. None when the line already says it is a repeat (76 or 77 from Gifford or a person).
     *
     * @param list<array{line: PendingLine, charge: ChargeRecord, priced: PricedCharge, providerId: int, measures: list<Measure>, answers: ?MeasureAnswers, diagnoses: list<string>}> $ready
     * @return list<string>
     */
    private function repeatOf(PendingLine $line, ChargeRecord $charge, array $ready, string $mrn): array
    {
        $modifiers = array_map(strtoupper(...), $charge->modifiers);
        if ($line->addedModifier !== '' || array_intersect(['76', '77'], $modifiers) !== []) {
            return [];
        }
        $accessions = [];
        foreach ($this->lines->postedSameCode($mrn, $charge->dateOfService, $charge->code, $line->id) as $posted) {
            if ($posted['batch_id'] !== $line->batchId && $posted['accession'] === $charge->accession) {
                continue;
            }
            $earlier = $this->parser->parse(new RawRow(0, $posted['raw']))->charge;
            if ($earlier !== null && self::otherSite($earlier, $charge)) {
                continue;
            }
            $accessions[] = $posted['accession'];
        }
        foreach ($ready as $r) {
            if ($r['charge']->codeType === $charge->codeType && $r['charge']->code === $charge->code && !self::otherSite($r['charge'], $charge)) {
                $accessions[] = $r['charge']->accession;
            }
        }

        return array_values(array_unique($accessions));
    }

    /**
     * Whether the lines name body sites that don't overlap (RT and LT, two fingers): the
     * same code done on two sites. A line without a site can't be told apart from the
     * other, so it is not another site; 50 overlaps RT and LT.
     */
    private static function otherSite(ChargeRecord $a, ChargeRecord $b): bool
    {
        $sites = static function (ChargeRecord $c): array {
            $found = [];
            foreach ($c->modifiers as $modifier) {
                $modifier = strtoupper($modifier);
                if ($modifier === '50') {
                    array_push($found, 'RT', 'LT');
                } elseif (in_array($modifier, self::SITE_MODIFIERS, true)) {
                    $found[] = $modifier;
                }
            }
            return $found;
        };
        $sitesA = $sites($a);
        $sitesB = $sites($b);

        return $sitesA !== [] && $sitesB !== [] && array_intersect($sitesA, $sitesB) === [];
    }

    private static function sameCharge(ChargeRecord $a, ChargeRecord $b): bool
    {
        $mods = static function (ChargeRecord $c): array {
            $m = array_map(strtoupper(...), $c->modifiers);
            sort($m);
            return $m;
        };

        return $a->codeType === $b->codeType
            && $a->code === $b->code
            && $a->units === $b->units
            && $a->dateOfService->format('Y-m-d') === $b->dateOfService->format('Y-m-d')
            && $mods($a) === $mods($b);
    }

    private static function patientOf(ParsedRow $row): PatientRecord
    {
        return $row->patient ?? throw new \LogicException('An importable row has a patient');
    }

    private static function encounterOf(ParsedRow $row): EncounterRecord
    {
        return $row->encounter ?? throw new \LogicException('An importable row has an encounter');
    }

    private static function chargeOf(ParsedRow $row): ChargeRecord
    {
        return $row->charge ?? throw new \LogicException('An importable row has a charge');
    }
}
