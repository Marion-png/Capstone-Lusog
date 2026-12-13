# LUSOG — ISO/IEC 25010 Evaluation: Objective Measures

**Responds to:** Mr. Cris John David Manero's comment: *"The ISO/IEC 25010 evaluation is perception-based only. Characteristics such as security, reliability, and performance efficiency should also be measured objectively, not only through end-users' ratings. Research the sub-characteristics of each characteristic and determine how each can be measured."*
**Prepared:** 1 December 2026 · **Baseline measured:** 1 December 2026, against the deployed system (`sigla-web.up.railway.app`) and its Railway database

---

## 1. Approach

The end-user survey stays. It is the right instrument for how people *perceive* the system. Every sub-characteristic now also gets at least one **objective measure**: a count or a time taken from the system itself, from its tests, or from its hosting platform. No measure in this plan depends on anybody's opinion.

- **Quality model:** ISO/IEC 25010:2011, with 8 characteristics and 31 sub-characteristics. Section 6 maps it to the 2023 revision in case the manuscript cites that one.
- **Measures:** ISO/IEC 25023:2016, *Measurement of system and software product quality*. This is the SQuaRE standard that defines a quality measure for each 25010 sub-characteristic. ISO reviewed and confirmed it in 2022, so the 2016 edition is still current. A revision (ISO/IEC DIS 25023:2026) is at draft stage. Each measure below gives its 25023 identifier, such as `PTb-1-G`. In that scheme, `-G` marks a generic measure and `-S` a special-purpose one.
  > The identifiers and names were written without access to the full text of the standard. Before the manuscript cites them, check them against the team's licensed copy.
- **Form of every measure:** most are a ratio **X = A / B**, between 0 and 1 where higher is better unless the table says otherwise, or a time in milliseconds or seconds. Each one is compared with a **target** to give *met* or *not met*.
- **Targets** in this plan are proposals. The team should confirm them with the adviser before the evaluation runs.

### Instruments

