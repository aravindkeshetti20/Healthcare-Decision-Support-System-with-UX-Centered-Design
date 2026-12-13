# Clinical Risk Assessment & Appointment Prioritization

This module extends the existing **eDoc Doctor Appointment Booking System**
with a clinical risk scoring step that runs **before an appointment is
confirmed**, and surfaces the result as colored priority badges on the
doctor and admin dashboards.

**Nothing existing was rewritten** — this is a pure addition on top of the
project (which already includes the earlier AI Symptom Checker module):
- 1 new DB table (migration script, additive only)
- 1 new modular rule-based scoring engine (`risk-engine/`)
- 1 new AJAX preview endpoint (`patient/risk-assessment-api.php`)
- Small, additive edits to `patient/booking.php` / `booking-complete.php`
  (vitals form + persisted score) and to `doctor/appointment.php`,
  `admin/index.php`, `admin/appointment.php` (badges, filters, stats)

---

## 1. Folder structure (new/changed files only)

```
edoc-doctor-appointment-system-main/
├── risk-engine/                              # standalone, framework-free PHP module
│   ├── RiskEngineInterface.php                # contract: assess(array $input): array
│   ├── RuleBasedRiskEngine.php                # current implementation (rule-based)
│   ├── RiskEngineFactory.php                  # single place to swap engines later
│   └── README.md
├── sql/
│   └── clinical_risk_assessment_migration.sql # adds risk_assessments table
├── css/
│   └── risk-assessment.css                    # badges, vitals form, filters, stat cards
├── js/
│   └── risk-assessment.js                     # vitals form + risk preview call
└── patient/
    ├── risk-assessment-api.php                # NEW: AJAX risk preview (no DB write)
    ├── booking.php                             # EDITED: + vitals intake form, gated submit
    └── booking-complete.php                    # EDITED: recomputes + persists risk score
└── doctor/
    └── appointment.php                         # EDITED: priority badges, filter, sort
└── admin/
    ├── index.php                               # EDITED: risk stat cards + daily stats table
    └── appointment.php                         # EDITED: priority badges, filter, sort
```

---

## 2. Database setup

```bash
mysql -u root -p edoc < sql/clinical_risk_assessment_migration.sql
```

Adds **`risk_assessments`** — one row per confirmed appointment, storing
the raw intake (vitals/symptoms/conditions) plus the computed
`risk_score`, `risk_level`, `priority_rank`, `recommendation`, a JSON
`score_breakdown` (which rules fired), and `engine_version` (so a future
ML engine's output can be told apart from the rule-based engine's).
Linked to `appointment.appoid`, `patient.pid`, and `doctor.docid`.

---

## 3. The rule-based engine

Kept deliberately dependency-free (no external calls) so it can run
synchronously inside `booking-complete.php`. See `risk-engine/README.md`
for the full scoring table and how to swap in an ML engine later without
touching any calling code — every caller only depends on
`RiskEngineInterface`, obtained via `RiskEngineFactory::create()`.

| Risk score | Level    | Priority rank | Recommendation          |
|-----------:|----------|:--------------:|--------------------------|
| 0–24       | Low      | 1              | Normal Appointment       |
| 25–49      | Medium   | 2              | Normal Appointment       |
| 50–74      | High     | 3              | Same Day Appointment     |
| 75–100     | Critical | 4              | Immediate Consultation   |

A single critically-abnormal vital (SpO2 < 90, HR > 130/< 40, a red-flag
symptom like chest pain, etc.) always floors the result at least at
"Critical"/"High" respectively, even if the additive total is lower —
mirroring how a triage nurse lets one severe finding override an
otherwise modest score.

---

## 4. How the pieces talk to each other

```
Patient opens a session on patient/booking.php
        │
        ▼
Fills in vitals/symptoms, clicks "Calculate Risk"
        │  (fetch/AJAX, JSON — preview only, nothing saved yet)
        ▼
patient/risk-assessment-api.php  →  RiskEngineFactory::create()->assess()
        │
        ▼
Result shown inline (score, level badge, recommendation);
"Confirm Appointment" button unlocks
        │  (form POST: scheduleid, apponum, date, vitals_json)
        ▼
patient/booking-complete.php
        │  1. inserts the appointment row (unchanged behaviour)
        │  2. RE-COMPUTES the risk score server-side (never trusts the
        │     client-supplied preview) via the same engine
        │  3. inserts into risk_assessments, linked by appoid/docid
        ▼
doctor/appointment.php & admin/appointment.php
        (left-joined to risk_assessments; colored priority badge per row;
         today's appointments sorted by priority; filter pills for
         Critical/High/Medium/Low)
        ▼
admin/index.php
        (Total Critical Patients, High Risk Patients, Average Risk Score,
         Assessments Today, Daily Risk Statistics table for last 7 days)
```

---

## 5. Testing steps

1. Import the migration (step 2 above) on top of an existing `edoc`
   database that already has `SQL_Database_edoc.sql` loaded.
2. Serve the PHP app as usual and log in as a **patient**.
3. Click **Book now** on any doctor's session — the booking page now
   shows a **Clinical Risk Assessment** card below the session details.
4. Fill in age, gender, temperature, heart rate (required), and
   optionally blood pressure / blood sugar / oxygen level, plus pain
   level, symptoms, existing conditions, smoking status. Click
   **Calculate Risk** — you'll see the score, a colored level badge, and
   the recommendation. The **Confirm Appointment** button unlocks.
5. Click **Confirm Appointment**. You're redirected to *My Bookings* as
   before; the risk score has been saved to `risk_assessments`.
6. Log in as the **doctor** for that session and open **My Appointments**
   (`doctor/appointment.php`). You'll see a **Priority** column with a
   colored badge and score, today's appointments sorted with the most
   urgent first, and filter pills (All / Critical / High / Medium / Low)
   above the list.
7. Log in as **admin** and open the dashboard (`admin/index.php`) — a
   **Clinical Risk Overview** section shows Total Critical Patients,
   High Risk Patients, Average Risk Score, Assessments Today, and a
   7-day Daily Risk Statistics table. `admin/appointment.php` gets the
   same badges/filter/sort as the doctor view, across all doctors.

### Testing the engine standalone (no server needed)

```bash
php -r '
require "risk-engine/RiskEngineFactory.php";
$e = RiskEngineFactory::create();
print_r($e->assess([
    "age" => 58, "temperature" => 99.5, "heart_rate" => 120,
    "oxygen_level" => 91, "pain_level" => 9,
    "symptoms" => ["chest pain", "shortness of breath"],
    "existing_conditions" => ["heart disease"],
    "smoking_status" => "current", "pregnancy_status" => "n_a",
]));'
```

Expected: `risk_score` 75, `risk_level` "Critical", `recommendation`
"Immediate Consultation".

---

## 6. Important notes

- This is **decision support only**, not a diagnostic tool — the intake
  form and result panel both say so.
- The risk score is **always recomputed server-side** in
  `booking-complete.php` from the submitted vitals; the client-side
  preview in `risk-assessment-api.php` is display-only and never trusted
  for what gets persisted.
- All original appointment booking functionality is unchanged — the
  vitals form is additive, and if the browser has JavaScript disabled or
  the required vitals are left blank, the appointment can no longer be
  submitted, since the "Confirm Appointment" button stays disabled until
  a risk score has been calculated (the doctor/admin dashboards degrade
  gracefully for any older appointments with no risk row, showing a
  neutral "Not assessed" badge instead).
