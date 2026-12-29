<?php
/**
 * Shared Appointment, Slot Validation, Status Transition, and Notification Helpers.
 */

if (!function_exists('aegis_set_timezone')) {
    function aegis_set_timezone(): void
    {
        date_default_timezone_set('Asia/Kolkata');
    }
}

aegis_set_timezone();

if (!function_exists('aegis_allowed_status_transitions')) {
    function aegis_allowed_status_transitions(): array
    {
        return [
            'Scheduled' => ['Arrived', 'Completed', 'Cancelled'],
            'Arrived'   => ['Completed', 'Cancelled'],
            'Completed' => [],
            'Cancelled' => [],
        ];
    }
}

if (!function_exists('aegis_canonical_status')) {
    function aegis_canonical_status(?string $status): string
    {
        $map = [
            'scheduled' => 'Scheduled',
            'arrived'   => 'Arrived',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
        ];
        $key = strtolower(trim((string)$status));
        return $map[$key] ?? '';
    }
}

if (!function_exists('aegis_is_approved_doctor')) {
    function aegis_is_approved_doctor(PDO $pdo, int $doctor_id): bool
    {
        if ($doctor_id <= 0) {
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM users WHERE id = ? AND LOWER(TRIM(role)) = 'doctor' AND LOWER(TRIM(status)) = 'approved' LIMIT 1"
        );
        $stmt->execute([$doctor_id]);
        return (bool)$stmt->fetchColumn();
    }
}

if (!function_exists('aegis_notify_once')) {
    /**
     * Inserts a notification only if an identical notification does not already exist.
     */
    function aegis_notify_once(PDO $pdo, int $user_id, string $title, string $message): bool
    {
        if ($user_id <= 0 || trim($title) === '' || trim($message) === '') {
            return false;
        }
        $safe_title = mb_substr(trim($title), 0, 100);
        $safe_msg   = trim($message);

        $check = $pdo->prepare(
            'SELECT id FROM notifications WHERE user_id = ? AND title = ? AND message = ? LIMIT 1'
        );
        $check->execute([$user_id, $safe_title, $safe_msg]);
        if ($check->fetchColumn()) {
            return false;
        }

        $ins = $pdo->prepare('INSERT INTO notifications (user_id, title, message) VALUES (?, ?, ?)');
        $ins->execute([$user_id, $safe_title, $safe_msg]);
        return true;
    }
}

if (!function_exists('aegis_parse_date')) {
    function aegis_parse_date(string $date): ?DateTimeImmutable
    {
        $date = trim($date);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            return null;
        }
        return $dt;
    }
}

if (!function_exists('aegis_parse_time')) {
    function aegis_parse_time(string $time): ?string
    {
        $time = trim($time);
        foreach (['H:i:s', 'H:i'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $time);
            if ($dt && $dt->format($fmt) === $time) {
                return $dt->format('H:i:s');
            }
        }
        return null;
    }
}

if (!function_exists('aegis_format_appt_datetime')) {
    /**
     * Safely formats appointment date/time without ever producing Jan 01, 1970 on NULL values.
     */
    function aegis_format_appt_datetime(?string $appointment_date, ?string $appointment_time = null): array
    {
        $raw_date = trim((string)$appointment_date);
        if ($raw_date === '' || strpos($raw_date, '0000-00-00') === 0) {
            return ['date' => 'TBD', 'time' => '', 'valid' => false];
        }

        $ts = strtotime($raw_date);
        if ($ts === false || $ts <= 0) {
            return ['date' => 'TBD', 'time' => '', 'valid' => false];
        }

        $time_str = date('h:i A', $ts);
        $raw_time = trim((string)$appointment_time);
        if (date('H:i:s', $ts) === '00:00:00' && $raw_time !== '' && $raw_time !== '00:00:00') {
            $parsed_t = aegis_parse_time($raw_time);
            if ($parsed_t !== null) {
                $time_str = date('h:i A', strtotime($parsed_t));
            }
        }

        return [
            'date'  => date('M d, Y', $ts),
            'time'  => $time_str,
            'valid' => true,
        ];
    }
}

