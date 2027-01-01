<?php
/**
 * Read-only bridge that pulls WhatsApp / Website bookings (and linked OPD queue
 * & patient records) from Convex into Hostinger MySQL so Cortex-Admin continues
 * displaying live WhatsApp bookings seamlessly without touching Convex DB.
 */

const CONVEX_EXTERNAL_SYNC_CUTOFF_MS = 1796889999000;

function ensureExternalSyncIgnoredTable(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS `external_sync_ignored` (
        `entity_type` VARCHAR(32) NOT NULL,
        `external_id` VARCHAR(128) NOT NULL,
        `deleted_at` BIGINT NOT NULL,
        PRIMARY KEY (`entity_type`, `external_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
}

function isExternalIgnored(PDO $pdo, string $entityType, string $externalId): bool {
    if ($externalId === '') return false;
    ensureExternalSyncIgnoredTable($pdo);
    $stmt = $pdo->prepare("SELECT 1 FROM `external_sync_ignored` WHERE `entity_type` = ? AND `external_id` = ? LIMIT 1");
    $stmt->execute([$entityType, $externalId]);
    return (bool)$stmt->fetchColumn();
}

function markExternalIgnored(PDO $pdo, string $entityType, string $externalId): void {
    if ($externalId === '') return;
    ensureExternalSyncIgnoredTable($pdo);
    $stmt = $pdo->prepare("INSERT INTO `external_sync_ignored` (`entity_type`, `external_id`, `deleted_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `deleted_at` = VALUES(`deleted_at`)");
    $stmt->execute([$entityType, $externalId, nowMs()]);
}

function convexHttpQuery(string $path, array $args = []): mixed {
    if (!function_exists('curl_init')) return null;
    $cfg = loadAppConfig();
    $base = rtrim((string)($cfg['convex_url'] ?? getenv('CONVEX_URL') ?: 'https://majestic-setter-702.convex.cloud'), '/');
    if ($base === '') return null;

    $ch = curl_init($base . '/api/query');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'path' => $path,
            'args' => empty($args) ? new stdClass() : $args,
            'format' => 'json',
        ]),
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 4,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    if ($code !== 200 || !$raw) return null;

    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded) || ($decoded['status'] ?? '') !== 'success') return null;
    return $decoded['value'] ?? null;
}

function shouldRunConvexSync(string $scope, int $ttlSeconds = 8): bool {
    $file = sys_get_temp_dir() . '/cortex_convex_sync_' . md5($scope) . '.lock';
    $mtime = @filemtime($file);
    if ($mtime !== false && (time() - $mtime) < $ttlSeconds) {
        return false;
    }
    @touch($file);
    return true;
}

function isExternalBookingAppointment(array $appt): bool {
    $notes = strtolower((string)($appt['notes'] ?? ''));
    $createdMs = (int)floor((float)($appt['_creationTime'] ?? $appt['created_at'] ?? 0));
    return str_contains($notes, 'whatsapp')
        || str_contains($notes, 'website')
        || $createdMs > CONVEX_EXTERNAL_SYNC_CUTOFF_MS;
}

function buildPatientSearchTermsSync(string $name, string $phone, string $ref): string {
    $source = preg_replace('/[^a-z0-9]/', '', strtolower($name . $phone . $ref)) ?? '';
    $len = min(strlen($source), 64);
    $terms = [];
    for ($s = 0; $s < $len; $s++) {
        for ($e = $s + 1; $e <= $len; $e++) {
            $terms[substr($source, $s, $e - $s)] = true;
        }
    }
    return implode(' ', array_keys($terms));
}

function isCompatiblePatientIdentity(array $row, string $phone10, string $normName): bool {
    $rowPhone = normalizePhone10((string)($row['phone_number'] ?? ''));
    $rowName = normalizeNameForIndex((string)($row['name'] ?? ''));
    if ($phone10 !== '' && $rowPhone !== '' && $phone10 === $rowPhone) {
        if ($normName === '' || $rowName === '' || $rowName === $normName) return true;
        return false;
    }
    if ($normName !== '' && $rowName !== '' && $rowName === $normName) {
        return $phone10 === '' || $rowPhone === '' || $phone10 === $rowPhone;
    }
    return $phone10 === '' && $normName === '';
}

