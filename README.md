# AegisCare — Hospital Management System

A full-stack **Hospital Management System** built with core **PHP 8.2, MySQL/MariaDB (PDO), HTML5, CSS3, and JavaScript** for local **XAMPP** deployment. Designed as a portfolio project demonstrating role-based portals, appointment slot scheduling, clinical record tracking, CSRF/RBAC security hardening, and clean light/dark UI themes.

---

## Features & User Roles

- **Public Website**
  - Responsive landing page (`index.php`) with light/dark mode toggle.
  - Filterable approved doctor directory (`our_doctors.php`) with profile modals.
  - Hospital facility gallery (`facilities.php`) combining core highlights and admin-managed entries with structured paragraph/bullet formatting.
  - Staff access request submission (`register.php`, `public_register.php`) — public requests always enter as `pending` until approved by an administrator.
- **Administrator (`admin_dashboard.php`, `manage_users.php`, `manage_patients.php`, `manage_appointments.php`)**
  - Live SQL summary counts (patients, approved doctors, receptionists, and appointment breakdown by `Scheduled`, `Arrived`, `Completed`, `Cancelled`).
  - Approve, reject, or delete pending staff applications; edit/remove active staff with validated profile photos.
  - View, search, and safely delete unlinked patient records (blocks deletion if appointments or medical records exist).
  - Manual walk-in booking, master schedule filtering/search, status updates, and validated facility gallery CRUD.
- **Doctor (`doctor_dashboard.php`, `view_patient.php`, `patient_history.php`)**
  - Assigned patient roster with today's active count and total patient count.
  - Complete or cancel assigned appointments using strict state-transition rules.
  - Configure weekly working hours and manage leave dates.
  - Open authorized patient medical charts (`view_patient.php`) and add clinical notes (symptoms & diagnosis) with duplicate-submission protection.
  - In-app notifications bell with mark-as-read support.
- **Receptionist (`reception_dashboard.php`, `process_walk_in.php`, `book_appointment.php`, `scan_qr.php`)**
  - Today's live schedule with check-in (`Arrived`) and cancellation actions + auto-dismissing feedback alerts.
  - Walk-in patient registration and immediate appointment booking with doctor availability and leave checks.
  - Legacy webcam QR code scanner (`scan_qr.php`) pinned to `html5-qrcode@2.3.8`.
- **Patient (`patient_portal.php`, `complete_profile.php`)**
  - Self-registration, secure login, medical profile completion, and printable QR pass.
  - AJAX-powered appointment slot booking respecting doctor schedules, leaves, and active bookings (cancelled/completed slots become bookable again).
  - Strictly isolated personal appointment history and status tracking with theme-aware SweetAlert2 toasts.

---

## Technology Stack

- **Backend:** PHP 8.2+ (procedural, PDO with prepared statements)
- **Database:** MariaDB 10.4+ / MySQL 8.0+ (`InnoDB`, `utf8mb4`)
- **Frontend:** HTML5, CSS3 (custom CSS variables for light/dark themes), Vanilla JavaScript (`fetch`)
- **CDN Libraries:** Bootstrap 5.3.0, Bootstrap Icons 1.10.5, SweetAlert2 v11, `html5-qrcode@2.3.8`
- **Local Environment:** XAMPP (Apache + MySQL/MariaDB) or PHP built-in server

---

## Screenshots

### Landing Page

![Landing Page](docs/screenshots/landing.png)

### Admin Dashboard

![Admin Dashboard](docs/screenshots/admin-dashboard.png)

### Doctor Dashboard

![Doctor Dashboard](docs/screenshots/doctor-dashboard.png)

### Reception Dashboard

![Reception Dashboard](docs/screenshots/reception-dashboard.png)

### Patient Portal

![Patient Portal](docs/screenshots/patient-portal.png)

---

## Prerequisites

- **XAMPP** with **Apache** and **MySQL/MariaDB**
- **PHP 8.2+**
- PHP extensions: **`pdo_mysql`**, **`fileinfo`**, and **`mbstring`** (enabled by default in XAMPP)
- A **modern web browser** (a webcam is required only for QR scanning in `scan_qr.php`)
- **Internet access** for CDN libraries, remote Pexels/Unsplash images, and the external QR code service (`api.qrserver.com`)

---

## XAMPP Installation & Setup