if (!function_exists('aegis_has_slot_conflict')) {
    /**
     * Checks if the doctor already has an active (Scheduled or Arrived) appointment
     * overlapping the target datetime within $window_minutes.
     * Completed and Cancelled appointments NEVER block slots.
     */
    function aegis_has_slot_conflict(PDO $pdo, int $doctor_id, string $datetime, int $window_minutes = 30, ?int $exclude_appt_id = null): bool
    {
        $window_seconds = max(1, $window_minutes) * 60;
        $sql = "SELECT id FROM appointments
                WHERE doctor_id = ?
                  AND status IN ('Scheduled', 'Arrived')
                  AND appointment_date IS NOT NULL
                  AND ABS(TIMESTAMPDIFF(SECOND, appointment_date, ?)) < ?";
        $params = [$doctor_id, $datetime, $window_seconds];

        if ($exclude_appt_id !== null && $exclude_appt_id > 0) {
            $sql .= ' AND id != ?';
            $params[] = $exclude_appt_id;
        }
        $sql .= ' LIMIT 1';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }
}

if (!function_exists('aegis_is_doctor_on_leave')) {
    function aegis_is_doctor_on_leave(PDO $pdo, int $doctor_id, string $date): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM doctor_leaves WHERE doctor_id = ? AND leave_date = ? LIMIT 1');
        $stmt->execute([$doctor_id, $date]);
        return (bool)$stmt->fetchColumn();
    }
}