function findPatientByRefAliasSync(PDO $pdo, string $ref): ?array {
    $aliases = getReferenceAliases($ref);
    $ph = implode(',', array_fill(0, count($aliases), '?'));
    $st = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` IN ({$ph}) LIMIT 1");
    $st->execute($aliases);
    return $st->fetch() ?: null;
}

function allocateNextUniqueCrxSync(PDO $pdo): string {
    $cStmt = $pdo->query("SELECT * FROM `reference_counter` WHERE `counter_id` = 1 FOR UPDATE");
    $counter = $cStmt->fetch();
    $maxExisting = 2;
    $rows = $pdo->query("SELECT `reference_number` FROM `patients` WHERE `reference_number` LIKE 'CRX%' OR `reference_number` LIKE 'CH%'")->fetchAll();
    foreach ($rows as $r) {
        if (preg_match('/^(?:CRX|CH)(\d+)$/i', trim((string)($r['reference_number'] ?? '')), $m)) {
            $maxExisting = max($maxExisting, (int)$m[1]);
        }
    }
    $nextNumber = max($maxExisting, (int)($counter['current_number'] ?? 0)) + 1;
    while (findPatientByRefAliasSync($pdo, 'CRX' . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT))) {
        $nextNumber++;
    }
    if ($counter) {
        $pdo->prepare("UPDATE `reference_counter` SET `current_number` = ? WHERE `_id` = ?")->execute([$nextNumber, $counter['_id']]);
    } else {
        dbInsert($pdo, 'reference_counter', ['counter_id' => 1, 'current_number' => $nextNumber]);
    }
    return 'CRX' . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT);
}

function ensurePatientFromConvex(PDO $pdo, array $hint, ?array $preloadedConvexPt = null): array {
    $patientId = trim((string)($hint['patientId'] ?? ''));
    $uhid = strtoupper(trim((string)($hint['uhid'] ?? $hint['reference_number'] ?? '')));
    if (str_starts_with($uhid, 'CH')) {
        $uhid = 'CRX' . substr($uhid, 2);
    }
    $name = trim((string)($hint['name'] ?? ''));
    $phone = trim((string)($hint['phone'] ?? $hint['phone_number'] ?? ''));
    $phone10 = normalizePhone10($phone);
    $normName = normalizeNameForIndex($name);

    // 1. Prefer exact phone + name match so a colliding UHID never binds the wrong person.
    if ($phone10 !== '' && $normName !== '') {
        $hash = computeIdentityHash($phone10, $name);
        $stHash = $pdo->prepare("SELECT * FROM `patients` WHERE `identity_hash` = ? LIMIT 1");
        $stHash->execute([$hash]);
        if ($ex = $stHash->fetch()) {
            return ['patientId' => $ex['_id'], 'uhid' => (string)($ex['reference_number'] ?? $uhid)];
        }
        $st = $pdo->prepare("SELECT * FROM `patients` WHERE RIGHT(REGEXP_REPLACE(COALESCE(`phone_number`, ''), '[^0-9]', ''), 10) = ?");
        $st->execute([$phone10]);
        foreach ($st->fetchAll() as $cand) {
            if (normalizeNameForIndex((string)($cand['name'] ?? '')) === $normName) {
                return ['patientId' => $cand['_id'], 'uhid' => (string)($cand['reference_number'] ?? $uhid)];
            }
        }
    }

    if ($patientId !== '') {
        $ex = dbGet($pdo, 'patients', $patientId);
        if ($ex && isCompatiblePatientIdentity($ex, $phone10, $normName)) {
            return ['patientId' => $ex['_id'], 'uhid' => (string)($ex['reference_number'] ?? $uhid)];
        }
    }
    if ($uhid !== '') {
        if ($ex = findPatientByRefAliasSync($pdo, $uhid)) {
            if (isCompatiblePatientIdentity($ex, $phone10, $normName)) {
                return ['patientId' => $ex['_id'], 'uhid' => (string)$ex['reference_number']];
            }
            // Existing UHID belongs to someone else; do not reuse or duplicate it.
            $uhid = '';
        }
    }

    // Use preloaded patient from push webhook if supplied; otherwise fall back to read-only lookup on Convex
    $convexPt = (is_array($preloadedConvexPt) && !empty($preloadedConvexPt['_id'])) ? $preloadedConvexPt : null;
    if (!$convexPt && $patientId !== '') {
        $res = convexHttpQuery('patients:getById', ['id' => $patientId]);
        if (is_array($res) && !empty($res['_id'])) $convexPt = $res;
    }
    if (!$convexPt && $uhid !== '') {
        $res = convexHttpQuery('patients:getByReference', ['reference_number' => $uhid]);
        if (is_array($res) && !empty($res['_id'])) $convexPt = $res;
    }
    if (!$convexPt && $phone !== '') {
        $args = ['phone_number' => $phone];
        if ($name !== '') $args['name'] = $name;
        $res = convexHttpQuery('patients:getByPhoneAndName', $args) ?: convexHttpQuery('patients:getByPhoneNumber', $args);
        if (is_array($res) && !empty($res['_id'])) $convexPt = $res;
    }
    if ($convexPt && !isCompatiblePatientIdentity($convexPt, $phone10, $normName)) {
        $convexPt = null;
    }

    $ptName = trim((string)($convexPt['name'] ?? $name ?: 'Patient'));
    $ptPhone = trim((string)($convexPt['phone_number'] ?? $phone));
    $ptPhone10 = normalizePhone10($ptPhone);
    $ptNormName = normalizeNameForIndex($ptName);
    $ptRef = strtoupper(trim((string)($convexPt['reference_number'] ?? $uhid)));
    if (str_starts_with($ptRef, 'CH')) $ptRef = 'CRX' . substr($ptRef, 2);

    $pdo->beginTransaction();
    try {
        if ($ptRef !== '') {
            if ($existingRefOwner = findPatientByRefAliasSync($pdo, $ptRef)) {
                if (isCompatiblePatientIdentity($existingRefOwner, $ptPhone10, $ptNormName)) {
                    $pdo->commit();
                    return ['patientId' => $existingRefOwner['_id'], 'uhid' => (string)$existingRefOwner['reference_number']];
                }
                // Reference already belongs to a different patient in MySQL; allocate a fresh unique CRX ID.
                $ptRef = '';
            }
        }

        if ($ptRef === '') {
            $ptRef = allocateNextUniqueCrxSync($pdo);
        } elseif (preg_match('/(\d+)$/', $ptRef, $m)) {
            $numVal = (int)$m[1];
            $cStmt = $pdo->query("SELECT * FROM `reference_counter` WHERE `counter_id` = 1 FOR UPDATE");
            $counter = $cStmt->fetch();
            if ($counter && $numVal > (int)($counter['current_number'] ?? 0)) {
                $pdo->prepare("UPDATE `reference_counter` SET `current_number` = ? WHERE `_id` = ?")->execute([$numVal, $counter['_id']]);
            }
        }

        $insertData = [
            '_creationTime' => (int)floor((float)($convexPt['_creationTime'] ?? nowMs())),
            'reference_number' => $ptRef,
            'name' => $ptName,
            'name_lower' => normalizeNameForIndex($ptName),
            'age' => (string)($convexPt['age'] ?? $hint['age'] ?? ''),
            'sex' => (string)($convexPt['sex'] ?? $hint['sex'] ?? 'Male'),
            'phone_number' => $ptPhone,
            'address' => $convexPt['address'] ?? ($hint['address'] ?? null),
            'email' => $convexPt['email'] ?? ($hint['email'] ?? null),
            'whatsapp_number' => $convexPt['whatsapp_number'] ?? ($hint['whatsapp_number'] ?? null),
            'identity_hash' => computeIdentityHash($ptPhone, $ptName),
            'visit_dates_initialized' => 1,
        ];
        if (!empty($convexPt['_id']) && !dbGet($pdo, 'patients', (string)$convexPt['_id'])) {
            $insertData['_id'] = (string)$convexPt['_id'];
        }
        $newId = dbInsert($pdo, 'patients', $insertData, [], ['visit_dates_initialized']);
        dbInsert($pdo, 'patient_search', [
            'patient_id' => $newId,
            'search_terms' => buildPatientSearchTermsSync($ptName, $ptPhone, $ptRef),
        ]);
        $pdo->commit();
        return ['patientId' => $newId, 'uhid' => $ptRef];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['patientId' => $patientId ?: null, 'uhid' => $uhid];
    }
}

function upsertConvexAppointment(PDO $pdo, array $a): ?string {
    $id = (string)($a['_id'] ?? '');
    if ($id === '' || empty($a['name']) || empty($a['phone']) || empty($a['date']) || empty($a['time'])) {
        return null;
    }
    if (!isExternalBookingAppointment($a)) return null;
    if (isExternalIgnored($pdo, 'appointment', $id)) return null;

    $extUpdated = (int)floor((float)($a['updated_at'] ?? $a['created_at'] ?? $a['_creationTime'] ?? 0));
    $existing = dbGet($pdo, 'appointments', $id);
    if (!$existing) {
        $creationMs = (int)floor((float)($a['_creationTime'] ?? $a['created_at'] ?? nowMs()));
        dbInsert($pdo, 'appointments', [
            '_id' => $id,
            '_creationTime' => $creationMs,
            'name' => (string)$a['name'],
            'phone' => (string)$a['phone'],
            'age' => isset($a['age']) ? (string)$a['age'] : null,
            'address' => $a['address'] ?? null,
            'date' => (string)$a['date'],
            'time' => (string)$a['time'],
            'doctor_name' => $a['doctor_name'] ?? null,
            'duration_minutes' => isset($a['duration_minutes']) ? (int)$a['duration_minutes'] : null,
            'dental_problem' => $a['dental_problem'] ?? null,
            'status' => (string)($a['status'] ?? 'CONFIRMED'),
            'notes' => $a['notes'] ?? null,
            'is_offline' => !empty($a['is_offline']) ? 1 : 0,
            'walk_in' => !empty($a['walk_in']) ? 1 : 0,
            'created_at' => (int)floor((float)($a['created_at'] ?? $creationMs)),
            'updated_at' => $extUpdated ?: $creationMs,
        ], [], ['is_offline', 'walk_in']);
        adjustDailyAppointmentCount($pdo, (string)$a['date'], 1);
        return $id;
    }

    $localUpdated = (int)($existing['updated_at'] ?? 0);
    if ($extUpdated > $localUpdated && ($existing['status'] ?? '') !== 'COMPLETED') {
        $patch = [
            'status' => (string)($a['status'] ?? $existing['status'] ?? 'CONFIRMED'),
            'notes' => $a['notes'] ?? ($existing['notes'] ?? null),
            'time' => (string)($a['time'] ?? $existing['time']),
            'doctor_name' => $a['doctor_name'] ?? ($existing['doctor_name'] ?? null),
            'updated_at' => $extUpdated,
        ];
        if (!empty($a['date']) && $a['date'] !== ($existing['date'] ?? '')) {
            adjustDailyAppointmentCount($pdo, $existing['date'] ?? null, -1);
            adjustDailyAppointmentCount($pdo, (string)$a['date'], 1);
            $patch['date'] = (string)$a['date'];
        }
        dbPatch($pdo, 'appointments', $id, $patch);
        if (($patch['status'] ?? '') === 'CANCELLED' || (!empty($patch['date']) && $patch['date'] !== istToday())) {
            $pdo->prepare("UPDATE `opd_queue` SET `status` = 'Cancelled', `updated_at` = ? WHERE (`appointmentId` = ? OR `queue_id` = ?) AND `status` = 'Waiting'")
                ->execute([nowMs(), $id, 'opd_wa_' . $id]);
        }
    }
    return $id;
}

function upsertConvexOpdQueueRow(PDO $pdo, array $q, ?array $preloadedConvexPt = null): void {
    $queueId = trim((string)($q['queue_id'] ?? $q['id'] ?? ''));
    $extId = (string)($q['_id'] ?? '');
    $apptId = (string)($q['appointmentId'] ?? '');
    $createdMs = (int)floor((float)($q['_creationTime'] ?? $q['created_at'] ?? 0));
    $isExternal = str_starts_with($queueId, 'opd_wa_')
        || $createdMs > CONVEX_EXTERNAL_SYNC_CUTOFF_MS;
    if (!$isExternal || $queueId === '') return;
    if (isExternalIgnored($pdo, 'opd_queue', $queueId)) return;

    $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? OR `_id` = ? LIMIT 1");
    $stmt->execute([$queueId, $extId]);
    $existing = $stmt->fetch();

    $extUpdated = (int)floor((float)($q['updated_at'] ?? $q['created_at'] ?? $createdMs));
    if (!$existing) {
        if ($apptId !== '') {
            $chk = $pdo->prepare("SELECT `_id` FROM `opd_queue` WHERE `appointmentId` = ? AND `queue_id` NOT LIKE 'appointment_%' LIMIT 1");
            $chk->execute([$apptId]);
            if ($chk->fetch()) return;
        }
        $pt = ensurePatientFromConvex($pdo, [
            'patientId' => $q['patientId'] ?? '',
            'uhid' => $q['uhid'] ?? '',
            'name' => $q['name'] ?? '',
            'phone' => $q['phone'] ?? '',
            'age' => $q['age'] ?? '',
            'sex' => $q['sex'] ?? 'Male',
            'address' => $q['address'] ?? null,
            'email' => $q['email'] ?? null,
            'whatsapp_number' => $q['whatsapp_number'] ?? null,
        ], $preloadedConvexPt);
        $rowData = [
            '_creationTime' => $createdMs ?: nowMs(),
            'queue_id' => $queueId,
            'token' => (string)($q['token'] ?? '01'),
            'uhid' => (string)($q['uhid'] ?? $pt['uhid'] ?? ''),
            'patientId' => $pt['patientId'] ?? ($q['patientId'] ?? null),
            'appointmentId' => $apptId !== '' ? $apptId : null,
            'name' => (string)($q['name'] ?? ''),
            'age' => (string)($q['age'] ?? '—'),
            'ageUnit' => $q['ageUnit'] ?? 'years',
            'sex' => (string)($q['sex'] ?? 'Male'),
            'phone' => (string)($q['phone'] ?? ''),
            'address' => $q['address'] ?? null,
            'email' => $q['email'] ?? null,
            'whatsapp_number' => $q['whatsapp_number'] ?? null,
            'doctor' => (string)($q['doctor'] ?? ''),
            'department' => (string)($q['department'] ?? ''),
            'priority' => (string)($q['priority'] ?? 'Normal'),
            'visitType' => (string)($q['visitType'] ?? 'Appointment'),
            'status' => (string)($q['status'] ?? 'Waiting'),
            'vitals' => is_array($q['vitals'] ?? null) ? $q['vitals'] : new stdClass(),
            'consultationFee' => $q['consultationFee'] ?? 0,
            'paymentMode' => $q['paymentMode'] ?? 'Pending at Counter',
            'paymentStatus' => $q['paymentStatus'] ?? 'PENDING',
            'registeredAt' => (string)($q['registeredAt'] ?? ''),
            'time' => (string)($q['time'] ?? ''),
            'created_at' => (int)floor((float)($q['created_at'] ?? $createdMs ?: nowMs())),
            'updated_at' => $extUpdated ?: nowMs(),
        ];
        if ($extId !== '' && !dbGet($pdo, 'opd_queue', $extId)) {
            $rowData['_id'] = $extId;
        }
        dbInsert($pdo, 'opd_queue', $rowData, ['vitals']);
        return;
    }

    $localUpdated = (int)($existing['updated_at'] ?? 0);
    if ($extUpdated > $localUpdated) {
        $patch = [];
        if (isset($q['status']) && $q['status'] !== ($existing['status'] ?? '') && ($existing['status'] ?? '') !== 'Completed') {
            $patch['status'] = (string)$q['status'];
        }
        if (($existing['status'] ?? '') === 'Waiting') {
            if (!empty($q['doctor']) && $q['doctor'] !== ($existing['doctor'] ?? '')) {
                $patch['doctor'] = (string)$q['doctor'];
            }
            if (!empty($q['time']) && $q['time'] !== ($existing['time'] ?? '')) {
                $patch['time'] = (string)$q['time'];
            }
            if (!empty($q['token']) && $q['token'] !== ($existing['token'] ?? '')) {
                $patch['token'] = (string)$q['token'];
            }
        }
        if (!empty($patch)) {
            $patch['updated_at'] = $extUpdated;
            dbPatch($pdo, 'opd_queue', $existing['_id'], $patch);
        }
    }
}

function ensureTodayWhatsappAppointmentInQueue(PDO $pdo, array $a, ?array $preloadedConvexPt = null): void {
    $id = (string)($a['_id'] ?? '');
    $notes = (string)($a['notes'] ?? '');
    if ($id === '' || ($a['date'] ?? '') !== istToday()) return;
    if (!str_contains(strtolower($notes), 'whatsapp')) return;
    $status = strtoupper((string)($a['status'] ?? 'CONFIRMED'));
    if ($status === 'CANCELLED' || $status === 'COMPLETED') return;

    $waQueueId = 'opd_wa_' . $id;
    if (isExternalIgnored($pdo, 'opd_queue', $waQueueId)) return;

    $token = '01';
    $hasParsedToken = false;
    if (preg_match('/Token:\s*#?(\d+)/i', $notes, $m)) {
        $token = str_pad($m[1], 2, '0', STR_PAD_LEFT);
        $hasParsedToken = true;
    }
    $doc = (string)($a['doctor_name'] ?? 'Dr. Vipeen Raut');
    $isGyn = str_contains(strtolower($doc), 'shilp') || str_contains(strtolower($doc), 'gyn');
    $timeStr = preg_match('/^\d{2}:\d{2}$/', (string)($a['time'] ?? '')) ? (string)$a['time'] : '09:00';
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $a['date'] . ' ' . $timeStr, new DateTimeZone('Asia/Kolkata'));
    $regIso = $dt ? $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z') : gmdate('Y-m-d\TH:i:s.000\Z');
    $dept = (string)($a['dental_problem'] ?? ($isGyn ? 'Obstetrics & Gynaecology' : 'Orthopaedics & Joint Replacement'));

    $chk = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? OR `appointmentId` = ? LIMIT 1");
    $chk->execute([$waQueueId, $id]);
    if ($existingRow = $chk->fetch()) {
        if (($existingRow['status'] ?? '') === 'Waiting') {
            $patch = [];
            if ((string)($existingRow['time'] ?? '') !== (string)($a['time'] ?? $timeStr)) {
                $patch['time'] = (string)($a['time'] ?? $timeStr);
                $patch['registeredAt'] = $regIso;
            }
            if ((string)($existingRow['doctor'] ?? '') !== $doc) {
                $patch['doctor'] = $doc;
                $patch['department'] = $dept;
            }
            if ($hasParsedToken && (string)($existingRow['token'] ?? '') !== $token) {
                $patch['token'] = $token;
            }
            if (!empty($patch)) {
                $patch['updated_at'] = nowMs();
                dbPatch($pdo, 'opd_queue', $existingRow['_id'], $patch);
            }
        }
        return;
    }

    $uhid = '';
    if (preg_match('/UHID:\s*([A-Z0-9-]+)/i', $notes, $m)) {
        $uhid = strtoupper($m[1]);
    }
    $pt = ensurePatientFromConvex($pdo, [
        'uhid' => $uhid,
        'name' => $a['name'] ?? '',
        'phone' => $a['phone'] ?? '',
        'age' => $a['age'] ?? '',
        'sex' => $isGyn ? 'Female' : 'Male',
        'address' => $a['address'] ?? null,
    ], $preloadedConvexPt);

    $now = nowMs();

    dbInsert($pdo, 'opd_queue', [
        'queue_id' => $waQueueId,
        'token' => $token,
        'uhid' => $pt['uhid'] ?: $uhid,
        'patientId' => $pt['patientId'],
        'appointmentId' => $id,
        'name' => (string)($a['name'] ?? ''),
        'age' => isset($a['age']) ? (string)$a['age'] : '—',
        'ageUnit' => 'years',
        'sex' => $isGyn ? 'Female' : 'Male',
        'phone' => (string)($a['phone'] ?? ''),
        'address' => $a['address'] ?? null,
        'doctor' => $doc,
        'department' => $dept,
        'priority' => 'Normal',
        'visitType' => 'Appointment',
        'status' => 'Waiting',
        'vitals' => new stdClass(),
        'consultationFee' => 0,
        'paymentMode' => 'Pending at Counter',
        'paymentStatus' => 'PENDING',
        'registeredAt' => $regIso,
        'time' => (string)($a['time'] ?? $timeStr),
        'created_at' => (int)floor((float)($a['created_at'] ?? $now)),
        'updated_at' => $now,
    ], ['vitals']);
}

function syncConvexExternalBookings(PDO $pdo, ?string $date = null, bool $force = false): array {
    $targetDate = ($date !== null && $date !== '') ? $date : istToday();
    $scope = 'date_' . $targetDate;
    if (!$force && !shouldRunConvexSync($scope, 8)) {
        return ['skipped' => true];
    }

    $syncedAppts = 0;
    $syncedQueue = 0;
    try {
        $seenAppts = [];
        $listGlobal = ($date === null || $date === '') || shouldRunConvexSync('global_list', 15);
        if ($listGlobal) {
            $recent = convexHttpQuery('appointments:list', []);
            if (is_array($recent)) {
                foreach ($recent as $a) {
                    if (is_array($a) && !empty($a['_id'])) {
                        $seenAppts[$a['_id']] = $a;
                    }
                }
            }
        }

        $byDate = convexHttpQuery('appointments:getByDate', ['date' => $targetDate]);
        if (is_array($byDate)) {
            foreach ($byDate as $a) {
                if (is_array($a) && !empty($a['_id'])) {
                    $seenAppts[$a['_id']] = $a;
                }
            }
        }

        $queueRows = convexHttpQuery('opd_queue:list', ['date' => $targetDate]);
        if (is_array($queueRows)) {
            foreach ($queueRows as $q) {
                if (is_array($q)) {
                    upsertConvexOpdQueueRow($pdo, $q);
                    $syncedQueue++;
                }
            }
        }

        foreach ($seenAppts as $a) {
            if (upsertConvexAppointment($pdo, $a) !== null) {
                $syncedAppts++;
                ensureTodayWhatsappAppointmentInQueue($pdo, $a);
            }
        }
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }

    return ['skipped' => false, 'appointments' => $syncedAppts, 'queue' => $syncedQueue];
}

function handleConvexWebhookEvent(PDO $pdo, array $payload): array {
    $type = (string)($payload['type'] ?? '');
    $action = (string)($payload['action'] ?? 'upsert');
    $patient = is_array($payload['patient'] ?? null) ? $payload['patient'] : null;

    if ($type === 'appointment') {
        if ($action === 'remove') {
            $id = trim((string)($payload['id'] ?? ''));
            if ($id === '') {
                return ['ok' => false, 'reason' => 'missing_id'];
            }
            markExternalIgnored($pdo, 'appointment', $id);
            $existing = dbGet($pdo, 'appointments', $id);
            if ($existing) {
                $pdo->prepare("DELETE FROM `appointments` WHERE `_id` = ?")->execute([$id]);
                if (!empty($existing['date']) && strtoupper((string)($existing['status'] ?? '')) !== 'CANCELLED') {
                    adjustDailyAppointmentCount($pdo, $existing['date'], -1);
                }
            }
            $pdo->prepare("UPDATE `opd_queue` SET `status` = 'Cancelled', `updated_at` = ? WHERE (`appointmentId` = ? OR `queue_id` = ?) AND `status` = 'Waiting'")
                ->execute([nowMs(), $id, 'opd_wa_' . $id]);
            return ['ok' => true, 'type' => 'appointment', 'action' => 'remove', 'id' => $id];
        }

        $appt = is_array($payload['appointment'] ?? null) ? $payload['appointment'] : null;
        if (!$appt) {
            return ['ok' => false, 'reason' => 'missing_appointment'];
        }
        $syncedId = upsertConvexAppointment($pdo, $appt);
        if ($syncedId !== null) {
            ensureTodayWhatsappAppointmentInQueue($pdo, $appt, $patient);
        }
        return [
            'ok' => true,
            'type' => 'appointment',
            'action' => 'upsert',
            'synced' => $syncedId !== null,
            'id' => $syncedId,
        ];
    }

    if ($type === 'opd_queue') {
        if ($action === 'remove') {
            $queueId = trim((string)($payload['queue_id'] ?? ''));
            if ($queueId === '') {
                return ['ok' => false, 'reason' => 'missing_queue_id'];
            }
            markExternalIgnored($pdo, 'opd_queue', $queueId);
            $pdo->prepare("DELETE FROM `opd_queue` WHERE `queue_id` = ? OR `_id` = ?")->execute([$queueId, $queueId]);
            return ['ok' => true, 'type' => 'opd_queue', 'action' => 'remove', 'queue_id' => $queueId];
        }

        $q = is_array($payload['opd_queue'] ?? null) ? $payload['opd_queue'] : null;
        if (!$q) {
            return ['ok' => false, 'reason' => 'missing_opd_queue'];
        }
        upsertConvexOpdQueueRow($pdo, $q, $patient);
        return [
            'ok' => true,
            'type' => 'opd_queue',
            'action' => 'upsert',
            'queue_id' => (string)($q['queue_id'] ?? $q['id'] ?? ''),
        ];
    }

    return ['ok' => false, 'reason' => 'unsupported_type'];
}
