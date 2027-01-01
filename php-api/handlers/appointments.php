<?php
require_once __DIR__ . '/../convex_sync.php';

$castAppt = static fn(?array $r): ?array => decodeDoc($r, [], ['is_offline', 'walk_in'], [], ['duration_minutes', 'reminder_minutes_before', 'created_at', 'updated_at']);

return [
    'syncFromConvex' => static function (PDO $pdo, array $args): array {
        return syncConvexExternalBookings($pdo, !empty($args['date']) ? (string)$args['date'] : null, true);
    },

    'getBookedSlots' => static function (PDO $pdo, array $args): array {
        $date = (string)($args['date'] ?? '');
        $doc = $args['doctor_name'] ?? null;
        $stmt = $pdo->prepare("SELECT `time`, `status`, `walk_in`, `doctor_name` FROM `appointments` WHERE `date` = ?");
        $stmt->execute([$date]);
        $slots = [];
        foreach ($stmt->fetchAll() as $a) {
            if (!isset($a['time']) || $a['time'] === '') continue;
            if (($a['status'] ?? '') === 'CANCELLED') continue;
            if (!empty($a['walk_in'])) continue;
            if ($doc && ($a['doctor_name'] ?? '') !== $doc) continue;
            $slots[] = $a['time'];
        }
        return $slots;
    },

    'create' => static function (PDO $pdo, array $args): string {
        $doc = $args['doctor_name'] ?? null;
        $date = (string)($args['date'] ?? '');
        $time = (string)($args['time'] ?? '');
        $stmt = $pdo->prepare("SELECT `_id`, `status`, `walk_in` FROM `appointments` WHERE `doctor_name` <=> ? AND `date` = ? AND `time` = ?");
        $stmt->execute([$doc, $date, $time]);
        foreach ($stmt->fetchAll() as $a) {
            if (($a['status'] ?? '') !== 'CANCELLED' && empty($a['walk_in'])) {
                throw new RuntimeException('This slot is already booked for this doctor.');
            }
        }

        $now = nowMs();
        $id = dbInsert($pdo, 'appointments', [
            'name' => $args['name'],
            'phone' => $args['phone'],
            'age' => isset($args['age']) ? (string)$args['age'] : null,
            'address' => $args['address'] ?? null,
            'date' => $date,
            'time' => $time,
            'doctor_name' => $doc,
            'duration_minutes' => $args['duration_minutes'] ?? null,
            'dental_problem' => $args['dental_problem'] ?? null,
            'status' => $args['status'] ?? 'CONFIRMED',
            'notes' => $args['notes'] ?? null,
            'is_offline' => !empty($args['is_offline']) ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        adjustDailyAppointmentCount($pdo, $date, 1);
        return $id;
    },

    'getDailyCounts' => static function (PDO $pdo, array $args): array|stdClass {
        if (!empty($args['startDate']) && !empty($args['endDate'])) {
            $stmt = $pdo->prepare("SELECT `date`, `count` FROM `appointment_daily_counts` WHERE `date` >= ? AND `date` <= ?");
            $stmt->execute([$args['startDate'], $args['endDate']]);
        } else {
            $stmt = $pdo->query("SELECT `date`, `count` FROM `appointment_daily_counts`");
        }
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            if ((int)$row['count'] > 0) $counts[$row['date']] = (int)$row['count'];
        }
        return empty($counts) ? new stdClass() : $counts;
    },

    'rebuildDailyCounts' => static function (PDO $pdo): array {
        $all = $pdo->query("SELECT `name`, `phone`, `date`, `time` FROM `appointments`")->fetchAll();
        $totals = [];
        foreach ($all as $a) {
            if (is_string($a['name']) && is_string($a['phone']) && is_string($a['date']) && is_string($a['time'])) {
                $totals[$a['date']] = ($totals[$a['date']] ?? 0) + 1;
            }
        }
        $pdo->exec("DELETE FROM `appointment_daily_counts`");
        $now = nowMs();
        foreach ($totals as $date => $count) {
            dbInsert($pdo, 'appointment_daily_counts', ['date' => $date, 'count' => $count, 'updated_at' => $now]);
        }
        return ['dates' => count($totals), 'totalAppointments' => count($all)];
    },

    'list' => static function (PDO $pdo) use ($castAppt): array {
        $rows = $pdo->query("SELECT * FROM `appointments` WHERE `name` IS NOT NULL AND `phone` IS NOT NULL AND `date` IS NOT NULL AND `time` IS NOT NULL ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll();
        return array_map($castAppt, $rows);
    },

    'getByDate' => static function (PDO $pdo, array $args) use ($castAppt): array {
        $date = (string)($args['date'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM `appointments` WHERE `date` = ? ORDER BY `_creationTime` ASC");
        $stmt->execute([$date]);
        return array_map($castAppt, $stmt->fetchAll());
    },

    'getById' => static function (PDO $pdo, array $args) use ($castAppt): ?array {
        return $castAppt(dbGet($pdo, 'appointments', (string)($args['id'] ?? '')));
    },

    'update' => static function (PDO $pdo, array $args): string {
        $id = (string)($args['id'] ?? '');
        $current = dbGet($pdo, 'appointments', $id);
        if (!$current) throw new RuntimeException('Appointment not found');
        $sex = $args['sex'] ?? null;
        unset($args['id'], $args['sex']);

        if (isset($args['date']) || isset($args['time']) || isset($args['doctor_name']) || isset($args['status'])) {
            if (!isset($current['date']) || !isset($current['time'])) {
                throw new RuntimeException('This legacy appointment must be opened and saved once before it can be rescheduled.');
            }
            $newDate = $args['date'] ?? $current['date'];
            $newTime = $args['time'] ?? $current['time'];
            $newDoc = $args['doctor_name'] ?? $current['doctor_name'];
            $newStatus = $args['status'] ?? $current['status'];
            if ($newStatus !== 'CANCELLED') {
                $stmt = $pdo->prepare("SELECT `_id`, `status`, `walk_in` FROM `appointments` WHERE `doctor_name` <=> ? AND `date` = ? AND `time` = ? AND `_id` != ?");
                $stmt->execute([$newDoc, $newDate, $newTime, $id]);
                foreach ($stmt->fetchAll() as $a) {
                    if (($a['status'] ?? '') !== 'CANCELLED' && empty($a['walk_in'])) {
                        throw new RuntimeException('This slot is already booked for this doctor.');
                    }
                }
            }
        }

        if (isset($args['age'])) $args['age'] = (string)$args['age'];
        $args['updated_at'] = nowMs();
        dbPatch($pdo, 'appointments', $id, $args, [], ['is_offline', 'walk_in']);
        if (!empty($args['date']) && $args['date'] !== ($current['date'] ?? '')) {
            adjustDailyAppointmentCount($pdo, $current['date'] ?? null, -1);
            adjustDailyAppointmentCount($pdo, $args['date'], 1);
        }

        if (
            isset($args['name']) ||
            isset($args['phone']) ||
            isset($args['age']) ||
            array_key_exists('address', $args) ||
            $sex !== null ||
            isset($args['doctor_name']) ||
            isset($args['time'])
        ) {
            syncPatientFromAppointmentUpdateSql($pdo, [
                'appointmentId' => $id,
                'oldName' => $current['name'] ?? '',
                'oldPhone' => $current['phone'] ?? '',
                'name' => $args['name'] ?? null,
                'phone' => $args['phone'] ?? null,
                'age' => $args['age'] ?? null,
                'sex' => $sex,
                'address' => $args['address'] ?? null,
                'doctor_name' => $args['doctor_name'] ?? null,
                'time' => $args['time'] ?? null,
            ]);
        }
        return $id;
    },

    'remove' => static function (PDO $pdo, array $args): void {
        $id = (string)($args['id'] ?? '');
        $existing = dbGet($pdo, 'appointments', $id);
        markExternalIgnored($pdo, 'appointment', $id);
        $pdo->prepare("DELETE FROM `appointments` WHERE `_id` = ?")->execute([$id]);
        if (!empty($existing['date'])) {
            adjustDailyAppointmentCount($pdo, $existing['date'], -1);
        }
    },
];