1. **Clone or copy the project into XAMPP's web root** (`C:\xampp\htdocs\aegiscare`). The folder name inside `htdocs` determines your local Apache URL (for example, `aegiscare` serves the app at `http://localhost/aegiscare/index.php`). Then change into the project directory in PowerShell so all subsequent setup commands run from the project root:
   ```powershell
   git clone <your-repo-url> C:\xampp\htdocs\aegiscare
   cd C:\xampp\htdocs\aegiscare
   ```
   *(If you copied the project folder manually instead of cloning, just run `cd C:\xampp\htdocs\aegiscare`.)*
2. **Start MySQL/MariaDB** (and Apache if using `htdocs`) from the XAMPP Control Panel.
3. **Create the local database configuration** from the project directory using the template:
   ```powershell
   Copy-Item includes\db_connect.example.php includes\db_connect.php
   ```
   Update `includes/db_connect.php` only if your MySQL host, port, username, or password differs from XAMPP defaults (`localhost`, `3306`, `hms_db`, `root`, empty password). You can also supply environment variables: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`.
4. **Import the clean database schema:**
   - Open `http://localhost/phpmyadmin` → **Import** → select `database/schema.sql` → click **Go**.
   - `database/schema.sql` automatically runs `CREATE DATABASE IF NOT EXISTS hms_db` and `USE hms_db;` with all 10 tables, indexes, and foreign keys (zero personal or sample records).
   - *(For existing databases using an older schema that lacks the `Arrived` appointment status, apply `database/migrations/2026_add_arrived_status.sql`.)*
5. **Create the first administrator account (CLI only):**
   There is no web installer; first-admin account creation is CLI-only. From the project directory, run this snippet in Windows PowerShell to insert your first approved admin account without storing plaintext passwords in source code:
   ```powershell
   @'
   <?php
   require 'includes/db_connect.php';
   $email = 'admin@example.com';
   $password = 'CHANGE_ME_12+_CHARS';
   $hash = password_hash($password, PASSWORD_DEFAULT);
   $stmt = $pdo->prepare("INSERT INTO users (name, email, joining_date, password, role, status) VALUES (?, ?, CURDATE(), ?, 'admin', 'approved')");
   $stmt->execute(['Admin User', $email, $hash]);
   echo "Admin created for {$email}\n";
   '@ | C:\xampp\php\php.exe
   ```
   Replace `admin@example.com` and `CHANGE_ME_12+_CHARS` with your own strong credentials. Note that in PowerShell, `@'` and `'@` must start at column zero (no leading spaces). Avoid exposing real credentials in shared terminal history.
6. **(Optional) Seed clearly fictional demo accounts & appointments (CLI only):**
   From the project directory, run:
   ```powershell
   C:\xampp\php\php.exe database\seed_demo.php
   ```
   - Creates 3 approved demo doctors (`General Medicine`, `Cardiology`, `Dermatology`), 2 approved receptionists, 3 patients, Mon–Sat schedules, 8 non-conflicting appointments across all 4 statuses, 2 fictional clinical notes, and notifications.
   - Idempotent: re-running never deletes or duplicates records.
   - Generates random passwords at runtime and prints them **once** in the terminal (never committed to Git).