if (!function_exists('aegis_get_doctor_schedule')) {
    function aegis_get_doctor_schedule(PDO $pdo, int $doctor_id, string $date): ?array
    {
        $day_of_week = date('l', strtotime($date));
        $stmt = $pdo->prepare(
            'SELECT start_time, end_time, slot_duration FROM doctor_schedules
             WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1 LIMIT 1'
        );
        $stmt->execute([$doctor_id, $day_of_week]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('aegis_get_available_slots')) {
    /**
     * Generates valid unbooked slots for a doctor on a given date.
     * Cancelled and Completed appointments do NOT block slots.
     */
    function aegis_get_available_slots(PDO $pdo, int $doctor_id, string $date): array
    {
        if (!aegis_is_approved_doctor($pdo, $doctor_id)) {
            return ['error' => 'Selected doctor is not available.'];
        }

        $date_obj = aegis_parse_date($date);
        if (!$date_obj) {
            return ['error' => 'Please select a valid date.'];
        }

        $today = new DateTimeImmutable('today');
        if ($date_obj < $today) {
            return ['error' => 'Please select today or a future date.'];
        }

        if (aegis_is_doctor_on_leave($pdo, $doctor_id, $date)) {
            return ['error' => 'The doctor is on leave on this specific date.'];
        }

        $schedule = aegis_get_doctor_schedule($pdo, $doctor_id, $date);
        if (!$schedule) {
            $day_of_week = $date_obj->format('l');
            return ['error' => "This doctor hasn't set working hours for {$day_of_week}."];
        }

        $duration_min = (int)($schedule['slot_duration'] ?? 30);
        if ($duration_min < 5 || $duration_min > 240) {
            $duration_min = 30;
        }
        $step = $duration_min * 60;

        $booked_stmt = $pdo->prepare(
            "SELECT appointment_date, appointment_time
             FROM appointments
             WHERE doctor_id = ?
               AND DATE(appointment_date) = ?
               AND status IN ('Scheduled', 'Arrived')"
        );
        $booked_stmt->execute([$doctor_id, $date]);
        $booked_ranges = [];
        foreach ($booked_stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $ts = strtotime($b['appointment_date']);
            if ($ts !== false && date('H:i:s', $ts) === '00:00:00' && !empty($b['appointment_time'])) {
                $ts = strtotime($date . ' ' . $b['appointment_time']);
            }
            if ($ts !== false) {
                $booked_ranges[] = $ts;
            }
        }

        $start = strtotime($date . ' ' . $schedule['start_time']);
        $end   = strtotime($date . ' ' . $schedule['end_time']);
        $now   = time();
        $is_today = ($date === date('Y-m-d'));

        $available = [];
        while ($start + $step <= $end) {
            if ($is_today && $start <= $now) {
                $start += $step;
                continue;
            }

            $blocked = false;
            foreach ($booked_ranges as $bts) {
                if (abs($bts - $start) < $step) {
                    $blocked = true;
                    break;
                }
            }

            if (!$blocked) {
                $available[] = [
                    'db_val'  => date('H:i:s', $start),
                    'display' => date('h:i A', $start),
                ];
            }
            $start += $step;
        }

        if (empty($available)) {
            return ['error' => 'Fully booked on this date. Please pick another day.'];
        }

        return ['slots' => $available];
    }
}

if (!function_exists('aegis_transition_appointment_status')) {
    /**
     * Atomically validates role authorization, state transition, and updates status.
     * Creates non-duplicate notifications for relevant transitions.
     */
    function aegis_transition_appointment_status(PDO $pdo, int $appt_id, string $requested_status, array $actor): array
    {
        $new_status = aegis_canonical_status($requested_status);
        if ($appt_id <= 0 || $new_status === '') {
            return ['ok' => false, 'error' => 'Invalid appointment or status.'];
        }

        $role     = strtolower(trim((string)($actor['role'] ?? '')));
        $actor_id = (int)($actor['id'] ?? 0);

        if ($role === 'receptionist' || $role === 'staff') {
            $role = 'reception';
        }

        // Role-level transition permissions
        $role_allowed = [
            'admin'     => ['Arrived', 'Completed', 'Cancelled'],
            'doctor'    => ['Completed', 'Cancelled'],
            'reception' => ['Arrived', 'Cancelled'],
        ];

        if (!isset($role_allowed[$role]) || !in_array($new_status, $role_allowed[$role], true)) {
            return ['ok' => false, 'error' => 'You are not permitted to set that appointment status.'];
        }

        $started_tx = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $started_tx = true;
            }

            $stmt = $pdo->prepare(
                'SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time, a.status, p.name AS patient_name
                 FROM appointments a
                 LEFT JOIN patients p ON a.patient_id = p.patient_id
                 WHERE a.id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$appt_id]);
            $appt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                if ($started_tx) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'error' => 'Appointment not found.'];
            }

            if ($role === 'doctor' && (int)$appt['doctor_id'] !== $actor_id) {
                if ($started_tx) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'error' => 'You can only update appointments assigned to you.'];
            }

            $current_status = aegis_canonical_status($appt['status']);
            $transitions = aegis_allowed_status_transitions();

            if (!isset($transitions[$current_status]) || !in_array($new_status, $transitions[$current_status], true)) {
                if ($started_tx) {
                    $pdo->rollBack();
                }
                return [
                    'ok'    => false,
                    'error' => "Cannot change status from {$current_status} to {$new_status}.",
                ];
            }

            $upd = $pdo->prepare('UPDATE appointments SET status = ? WHERE id = ?');
            $upd->execute([$new_status, $appt_id]);

            // Notify assigned doctor on arrival or external cancellation (non-duplicate)
            $doc_id = (int)($appt['doctor_id'] ?? 0);
            if ($doc_id > 0) {
                $fmt = aegis_format_appt_datetime($appt['appointment_date'] ?? null, $appt['appointment_time'] ?? null);
                $when = $fmt['valid'] ? "{$fmt['date']} {$fmt['time']}" : 'upcoming consultation';
                $patient_label = trim((string)($appt['patient_name'] ?? 'Patient'));

                if ($new_status === 'Arrived') {
                    aegis_notify_once(
                        $pdo,
                        $doc_id,
                        'Patient Arrived',
                        "{$patient_label} has arrived for the {$when} appointment."
                    );
                } elseif ($new_status === 'Cancelled' && $role !== 'doctor') {
                    aegis_notify_once(
                        $pdo,
                        $doc_id,
                        'Appointment Cancelled',
                        "The appointment with {$patient_label} ({$when}) was cancelled by {$role}."
                    );
                }
            }

            if ($started_tx) {
                $pdo->commit();
            }

            return ['ok' => true, 'error' => '', 'status' => $new_status];
        } catch (Throwable $e) {
            if ($started_tx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Appointment transition error: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Unable to update appointment status. Please try again.'];
        }
    }
}
