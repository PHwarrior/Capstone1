# GLC-NCMS — Golden Link College Non-Compliance Monitoring System

A web-based system (PHP + MySQL, runs on **XAMPP**) that implements the capstone flowchart:
a Reporter logs a violation → the system validates, saves, classifies (Minor / Intermediate / Major) and checks the
student's history → **Decision 1** (1st minor offense = automated warning; repeated / intermediate / major = flag the account,
notify student + parent + Guidance, queue counseling or hearing) → Guidance conducts the session and assigns a sanction with a
deadline → **Decision 2** (complied by the deadline? yes = Resolved / Cleared; no = Unresolved / Hold, clearance blocked, follow-up
summons) → compliance report generated and the record archived → Analytics for the Admin / Dean.

No framework and no Composer: plain PHP 8 + MySQL, so it runs on a fresh XAMPP.

---

## 1. Run it on XAMPP (about 5 minutes)

1. Install **XAMPP** (PHP 8.0 or newer; any current download works). Open the XAMPP Control Panel and **Start Apache and MySQL**.
2. Copy this whole `ncms` folder into `C:\xampp\htdocs\` (so you have `C:\xampp\htdocs\ncms\index.php`).
3. Open **http://localhost/ncms/** in your browser. The first visit opens the **installer**.
4. Enter your administrator name, email and password, keep **"Also load demo data"** ticked for testing, and press **Install**.
   The installer creates the database `ncms_glc`, all tables, the violation types, your admin account and the demo data.
5. Log in. The installer page lists the demo accounts.

If MySQL has a root password (or a different port), edit `includes/config.php` → `db` *before* step 3.
If the installer says it cannot connect, MySQL is not started in the Control Panel.

To start over: in phpMyAdmin drop the database `ncms_glc`, delete `storage/installed.lock`, and open the site again.

### Demo accounts (password for all demo accounts: `Demo@12345`)

| Role | Email |
|---|---|
| Administrator | the email you typed during install |
| Guidance Counselor / Prefect of Discipline | `counselor@demo.test` |
| Reporter (Faculty / Rules Committee) | `faculty@demo.test` |
| Dean | `dean@demo.test` |
| Student (flagged, counseling queued) | `mariasantos@student.demo.test` |
| Student (warning to acknowledge) | `juandelacruz@student.demo.test` |
| Student (missed deadline, on Hold) | `analim@student.demo.test` |
| Student (sanction in progress) | `gracetan@student.demo.test` |

The demo data walks every branch of the flowchart: a first-minor warning, a repeat offense, a major offense with a scheduled
hearing, a missed deadline (Hold + summons), a fully resolved case, and a sanction waiting for verification.
**Do not use demo data with real students.**

---

## 2. Walk-through to test (and to demo at your defense)

1. **Reporter** (`faculty@demo.test`) → *Report a violation*. Pick a student with no history, a **Minor** violation, submit.
   → *First minor offense: automated warning sent.* The student's account is **not** flagged.
2. **Student** (`juandelacruz@student.demo.test`) → *Notifications* shows the warning → press *I acknowledge this warning*.
   The case is archived and has a compliance report.
3. **Reporter** → report the same student again, or any **Major** violation (e.g. Fighting).
   → *Account flagged, student and parent notified, counseling/hearing queued.* (Check **Email log** as counselor/admin.)
4. **Counselor** (`counselor@demo.test`) → Dashboard → open the case → **Schedule** (student and parent are notified) →
   **Record the session & assign a sanction** with a deadline.
5. **Student** → dashboard → *Corrective actions* → **Submit compliance**.
6. **Counselor** → *Verify compliance* → **Complied: mark Resolved / Cleared** (Decision 2 = Yes).
   The flag clears, the compliance report is generated and the record is archived.
7. **Decision 2 = No:** in the demo, Ana Lim missed her deadline: the case is *Unresolved / Hold*, her clearance is blocked and a
   follow-up summons is queued. (To create your own: assign a sanction with a deadline of today, then see it move to Hold the day
   after. The system checks deadlines automatically every 5 minutes while staff use it.)
8. **Dean / Admin** → *Analytics*: totals, trends, repeat offenders, compliance rate, CSV export, print. Click a student for the
   **individual profile**.

---

## 3. Who can do what

| | Reporter | Counselor | Admin | Dean | Student |
|---|:-:|:-:|:-:|:-:|:-:|
| Log a violation | yes | yes | yes | – | – |
| See cases | own reports | all | all | all (read-only) | own record |
| Schedule / record sessions / verify compliance / dismiss | – | yes | yes | – | – |
| Acknowledge warning / submit compliance | – | – | – | – | yes (own) |
| Student profiles | – | yes | yes | yes | – |
| Analytics, CSV export | – | – | yes | yes | – |
| Students, users, violation types, audit log | – | students (read) | yes | students (read) | – |

---

## 4. Things to set up for real use

* **Violation types.** The list is a **sample**. Replace it with the offenses and categories in the Golden Link College student
  handbook (Admin → *Violation types*). The *severity* you choose decides how each case is routed.
* **Students.** Admin → *Students* → add one by one, or **import a CSV** (columns: `student_no, first_name, last_name, email`, optional
  `program, year_level, section, parent_name, parent_email, parent_phone`). *Create all missing logins* downloads a CSV of temporary
  passwords; students must change them at first login. A student's school email is their login and notification address.
* **Real emails.** XAMPP has no mail server, so email is **off**: every notification is still saved (students read theirs in the
  system, staff see everything under *Email log*). To send real emails:
  1. Use a mail account that allows app passwords (for Gmail: turn on 2-step verification, then create an *App password*).
  2. `C:\xampp\sendmail\sendmail.ini` → `smtp_server=smtp.gmail.com`, `smtp_port=587`, `auth_username=`, `auth_password=`, `force_sender=`.
  3. `C:\xampp\php\php.ini` → `sendmail_path = "\"C:\xampp\sendmail\sendmail.exe\" -t"`, restart Apache.
  4. `includes/config.php` → `'mail' => ['enabled' => true, 'from' => 'your@address', ...]`.
  Messages that cannot be delivered (for example a missing parent email) show as **failed** in the Email log. SMS is not included.
* **Deadline check without anyone logged in** (optional): Windows Task Scheduler →
  `C:\xampp\php\php.exe C:\xampp\htdocs\ncms\cron\check_deadlines.php` daily.
* **Policy rules** are in `includes/policy.php` (Decision 1 and the on-time rule) and `includes/workflow.php` (the process).

### Before real student data goes in
* Delete `install.php`, and remove/disable the demo accounts (Admin → *Users*) — or install again **without** demo data.
* Set a MySQL root password in phpMyAdmin (and put it in `includes/config.php`). Do not expose XAMPP to the internet; on a school
  network use HTTPS and keep regular backups (phpMyAdmin → Export).
* The system holds disciplinary records of students, many of them minors. The **Data Privacy Act of 2012 (RA 10173)** applies:
  decide with the school who may see what, how long records are kept, and how students/parents are informed. The system already
  limits access by role, hashes passwords, keeps evidence files out of public access, and logs who views cases, profiles,
  evidence and exports (Admin → *Audit log*). This is not legal advice — confirm requirements with the school's data protection officer.

---

## 5. Project layout

```
ncms/
  index.php login.php logout.php install.php account.php dashboard.php   entry, login, one-time setup, role dashboards
  incident_new.php incidents.php case.php case_report.php evidence.php   report, list, case + all workflow actions, report, files
  student_profile.php students.php users.php violation_types.php        profiles and admin pages
  analytics.php export.php audit.php notifications.php                  reports, CSV, audit trail, inbox / email log
  includes/   config.php (settings)  policy.php (Decision 1 & 2 rules)  workflow.php (the flowchart)  notify.php
              analytics.php  auth.php  people.php  installer.php  db.php  helpers.php  layout.php  bootstrap.php
  database/schema_mysql.sql                                              MySQL tables
  assets/     style.css  app.js
  storage/    evidence uploads, logs, install lock (blocked from the web by .htaccess)
  cron/       check_deadlines.php (optional)
  tests/      run_tests.php  http_smoke.php  sqlite_schema.php           automated checks
```

Database tables: `users, students, violation_types, incidents, interventions, sanctions, notifications, audit_logs, case_archives, login_attempts`.
Every status change goes through `includes/workflow.php`, which mirrors the flowchart step by step.

## 6. Automated tests

```
C:\xampp\php\php.exe tests\run_tests.php      (100 checks of the flowchart logic, permissions, deadlines, analytics)
C:\xampp\php\php.exe tests\http_smoke.php     (107 checks through real HTTP: every page, every role, forms, upload, CSRF)
```
They use a temporary SQLite database, so your MySQL data is never touched (they need PHP's `pdo_sqlite`, enabled in php.ini;
the system itself does not need it).

## 7. Known limits (good to mention in your documentation)
* "Repeated offense" means the student has **any** earlier, non-dismissed case, of any severity, with no time window. If the
  handbook resets records per school year, change the prior-offense count query in `report_incident()` (`includes/workflow.php`).
* Intermediate offenses are routed like repeated/major ones (counseling, flag, notify), as in the flowchart notes.
* No SMS, no password reset by email (an admin resets passwords), single school, English only.
* Attendance of a session is recorded by Guidance; there is no calendar sync.