| Instrument | What it measures | How to run it |
|---|---|---|
| **Automated test suite** (PHPUnit; 2,428 tests on 1 Dec 2026) | Functional correctness, access control, encryption, audit integrity, fault handling, query budgets | `composer run test` (in-memory database; never touches Railway) |
| **`php artisan quality:measure`** (added for this evaluation) | From the live database: the VLM's correctness, data encryption correctness, audit trail integrity / attribution / retention, password storage | Read-only, reports totals only; `--json=<file>` keeps the results |
| **`php artisan quality:probe`** (added for this evaluation) | Response time (mean, median, p95, max), throughput and failures of the running site, signed in or not, with *n* simultaneous users | See §4.2 |
| **`php artisan audit:verify`** | Re-checks every audit entry's HMAC seal | Read-only |
| **Railway observability** | CPU and memory use, HTTP 5xx rate, deployment history | Railway dashboard, or its metrics API |
| **Uptime workflow** (`.github/workflows/uptime.yml`) + **`php artisan quality:uptime`** | Availability, outages, mean down time | GitHub checks `/up` (Laravel's health route) every 5 minutes once the workflow is on `main`; the command counts the checks (§4.3) |
| **`composer audit`, `npm audit --omit=dev`** | Known vulnerabilities in dependencies | Command line |
| **`./vendor/bin/pint --test`** | Conformity to the coding rules | Command line |
| **Labelled consent-form set** + **`php artisan quality:vlm-benchmark`** | The VLM's accuracy against an answer key written before reading | §5; template in `docs/vlm-benchmark/answers.example.json` |
| **`php artisan quality:functional`** (added 8 Dec 2026) | FCp-1-G and FAp-1-G per role: each case in `docs/test-cases.md` counts as working only when every test `tests/functional-cases.php` names for it passes | Runs those tests on the in-memory database, or reads a JUnit file from a full run (`php artisan quality:functional <junit.xml>`) |
| **`UserErrorProtectionTest`** (added 8 Dec 2026) | UEp-1-G: every input of every form of every role, sent each mistake a user can make | `php artisan test --group=quality` (about 10 minutes; left out of the default suite) |
| **`CoexistenceTest`** (added 8 Dec 2026) | CCo-1-G: the session cookie, framing and posting rules, and the live refresh's share of the connection | Part of `composer run test` |
| **`scripts/quality/viewport-check.cjs`** (rewritten 8 Dec 2026) | PAd-1-G: 16 pages at phone (360 px), tablet (768 px) and desktop (1,366 px) width in Chrome and Edge: each must load, fit, and be navigable (the side menu opened, every link on screen, closed again) | Playwright; usage at the top of the script |
| **`scripts/quality/browser-engines-check.cjs`** (added 8 Dec 2026) | PAd-2-G: 13 pages in Chrome, Edge, Firefox's engine, Chrome as an Android phone and Safari's engine as an iPhone | Playwright; usage at the top of the script |
| **Task-based usability test** (to run with the survey) | Task completion rate, time on task, errors, first-click success, learning curve | `docs/usability-test.md`, run by real users; scored by `php artisan quality:usability <sheet>` |
| **Lighthouse** (accessibility category) | Accessibility (WCAG 2.1 AA) | `npx lighthouse <url> --only-categories=accessibility`, or Chrome DevTools → Lighthouse |

---

## 2. Measures by characteristic

Under **Baseline**, a value is what was measured on 1 December 2026, unless it is marked 8 Dec 2026 (§3a). "—" means the instrument still has to be run.

### 2.1 Functional suitability

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Functional completeness | FCp-1-G Functional coverage | X = 1 − A/B; A = specified functions missing, B = functions specified | B = the test cases in `docs/test-cases.md` (one per required function, by role). A = cases with no working function. `php artisan quality:functional` | 1.00 | 8 Dec 2026: **143 / 143 = 1.00** (§3a) |
| Functional correctness | FCr-1-G Functional correctness | X = 1 − A/B; A = functions giving an incorrect result, B = functions considered | (1) The automated suite: A = failing tests, B = tests. (2) The test cases above, executed by hand. (3) **The consent-form VLM**, two ways: the live review log (`quality:measure`) and the labelled set (`quality:vlm-benchmark`, §5) | (1) 1.00 (2) 1.00 (3) see §5 | (1) **2,428 / 2,428 = 1.00** (3) live: 11 / 11 values kept (1 form, too few to conclude) |
| Functional appropriateness | FAp-1-G Functional appropriateness of usage objective | X = 1 − A/B; A = functions missing or incorrect for a user's objective, B = functions that objective needs | For each role, list the tasks its users must do (the role sections of `docs/test-cases.md`). In the task-based test, count the tasks a user could not finish without a workaround | ≥ 0.95 per role | 8 Dec 2026, automated: **1.00 for each of the 8 roles** (§3a); users: — |

### 2.2 Performance efficiency

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Time behaviour | PTb-1-G Mean response time | X = Σ(response time) / n | `quality:probe`: each page requested *n* times; time from first byte sent to last byte received, as the user waits | Page mean ≤ 1,000 ms | Sign-in page **381 ms** (n = 30). Signed in as School Nurse (n = 20 each): dashboard **1,076**, Health Records **1,484**, consultation log **1,168**, medicine inventory **949 ms**. **Met on 2 of 5 pages**. 8 Dec 2026, after the deploy (§3a): sign-in **289**, dashboard **479**, Health Records **670**, consultation log **530**, medicine inventory **456 ms**: **met on 5 of 5** |
| | PTb-2-G Response time adequacy | X = A / B; A = mean response time, B = target response time (≤ 1 is adequate) | Mean from the probe ÷ the target | ≤ 1.0 | Sign-in 0.38; dashboard 1.08, Health Records 1.48, consultation log 1.17, medicine inventory 0.95. 8 Dec: 0.29; 0.48, 0.67, 0.53, 0.46 |
| | — p95 response time (supplementary) | 95th percentile of the same samples | `quality:probe` | ≤ 3,000 ms | Sign-in 744; dashboard 1,854, Health Records 2,283, consultation log 2,165, medicine inventory 1,721 ms. **Met on 5 of 5**. 8 Dec: sign-in 320; dashboard 531, Health Records 720, consultation log 581, medicine inventory 505 ms |
| | PTb-3-G Mean turnaround time | X = Σ(completion time) / n, for jobs that take long | Time from *Read the answer from the photo* to the reading on screen; time to generate each export (SF8, SBFP forms, MLAT). Use a stopwatch or the browser's Network tab, n ≥ 10 each | Photo reading ≤ 60 s; export ≤ 10 s | — |
| | PTb-5-G Mean throughput | X = completed requests / time | `quality:probe` with `--concurrency` | ≥ 5 req/s at 10 users | 8 Dec 2026, after the deploy: sign-in page **25.1 req/s at 10 users**, 75.1 at 40 (§3a); nurse dashboard **18.1 req/s at 10 users**, 30.5 at 20, 45.9 at 40: **met**. 1 Dec: sign-in page 7.0 req/s at 10 users, 20.8 at 40. Nurse dashboard: **3.1 req/s at 10 users** (not met), 5.0 at 20, 5.6 at 40 |
| | — Database round trips per page (supplementary) | Queries per page, fixed whatever the list length | `DashboardQueryBudgetTest` (16 tests), `AdviserDashboardQueryBudgetTest` (4) | All within budget | **20 / 20 pass** |
| Resource utilization | PRu-1-G Mean processor utilization | X = Σ(CPU used) / (CPU available × n samples) | Railway metrics for `lusog-web`, over the evaluation period and during the load test | ≤ 0.70 at peak | 7 days: mean **0.00003 of 8 vCPU** (idle). 8 Dec, at the peak of the 40-user signed-in run: **0.34 of 8 vCPU (0.04)** |
| | PRu-2-G Mean memory utilization | X = Σ(memory used) / (memory available × n) | Railway metrics | ≤ 0.70 at peak | 7 days: mean **0.116 GB**, max 0.194 GB of 8 GB (**0.014 / 0.024**). 8 Dec, at the peak of the 40-user run: 0.25 GB (**0.03**) |
| Capacity | PCa-2-G User access capacity | Largest number of simultaneous users served with no failure and within the response-time target | `quality:probe --concurrency` raised step by step (1, 5, 10, 20, 40) on a signed-in page, until p95 > 3,000 ms or a request fails | ≥ the school's clinic and adviser staff signed in at once (count them, e.g. 40) | Sign-in page: **≥ 40 users** (0 failures in 730 requests, p95 never over 1.7 s). Nurse dashboard: **0 failures at any level up to 40 users**, but p95 is 3,087 ms at 10 users, 3,917 at 20 and 10,829 at 40, so **fewer than 10 users** are served within the 3-second target. 8 Dec 2026, after the deploy: nurse dashboard **≥ 40 users**, 0 failures in 290 requests, p95 551 ms at 10, 642 at 20 and **823 ms at 40**: **met** |
| | PCa-1-G Transaction processing capacity | Most transactions per unit time within the target | As above, counting completed requests per second at the highest level that still met the target | — | Sign-in page ≥ 20.8 req/s; nurse dashboard ≈ 3 req/s. 8 Dec: sign-in 75.1, nurse dashboard 45.9 req/s at 40 users |

### 2.3 Compatibility

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Co-existence | CCo-1-G Co-existence with other products | X = A / B; A = products the system runs beside with no constraint or failure, B = products it must run beside | B = what the staff run at the same time on the same computer and connection: the browsers in use, Excel or Google Sheets (opening exports), LIS / DepEd systems in other tabs. A = those where a fixed set of test cases still passes with them open | 1.00 | 8 Dec 2026: **4 / 4 = 1.00** automated (`CoexistenceTest` and the export tests, §3a); exports opened by hand in each spreadsheet program: — |
| Interoperability | CIn-1-G Data formats exchangeability | X = A / B; A = data formats exchanged correctly, B = formats to be exchanged | B: exports (.xlsx SF8 / SBFP forms / MLAT / class masterlist, PDF narrative) and imports (class-list .xlsx, attendance sheets, JPG/PNG photos). A: (1) automated: `SbfpFormDownloadTest` 14, `MlatExportTest` 16, `SchoolHeadReportExportTest` 10, `ClassMasterlistDownloadTest` 8, `AdviserStudentImportTest` 23, `FeedingAttendanceImportTest` 17; (2) by hand: each exported file opened in Excel, LibreOffice and Google Sheets with no repair prompt | 1.00 | (1) **88 / 88 tests pass**; (2) — |
| | CIn-2-G Data exchange protocol sufficiency | X = A / B; A = exchange protocols supported, B = protocols required | External interfaces: RxNorm (allergy check), Gemini (photo readers), the public-holiday API (school calendar). A = those that work, and fail safely when the service is down | 1.00 | 3 / 3 integrated, each stubbed in tests |

### 2.4 Usability

The survey stays the main instrument here, because these sub-characteristics are about people. The objective measures come from a **task-based test**. Give 5 or more users per role the role's tasks from `docs/test-cases.md`, without help, and record for each task: completed or not, time taken, and errors made. `docs/usability-test.md` sets out the tasks, the results sheet and the scoring (`php artisan quality:usability`).

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Appropriateness recognizability | UAp-1-G Description completeness | X = A / B; A = usage scenarios described in the user documentation, B = usage scenarios | The scenarios are the test cases per role; A = those the user guide or orientation material covers | ≥ 0.90 | — |
| | (supplementary) First-click success | Users whose first click for a task is the right tab ÷ users | Task-based test | ≥ 0.80 | — |
| Learnability | ULe-1-G User guidance completeness | X = A / B; A = functions explained in guidance, B = functions | As UAp-1-G, per function | ≥ 0.90 | — |
| | (supplementary) Learning curve | Time on task, 2nd attempt ÷ 1st attempt | Task-based test, the same task twice | ≤ 0.70 | — |
| Operability | UOp-1-G Operational consistency | X = 1 − A/B; A = tasks done inconsistently with similar tasks elsewhere, B = tasks | Review: the same action (search, open a learner, upload, export) works the same way on every role's pages | ≥ 0.95 | — |
| | (supplementary) Task completion rate · time on task | Completed ÷ attempted; mean seconds per task | Task-based test | ≥ 0.90 · per task | — |
| User error protection | UEp-1-G Avoidance of user operation error | X = A / B; A = user inputs protected from causing a malfunction, B = inputs that could be | Inventory of each form's inputs: server-side validation, plausibility checks (`MeasurementPlausibilityTest`), a confirmation step before an irreversible write (e.g. the consent *Confirm Upload*). `UserErrorProtectionTest` sends every input of every role's forms each user mistake (§3a) | ≥ 0.95 | 8 Dec 2026: **746 / 746 = 1.00** (129 forms, 8 roles; 48 inputs fixed that day) |
| | UEp-3-S User error recoverability | X = A / B; A = user errors the system can recover from, B = user errors tested | Test cases that make a mistake on purpose (wrong learner, wrong file, Back from a confirmation) and check it can be undone | ≥ 0.90 | — |
| User interface aesthetics | UIn-1-S Appearance aesthetics of user interfaces | User rating | **Perception only**: kept in the survey | Survey mean ≥ 4.0 / 5 | — |
| Accessibility | UAc-1-G Accessibility for users with disabilities | X = A / B; A = functions usable by users with a given disability, B = functions | Lighthouse accessibility score and axe violations on each role's main pages; WCAG 2.1 AA contrast; keyboard-only run of the test cases | Lighthouse 100; 0 contrast failures | **9 / 9 pages score 100** in production: the 4 public pages (sign-in, account request, terms, admin sign-in) and 5 School Nurse pages (dashboard, Health Records, consultation log, medicine inventory, consent list). At first they scored 93–98. Fixes, 1 Dec 2026: muted text `--lg-ink-soft` `#6B7C72` → `#617168` (4.34 → 5.07:1) everywhere; the legacy green `--g700` `#1F8A4C` → `#1B7842` (4.37 → 5.51:1 on white); the admin page's gold label (2.2 → 4.6:1); one heading out of order on Health Records. Other roles' pages: — |
| | UAc-2-S Supported languages adequacy | X = A / B; A = languages supported, B = languages needed | English interface; consent letter in Cebuano as printed | 1.00 | 2 / 2 |

### 2.5 Reliability

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Maturity | RMa-1-G Fault correction | X = A / B; A = faults corrected, B = faults detected | The testers' reports (November 2026): items fixed ÷ items reported. Each fix carries a regression test (`TesterReportNovemberTest`) | ≥ 0.95 before final defense | — (count the reports) |
| | RMa-2-G Mean time between failures (MTBF) | X = operation time ÷ number of failures | Failures = HTTP 5xx responses and crashed deployments (Railway), over the evaluation period | ≥ 720 h (one per month at most) | 7 days: 0 failures; 0 of the last 30 deployments crashed |
| | RMa-3-G Failure rate | X = failures ÷ requests | Railway HTTP error rate (5xx ÷ requests) | ≤ 0.001 | 7 days: **0 / 11** (traffic too low to conclude) |
| | RMa-4-S Test coverage | X = A / B; A = test cases executed, B = test cases required | Automated: tests run ÷ tests in the suite. Manual: test cases executed ÷ cases in `docs/test-cases.md`. Line coverage needs a coverage driver (`pcov` or Xdebug, not installed) | 1.00 executed; line coverage ≥ 0.80 | Automated **2,428 / 2,428**; manual —; line —|
| Availability | RAv-1-G System availability | X = A / B; A = time the system was up, B = time it was scheduled to be up | The Uptime workflow checks `https://sigla-web.up.railway.app/up` every 5 minutes for the evaluation period (≥ 30 days); `quality:uptime` gives passed checks ÷ checks | ≥ 0.995 | Interim, 2–8 Dec 2026: **15 / 15 checks = 1.00**; 8–9 Dec, every 5 minutes: **283 / 283 = 1.00**; Railway **644 / 644** requests answered, 0 server errors (7 days). Final figure after 30 days of the 5-minute chain (§3a, §4.3) |
| | RAv-2-G Mean down time | X = total down time ÷ number of outages | `quality:uptime`: failed checks within two intervals of each other are one outage, each failed check counted as one 5-minute interval | ≤ 15 min | Interim (2–9 Dec): **0 outages**, so 0 min down |
| Fault tolerance | RFt-1-G Failure avoidance | X = A / B; A = fault patterns the system survives without a failure, B = fault patterns tested | Automated fault-injection tests: one Gemini reading fails and the other stands, flagged for review (`ConsentReadingCrossCheckTest` 20); both fail and the adviser fills the form by hand (`ConsentFormScanTest` 109); RxNorm down and the dispense continues, retried later (`RxNormAllergyCheckTest`); a table not yet migrated and the page falls back; a session expired or missing its school and the user is signed out (`InstitutionScopeTest`, `SessionLifecycleTest`) | 1.00 | All pass (part of the 2,428) |
| | RFt-3-S Mean fault notification time | Mean time from a fault to someone being told | Uptime monitor alert delay; Railway deploy-failure e-mail | ≤ 10 min | — |
| Recoverability | RRe-1-G Mean recovery time | X = Σ(time to recover) / n | (1) A failed deployment: Railway keeps the previous one serving, so recovery time is 0. (2) A bad deployment: time to roll back in Railway. (3) Database: time to restore a Railway backup into a copy and verify it (a drill, never against production) | (2) ≤ 5 min (3) ≤ 60 min | (1) The 3 failed builds of 30 Nov caused **no down time**; latest deploy live in 48 s. (2), (3): — |
| | RRe-2-S Backup data completeness | X = A / B; A = data items backed up, B = data items to back up | Railway Postgres backups (enabled, frequency), plus the files under encrypted storage. Restore drill: rows and files restored ÷ rows and files at backup time | 1.00 | — (confirm backups are on) |

### 2.6 Security

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Confidentiality | SCo-1-G Access controllability | X = A / B; A = attempts to reach data or functions a user is not entitled to that are refused, B = such attempts made | Automated attempts with real sessions for every role: `RoleBoundaryTest` 29, `SchoolHeadRoleTest` 39, `SchoolSeparationCrawlTest` 24, `MultiSchoolSeparationTest` 6, `SchoolSealSeparationTest` 53, `AdviserClassScopeTest` 7, `InstitutionScopeTest` 7, `SecurityTestCasesTest` 7 | 1.00 | **172 / 172 refused correctly** |
| | SCo-2-G Data encryption correctness | X = A / B; A = data items correctly encrypted, B = data items that must be | `quality:measure`: every stored value in all 157 encrypted columns is decrypted, and its MAC checked, with the deployed key | Personal data 1.00; plaintext 0 | **Personal-data tables 2,774 / 2,774 = 1.00**; plaintext **0**. Audit-trail details 2,912 / 2,964: 52 entries (7 Sep–5 Oct 2026) were written under an earlier APP_KEY and cannot be opened. They are lost, not exposed, and none has occurred since |
| | SCo-3-S Strength of cryptographic algorithms | X = 1 − A/B; A = broken or risky algorithms in use, B = algorithms in use | Configuration review: AES-256-CBC + HMAC-SHA256 for data at rest, bcrypt for passwords, HMAC-SHA256 seals on the audit trail, TLS at the Railway edge (grade it with the SSL Labs server test) | 1.00; SSL Labs ≥ A | 4 / 4 current algorithms; SSL Labs — |
| Integrity | SIn-1-G Data integrity | X = 1 − A/B; A = data items altered without authorisation, B = data items checked | Audit trail: each entry's HMAC seal recomputed (`quality:measure`, `audit:verify`). Encrypted data: MAC checked on every read | 1.00 | **10,162 / 10,162 sealed entries unaltered**; 1,336 more were written before sealing began |
| | SIn-2-G Internal data corruption prevention | X = A / B; A = corruption-prevention methods implemented, B = methods required | Checklist: CSRF tokens, server-side validation, MAC on ciphertext, database triggers refusing UPDATE/DELETE on the audit trail (`AuditLogImmutabilityTest` 7), records never overwritten across school years | 1.00 | 5 / 5 |
| | SIn-3-S Buffer overflow prevention → injection prevention | X = A / B; A = inputs proven safe against injection, B = inputs tested | PHP manages memory, so this is read as injection: `PenetrationTest` 16 (SQL injection, XSS, escaping), and an **OWASP ZAP baseline scan** of the deployed site (count High / Medium alerts) | 1.00; 0 High, 0 Medium | `PenetrationTest` **16 / 16**; ZAP 2.17.1 baseline, 13 Dec 2026, before fixes (02:54 UTC): 0 High, 4 Medium (CSP without `default-src`, CSP script and style `'unsafe-inline'`, Google Fonts without SRI), 2 Low, 3 Informational. After fixes (fonts and Chart.js self-hosted, full CSP with a per-response script nonce, HSTS on static files; deployed and re-scanned 03:40 UTC): **0 High, 1 Medium, 1 Low, 3 Informational**. The Medium left is CSP style `'unsafe-inline'`, accepted (the pages set `style=""` throughout; CSS cannot run code, and scripts now need the nonce). The Low is the `XSRF-TOKEN` cookie without HttpOnly, accepted (Laravel keeps it readable to scripts on purpose; it carries no session). Reports `storage/app/quality/zap-baseline-report-2026-12-13.html` and `…-after.html` |
| | (supplementary) Known vulnerable dependencies | Count of advisories | `composer audit`; `npm audit --omit=dev` (only production code ships) | 0 | Composer: 5 advisories in 3 packages (`symfony/http-kernel`, `symfony/mailer`, `symfony/routing`), fixed on 1 Dec 2026 by `composer update "symfony/*"`: 16 packages, patch and minor versions only, all tests still pass. Now **0**, and in production from the next deploy. npm **0** |
| Non-repudiation | SNo-1-G Digital signature usage | X = A / B; A = events that need proof of origin which carry it, B = such events | Each write and sensitive read is an audit entry that names the actor and is sealed with an HMAC. A paper consent keeps the photographed signature as evidence | 1.00 | Sealed: 1.00 (above); naming the actor: see SAc-1-G |
| Accountability | SAc-1-G User audit trail completeness | X = A / B; A = accesses recorded in the audit trail, B = accesses made | (1) Automated: actions done in a test, then counted in the trail (`AuditTrailTest` 9). (2) Live: share of entries that name who acted (`quality:measure`; `--since=<date>` also counts from a date on) | 1.00 | (1) **9 / 9**; (2) 1 Dec: **11,448 / 11,498 = 0.996**; 9 Dec, after the restore (§3a): **7,769 / 7,783 = 0.998**. The entries that name nobody were written by commands run from the server console, which had no signed-in user (the newest on 8 Dec, 12:07 UTC). Since 9 Dec a console write names itself (§3a). The old entries cannot be rewritten, so the whole-trail figure stays below 1.00; from the deploy of the fix on, the figure is counted with `--since` |
| | SAc-2-S System log retention | X = A / B; A = how long logs are kept, B = how long they must be kept | Audit trail is append-only (triggers) and has no purge. Required period: the team's retention policy under the Data Privacy Act | ≥ 1.00 | Kept continuously since **7 Sep 2026**, none removed. There are 1,378 IDs missing in 192 small gaps (largest: 46 IDs inside 14 seconds), which fits rolled-back writes; triggers refuse deletion |
| Authenticity | SAu-1-G Authentication mechanism sufficiency | X = A / B; A = authentication mechanisms provided, B = mechanisms required | Required list (team to fix): password, per-school account, failed-login throttle, session renewed on sign-in and sign-out, generic error for unknown user / wrong password. Multi-factor sign-in is **not** implemented: decide whether it is required | 1.00 of the agreed list | 5 / 5 if MFA is not required; 5 / 6 if it is |
| | SAu-2-S Authentication rules conformity | X = A / B; A = authentication rules implemented, B = rules specified | `quality:measure` (how passwords are stored), `PenetrationTest`, `SessionLifecycleTest` 4, `PrototypeSessionTest` 8 (no test sign-in on the deployed site), `PublicExposureTest` 7 | 1.00 | **58 / 58 accounts bcrypt**, 0 without a password; tests pass |

### 2.7 Maintainability

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Modularity | MMo-1-G Coupling of components | X = A / B; A = components with no impact on others, B = components | Static analysis (PHPMetrics: afferent / efferent coupling per class) | ≥ 0.80 | — |
| | MMo-2-S Cyclomatic complexity adequacy | X = 1 − A/B; A = methods over the complexity threshold, B = methods | PHPMetrics or phploc; threshold 10 per method | ≥ 0.90 | — |
| Reusability | MRe-1-G Reusability of assets | X = A / B; A = assets designed to be reused, B = assets | Shared partials and support classes used by more than one role (e.g. the consent upload dialog, learner search, `AdviserClassScope`) ÷ all | — | — |
| | MRe-2-S Coding rules conformity | X = A / B; A = files conforming to the coding rules, B = files | Laravel Pint (`pint --test`) over all 493 PHP files of the project | 1.00 | **493 / 493 = 1.00** (was 489 / 493: 4 School Head controllers fixed on 1 Dec 2026) |
| Analysability | MAn-1-G System log completeness | X = A / B; A = events logged, B = events that must be logged | As SAc-1-G, plus the Laravel application log on Railway for errors | 1.00 | 0.998 (see SAc-1-G) |
| | MAn-3-S Diagnosis function sufficiency | X = A / B; A = diagnostic functions provided, B = needed | `audit:verify`, `quality:measure`, `scripts/check-railway-db.php` (connection, schema, accounts, key), Railway logs and traces | 1.00 | 4 / 4 |
| Modifiability | MMd-1-G Modification efficiency | X = Σ(actual time to make a change) / Σ(expected time) | For each testers'-report item: time from report to fix deployed | ≤ 1.0 | — |
| | MMd-2-G Modification correctness | X = 1 − A/B; A = changes that caused a new failure within 30 days, B = changes made | Testers'-report fixes and panel revisions that had to be re-opened; the full suite run before every deploy | ≥ 0.95 | — |
| Testability | MTe-1-G Test function completeness | X = A / B; A = test functions implemented, B = test functions required | Each invariant in `CLAUDE.md` names the test that guards it; count invariants with a guarding test | 1.00 | — (count) |
| | MTe-2-S Autonomous testability | X = A / B; A = tests that depend on another system and can run with it stubbed, B = tests that depend on one | Tests run on an in-memory database with stray HTTP requests refused and every provider key blanked, so no test reaches Railway, Gemini, RxNorm or the holiday API | 1.00 | **1.00** |
| | MTe-3-S Test restartability | X = A / B; A = tests that can be stopped and re-run from a clean state, B = tests | Every test rebuilds its database (`RefreshDatabase`) | 1.00 | **1.00** |

### 2.8 Portability

| Sub-characteristic | ISO/IEC 25023 measure | Formula | How it is measured in LUSOG | Proposed target | Baseline |
|---|---|---|---|---|---|
| Adaptability | PAd-1-G Hardware environmental adaptability | X = A / B; A = device classes on which the test cases pass, B = device classes required | Desktop (1366 px), tablet (768 px), phone (360 px). `scripts/quality/viewport-check.cjs` | 1.00 | 8 Dec 2026: **3 / 3** sizes, 16 pages each in Chrome and Edge (§3a) |
| | PAd-2-G System software environmental adaptability | X = A / B; A = browsers / OS on which the test cases pass, B = those required | Chrome, Edge, Firefox (Windows); Chrome (Android); Safari (iOS). `scripts/quality/browser-engines-check.cjs` | 1.00 | 8 Dec 2026: **5 / 5** browser engines, 13 pages each (§3a); real phones: — |
| | PAd-3-S Operational environment adaptability | X = A / B; A = schools the system runs at with no code change, B = schools | Two schools (Sta. Ana NHS, Davao City NHS) run on the same code and defaults; `DavaoCityNationalHighSchoolTest`, `SchoolSeparationCrawlTest` | 1.00 | **2 / 2** |
| Installability | PIn-1-G Installation time efficiency | X = A / B; A = actual time to install, B = expected time | (1) Deployment: Railway build-to-live time. (2) A new developer machine: time to follow the setup in `CLAUDE.md` from a clean checkout | ≤ 1.0 (expected: 5 min deploy, 30 min setup) | (1) Latest deploy **48 s** |
| | PIn-2-G Ease of installation | X = A / B; A = installations that succeeded without help, B = attempted | Team members set up from the written steps alone | 1.00 | — |
| Replaceability | PRe-1-G Usage similarity | X = A / B; A = functions of the old process the system still provides, B = functions of the old process | The paper and Excel process it replaces: school health card, consent letter, SF8 / SBFP forms, MLAT, clinic logbook. A = those produced by the system in the DepEd format | 1.00 | — (list and count) |
| | PRe-4-S Data reusability / import capability | X = A / B; A = data from the old process that can be imported, B = data to bring over | Class lists (.xlsx), attendance sheets (.xlsx / photo), masterlist photo, consent forms on paper (photo) | 1.00 | 4 / 4 import paths, each tested |

---

## 3. Baseline summary (1 December 2026)

| Characteristic | Objective result so far |
|---|---|
| Functional suitability | 2,428 / 2,428 automated tests pass. The VLM has been used on 1 live form (11 / 11 values kept), too few to judge, so §5 provides the real measure |
| Performance efficiency | **Partly met.** No request failed at any load. The sign-in page meets every target up to 40 users at once. Signed-in pages meet the p95 target (all under 2.3 s for one user), but 3 of 4 miss the 1-second mean (0.95–1.48 s), and the nurse dashboard stays within 3 s for fewer than 10 users at once (tables below) |
| Compatibility | 88 / 88 import and export tests pass |
| Usability | 9 / 9 pages measured score 100 in Lighthouse accessibility (after the contrast fixes) |
| Reliability | 0 server errors and 0 crashed deployments in the period; failed builds caused no down time |
| Security | 172 / 172 unauthorised attempts refused; personal data 100% encrypted, 0 plaintext; 10,162 / 10,162 audit seals intact; 58 / 58 passwords bcrypt; dependency advisories 5 → 0 |
| Maintainability | Coding rules 493 / 493; tests fully autonomous and restartable |
| Portability | Runs 2 / 2 schools on one code base; deploys in 48 s |

**Performance runs, 1 December 2026, after 14:30 PHT** (`quality:probe`; result files in `storage/app/quality/`). Pages were requested compressed, as a browser requests them. Earlier runs that day asked for them uncompressed, a fault in the first version of the probe, and are not used: they made Health Records look 4 times slower than it is (2.5 MB instead of 0.2 MB).

*Sign-in page (public):*

| Users at once | Requests | Failed | Mean ms | Median ms | p95 ms | Max ms | Throughput req/s |
|---|---|---|---|---|---|---|---|
| 1 | 30 | 0 | 381 | 280 | 744 | 1,576 | 2.6 |
| 10 | 100 | 0 | 591 | 367 | 1,472 | 2,365 | 7.0 |
| 20 | 200 | 0 | 596 | 366 | 1,652 | 2,794 | 8.8 |
| 40 | 400 | 0 | 576 | 416 | 1,371 | 2,514 | 20.8 |

*Signed in as School Nurse (`quality.nurse`), one user:*

| Page | Requests | Failed | Mean ms | Median ms | p95 ms | Max ms |
|---|---|---|---|---|---|---|
| Dashboard | 20 | 0 | 1,076 | 838 | 1,854 | 1,880 |
| Health Records | 20 | 0 | 1,484 | 1,276 | 2,283 | 3,039 |
| Consultation log | 20 | 0 | 1,168 | 999 | 2,165 | 3,043 |
| Medicine inventory | 20 | 0 | 949 | 830 | 1,721 | 2,238 |

*Nurse dashboard under load:*

| Users at once | Requests | Failed | Mean ms | Median ms | p95 ms | Max ms | Throughput req/s |
|---|---|---|---|---|---|---|---|
| 10 | 50 | 0 | 1,624 | 1,426 | 3,087 | 5,769 | 3.1 |
| 20 | 100 | 0 | 2,489 | 2,314 | 3,917 | 5,968 | 5.0 |
| 40 | 120 | 0 | 5,156 | 3,855 | 10,829 | 11,560 | 5.6 |

The public page barely slowed between 1 and 40 users. A signed-in page reads the school's records from the database on every request, and its throughput levels off near 5 requests a second, so response time grows with each user added. Nothing failed: users wait longer, they are not turned away. Every signed-in request is written to the audit trail, so these runs added about 350 entries naming `quality.nurse`.

Measured from a developer's computer in the Philippines against the Railway service in `asia-southeast1` (Singapore). Response times include that network distance, which is what a school user also experiences. Repeat the probe from a school's own connection for the final figures.

## 3a. Update, 8 December 2026: the measures that were Pending or Partly met

What changed for each measure the panel's response marked **Pending** or **Partly**. Every figure can be reproduced with the command named beside it.

| Measure | Was | Now | Evidence |
|---|---|---|---|
| FCp-1-G Functional coverage | Pending | **143 / 143 = 1.00** | `docs/test-cases.md` brought up to the system as it is: 143 cases over the 8 roles and the shared flows (Clinic Teacher, School Admin and Super Admin added; the retired Nutrition Coordinator and deworming request taken out). Each case names the automated tests that prove it (`tests/functional-cases.php`); `TestCaseCatalogueTest` fails if a case names none or names one that does not exist. `php artisan quality:functional` scores them from a full run: 2,488 tests, 0 failures |
| FAp-1-G Functional appropriateness | Pending | **1.00 for each of the 8 roles** (automated) | The same run, per role (table below). The users' reading comes from the task-based test (last row) |
| UEp-1-G Avoidance of user operation error | Pending | **746 / 746 = 1.00** | `UserErrorProtectionTest` signs in as each of the 8 roles, opens every page the role may open, and sends every input of every form on it (129 forms, filters included) each mistake a user can make: nothing, a list where one value belongs, 10,000 characters, markup and quotes, the wrong kind of value, an option not offered, a script for a photo. The first runs found 48 inputs that answered with a server error (45 on the School Nurse's pages, 3 on the adviser's enrolment form), every one from a list sent where one value belongs: the page filters, the medicine form, the nurse's examination date and the adviser's grade, section and birth date. All are now refused or ignored. Run it with `php artisan test --group=quality` (about 10 minutes); `MalformedInputTest` keeps the fixed inputs in the default suite |
| CCo-1-G Co-existence | Pending | **4 / 4 = 1.00** (automated) | B = what staff run beside LUSOG: other sites in the same browser (LIS, DepEd mail), spreadsheet programs opening its exports, PDF readers, and other users of the school's connection. `CoexistenceTest`: the session cookie is host-only, HttpOnly and SameSite=Lax, so no other site reads it; no page frames or is framed by another site or posts to one, and none relaxes the same-origin rule; the live refresh asks for a stamp under 200 bytes every 20 s. Each export is served with its file type and extension (`SbfpFormDownloadTest`, `MlatExportTest`, `SchoolHeadReportExportTest`). By hand: open each export in Excel, LibreOffice and Google Sheets (CIn-1-G (2)) |
| PAd-2-G System software adaptability | Partly (2 / 5: Chrome, Edge) | **5 / 5 = 1.00** (browser engines) | `scripts/quality/browser-engines-check.cjs` (Playwright) opens 13 pages (the 4 public pages and 9 role pages, on Sta. Ana's records) in each browser and checks the status, JavaScript errors, sideways scrolling, and any text, picture or control cut off at the right edge or pushed past it. The first run failed both phones: on the clinic and adviser pages the top bar did not fit a phone's width, so the clock (and on the adviser's pages the bell and profile) ran off the screen. The bar now takes a second line on a phone, and the second run passed every page in every browser. Chrome and Edge are the installed browsers; Firefox is Playwright's Gecko build; Android Chrome is Chrome emulating a Pixel 7; iOS Safari is Playwright's WebKit emulating an iPhone 14. The last three are the browsers' **engines**, not the phones: confirm on one real Android phone and one iPhone before the final defense |
| PAd-1-G Hardware environmental adaptability | No (1 / 3: desktop only) | **3 / 3 = 1.00** (phone, tablet, desktop) | Below 900 px wide every role's side menu was hidden, so a tablet or phone could open a page but not move to another. The menu is now a drawer on every role's pages (`partials/rail-drawer`, `RailDrawerTest`): a menu button at the start of the top bar slides it in over the page; the shade behind it or Escape slides it out. `scripts/quality/viewport-check.cjs` (Playwright, Chrome and Edge) opens 16 pages (the 4 public pages and 12 signed-in pages: every rail, the clinic's shared pages and the retired Deworming rail) at 360, 768 and 1,366 px and requires each to load, fit with nothing cut off, and on a signed-in page open the menu with every link on screen and close it again. The nurse's Consent Forms page has no menu at any size; its Back to Dashboard link must be on screen instead. The first run failed the Deworming page on the phone and tablet (its top bar and table ran past the edge); it now wraps and scrolls like the other pages, and the second run passed **96 / 96**. The five-browser check (PAd-2-G) was run again with the menu button in place: **65 / 65** |
| RAv-1-G System availability, RAv-2-G Mean down time | Pending (window ends 1 Jan 2027) | **Interim 15 / 15 checks = 1.00, 0 outages** (2–8 Dec); **283 / 283** on the 5-minute chain (8–9 Dec). Final figure on **7 January 2027** | GitHub ran the first version's `*/5` schedule only 15 times in six days, too few to measure. Since 8 December 11:26 UTC each check queues the next one itself, so the site is checked every 5 minutes (288 checks a day), with the schedule as a fallback (`.github/workflows/uptime.yml`, §4.3). Thirty days of checks: `php artisan quality:uptime --since=2026-12-08 --until=2027-01-07` |
| PTb-1-G, PTb-5-G, PCa-2-G Time behaviour, throughput, capacity | No / Partly | **Met.** Signed-in pages 456–670 ms mean with one user (5 / 5 pages under 1 s); nurse dashboard 18.1 req/s at 10 users and p95 823 ms at 40, 0 failures; sign-in page met at every load | Profiling the slow signed-in pages found the cost was the session, not the queries: every signed-in request read and rewrote about 2 MB of encrypted session (the school's whole decrypted roster) and rebuilt the roster from the database. The session now keeps the roster as references (about 21 KB) and the roster is rebuilt only when a record changes (`RosterCache`, `SessionRosterByReferenceTest`). Deployed 8 December. Measured again that evening (14:20–14:35 UTC) with §4.2, signed in as the tester account `tester.nurse` (Sta. Ana), on the same pages, rounds and loads as on 1 December (`storage/app/quality/probe-2026-12-08-nurse-c{1,10,20,40}.json`); Railway CPU and memory read during the run. Both tables below. The database then held the records restored from 6 November (§3a, last paragraph), a slightly smaller school than on 1 December |
| SAc-1-G User audit trail completeness | No (0.996) | **Fixed for every new entry.** Whole trail 7,769 / 7,783 = 0.998 (9 Dec); the 14 that name nobody predate the fix and cannot be rewritten | A write made by a command on the server (a maintenance command, the scheduler, the queue worker) has no signed-in user, so it was recorded with no actor. It is now recorded under the role `console` with the command's name (`Server console: php artisan <command>`), never its arguments, and without the stand-in request's address (`AuditTrail::CONSOLE_ROLE`, `AuditTrailTest`). Page requests are unchanged. Audit entries are append-only and sealed, so the 14 earlier ones stay as they are (2 Nov and 8 Dec 2026). `php artisan quality:measure --only=audit --since=<deploy date>` counts the entries made since the fix and gives the date of the newest entry naming nobody |
| Operability, learnability, recognizability (task-based test) | Pending | **Instrument ready; needs the users** | `docs/usability-test.md`: participants, the tasks per role (each a test case), the results sheet (`docs/usability/results.example.csv`) and `php artisan quality:usability <sheet>`, which scores completion rate, user-based FAp-1-G, time on task, errors, first-click success and the learning curve. It needs ≥ 5 users per role: one session per school |
| VLM accuracy on the labelled set | Pending | **Needs the 30 filled forms** | `quality:vlm-benchmark` and the answer-key template are ready (§5). The forms must be filled by hand for invented learners and photographed; at 10 forms a day (the reader's quota), the set reads in 3 days |

**Functional suitability by role** (`php artisan quality:functional`, 8 December 2026, from a full run of 2,488 tests):

| Role (FAp-1-G) | Cases (B) | Working | Missing or failing (A) | X = 1 − A/B |
|---|---|---|---|---|
| School Nurse | 25 | 25 | 0 | 1.00 |
| Clinic Staff | 11 | 11 | 0 | 1.00 |
| Class Adviser | 22 | 22 | 0 | 1.00 |
| School Head | 15 | 15 | 0 | 1.00 |
| Feeding Coordinator | 21 | 21 | 0 | 1.00 |
| Clinic Teacher | 12 | 12 | 0 | 1.00 |
| Super Admin | 12 | 12 | 0 | 1.00 |
| School Admin | 12 | 12 | 0 | 1.00 |
| Cross-role and public | 13 | 13 | 0 | 1.00 |
| **All cases (FCp-1-G)** | **143** | **143** | **0** | **1.00** |

**Sign-in page after the 8 December deploy** (`quality:probe`, `storage/app/quality/probe-2026-12-08-c*.json`), against 1 December:

| Users at once | Requests | Failed | Mean ms (1 Dec) | p95 ms (1 Dec) | Throughput req/s (1 Dec) |
|---|---|---|---|---|---|
| 1 | 30 | 0 | **289** (381) | **320** (744) | 3.5 (2.6) |
| 10 | 100 | 0 | **324** (591) | **418** (1,472) | **25.1** (7.0) |
| 20 | 200 | 0 | **342** (596) | **393** (1,652) | **47.9** (8.8) |
| 40 | 400 | 0 | **409** (576) | **492** (1,371) | **75.1** (20.8) |

**Nurse dashboard after the 8 December deploy** (`quality:probe` signed in as `tester.nurse`, `storage/app/quality/probe-2026-12-08-nurse-c*.json`), against 1 December:

| Users at once | Requests | Failed | Mean ms (1 Dec) | p95 ms (1 Dec) | Throughput req/s (1 Dec) |
|---|---|---|---|---|---|
| 1 | 20 | 0 | **479** (1,076) | **531** (1,854) | 2.1 (0.9) |
| 10 | 50 | 0 | **498** (1,624) | **551** (3,087) | **18.1** (3.1) |
| 20 | 100 | 0 | **542** (2,489) | **642** (3,917) | **30.5** (5.0) |
| 40 | 120 | 0 | **652** (5,156) | **823** (10,829) | **45.9** (5.6) |

One user, the other signed-in pages: Health Records 670 ms mean (p95 720), consultation log 530 (581), medicine inventory 456 (505).

**Database restored, 8 December 2026.** That afternoon a test run reached the Railway database and dropped its tables; it was restored from the volume backup of 6 November 2026, so changes made between 6 November and 8 December are lost and the figures in §2 that were read from the database on 1 December describe it before the restore. After the restore (`quality:measure`, `storage/app/quality/measure-2026-12-08.json`): audit trail 5,836 / 5,836 sealed entries unaltered, 0 altered; personal data 0 values in plaintext (the 52 audit details under an earlier key, see SCo-2-G, are unchanged); 43 / 43 accounts bcrypt. The database had no backup schedule and no point-in-time recovery (RRe-2-S); tests can no longer reach it (`Tests\TestCase`, `phpunit.xml`).

---

## 4. Running the measurements

### 4.1 Database measures

```bash
php artisan quality:measure                                     # all four
php artisan quality:measure --only=vlm --only=audit
php artisan quality:measure --json=storage/app/quality/2026-12-01.json
```

The command is read-only and names nobody: reading a record writes no audit entry. It exits with code 1 if a value in an encrypted column is stored as plaintext, an audit entry has been altered, or a password is stored with anything but bcrypt / Argon2.

### 4.2 Response time, throughput, capacity

```bash
# Public page, one user
php artisan quality:probe https://sigla-web.up.railway.app --runs=30

# Signed in as a tester account, several pages, 10 users at once
php artisan quality:probe https://sigla-web.up.railway.app \
    --username=<tester account> --school=<institution id> \
    --path=dashboard/school-nurse --path=dashboard/student-health-records \
    --runs=20 --concurrency=10 --json=storage/app/quality/probe-c10.json
```

- The command asks for the password. To read it from a file instead, use `--password-file=<file>`. Never put it on the command line.
- In **Git Bash**, write paths without the leading slash (`--path=dashboard/school-nurse`). Git Bash turns `/dashboard/…` into a Windows folder path, and the page answers 404. PowerShell takes either form.
- Sign in with a **tester account**: the visits go into the audit trail like any other.
- Before counting, the probe makes one warm-up request per page, which is not counted.
- Any answer except 200 counts as a failure. That includes a redirect to the sign-in page.
- For **capacity** (PCa-2-G), repeat with `--concurrency` at 1, 5, 10, 20 and 40. Watch Railway's CPU and memory while it runs (PRu-1-G, PRu-2-G).
- Run it outside school hours.

### 4.3 Availability

`.github/workflows/uptime.yml` makes GitHub check `https://sigla-web.up.railway.app/up` every 5 minutes. A check runs as a workflow run: one that succeeds is a check passed, one that fails is a check failed. The repository is public, so this costs nothing.

GitHub ran the first version's `*/5` schedule only 15 times from 2 to 8 December. So each run now queues the next one itself and waits out its five minutes, and the schedule stays as a fallback that restarts the chain if it ever breaks.

1. Push the workflow to `main`: a change to it starts the chain at once (it did on 8 December 2026, 11:26 UTC). If the chain ever stops, start it from the repository's Actions tab (Uptime → Run workflow), or the next scheduled run restarts it.
2. Let it run for at least 30 days.
3. Count the checks:

```bash
php artisan quality:uptime --since=2026-12-02 --until=2027-01-01 --json=storage/app/quality/uptime.json
```

GitHub runs schedules on a best-effort basis, so a check can start late or be skipped. A skipped check counts as neither up nor down. GitHub pauses a schedule if the repository has no commits for 60 days.

### 4.4 The consent reader (VLM)

```bash
php artisan quality:vlm-benchmark storage/app/vlm-benchmark --limit=10 --json=storage/app/quality/vlm.json
```

See §5.

---

## 5. The consent-form VLM: a labelled test

The review log counts how often an adviser kept the reader's proposal. It treats the adviser's saved value as the truth, so it is only as good as the advisers' checking. The panel's concern about the reader (comment 2) needs a measure that does not depend on that. That measure is a **labelled set**: forms whose correct answers are known before they are read.

1. **Build the set:** ≥ 30 Sulat-Pahibalo sheets filled in by the team for **invented** learners, never real ones. Cover:
   - each answer: full, partial with exceptions, refused, none marked, two marked
   - each allergy and illness row ticked, with and without details
   - neat and untidy handwriting, and light pencil
   - a photo turned sideways, a blurred photo, a sheet for a different learner, and a sheet dated in another school year
2. **Write the answer key first.** Photograph each sheet into one folder, such as `storage/app/vlm-benchmark/`. Then copy `docs/vlm-benchmark/answers.example.json` into it as `answers.json`, and fill in one entry per photo: the answer, each allergy box, each written line exactly as written, whether it is signed, and any defect planted on purpose. Then check the key against the template and the folder, which reads nothing:

   ```bash
   php artisan quality:vlm-benchmark storage/app/vlm-benchmark --check
   ```

   It lists every problem: a photo with no entry or an entry with no photo, an unknown field, a box not written `yes` / `no`, a `wrong_learner` sheet with no `learner`, an `other_year` sheet with no `school_year`. A full run makes the same check first and reads nothing until the key passes.
3. **Read and score:**

   ```bash
   php artisan quality:vlm-benchmark storage/app/vlm-benchmark --limit=10 --json=storage/app/quality/vlm.json
   ```

   - The reader's quota is 20 requests a day per model, and each sheet is read twice, so `--limit=10` reads 10 new sheets.
   - Every reading is kept in `readings/` beside the photos, and no sheet is ever read twice. Run the same command each day until the report says nothing is left to read. `--score-only` re-scores what has been read without reading anything new.
   - The command sends the reader the whole sheet only. The Upload dialog also sends close-ups cut in the browser, which the server can't cut, so these figures are the **lowest** accuracy an adviser would see.
   - Each reading keeps Gemini's own token count for its requests (prompt, thinking, answer) and the model that answered. The report gives the mean per request, from which the cost of a paid key follows.
4. **Measure** (the command prints all of these, and lists every value it got wrong and whether the adviser would have been shown it):

| Measure | Formula | Proposed target |
|---|---|---|
| Answer accuracy (FCr-1-G) | Correct consent answers ÷ answers proposed | ≥ 0.95 |
| Field accuracy (FCr-1-G) | Correct boxes and lines ÷ boxes and lines proposed | ≥ 0.90 |
| Abstention rate | Values left for the adviser (UNCLEAR, "check the paper", Unreadable) ÷ values on the sheets | Report it. Abstaining is safe; guessing wrong is not |
| **Confident-error rate** | Wrong values that were *not* flagged for review ÷ values proposed | **0** for consent boxes and allergies |
| Defect detection | Wrong-learner, wrong-year and sideways sheets caught ÷ such sheets | 1.00 |
| Turnaround (PTb-3-G) | Seconds from *Read* to the reading on screen | ≤ 60 s |

The **confident-error rate** answers the panel's worry directly: a reading that is wrong *and* looks sure of itself is the one a teacher would not catch. Report it on its own.

---

## 6. ISO/IEC 25010:2023 mapping

If the manuscript cites the 2023 revision, keep the measures above and rename:

| 25010:2011 | 25010:2023 |
|---|---|
| Usability | Interaction capability (adds *user engagement*, *inclusivity*, *user assistance*, *self-descriptiveness*; *user interface aesthetics* becomes *user engagement*; *accessibility* becomes *inclusivity* + *user assistance*) |
| Reliability → Maturity | Reliability → Faultlessness |
| Security | adds *Resistance*: measure it with the OWASP ZAP scan and `PenetrationTest` |
| Portability | Flexibility (adds *Scalability*: measure it with PCa-2-G at increasing concurrency) |
| — | Safety, a new characteristic (*operational constraint*, *risk identification*, *fail safe*, *hazard warning*, *safe integration*). For LUSOG, measure it with the consent reader's confident-error rate (§5), the RxNorm allergy warning at dispensing, and plausibility checks on measurements |

---

## 7. Reporting

For each characteristic, report two things side by side:

1. **Objective:** each measure's value, its target, and whether it was met. Count *met ÷ measures* for each characteristic.
2. **Perceived:** the survey's weighted mean and its verbal interpretation, as before.

Where the two disagree, say so: for example, users rate the system fast but the p95 is over target. A disagreement is a finding, not something to smooth over.
