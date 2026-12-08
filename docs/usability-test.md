# LUSOG — Task-Based Usability Test

**Measures:** ISO/IEC 25023 operability (task completion, time on task, errors), learnability (learning curve), appropriateness recognizability (first-click success), and the user-based reading of FAp-1-G. See `docs/iso25010-evaluation.md` §2.1 and §2.4.
**Instrument:** this protocol, the results sheet `docs/usability/results.example.csv`, and `php artisan quality:usability <results.csv>`.

## Participants

At least **5 per role** who did not build the system: school nurses, clinic staff and clinic teachers, class advisers, a school head, feeding coordinators, and a School Admin. Real users are preferred, and testers from another section are the fallback. Each participant signs in with a **tester account** at their own school and works only with invented learners.

## Tasks

Every task is a test case from `docs/test-cases.md`. Read the participant the **goal**, never the procedure. Each one does their role's tasks once, and then the first task again (attempt 2) for the learning curve.

| Role | Tasks (case: goal read aloud) |
|---|---|
| School Nurse | SN-09: "Find Juan Dela Cruz's health record." · SN-11: "Record that he came in with a headache and was given 2 paracetamol." · SN-14: "Record his temperature, pulse and blood pressure." · SN-15: "File an incident report for a fall at PE." |
| Clinic Staff | CS-04: "Record a visit for a cough and give 1 paracetamol." · CS-10: "Change that visit's status to Referred." |
| Clinic Teacher | CT-02: "Give a learner 1 paracetamol for a fever." · CT-06: "Record a learner's vital signs." |
| Class Adviser | CA-02: "Enrol a new learner in your class." · CA-11: "Send the consent letter for deworming to a learner's parent." · CA-15: "Upload a signed paper consent for a learner." |
| School Head | SH-10: "Find which learners are consented for deworming." · SH-13: "Download the nutritional status masterlist." |
| Feeding Coordinator | FC-02: "Enrol a qualified learner in the feeding programme." · FC-04: "Record today's attendance." · FC-16: "Download the master list of beneficiaries." |
| School Admin | AD-04: "Approve the pending account request for your school." · AD-06: "Change your school's at-risk rule." |

## Recording each attempt

One row per participant, task and attempt in a copy of `docs/usability/results.example.csv`:

| Column | What to write |
|---|---|
| `participant` | A code (P01, P02…), never a name |
| `role` | The role key: `school_nurse`, `clinic_staff`, `clinic_teacher`, `class_adviser`, `school_head`, `feeding_coor`, `school_admin` |
| `case` | The case id, e.g. `SN-11` |
| `attempt` | `1`, or `2` for the repeat |
| `outcome` | `completed` (unaided), `assisted` (finished only with a hint or a workaround), or `failed` (gave up, or ended in the wrong place) |
| `seconds` | From reading the goal to the result on screen |
| `errors` | Wrong turns: a wrong page opened, a wrong field filled, a refused submission |
| `first_click` | `yes` if the first click went toward the task (the right rail item, button or tab), otherwise `no` |

Stopwatch only. Don't help unless the participant asks or is stuck for 3 minutes, and record that attempt as `assisted`.

## Scoring

```bash
php artisan quality:usability storage/app/quality/usability.csv --json=storage/app/quality/usability.json
```

| Measure | Formula | Target |
|---|---|---|
| Task completion rate | Attempts `completed` ÷ attempts | ≥ 0.90 |
| FAp-1-G, user-based | 1 − (tasks with any `assisted` or `failed` attempt 1 ÷ tasks attempted), per role | ≥ 0.95 |
| Time on task | Mean seconds per case, attempt 1 | Reported |
| Errors per task | Mean `errors` per attempt | Reported |
| First-click success | `first_click = yes` ÷ attempts 1 | ≥ 0.80 |
| Learning curve | Mean seconds of attempt 2 ÷ attempt 1, over participants who did both | ≤ 0.70 |
