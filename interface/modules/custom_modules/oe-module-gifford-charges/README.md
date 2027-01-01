# Gifford Charge Import

Imports Gifford's radiology charge files (one a day) into site 2400.

## What it does now (staging)

An hourly background service, `Gifford_Charge_Import`, reads each new `.xlsx`, `.csv`
or `.txt` file in the charge file directory and:

- skips a file whose bytes it has already seen, moving it to `processed/`;
- saves a file it cannot read (wrong type, missing columns) as a failed batch in
  `gifford_charge_batch` and moves it to `failed/`;
- otherwise saves the file as a batch and every row as a line in
  `gifford_charge_line` (`staged`, or `held` with its problems), then moves it to
  `processed/`.

Moved files are renamed `<batch id>-<name>`. A file modified in the last two minutes
is left for the next run, so one still arriving is not read half-written.

A file's first row is its header (column names in any order). Gifford's export
(`GIFFORD_CMSVT_RadiologyBilling_<from>_<to>.txt`) has no header: a file whose first
row names none of the required columns is read in the sample's 113-column order, and
is rejected unless every row has exactly 113 fields. A `.txt` file is tab-separated,
UTF-8 or UTF-16 with a byte-order mark. A text file sent under an `.xlsx` name
(Gifford's SFTP script only sends `.xlsx`) is read as text.

The billing-system feed (November 2026) adds three columns after the sample's 113, so
a headerless file may also have 116 fields on every row: `report_signed` (mm/dd/yyyy
hh:mm), `report_status` and `report_text`. The report text is a JSON string body: `\n`
for a line break, `\t`, `\"`, `\\`, `\uXXXX`. When a file has these columns every line
needs a report that reads: status `Signed` or `ISigned` (final) or `Addendum` (added to
or corrected), a signed date and time, and text that decodes. A `Draft` or `Cancelled`
report, an unknown status, a missing signed time or text that does not decode holds
the line with that reason. A file without the report columns is read as before. The
report is saved with the line and shown, folded, beside it on the review page and on
Fees > Quality Measures, where the coder answers the measure questions from it.

## Posting

After staging, the same run posts every line that is not finished (staged, or held),
reading its saved row again, so a held line posts by itself once its cause is fixed.
Lines are posted per patient, visit (`encounter_num`) and date of service, each group
in one transaction:

- **Patient:** found by `pubpid` = `pat_mrn`, else created. Never matched by name or
  date of birth. When the line's date of service is the newest posted for the patient, the
  file's address, phone and email replace the patient's (blank values never erase); a
  replaced address is kept as an inactive Additional Address (Old/Incorrect, reason Moved).
- **Guarantor and employer:** a guarantor (`guar_*`) other than the patient goes in the
  guardian fields, so statements are addressed to them; the patient as guarantor (first and
  last name in either order) clears them. An employer (`emp_*`) different from the latest on
  file is added as a new employer row. Both also only from the newest file.
- **Policies:** each `ins*` policy goes to the insurance company its mnemonic is mapped
  to (`gifford_payer_map`, see Payers). When the policy in effect on the date of service
  has another payer or member id, a new one starts that day and an open-ended older one
  ends the day before. `SP` (self pay) adds none.
- **Self pay:** a visit whose only payer is `SP` has no claim to send, so its charges are
  marked billed as they post (what **Mark as Cleared** does in the Billing Manager) and
  never wait in the unbilled list; the balance goes out on the patient's statement. Two
  cases stay unbilled for a person to look at: a row that names no payer at all (the
  insurance may only be missing), and a self pay visit of a patient who has a policy in
  effect that day from another visit.
- **Encounter:** found by patient, `external_id` = `encounter_num` and date, else created
  on the date of service with the settings' facility and billing facility, the file's
  place of service (`pos_code`), the rendering provider (the active, authorized user
  with `prov_rend_npi`) and the referring provider (any user with `prov_ref_npi`, else a
  new address book entry, External Provider, with the file's name and NPI).
- **Two visits on one day:** Gifford may register a patient twice on a day (a mammogram
  and an ultrasound, two orders from two providers), each with its own `encounter_num`.
  The second visit's charges go on the first visit's encounter, so the payer gets one
  claim for the day, when all of this holds:
  - both visits have the same place of service, the same payers and member ids, the same
    authorization number (or none), and the same work comp flag and accident date;
  - no charge of the encounter has been billed yet (claim generated, or marked as
    cleared);
  - the second visit's `prov_ref_npi` is a 10-digit NPI;
  - the referring providers are the same, or the visit's primary payer is billed
    electronically (its insurance company has an X12 partner). A paper claim has room
    for one referring provider. Only the primary payer is asked: a secondary's claim
    printed for such an encounter names the encounter's referring provider.

  Otherwise the visit gets its own encounter, as before. The shared encounter keeps the
  first visit's number (`external_id`) and referring provider. A charge referred by
  another provider names its own on the 837P (see below), and that provider is added to
  the address book as for a new encounter. The first visit's own charges follow the
  encounter's referring provider, so a person can correct it there; a joined visit's
  comes from the file and cannot be changed on the encounter. The visits may be read by different
  radiologists: each charge has its own rendering provider, and the 837P names the one
  who is not the encounter's on the charge's line (loop 2420A). Once a visit's charges are on another visit's
  encounter, the visit's later charges go there too, billed or not. The posting run logs
  how many visits it joined (`visits_joined`). Encounters posted before this stay as
  they are until the command below is run.

  `bin/console gifford:same-day-merge --site=<site>` is the one-time repair for the days
  posted to separate encounters before this. By the same rule it moves the later
  encounter's charges, measure codes and the diagnoses the earlier one lacks onto the
  earlier encounter, points the Gifford lines there and deletes the emptied encounter
  (left in place it would keep the visit number and take the visit's late charges). It
  leaves a day alone, and counts why, when a charge of either encounter is billed, or the
  later one has more than the import wrote: a claim on record, a payment, adjustment,
  statement or billing note, another form, a linked document, order or issue, Misc
  Billing Options that differ from the earlier encounter's, or a referring or ordering
  provider a person changed. Without `--apply` it only counts, and the counts name no
  patient. `--apply` needs `--save=<file>`, which gets every row as it was before each
  merge, one JSON line per merge, to undo one by hand. `--pid=<pid>` limits it to one
  patient; `--list` adds each encounter's claim id and date. The `--list` output and the
  `--save` file stay on the server. Run it when nobody has those encounters open.
- **Accident claims:** a new encounter gets a Misc Billing Options form when the visit is
  an accident claim: `enc_workcomp` is `Y`, or there is an `enc_accident_date`, or the
  primary payer's insurance type is workers' compensation, automobile medical or liability.
  The form has one cause (Employment related for work comp, by the file or the payer; else
  Auto Accident for an auto payer; else Other Accident) and, when the file gives the date,
  box 15 "Accident" with it, so the 837P carries `CLM11` and `DTP*439`. The file has no
  state for an auto accident. An accident visit the file leaves incomplete (no accident
  date, or an auto accident, which never has its state) is held on Fees > Gifford Charges:
  **Post it** posts it with the cause set, and a person then adds the date or the state on
  the encounter's Misc Billing Options before the claim goes. An encounter that already
  exists is left as it is.
- **Prior authorization:** a new encounter also gets a Misc Billing Options form when the
  file gives an authorization number (`enc_auth_num`), with it in Prior Auth Number, so
  the 837P carries `REF*G1`. On an accident claim it goes on the same form as the cause.
  A number longer than the form's 20 characters is left off for a person to deal with.
  An encounter that already exists is left as it is. Gifford sends `ACT111` there for an
  exam Vermont's Act 111 takes prior approval off: that is not a number, so whoever the
  payer is the visit counts as having none (see Ordering provider below).
- **VA Community Care with no authorization:** a visit whose payer is mapped to the
  insurance company with payer ID `VACCN` and that has no authorization number (none in
  `enc_auth_num`, or one too long for the form, and none on the Misc Billing Options of the
  visit's encounter when it exists already) is billed to the insurance company with payer
  ID `12115` instead: that company goes on the patient's policy for the date of service,
  with the member id and subscriber the file gives. It is the practice's rule
  (`src/Post/VaCommunityCare.php`). When no active insurance company has payer ID `12115`
  the visit is held until one is added. With a number the visit is billed to VA Community
  Care as mapped.
- **Railroad Medicare stays:** Gifford registers railroad retirees as plain Medicare (the
  hospital's own claims go to the Medicare contractor either way), so Medicare denies our
  claim as the Railroad Retirement Board's. Once a person moves the patient's policy to the
  insurance company with payer ID `00882` (Palmetto GBA), a later visit Gifford sends as
  Medicare with the same member id (the MBI) posts under Railroad Medicare and the policy
  is left alone (`src/Post/RailroadMedicare.php`). A different member id starts a new
  policy as usual.
- **BCBSVT prior approval:** a charge whose code is on BCBSVT's prior approval list for
  outpatient imaging (CT, CTA, MRI, MRA, PET, SPECT, cardiac blood pool and gamma imaging;
  the list is in `src/Post/BcbsvtPriorApproval.php`, the same as the practice's check of its
  other hospital's charges, `pas002` in the cms repo) is held when the visit's primary
  payer is one of Gifford's BCBSVT mnemonics (they all start `BCBSVT`), the place of
  service is 22 (outpatient hospital) and the visit has no authorization number: none in
  `enc_auth_num` (or one too long for the form) and none on the Misc Billing Options of the
  encounter already posted. A member id that starts `FVT` (State of Vermont Total Choice
  Plan, no prior approval) is not checked, nor is a visit where BCBSVT is secondary. On
  Fees > Gifford Charges it reads "prior approval:". Vermont's Act 111 takes prior approval
  off what primary care orders, so when the referring provider is primary care **Post it**
  is all it takes. A charge Gifford sent `ACT111` for is not held (`BCBSVTADV` still is):
  it posts and the claim names the ordering provider. Otherwise ask Gifford for the number; **Post it** posts the charge
  without one and a person adds the number on the encounter's Misc Billing Options (add the
  form when the encounter has none) before the claim goes. The visit's other lines post
  meanwhile.
- **Medicare supplement sent as primary:** BCBSVT's Medicare supplement members have a
  member id starting `ZIBV`, and a supplement pays after Medicare. A visit whose primary
  policy has one is held ("supplement first:"), saying where Medicare is in the file. When
  the file sent Medicare too (an insurance company of type Medicare Part B), **Post it**
  posts the visit with Medicare as primary and the supplement in Medicare's place. When it
  did not, **Post it** posts it as sent, and a person adds Medicare ahead of it on the
  patient's insurance. Tell Gifford, so their registration is corrected.
- **Ordering provider (Act 111):** BCBSVT tells a claim Act 111 covers by the ordering
  provider on its service lines. So when a charge on the prior approval list posts for a
  visit with no authorization number and a BCBSVT primary payer other than `BCBSVTADV`
  (Medicare Advantage), the encounter's referring provider becomes its Ordering Provider
  too, unless it has one, and the 837P names it on each line (loop 2420E, `NM1*DK`). On an
  encounter shared by two visits, a charge of the other visit names its own referring
  provider there instead, as long as the encounter's ordering provider is still its
  referring provider (one a person chose stays on every line). This
  is whatever the place of service or the member's plan, as on the practice's claims for
  its other hospital (`npi5r037` in the cms repo). The file has no way to tell primary
  care from a specialist, so the claim names the provider either way.
- **Billing:** the visit's first two diagnoses (`enc_dx_codes`) the encounter does not have yet, then the
  charge, unbilled, so it is in the Billing Manager. A code priced on the site with
  modifier 26 (standard price level) is billed as code-26, Gifford's modifiers after it
  (`26:RT`); a code priced only without a modifier is billed bare. Fee = price x units;
  the line points to the visit's first two diagnoses, and only those two go on the
  encounter (the coders put two on a charge at most).

A line is **held**, with the reason in `gifford_charge_line.problems_json`, when the row
has problems, a payer mnemonic is not mapped, a payer's insurance company has no address
(street, city, state and zip; it posts by itself once the address is added under Admin >
Practice > Insurance Companies), the visit has a policy under one of Gifford's generic
payers that no one has chosen the patient's insurance company for yet (see Payers), the rendering NPI is not a provider on the
site, the visit's lines (or its posted encounter) disagree on place of service, the code
has no price, the visit has no encounter yet and `prov_ref_npi` is not a 10-digit NPI (no referring
provider for the claim; held until a person posts it anyway, then adds the provider on the
encounter, or skips it), Gifford sent `GZ` (expected denial, no ABN; held until a person releases or skips it), the line's accession was posted from an earlier file
as a different charge (a corrected re-send, held until a person releases or skips it), or
the patient already has the same code that day (posted from the same file, or from another
file on another accession, or posting in the same run) and the line has no `76`/`77` (a
possible repeat procedure, held until a person posts it with 76 or 77 or skips it), a BCBSVT
outpatient charge on the prior approval list has no authorization number (see BCBSVT prior
approval above), or the
line is an add-on code whose primary procedure isn't billed for the patient that day
(`77063` needs `77067`; `G0279` needs `77065` or `77066`; the obstetric ultrasound add-ons
need their first-gestation code; held until the parent posts, from this file or a later
one, or a person skips it). The same code on different body sites (`RT` and `LT`, two
fingers or toes, two eyelids or coronary branches) is two procedures, not a repeat; `50`
counts as both sides, and a line without a site modifier can't be told apart, so it is
still a possible repeat.
A line identical to a charge posted from an earlier file on the same accession (the file sent
again) is marked `duplicate`.

Posting needs Admin > Config > Gifford Charge Import > **Facility ID** (the service
facility where the studies are done, Gifford: the claim's service location, loop 2310C)
and **Billing Facility ID** (the reading practice); while either is 0, lines are staged
only. The rendering providers keep their own default facility (where they read).

**Hold These Codes** (same place) is a list of procedure codes, separated by commas, whose
charges are staged and held instead of posted: mammograms until the facility has its FDA
certification number, say, or a code Gifford's charge master maps wrongly. The visit's
other lines post meanwhile. A held charge shows on Fees > Gifford Charges with "on hold:";
it cannot be posted anyway from there, only skipped. It posts on the next run after its code
is taken off the list, or once its code is changed to one that is not on it.

**Service location on the 837P.** Commercial claims for a Gifford encounter send the
Facility ID facility (Gifford, where the image was done) as the service location, loop
2310C (BCBSVT's guidance). Medicare (claim filing code MA/MB) and Medicaid (MC) claims
leave 2310C out, so their service location is the billing provider, where the
radiologist reads. The check is on the payer the claim goes to, so a secondary claim
follows its own payer. Medicare Advantage plans are commercial here (their insurance
type is commercial). The module wraps the site's claim rules (e.g. the CMS ones) and
changes only this decision. Paper claims (box 32) are not affected.

**Referring provider on the 837P.** The claim names the encounter's referring provider
(loop 2310A). On an encounter shared by two visits of a day, a charge whose row in
Gifford's file has another `prov_ref_npi` names that provider on its own service line
(loop 2420F, `NM1*DN`), read from the address book by NPI, else from the file's name. A
quality measure code added beside a charge is not in Gifford's file and carries the
claim's. This needs the claim rules' `lineReferringProvider` and `lineOrderingProvider`
hooks (`src/Billing/X12/Claim837PRules.php`), which the stock rules leave unused.

## NCCI edits and modifier 59

`bin/console gifford:cci-import --site=<site> --file=<path>` loads the billing system's
unloaded CCIFILE into `gifford_cci_edit`, replacing what was there (`--dry-run` reads
and counts only). Each line is the column 1 code, the column 2 code and the modifier
indicator, 11 characters with nothing between them. Until the table is loaded nothing
is checked.

When a line posts, its code is looked up against the patient's other codes for that day
(pending in any visit, or posted and still billed), as the billing system's `cci005`
did:

- **Indicator 1:** the column 2 line is held on Fees > Gifford Charges ("NCCI pair:")
  for a person to say whether the two were distinct services, which the reports show and
  the file does not: an MRCP and an abdomen MRI in one session are one exam, a pelvis
  film beside a hip code that includes the pelvis is none. **Post with 59** posts it with
  `59` after its other modifiers (`26:RT:59`); **Skip** leaves it off. The column 1 line
  posts meanwhile. A column 2 line Gifford sent with `59`, `XE`, `XS`, `XP` or `XU` is
  not held and keeps its own modifier. If the column 2 code was posted earlier without
  one, the new line is held until `59` is added to that charge in the fee sheet, or a
  person posts or skips it. (Until 2026-12 the column 2 code got `59` by itself, as the
  billing system's `cci005` did.)
- **Indicator 0:** the column 2 line is held (the pair is not billed together); the
  column 1 line posts, unless the column 2 code is already posted, which holds it too.
  **Post it** posts a held line as it is.
- **Indicator 9:** the edit was deleted; nothing happens.

## Diagnoses from the report (Fees > Gifford Diagnoses)

On by default (**Code Diagnoses From the Report**, Admin > Config > Gifford Charge Import):
each charge posts with its own accession's diagnoses, coded from the radiologist's report,
finding first, and is held until they are settled. A line Gifford sent with no diagnosis is
then no longer a problem. Off: charges post with the first two diagnoses Gifford sent for
the visit.

- A suggestion read from the report is loaded per accession with
  `bin/console gifford:dx-import --site=2400 --run=<run>.json --lists=gifford-dx-lists.json`
  (`--dry-run` to count without writing). The run is the pair of files `dx_compare.php`
  writes (cms repo); they hold patient data and stay on the server. Stage the charge file
  first. The command prints counts only.
- The suggestion posts without a coder when its first code is high confidence, every
  code is valid for coding on the site and it passes the coders' workbook checks (first
  code not on the cannot-be-primary list; not unspecified when Medicaid is primary; a code
  on the Medicare list for the exam when Medicare or Medicare Advantage is primary). It no
  longer has to agree with a code Gifford sent.
- The first two codes Gifford sent post instead, also without a coder, on a film taken
  during surgery (location `GMC.OR`: Gifford's is the surgical diagnosis) and when there
  is no suggestion in the run or its first code is not high confidence, if they pass the
  same checks (`Dx\DxRule`).
- A screening mammogram (every code on the accession is 77067 or its 3-D add-on 77063)
  is coded from the exam, with no report read and no coder: Z12.31, then the first other
  valid code Gifford sent (a family history, say). The practice's own coding screen has
  always auto-coded these. `gifford:dx-import` leaves them that way.
- A screening call back is coded from the exam too: a diagnostic mammogram (77065, 77066,
  with or without G0279, 77061 or 77062) or a breast ultrasound (76641, 76642) on a
  patient whose last screening mammogram in the 90 days before, the same day included,
  was read as BI-RADS 0. The category is read from the screening's report as Gifford sent
  it (`Dx\BiRads`). It posts with R92.8, then the first other valid code Gifford sent
  that is not Z12.31; the procedure code and the side stay as Gifford sent them. Vermont's
  payers cover the call back as part of the screening, at no cost to the patient, only
  with an abnormal-mammogram diagnosis first (Blue Cross VT provider handbook, section
  6.7D; 8 V.S.A. § 4100a). A call back whose suggestion had already been agreed is
  changed to this at the next run while its lines are not posted; one a coder confirmed
  is left alone. Not seen: a screening done somewhere else.
- Every other accession waits on Fees > Gifford Diagnoses, where the coder sees the report,
  Gifford's indication and codes, the suggestion and why it waits, and saves up to two
  codes in claim order. An accession with no suggestion loaded can be coded there too.
  A **Same as** button fills in what another accession of the patient's that day posts
  with (not a screening mammogram's or a call back's).
  Accessions nothing else holds are listed first. The page counts how often the coders kept
  the suggestion, kept its first code, or changed it.

Go-live needs the module's `table.sql` run again (table `gifford_dx`) and the site's
ICD-10 code set loaded: a code is valid when it is active and valid for coding there.

## The coders' lists (Fees > Gifford Dx Lists)

The checks above and the model's prompt read the coders' lists: one list for each exam
Medicare limits by diagnosis (the CPT codes it is for, the diagnoses that support the exam
as single codes and ranges, and the coders' notes, which go to the model with every report
of that exam), VT Medicaid's cannot-be-primary and unspecified codes, and the coders'
quick-pick list. They started as the coders' workbook (`RadiologyDiags.ods`, turned into
`gifford-dx-lists.json` by `gifford-dx-lists.py`) and are kept in the site's database
(`gifford_dx_exam`, `gifford_dx_exam_code`, `gifford_dx_exam_note`, `gifford_dx_list_part`;
needs the module's `table.sql` run again).

- **Load once:** `bin/console gifford:dx-lists-import --site=<site> --lists=<gifford-dx-lists.json>`.
  A later run replaces VT Medicaid's two lists and the quick-pick list with the file's (how a
  new Medicaid list comes in) and leaves the exam lists alone; `--replace-exams` replaces
  them too, losing what was edited on the page.
- **Edit:** on Fees > Gifford Dx Lists a biller or coder adds an exam with its CPT codes
  (a CPT code belongs to one exam), adds diagnoses (codes separated by blanks or commas, a
  range as `E24.2 - E24.4`; a single code has to be valid for billing in the site's ICD-10
  set) or removes them, and adds or removes notes. When Medicare denies a diagnosis for an
  exam under an LCD or NCD, this is where it is taken off the list, or the exam gets a
  list and a note.
- **Rules:** a diagnosis can support only some of the exam's CPT codes ("only for CPT";
  the J-K Medicare article A56787 pays C77.3, D36.0 and K40.00-K40.91 for 76882 and not 76881), and
  an exam can require codes besides a supporting one: every one of some, at least one of
  others (the AAA screen, 76706: Z13.6, and a tobacco code or Z84.89). A Medicare,
  Railroad Medicare or Medicare Advantage charge that misses a rule waits for a coder on
  Fees > Gifford Diagnoses, with what it misses. An exam marked "Medicare pays it once per
  patient" holds a Medicare patient's second one, on another day, on Fees > Gifford
  Charges ("once per patient:"); **Post it** posts it anyway. These replace the workbook's
  asterisk: the import turns an asterisk whose note says the codes "are only payable for
  CPT code NNNNN" into that limit and counts the others for a person to set.
- **Use:** `gifford:dx-import` checks a run against the site's lists as they are (`--lists`
  takes a file instead). The suggestion runs read a file, for the notes and the quick
  picks: `bin/console gifford:dx-lists-export --site=<site>` prints it with the lists as
  they are now (nothing else goes to standard output). On whiterocks
  `sudo bash cms-2400-gifford-dx-lists.sh` writes it to `~/gifford-dx-lists.json` for
  `dx_compare.php --lists`, and with `RRI=1` to `/home/rri/gifford-dx-lists.json` for the
  Rutland autocode. Run it before a run.

## Measure answers from the report (Fees > Quality Measures)

A charge that carries a quality measure (QMM26, 364, 405, 406) is held until its questions
are answered. The answers can be read from the reports first:

    bin/console gifford:measure-import --site=2400 --run=<run>.json

(`--dry-run` to count without writing). The run is the pair of files `measure_compare.php`
writes (cms repo); they hold patient data and stay on the server. Stage the charge file
first. The command prints counts only and can be run again with a later run.

- A "no finding" the reading was sure of (answer 0, high confidence) answers its question
  by itself. A line posts without a coder when every one of its measures is answered that
  way: nothing goes to the registry for 364, and 405 and 406 put their "no lesion" and "no
  nodule" G-codes on the claim, as when a coder answers 0.
- Every other answer (a finding of any kind, or one the reading was less than sure of) is
  shown under its question on Fees > Quality Measures with the words of the report it rests
  on, and the coder answers. QMM26 has no "no finding" answer, so it always goes to a coder.
- An answer a coder gave, and a released line, are never changed.
- The page counts the questions answered from the report alone, by a coder, and released.

Needs the module's `table.sql` run again (table `gifford_measure_suggestion`).

## Review page (Fees > Gifford Charges)

For users with Accounting > Billing (write):

- **Unmapped payers:** each payer mnemonic on held lines with no insurance company,
  with Gifford's name, how many lines it holds and when it was first seen. Map it to an
  existing company, or create it: Gifford's name, an insurance type and the address, which
  is filled in with the one Gifford sends for that payer, plus a payer ID and an X12
  partner unless it is billed on paper. A company cannot be created without an address.
  Its lines post on the next run.
- **Generic payers:** a held line of a visit with a policy under GENCOMM, GENWORKCOM,
  GENMCD or GENMCRADV has a list of the site's insurance companies beside it. **Use this
  insurance** bills that policy to the company chosen, for this visit and for the patient's
  later visits with the same member id (see Payers).
- **Held lines:** file, line, patient, MRN, visit, date, code, accession and why each is
  held. **Skip** marks a line never to be posted; **Post it** releases a line held as a
  corrected re-send so it posts on the next run (fix or void the earlier charge in the
  encounter's fee sheet as needed); **Post with 76** / **Post with 77** releases a possible
  repeat procedure, which then posts with that modifier after the others (`26:76`);
  **Post it** also releases a line an NCCI edit holds, an accident claim held for its
  accident date or state, and a BCBSVT charge held for its prior approval (add the date,
  state or authorization number on the encounter's Misc Billing Options afterwards);
  **Post with GZ** releases a line Gifford sent with `GZ` (it expected a denial as not
  medically necessary, with no ABN), which then posts with the `GZ` kept (`26:GZ`).
- **Change a charge code:** for a charge not yet posted whose report is for another exam
  than Gifford charged (a venous duplex sent as 93926, the arterial code, posts as
  93971). Give the accession, the code on the charge now and the code to post; every
  waiting line of the accession with that code changes. The new code must be an active
  code of the same type on the site. The row keeps the code Gifford sent
  (`gifford_charge_line.changed_code` holds the new one), Fees > Gifford Diagnoses shows
  `93971-LT (sent as 93926)`, and changing back to the sent code undoes it. Gifford
  sending the charge again, as it was or corrected, is a duplicate of the posted one.
  The same action is on each accession of Fees > Gifford Diagnoses: change the code,
  then check the diagnoses against the new exam and Save. A posted charge is changed in
  the encounter's fee sheet instead. Needs the module's `table.sql` run again (column
  `changed_code`).
- **Post ready lines now** runs posting without waiting for the hour.

## The report of a posted charge (on the encounter)

A report is kept with its charge line and nowhere else in the chart. Once the charge has
posted, the encounter page shows it above the visit summary (for users with Accounting >
Billing, on an encounter posted from a Gifford file that sent a report): a line per
accession, `Radiology Report: Accession 123456 (71046); Radiologist: Reader, Rae;
Referring Provider: Sender, Sue`, which opens to the report with its status, signed time
and the radiologist Gifford named. The encounter itself names one provider and one
referring provider, so on an encounter shared by two visits of a day this line is where
each exam's own shows. When a later file sent the
accession again with a changed report (an addendum), each version is shown, oldest
first.

**Print Radiology Report** under them opens `public/report.php` in a new window: for
each accession, the patient, date of birth, medical record number, claim ID
(pid-encounter, as the Billing Manager shows it), date of service, accession, procedure
codes as posted, the radiologist, the referring provider and the report, one accession to
a page when printed.
**Print** there sends it to the printer or to a PDF, for a payer that asks for the
report (an accident or work comp claim).

## Setting it up on a site

1. Modules > Manage Modules: register, install and enable **Gifford Charge Import**.
   Installing creates the two tables and the background service; enabling switches
   the service on.
2. Admin > Config > Gifford Charge Import > **Charge File Directory**: the directory
   as the server (the container) sees it; **Facility ID** and **Billing Facility ID**
   (Posting). The import must be able to read it and
   create `processed/` and `failed/` inside it.
3. The site's background services cron runs the service (contrib/cms/docker
   README, "Background services"). To run it by hand:

       docker compose exec -T -u apache openemr php /var/www/localhost/htdocs/openemr/bin/console background:services run --name=Gifford_Charge_Import --force --site=2400

A run started by name prints a warning for a file it could not read. In the cron's
"run all due" mode services run in a child process whose output is not kept, so look
for failed files in `gifford_charge_batch` (`status = 'failed'`, `failure`).

## Payers

Each Gifford payer mnemonic (`ins1_mnemonic` ...) is billed to one of the site's
insurance companies; `gifford_payer_map` holds which. The companies are created from
the payer crosswalk CSV (one row per mnemonic; `SP`, self pay, is not a payer):

| Column | Use |
|---|---|
| `gifford_mnemonic`, `gifford_name` | the map key, and the company's name |
| `electronic` | `Y`: payer ID, X12 partner and address are set; `N`: paper, name only |
| `payer_id_to_use` | the company's payer ID (electronic only) |
| `x12_partner` | starts with the partner id, e.g. `111462 Optum iEDI` (electronic only) |
| `ins_type_code` | the insurance type (2 Medicare B, 3 Medicaid, 6 BCBS, 17 commercial, ...) |
| `street`, `city`, `state`, `zip` | the address (electronic only; zip 5 or 9 digits) |

A header is matched up to its first ` (`, so columns may carry a description; other
columns are ignored. Every bad row is listed and nothing is written. The X12 partners
and insurance types the file names must exist on the site.

    docker compose cp payer-crosswalk.csv openemr:/tmp/payer-crosswalk.csv
    docker compose exec -T -u apache openemr php /var/www/localhost/htdocs/openemr/bin/console gifford:payer-import --site=2400 --file=/tmp/payer-crosswalk.csv --dry-run

then again without `--dry-run`. A mnemonic already mapped is left alone, so billers'
changes to a company are kept, and running it again only adds new mnemonics. A mapped
company that was deleted is created again. A paper payer from the crosswalk has a name
only: its charges are held until someone gives the company an address.

**Generic payers.** GENCOMM, GENWORKCOM, GENMCD and GENMCRADV are Gifford's catch-alls: the
file sends the mnemonic and a member id, never the real payer's name or address, so no
claim can be built from one, whatever company the mnemonic is mapped to. A visit with such
a policy is held until a biller or coder chooses the patient's insurance company for it on
Fees > Gifford Charges. The choice is kept by patient (MRN), mnemonic and member id
(`gifford_patient_payer`) and the policy posts under the company chosen; the patient's
later visits with that policy post by themselves. GENBCBS is not one of these: it is
billed to the local Blue plan. Needs the module's `table.sql` run again (table
`gifford_patient_payer`).
