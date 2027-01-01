<?php
/**
 * Hostinger PHP 8.3 API Bootstrap for Cortex Hospital / Svaasth-HMS
 */

function loadAppConfig(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $localFile = __DIR__ . '/config.php';
    if (file_exists($localFile)) {
        $cfg = require $localFile;
    } else {
        $cfg = require __DIR__ . '/config.example.php';
    }
    return $cfg;
}

function applyCorsHeaders(): void {
    $cfg = loadAppConfig();
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
    $allowed = $cfg['cors_origin'] ?? '*';
    header('Access-Control-Allow-Origin: ' . ($allowed === '*' ? ($origin ?: '*') : $allowed));
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    header('Access-Control-Allow-Credentials: true');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function getDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $cfg = loadAppConfig();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $cfg['db_host'] ?? 'localhost',
        (int)($cfg['db_port'] ?? 3306),
        $cfg['db_name'] ?? 'u132569557_cortex_hms'
    );
    $pdo = new PDO($dsn, $cfg['db_user'] ?? '', $cfg['db_pass'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function nowMs(): int {
    return (int)round(microtime(true) * 1000);
}

function genId(string $prefix = 'hx'): string {
    return $prefix . '_' . bin2hex(random_bytes(12));
}

function istToday(): string {
    $dt = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    return $dt->format('Y-m-d');
}

function istBoundsIso(string $dateYmd): array {
    $tz = new DateTimeZone('Asia/Kolkata');
    $utc = new DateTimeZone('UTC');
    $start = new DateTimeImmutable($dateYmd . ' 00:00:00', $tz);
    $end = $start->modify('+1 day');
    return [
        $start->setTimezone($utc)->format('Y-m-d\TH:i:s.000\Z'),
        $end->setTimezone($utc)->format('Y-m-d\TH:i:s.000\Z'),
        $start->getTimestamp() * 1000,
        $end->getTimestamp() * 1000 - 1,
    ];
}

function normalizePhone10(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
}

function normalizeNameForIndex(string $name): string {
    return trim(preg_replace('/\s+/', ' ', strtolower($name)) ?? '');
}

function normalizeNameForHash(string $name): string {
    $s = trim(strtolower($name));
    $s = preg_replace('/^(mr|mrs|ms|miss|dr|smt|shri)\.?\s+/i', '', $s) ?? $s;
    return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
}

function fnv1a64Hex(string $input): string {
    $h1 = 0x811c9dc5;
    $h2 = 0x01000193;
    $len = strlen($input);
    for ($i = 0; $i < $len; $i++) {
        $c = ord($input[$i]);
        $h1 = ($h1 ^ $c) & 0xffffffff;
        // 32-bit unsigned multiply with 0x01000193 (16777619)
        $h1 = (($h1 * 0x01000193) & 0xffffffff);
        $h2 = ($h2 ^ (($c + $i) & 0xff)) & 0xffffffff;
        $h2 = (($h2 * 0x85ebca6b) & 0xffffffff);
    }
    return sprintf('%08x%08x', $h1 & 0xffffffff, $h2 & 0xffffffff);
}

function computeIdentityHash(string $phone, string $name): string {
    return fnv1a64Hex(normalizePhone10($phone) . '_' . normalizeNameForHash($name));
}

function getReferenceAliases(string $ref): array {
    $norm = strtoupper(trim($ref));
    if (str_starts_with($norm, 'CH')) {
        return [$norm, 'CRX' . substr($norm, 2)];
    }
    if (str_starts_with($norm, 'CRX')) {
        return [$norm, 'CH' . substr($norm, 3)];
    }
    return [$norm];
}

function encodeJsonCol(mixed $val): ?string {
    if ($val === null) return null;
    if (is_string($val)) return $val;
    return json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function decodeDoc(?array $row, array $jsonFields = [], array $boolFields = [], array $floatFields = [], array $intFields = []): ?array {
    if ($row === null) return null;
    if (isset($row['_creationTime'])) {
        $row['_creationTime'] = (int)$row['_creationTime'];
    }
    foreach ($jsonFields as $f) {
        if (array_key_exists($f, $row) && is_string($row[$f])) {
            $decoded = json_decode($row[$f], true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $row[$f] = $decoded;
            }
        }
    }
    foreach ($boolFields as $f) {
        if (array_key_exists($f, $row) && $row[$f] !== null) {
            $row[$f] = (bool)(int)$row[$f];
        }
    }
    foreach ($floatFields as $f) {
        if (array_key_exists($f, $row) && $row[$f] !== null) {
            $row[$f] = (float)$row[$f];
        }
    }
    foreach ($intFields as $f) {
        if (array_key_exists($f, $row) && $row[$f] !== null) {
            $row[$f] = (int)$row[$f];
        }
    }
    // Omit null optional keys to behave cleanly like Convex optional fields
    foreach ($row as $k => $v) {
        if ($v === null) {
            unset($row[$k]);
        }
    }
    return $row;
}

function dbInsert(PDO $pdo, string $table, array $data, array $jsonFields = [], array $boolFields = []): string {
    $id = $data['_id'] ?? genId(substr($table, 0, 3));
    $creationTime = $data['_creationTime'] ?? nowMs();
    $data['_id'] = $id;
    $data['_creationTime'] = $creationTime;

    $cols = [];
    $vals = [];
    foreach ($data as $k => $v) {
        if ($v === null) continue;
        $cols[] = "`{$k}`";
        if (in_array($k, $jsonFields, true)) {
            $vals[] = encodeJsonCol($v);
        } elseif (in_array($k, $boolFields, true)) {
            $vals[] = $v ? 1 : 0;
        } elseif (is_bool($v)) {
            $vals[] = $v ? 1 : 0;
        } elseif (is_array($v) || is_object($v)) {
            $vals[] = encodeJsonCol($v);
        } else {
            $vals[] = $v;
        }
    }
    $placeholders = implode(', ', array_fill(0, count($cols), '?'));
    $sql = "INSERT INTO `{$table}` (" . implode(', ', $cols) . ") VALUES ({$placeholders})";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    return $id;
}

function dbPatch(PDO $pdo, string $table, string $id, array $updates, array $jsonFields = [], array $boolFields = []): void {
    if (empty($updates)) return;
    $sets = [];
    $vals = [];
    foreach ($updates as $k => $v) {
        if ($k === '_id' || $k === '_creationTime') continue;
        $sets[] = "`{$k}` = ?";
        if ($v === null) {
            $vals[] = null;
        } elseif (in_array($k, $jsonFields, true)) {
            $vals[] = encodeJsonCol($v);
        } elseif (in_array($k, $boolFields, true)) {
            $vals[] = $v ? 1 : 0;
        } elseif (is_bool($v)) {
            $vals[] = $v ? 1 : 0;
        } elseif (is_array($v) || is_object($v)) {
            $vals[] = encodeJsonCol($v);
        } else {
            $vals[] = $v;
        }
    }
    if (empty($sets)) return;
    $vals[] = $id;
    $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE `_id` = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
}

function dbGet(PDO $pdo, string $table, string $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `_id` = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function jsonResponse(mixed $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function adjustDailyAppointmentCount(PDO $pdo, ?string $date, int $delta): void {
    if (!$date || $delta === 0) return;
    $stmt = $pdo->prepare("SELECT * FROM `appointment_daily_counts` WHERE `date` = ? LIMIT 1");
    $stmt->execute([$date]);
    $existing = $stmt->fetch();
    $now = nowMs();
    if ($existing) {
        $nextCount = max(0, (int)$existing['count'] + $delta);
        if ($nextCount === 0) {
            $pdo->prepare("DELETE FROM `appointment_daily_counts` WHERE `_id` = ?")->execute([$existing['_id']]);
        } else {
            $pdo->prepare("UPDATE `appointment_daily_counts` SET `count` = ?, `updated_at` = ? WHERE `_id` = ?")
                ->execute([$nextCount, $now, $existing['_id']]);
        }
    } elseif ($delta > 0) {
        dbInsert($pdo, 'appointment_daily_counts', [
            'date' => $date,
            'count' => $delta,
            'updated_at' => $now,
        ]);
    }
}

function requireBillEncounter(PDO $pdo, array $bill): array {
    $ref = $bill['reference_number'] ?? '';
    $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` = ? LIMIT 1");
    $stmt->execute([$ref]);
    $patient = $stmt->fetch();
    if (!$patient) {
        throw new RuntimeException('A registered patient is required before taking payment.');
    }
    $rxId = (string)($bill['prescription_id'] ?? '');
    if ($rxId === 'IPD_DIRECT') {
        $s = $pdo->prepare("SELECT `_id` FROM `ipd_admissions` WHERE `uhid` = ? LIMIT 1");
        $s->execute([$ref]);
        if (!$s->fetch()) {
            throw new RuntimeException('A linked admission is required before taking payment.');
        }
        return $patient;
    }
    $visitId = str_starts_with($rxId, 'OPD_VISIT:') ? substr($rxId, strlen('OPD_VISIT:')) : '';
    if ($visitId === '') {
        $rx = dbGet($pdo, 'prescriptions', $rxId);
        if (!$rx || ($rx['reference_number'] ?? '') !== $ref) {
            throw new RuntimeException('This bill must be linked to the patient’s OPD visit before taking payment.');
        }
        $visitId = (string)($rx['opd_visit_id'] ?? '');
    }
    $visit = null;
    if ($visitId !== '') {
        $vs = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
        $vs->execute([$visitId]);
        $visit = $vs->fetch() ?: null;
    }
    if (!$visit || ($visit['uhid'] ?? '') !== $ref) {
        throw new RuntimeException('This bill must be linked to the patient’s OPD visit before taking payment.');
    }
    return $patient;
}

function stripSalutationAndCollapse(string $name): string {
    $s = trim(strtolower($name));
    $s = preg_replace('/^(mr|mrs|ms|miss|dr|smt|shri)\.?\s+/i', '', $s) ?? $s;
    $s = preg_replace('/[^a-z0-9\s]/', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? '');
}

function isFuzzySamePersonName(?string $nameA, ?string $nameB): bool {
    $normA = normalizeNameForHash((string)$nameA);
    $normB = normalizeNameForHash((string)$nameB);
    if ($normA === '' || $normB === '') return false;
    if ($normA === $normB) return true;
    if (strlen($normA) >= 4 && strlen($normB) >= 4 && (str_contains($normA, $normB) || str_contains($normB, $normA))) {
        return true;
    }

    $tokensA = array_values(array_filter(explode(' ', stripSalutationAndCollapse((string)$nameA)), static fn($t) => $t !== ''));
    $tokensB = array_values(array_filter(explode(' ', stripSalutationAndCollapse((string)$nameB)), static fn($t) => $t !== ''));
    if (count($tokensA) >= 2 && count($tokensB) >= 2) {
        $firstA = $tokensA[0];
        $firstB = $tokensB[0];
        $firstMatches = $firstA === $firstB || (min(strlen($firstA), strlen($firstB)) >= 5 && levenshtein($firstA, $firstB) <= 1);
        if ($firstMatches) {
            $restA = implode('', array_slice($tokensA, 1));
            $restB = implode('', array_slice($tokensB, 1));
            if ($restA === $restB) return true;
            if (max(strlen($restA), strlen($restB)) >= 5 && levenshtein($restA, $restB) <= 2) {
                return true;
            }
        }
    }
    return false;
}

function buildPatientSearchTermsSql(string $name, string $phone, string $ref): string {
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

function syncPatientSearchSql(PDO $pdo, string $patientId, string $terms): void {
    $stmt = $pdo->prepare("SELECT `_id` FROM `patient_search` WHERE `patient_id` = ? LIMIT 1");
    $stmt->execute([$patientId]);
    $existing = $stmt->fetch();
    if ($existing) {
        dbPatch($pdo, 'patient_search', $existing['_id'], ['search_terms' => $terms]);
    } else {
        dbInsert($pdo, 'patient_search', ['patient_id' => $patientId, 'search_terms' => $terms]);
    }
}

function syncRelatedPatientRecordsSql(PDO $pdo, array $params): void {
    $patientDoc = $params['patientDoc'] ?? null;
    $refRaw = trim((string)($params['referenceNumber'] ?? ($patientDoc['reference_number'] ?? '')));
    $refNorm = preg_replace('/^CH/i', 'CRX', strtoupper($refRaw)) ?? strtoupper($refRaw);
    $refAliases = $refNorm !== '' ? array_values(array_unique(array_filter([$refRaw, $refNorm, ...getReferenceAliases($refNorm)]))) : [];

    $oldName = trim((string)($params['oldName'] ?? ($patientDoc['name'] ?? '')));
    $oldPhoneRaw = trim((string)($params['oldPhone'] ?? ($patientDoc['phone_number'] ?? '')));
    $oldPhone10 = normalizePhone10($oldPhoneRaw);

    $nextName = trim((string)($params['name'] ?? ($patientDoc['name'] ?? '')));
    $nextPhoneRaw = trim((string)($params['phone_number'] ?? ($patientDoc['phone_number'] ?? '')));
    $nextPhone10 = normalizePhone10($nextPhoneRaw) ?: $nextPhoneRaw;
    $nextAge = array_key_exists('age', $params) && $params['age'] !== null
        ? trim((string)$params['age'])
        : (isset($patientDoc['age']) ? trim((string)$patientDoc['age']) : null);
    $nextSex = $params['sex'] ?? ($patientDoc['sex'] ?? null);
    $nextAddress = array_key_exists('address', $params) ? $params['address'] : ($patientDoc['address'] ?? null);
    $nextEmail = array_key_exists('email', $params) ? $params['email'] : ($patientDoc['email'] ?? null);

    // 1. Update all prescriptions (active + all past prescriptions) belonging to this patient
    $rxRows = [];
    if (!empty($refAliases)) {
        $ph = implode(',', array_fill(0, count($refAliases), '?'));
        $s = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `reference_number` IN ({$ph})");
        $s->execute($refAliases);
        foreach ($s->fetchAll() as $r) {
            $rxRows[$r['_id']] = $r;
        }
    }
    $phoneQueries = array_values(array_unique(array_filter([$oldPhoneRaw, $oldPhone10, $nextPhoneRaw, $nextPhone10])));
    if (!empty($phoneQueries)) {
        $ph = implode(',', array_fill(0, count($phoneQueries), '?'));
        $s = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `phone_number` IN ({$ph})");
        $s->execute($phoneQueries);
        foreach ($s->fetchAll() as $r) {
            $rxRef = preg_replace('/^CH/i', 'CRX', strtoupper(trim((string)($r['reference_number'] ?? '')))) ?? '';
            if ($refNorm !== '' && $rxRef !== '' && $rxRef !== $refNorm) continue;
            $matchesName =
                ($oldName !== '' && isFuzzySamePersonName($r['patient_name'] ?? '', $oldName)) ||
                ($nextName !== '' && isFuzzySamePersonName($r['patient_name'] ?? '', $nextName));
            if ($matchesName || ($refNorm !== '' && $rxRef === $refNorm)) {
                $rxRows[$r['_id']] = $r;
            }
        }
    }

    foreach ($rxRows as $rx) {
        $rxPatch = [];
        if ($nextName !== '' && ($rx['patient_name'] ?? '') !== $nextName) $rxPatch['patient_name'] = $nextName;
        if ($nextPhone10 !== '' && ($rx['phone_number'] ?? '') !== $nextPhone10) $rxPatch['phone_number'] = $nextPhone10;
        if ($nextAge !== null && $nextAge !== '' && $nextAge !== '0' && ($rx['age'] ?? '') !== $nextAge) $rxPatch['age'] = $nextAge;
        if ($nextSex && ($rx['sex'] ?? '') !== $nextSex) $rxPatch['sex'] = $nextSex;
        if ($nextEmail !== null && ($rx['email'] ?? null) !== $nextEmail) $rxPatch['email'] = $nextEmail;
        if ($refNorm !== '' && empty($rx['reference_number'])) $rxPatch['reference_number'] = $refNorm;
        if (!empty($rxPatch)) {
            dbPatch($pdo, 'prescriptions', $rx['_id'], $rxPatch);
        }
    }

    // 2. Update matching opd_queue entries
    $patientIdStr = $patientDoc['_id'] ?? null;
    $qRows = $pdo->query("SELECT * FROM `opd_queue` ORDER BY `_creationTime` DESC LIMIT 250")->fetchAll();
    foreach ($qRows as $qItem) {
        $qRef = preg_replace('/^CH/i', 'CRX', strtoupper(trim((string)($qItem['uhid'] ?? '')))) ?? '';
        $qPhone10 = normalizePhone10((string)($qItem['phone'] ?? ''));
        $matchesPatientId = $patientIdStr && !empty($qItem['patientId']) && (string)$qItem['patientId'] === (string)$patientIdStr;
        $matchesRef = $refNorm !== '' && $qRef !== '' && $qRef === $refNorm;
        $matchesPhoneAndName =
            ($oldPhone10 !== '' && $qPhone10 === $oldPhone10) &&
            (($oldName !== '' && isFuzzySamePersonName($qItem['name'] ?? '', $oldName)) ||
                ($nextName !== '' && isFuzzySamePersonName($qItem['name'] ?? '', $nextName)));
        if (!$matchesPatientId && !$matchesRef && !$matchesPhoneAndName) continue;

        $qPatch = [];
        if ($nextName !== '' && ($qItem['name'] ?? '') !== $nextName) $qPatch['name'] = $nextName;
        if ($nextPhone10 !== '' && ($qItem['phone'] ?? '') !== $nextPhone10) $qPatch['phone'] = $nextPhone10;
        if ($nextAge !== null && $nextAge !== '' && $nextAge !== '0' && ($qItem['age'] ?? '') !== $nextAge) $qPatch['age'] = $nextAge;
        if ($nextSex && ($qItem['sex'] ?? '') !== $nextSex) $qPatch['sex'] = $nextSex;
        if ($nextAddress !== null && ($qItem['address'] ?? null) !== $nextAddress) $qPatch['address'] = $nextAddress;
        if ($nextEmail !== null && ($qItem['email'] ?? null) !== $nextEmail) $qPatch['email'] = $nextEmail;
        if (!empty($qPatch)) {
            $qPatch['updated_at'] = nowMs();
            dbPatch($pdo, 'opd_queue', $qItem['_id'], $qPatch);
        }
    }

    // 3. Optionally update appointments (when edited from Patients directory)
    if (!empty($params['syncAppointments']) && !empty($phoneQueries)) {
        $ph = implode(',', array_fill(0, count($phoneQueries), '?'));
        $aStmt = $pdo->prepare("SELECT * FROM `appointments` WHERE `phone` IN ({$ph})");
        $aStmt->execute($phoneQueries);
        foreach ($aStmt->fetchAll() as $appt) {
            $matchesName =
                ($oldName !== '' && isFuzzySamePersonName($appt['name'] ?? '', $oldName)) ||
                ($nextName !== '' && isFuzzySamePersonName($appt['name'] ?? '', $nextName));
            if (!$matchesName) continue;
            $aPatch = [];
            if ($nextName !== '' && ($appt['name'] ?? '') !== $nextName) $aPatch['name'] = $nextName;
            if ($nextPhone10 !== '' && ($appt['phone'] ?? '') !== $nextPhone10) $aPatch['phone'] = $nextPhone10;
            if ($nextAge !== null && $nextAge !== '' && $nextAge !== '0' && (string)($appt['age'] ?? '') !== $nextAge) $aPatch['age'] = $nextAge;
            if ($nextAddress !== null && ($appt['address'] ?? null) !== $nextAddress) $aPatch['address'] = $nextAddress;
            if (!empty($aPatch)) {
                $aPatch['updated_at'] = nowMs();
                dbPatch($pdo, 'appointments', $appt['_id'], $aPatch);
            }
        }
    }
}

function syncPatientFromAppointmentUpdateSql(PDO $pdo, array $params): void {
    $apptId = (string)$params['appointmentId'];
    $oldName = trim((string)($params['oldName'] ?? ''));
    $oldPhoneRaw = trim((string)($params['oldPhone'] ?? ''));
    $oldPhone10 = normalizePhone10($oldPhoneRaw);

    $nextName = trim((string)($params['name'] ?? $oldName));
    $nextPhoneRaw = trim((string)($params['phone'] ?? $oldPhoneRaw));
    $nextPhone10 = normalizePhone10($nextPhoneRaw) ?: $nextPhoneRaw;
    $nextAge = array_key_exists('age', $params) && $params['age'] !== null ? trim((string)$params['age']) : null;
    $nextSex = $params['sex'] ?? null;
    $nextAddress = $params['address'] ?? null;

    $qStmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `appointmentId` = ? OR `queue_id` IN (?, ?)");
    $qStmt->execute([$apptId, 'appointment_' . $apptId, 'opd_wa_' . $apptId]);
    $linkedQueue = $qStmt->fetchAll();

    $linkedPatientId = null;
    $linkedUhid = null;
    foreach ($linkedQueue as $qItem) {
        if (!$linkedPatientId && !empty($qItem['patientId'])) $linkedPatientId = (string)$qItem['patientId'];
        if (!$linkedUhid && !empty($qItem['uhid'])) $linkedUhid = trim((string)$qItem['uhid']);
        $qPatch = [];
        if ($nextName !== '' && ($qItem['name'] ?? '') !== $nextName) $qPatch['name'] = $nextName;
        if ($nextPhone10 !== '' && ($qItem['phone'] ?? '') !== $nextPhone10) $qPatch['phone'] = $nextPhone10;
        if ($nextAge !== null && $nextAge !== '' && $nextAge !== '0' && ($qItem['age'] ?? '') !== $nextAge) $qPatch['age'] = $nextAge;
        if ($nextSex && ($qItem['sex'] ?? '') !== $nextSex) $qPatch['sex'] = $nextSex;
        if ($nextAddress !== null && ($qItem['address'] ?? null) !== $nextAddress) $qPatch['address'] = $nextAddress;
        if (!empty($params['doctor_name']) && ($qItem['doctor'] ?? '') !== $params['doctor_name']) $qPatch['doctor'] = $params['doctor_name'];
        if (!empty($params['time']) && ($qItem['time'] ?? '') !== $params['time']) $qPatch['time'] = $params['time'];
        if (!empty($qPatch)) {
            $qPatch['updated_at'] = nowMs();
            dbPatch($pdo, 'opd_queue', $qItem['_id'], $qPatch);
        }
    }

    $patientDoc = null;
    if ($linkedPatientId) {
        $patientDoc = dbGet($pdo, 'patients', $linkedPatientId);
    }
    if (!$patientDoc && $linkedUhid) {
        $aliases = getReferenceAliases($linkedUhid);
        $ph = implode(',', array_fill(0, count($aliases), '?'));
        $ps = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` IN ({$ph}) LIMIT 1");
        $ps->execute($aliases);
        $patientDoc = $ps->fetch() ?: null;
    }
    if (!$patientDoc) {
        $phoneLookups = array_values(array_unique(array_filter([$oldPhoneRaw, $oldPhone10, $nextPhoneRaw, $nextPhone10])));
        if (!empty($phoneLookups)) {
            $ph = implode(',', array_fill(0, count($phoneLookups), '?'));
            $ps = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` IN ({$ph})");
            $ps->execute($phoneLookups);
            $cands = $ps->fetchAll();
            foreach ($cands as $cand) {
                if ($oldName !== '' && isFuzzySamePersonName($cand['name'] ?? '', $oldName)) { $patientDoc = $cand; break; }
            }
            if (!$patientDoc && $nextName !== '') {
                foreach ($cands as $cand) {
                    if (isFuzzySamePersonName($cand['name'] ?? '', $nextName)) { $patientDoc = $cand; break; }
                }
            }
        }
    }

    if ($patientDoc) {
        $pPatch = [];
        $finalName = $nextName !== '' ? $nextName : (string)$patientDoc['name'];
        $finalPhone = $nextPhone10 !== '' ? $nextPhone10 : (string)$patientDoc['phone_number'];
        if ($nextName !== '' && ($patientDoc['name'] ?? '') !== $nextName) $pPatch['name'] = $nextName;
        if ($nextPhone10 !== '' && ($patientDoc['phone_number'] ?? '') !== $nextPhone10) $pPatch['phone_number'] = $nextPhone10;
        if ($nextAge !== null && $nextAge !== '' && $nextAge !== '0' && ($patientDoc['age'] ?? '') !== $nextAge) $pPatch['age'] = $nextAge;
        if ($nextSex && ($patientDoc['sex'] ?? '') !== $nextSex) $pPatch['sex'] = $nextSex;
        if ($nextAddress !== null && ($patientDoc['address'] ?? null) !== $nextAddress) $pPatch['address'] = $nextAddress;
        if (!empty($pPatch)) {
            $pPatch['name_lower'] = normalizeNameForIndex($finalName);
            $pPatch['identity_hash'] = computeIdentityHash($finalPhone, $finalName);
            dbPatch($pdo, 'patients', $patientDoc['_id'], $pPatch);
            syncPatientSearchSql($pdo, $patientDoc['_id'], buildPatientSearchTermsSql($finalName, $finalPhone, (string)($patientDoc['reference_number'] ?? '')));
            $patientDoc = dbGet($pdo, 'patients', $patientDoc['_id']);
        }
    }

    syncRelatedPatientRecordsSql($pdo, [
        'patientDoc' => $patientDoc,
        'oldName' => $oldName,
        'oldPhone' => $oldPhoneRaw,
        'referenceNumber' => $patientDoc['reference_number'] ?? $linkedUhid,
        'name' => $nextName,
        'phone_number' => $nextPhone10,
        'age' => $nextAge,
        'sex' => $nextSex,
        'address' => $nextAddress,
        'syncAppointments' => false,
    ]);
}