7. **Start the application locally:**
   - Via Apache: visit `http://localhost/aegiscare/index.php` (matching the folder name inside `C:\xampp\htdocs\`).
   - Or via PHP built-in server from the project directory (`C:\xampp\htdocs\aegiscare`):
     ```powershell
     C:\xampp\php\php.exe -S localhost:8000
     ```
     Then open `http://localhost:8000/index.php`.

---

## Project Structure

```text
├── admin_dashboard.php          # Super Admin dashboard & content manager
├── book_appointment.php         # Staff appointment scheduling form
├── complete_profile.php         # Patient medical profile completion & QR pass
├── doctor_dashboard.php         # Doctor roster, schedules, leaves & notifications
├── facilities.php               # Public facilities gallery & detail modals
├── index.php                    # Public landing page
├── login.php                    # Staff login portal
├── logout.php                   # Session destruction endpoint
├── manage_appointments.php      # Filterable appointment ledger & status controls
├── manage_patients.php          # Scoped patient directory & search
├── manage_users.php             # Staff directory, approval & removal
├── our_doctors.php              # Public filterable doctor directory
├── patient_history.php          # Doctor's patient history summary
├── patient_portal.php           # Patient auth, booking, profile & history portal
├── process_walk_in.php          # Walk-in registration & booking handler
├── public_register.php          # Legacy duplicate public staff application form
├── read_notification.php        # POST-only mark-notification-as-read handler
├── reception_dashboard.php      # Front desk schedule & walk-in modal
├── register.php                 # Staff access request / admin staff creation
├── scan_qr.php                  # Webcam QR code scanner
├── view_patient.php             # Role/ownership-protected medical chart
├── database/
│   ├── schema.sql               # Clean DDL-only schema (no PII)
│   ├── seed_demo.php            # CLI-only idempotent demo data seeder
│   └── migrations/
│       └── 2026_add_arrived_status.sql
├── includes/
│   ├── appointments.php         # Slot, conflict, status machine & notification helpers
│   ├── auth.php                 # Sessions, RBAC, IDOR checks & CSRF protection
│   ├── db_connect.example.php   # Committed PDO configuration template
│   └── uploads.php              # Strict image upload validation & safe deletion
└── uploads/
    ├── .htaccess                # Blocks directory listing & script execution
    ├── facilities/.gitkeep
    └── profiles/.gitkeep
```

---

## Security Notes & Known Limitations

**Implemented:**
- Passwords hashed with `password_hash(..., PASSWORD_DEFAULT)` and verified strictly with `password_verify()`.
- Session hardening: `use_strict_mode`, `use_only_cookies`, `HttpOnly`, `SameSite=Lax`, adaptive `Secure` flag, `session_regenerate_id(true)` on login, and full cookie/session cleanup on logout.
- Live database-backed RBAC across all protected pages (`admin`, `doctor`, `reception`, `patient`) with doctor–patient IDOR protection on `view_patient.php` and scoped patient listings on `manage_patients.php`.
- Per-session CSRF tokens (`hash_equals`) on all POST forms and actions; state-changing actions (`delete_facility`, `delete_leave`, `read_notification`, patient logout) use POST.
- Strict server-side image upload validation (extension, `finfo` MIME match, `getimagesize()`, 5 MB limit) + `uploads/.htaccess` script-execution block + path-traversal-safe deletion.
- Prepared PDO statements across all queries; database and technical errors logged via `error_log()` rather than shown to users.

**Known Limitations (Portfolio Scope):**
- Uses external CDNs (Bootstrap, Bootstrap Icons, SweetAlert2, `html5-qrcode@2.3.8`, Pexels/Unsplash images) and `api.qrserver.com` for QR code pass rendering; internet access is required for full styling, background/facility imagery, and QR display.
- `uploads/.htaccess` protects Apache deployments; PHP's built-in dev server (`php -S`) does not interpret `.htaccess` files.
- Clinical notes in `medical_records` are append-only (no edit/delete workflow or prescription module).
- `doctors` and `hospital_branches` tables are preserved in `schema.sql` for future normalization/multi-branch expansion.
- `public_register.php` is retained for backwards compatibility as an unlinked legacy duplicate of `register.php` (hardened with the same CSRF, validation, and pending-only rules).
- Intended for educational and local portfolio demonstration — not certified for HIPAA/GDPR clinical production use.

**Production Deployment Precautions:**
If adapting this project beyond local XAMPP testing:
- Serve the application strictly over **HTTPS** (so session cookies transmit securely).
- Use a **dedicated least-privilege database user** instead of `root` with an empty password.
- Configure PHP with **`display_errors = Off`** and **`log_errors = On`**.
- **Block script execution in `uploads/`** at the production web server level (Apache/Nginx), not solely via `.htaccess`.
- **Remove or restrict `database/seed_demo.php`** on production hosts.

---

## Third-Party Libraries & Services

External libraries and services are loaded at runtime and are not vendored in this repository:

- **Bootstrap 5.3.0** — MIT License (CDN)
- **Bootstrap Icons 1.10.5** — MIT License (CDN)
- **SweetAlert2 v11** — MIT License (CDN)
- **`html5-qrcode@2.3.8`** — Apache-2.0 License (CDN)
- **Pexels** — hero background photo (*A Concrete Building*, [photo #9741530](https://www.pexels.com/photo/a-concrete-building-9741530/)) by **Mathias Reding** ([`@matreding`](https://www.pexels.com/@matreding/)), subject to the [Pexels License](https://www.pexels.com/license/)
- **Unsplash** — remote photography subject to the Unsplash License
- **`api.qrserver.com`** — external QR code image generation service used for patient QR passes

> **Third-party image licensing:** The remote Pexels and Unsplash images referenced by the application are **not** covered by this project's MIT License; they remain subject to their respective source licenses. The original local copy of `assets/images/landing-hero.jpg` is excluded from version control via `.gitignore`.

---

## License

Licensed under the [MIT License](LICENSE).
