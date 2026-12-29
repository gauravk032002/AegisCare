<?php
/**
 * AegisCare Hospital Management System — CLI-Only Demo Data Seeder
 *
 * Usage (local development / XAMPP only):
 *   C:\xampp\php\php.exe database\seed_demo.php
 *
 * Guarantees:
 *   - Refuses to execute through a web browser (HTTP 403).
 *   - Idempotent: never deletes or overwrites existing accounts or records.
 *   - Uses password_hash(..., PASSWORD_DEFAULT) with strong random passwords
 *     generated at runtime (no passwords stored in source code).
 *   - Prints generated demo credentials ONCE in the CLI when created.
 *   - All seeded records use clearly fictional names under @example.com.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "403 Forbidden: database/seed_demo.php is CLI-only and cannot be run in a browser.\n";
    exit(1);
}

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/appointments.php';

function aegis_generate_demo_password(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $len = strlen($alphabet);
    $chars = [];
    for ($i = 0; $i < 14; $i++) {
        $chars[] = $alphabet[random_int(0, $len - 1)];
    }
    return 'Demo-' . implode('', $chars);
}

$created_credentials = [];
$created_counts = [
    'doctors'       => 0,
    'receptionists' => 0,
    'patients'      => 0,
    'schedules'     => 0,
    'appointments'  => 0,
    'records'       => 0,
    'notifications' => 0,
];

$demo_staff = [
    [
        'key'        => 'doc_general',
        'name'       => 'Maya Demo',
        'email'      => 'demo.doctor.general@example.com',
        'phone'      => '555-0101',
        'gender'     => 'Female',
        'role'       => 'doctor',
        'speciality' => 'General Medicine',
        'experience' => 8,
    ],
    [
        'key'        => 'doc_cardio',
        'name'       => 'Arjun Demo',
        'email'      => 'demo.doctor.cardio@example.com',
        'phone'      => '555-0102',
        'gender'     => 'Male',
        'role'       => 'doctor',
        'speciality' => 'Cardiology',
        'experience' => 12,
    ],
    [
        'key'        => 'doc_derm',
        'name'       => 'Nora Demo',
        'email'      => 'demo.doctor.derm@example.com',
        'phone'      => '555-0103',
        'gender'     => 'Female',
        'role'       => 'doctor',
        'speciality' => 'Dermatology',
        'experience' => 6,
    ],
    [
        'key'        => 'rec_1',
        'name'       => 'Alex Demo',
        'email'      => 'demo.reception1@example.com',
        'phone'      => '555-0201',
        'gender'     => 'Other',
        'role'       => 'reception',
        'speciality' => null,
        'experience' => null,
    ],
    [
        'key'        => 'rec_2',
        'name'       => 'Sam Demo',
        'email'      => 'demo.reception2@example.com',
        'phone'      => '555-0202',
        'gender'     => 'Female',
        'role'       => 'reception',
        'speciality' => null,
        'experience' => null,
    ],
];

$demo_patients = [
    [
        'key'         => 'pat_1',
        'name'        => 'Jordan Demo',
        'email'       => 'demo.patient1@example.com',
        'phone'       => '555-0301',
        'contact'     => '555-0301',
        'age'         => 34,
        'gender'      => 'Male',
        'blood_group' => 'O+',
        'weight'      => '72',
        'address'     => 'Demo Patient Record — Local Testing Only',
    ],
    [
        'key'         => 'pat_2',
        'name'        => 'Priya Demo',
        'email'       => 'demo.patient2@example.com',
        'phone'       => '555-0302',
        'contact'     => '555-0302',
        'age'         => 29,
        'gender'      => 'Female',
        'blood_group' => 'B+',
        'weight'      => '58',
        'address'     => 'Demo Patient Record — Local Testing Only',
    ],
    [
        'key'         => 'pat_3',
        'name'        => 'Liam Demo',
        'email'       => 'demo.patient3@example.com',
        'phone'       => '555-0303',
        'contact'     => '555-0303',
        'age'         => 46,
        'gender'      => 'Male',
        'blood_group' => 'A+',
        'weight'      => '80',
        'address'     => 'Demo Patient Record — Local Testing Only',
    ],
];

$staff_ids   = [];
$patient_ids = [];

$pdo->beginTransaction();
try {
    // 1. Seed approved demo doctors & receptionists
    $find_user = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $ins_user  = $pdo->prepare(
        "INSERT INTO users (name, email, phone, gender, address, joining_date, password, role, status, speciality, experience, profile_image)
         VALUES (?, ?, ?, ?, 'Demo Account — Local Testing Only', CURDATE(), ?, ?, 'approved', ?, ?, 'default.png')"
    );

    foreach ($demo_staff as $s) {
        $find_user->execute([$s['email']]);
        $existing_id = $find_user->fetchColumn();
        if ($existing_id) {
            $staff_ids[$s['key']] = (int)$existing_id;
            continue;
        }

        $plain = aegis_generate_demo_password();
        $hash  = password_hash($plain, PASSWORD_DEFAULT);

        $ins_user->execute([
            $s['name'],
            $s['email'],
            $s['phone'],
            $s['gender'],
            $hash,
            $s['role'],
            $s['speciality'],
            $s['experience'],
        ]);

        $staff_ids[$s['key']] = (int)$pdo->lastInsertId();
        $created_counts[$s['role'] === 'doctor' ? 'doctors' : 'receptionists']++;
        $created_credentials[] = [
            'role'  => $s['role'] === 'doctor' ? "Doctor ({$s['speciality']})" : 'Receptionist',
            'name'  => $s['name'],
            'email' => $s['email'],
            'pass'  => $plain,
        ];
    }

    // 2. Seed weekly schedules (Mon-Sat 09:00-17:00, 30-min slots) for demo doctors
    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $find_sched = $pdo->prepare('SELECT id FROM doctor_schedules WHERE doctor_id = ? AND day_of_week = ? LIMIT 1');
    $ins_sched  = $pdo->prepare(
        "INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_duration, is_active)
         VALUES (?, ?, '09:00:00', '17:00:00', 30, 1)"
    );

    foreach (['doc_general', 'doc_cardio', 'doc_derm'] as $doc_key) {
        $doc_id = $staff_ids[$doc_key];
        foreach ($days as $day) {
            $find_sched->execute([$doc_id, $day]);
            if (!$find_sched->fetchColumn()) {
                $ins_sched->execute([$doc_id, $day]);
                $created_counts['schedules']++;
            }
        }
    }

    // 3. Seed demo patients (complete profiles so booking works immediately)
    $find_pat = $pdo->prepare('SELECT patient_id FROM patients WHERE email = ? OR contact = ? LIMIT 1');
    $ins_pat  = $pdo->prepare(
        'INSERT INTO patients (name, age, gender, phone, email, address, blood_group, weight, contact, password)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($demo_patients as $p) {
        $find_pat->execute([$p['email'], $p['contact']]);
        $existing_pid = $find_pat->fetchColumn();
        if ($existing_pid) {
            $patient_ids[$p['key']] = (int)$existing_pid;
            continue;
        }

        $plain = aegis_generate_demo_password();
        $hash  = password_hash($plain, PASSWORD_DEFAULT);

        $ins_pat->execute([
            $p['name'],
            $p['age'],
            $p['gender'],
            $p['phone'],
            $p['email'],
            $p['address'],
            $p['blood_group'],
            $p['weight'],
            $p['contact'],
            $hash,
        ]);

        $patient_ids[$p['key']] = (int)$pdo->lastInsertId();
        $created_counts['patients']++;
        $created_credentials[] = [
            'role'  => 'Patient',
            'name'  => $p['name'],
            'email' => $p['email'],
            'pass'  => $plain,
        ];
    }

    // 4. Seed 8 non-conflicting demo appointments across all 4 statuses
    $today = new DateTimeImmutable('today');
    $demo_appointments = [
        [
            'pat'    => 'pat_1',
            'doc'    => 'doc_general',
            'date'   => $today->modify('-5 days')->format('Y-m-d'),
            'time'   => '10:00:00',
            'status' => 'Completed',
            'reason' => '[DEMO] Routine annual checkup',
            'note'   => ['Mild fatigue after travel', 'Normal exam; hydration and rest advised'],
        ],
        [
            'pat'    => 'pat_2',
            'doc'    => 'doc_cardio',
            'date'   => $today->modify('-3 days')->format('Y-m-d'),
            'time'   => '11:30:00',
            'status' => 'Completed',
            'reason' => '[DEMO] Blood pressure follow-up',
            'note'   => ['Occasional morning headaches', 'Borderline reading; home log requested (fictional demo note)'],
        ],
        [
            'pat'    => 'pat_3',
            'doc'    => 'doc_derm',
            'date'   => $today->format('Y-m-d'),
            'time'   => '09:30:00',
            'status' => 'Arrived',
            'reason' => '[DEMO] Skin rash evaluation',
            'note'   => null,
        ],
        [
            'pat'    => 'pat_1',
            'doc'    => 'doc_cardio',
            'date'   => $today->format('Y-m-d'),
            'time'   => '16:30:00',
            'status' => 'Scheduled',
            'reason' => '[DEMO] Preventive cardiac consultation',
            'note'   => null,
        ],
        [
            'pat'    => 'pat_2',
            'doc'    => 'doc_general',
            'date'   => $today->modify('+1 day')->format('Y-m-d'),
            'time'   => '10:00:00',
            'status' => 'Scheduled',
            'reason' => '[DEMO] General wellness consultation',
            'note'   => null,
        ],
        [
            'pat'    => 'pat_3',
            'doc'    => 'doc_cardio',
            'date'   => $today->modify('+2 days')->format('Y-m-d'),
            'time'   => '14:00:00',
            'status' => 'Scheduled',
            'reason' => '[DEMO] Follow-up ECG review',
            'note'   => null,
        ],
        [
            'pat'    => 'pat_1',
            'doc'    => 'doc_derm',
            'date'   => $today->modify('+1 day')->format('Y-m-d'),
            'time'   => '11:00:00',
            'status' => 'Cancelled',
            'reason' => '[DEMO] Rescheduled skin checkup',
            'note'   => null,
        ],
        [
            'pat'    => 'pat_2',
            'doc'    => 'doc_derm',
            'date'   => $today->modify('+3 days')->format('Y-m-d'),
            'time'   => '10:30:00',
            'status' => 'Scheduled',
            'reason' => '[DEMO] Allergy follow-up consultation',
            'note'   => null,
        ],
    ];

    $find_appt = $pdo->prepare(
        'SELECT id FROM appointments WHERE patient_id = ? AND doctor_id = ? AND reason = ? LIMIT 1'
    );
    $ins_appt = $pdo->prepare(
        'INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, status)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $find_rec = $pdo->prepare(
        'SELECT id FROM medical_records WHERE patient_id = ? AND doctor_id = ? AND symptoms = ? LIMIT 1'
    );
    $ins_rec = $pdo->prepare(
        'INSERT INTO medical_records (patient_id, doctor_id, symptoms, diagnosis)
         VALUES (?, ?, ?, ?)'
    );

    foreach ($demo_appointments as $a) {
        $pid      = $patient_ids[$a['pat']];
        $did      = $staff_ids[$a['doc']];
        $datetime = $a['date'] . ' ' . $a['time'];

        $find_appt->execute([$pid, $did, $a['reason']]);
        if (!$find_appt->fetchColumn()) {
            // Double-check no overlapping active conflict for Scheduled/Arrived
            if (in_array($a['status'], ['Scheduled', 'Arrived'], true) && aegis_has_slot_conflict($pdo, $did, $datetime, 30)) {
                throw new RuntimeException("Demo slot conflict detected for doctor #{$did} at {$datetime}");
            }

            $ins_appt->execute([$pid, $did, $datetime, $a['time'], $a['reason'], $a['status']]);
            $created_counts['appointments']++;

            if ($a['status'] === 'Arrived') {
                if (aegis_notify_once($pdo, $did, 'Patient Arrived', '[DEMO] Patient has checked in for ' . date('M d, Y h:i A', strtotime($datetime)) . '.')) {
                    $created_counts['notifications']++;
                }
            } elseif ($a['status'] === 'Scheduled') {
                if (aegis_notify_once($pdo, $did, 'New Appointment Booked', '[DEMO] Consultation scheduled for ' . date('M d, Y h:i A', strtotime($datetime)) . '.')) {
                    $created_counts['notifications']++;
                }
            }
        }

        if ($a['note'] !== null) {
            [$sym, $diag] = $a['note'];
            $find_rec->execute([$pid, $did, $sym]);
            if (!$find_rec->fetchColumn()) {
                $ins_rec->execute([$pid, $did, $sym, $diag]);
                $created_counts['records']++;
            }
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Demo seed error: ' . $e->getMessage());
    fwrite(STDERR, 'Error seeding demo data: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "=================================================================\n";
echo "AegisCare Demo Data Seeder — Summary\n";
echo "=================================================================\n";
echo "Created doctors       : {$created_counts['doctors']}\n";
echo "Created receptionists : {$created_counts['receptionists']}\n";
echo "Created patients      : {$created_counts['patients']}\n";
echo "Created schedules     : {$created_counts['schedules']}\n";
echo "Created appointments  : {$created_counts['appointments']}\n";
echo "Created med. records  : {$created_counts['records']}\n";
echo "Created notifications : {$created_counts['notifications']}\n\n";

if (!empty($created_credentials)) {
    echo "WARNING: LOCAL DEMO CREDENTIALS ONLY — DO NOT USE IN PRODUCTION.\n";
    echo "Shown ONCE below. Passwords are stored only as secure hashes.\n";
    echo "-----------------------------------------------------------------\n";
    foreach ($created_credentials as $cred) {
        echo sprintf("%-28s | %-34s | %s\n", $cred['role'], $cred['email'], $cred['pass']);
    }
    echo "-----------------------------------------------------------------\n";
} else {
    echo "No new accounts were created (demo data already exists; existing records untouched).\n";
}
