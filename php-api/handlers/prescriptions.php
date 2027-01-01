<?php

$rxJsonFields = ['treatment_plan', 'selected_teeth', 'medicines', 'treatment_done', 'vitals'];
$castRx = static fn(?array $r): ?array => decodeDoc($r, $rxJsonFields);

$getPatientByRef = static function (PDO $pdo, string $ref): ?array {
    $aliases = getReferenceAliases($ref);
    $ph = implode(',', array_fill(0, count($aliases), '?'));
    $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` IN ({$ph}) LIMIT 1");
    $stmt->execute($aliases);
    return $stmt->fetch() ?: null;
};

$getLatestTwoVisitDates = static function (PDO $pdo, string $ref): array {
    $aliases = getReferenceAliases($ref);
    $ph = implode(',', array_fill(0, count($aliases), '?'));
    $stmt = $pdo->prepare("SELECT DISTINCT `prescription_date` FROM `prescriptions` WHERE `reference_number` IN ({$ph}) AND `prescription_date` IS NOT NULL AND `prescription_date` != '' ORDER BY `prescription_date` DESC LIMIT 2");
    $stmt->execute($aliases);
    return array_values(array_column($stmt->fetchAll(), 'prescription_date'));
};

$updateCachedVisitDates = static function (PDO $pdo, ?string $ref, ?string $rxDate) use ($getPatientByRef): void {
    if (!$ref) return;
    $p = $getPatientByRef($pdo, $ref);
    if (!$p || (int)($p['visit_dates_initialized'] ?? 0) !== 1) return;
    $dates = array_values(array_unique(array_filter([$p['last_visit_date'] ?? null, $p['previous_visit_date'] ?? null, $rxDate])));
    rsort($dates);
    $last = $dates[0] ?? null;
    $prev = $dates[1] ?? null;
    if (($p['last_visit_date'] ?? null) !== $last || ($p['previous_visit_date'] ?? null) !== $prev) {
        dbPatch($pdo, 'patients', $p['_id'], ['last_visit_date' => $last, 'previous_visit_date' => $prev]);
    }
};

$refreshCachedVisitDates = static function (PDO $pdo, ?string $ref) use ($getPatientByRef, $getLatestTwoVisitDates): void {
    if (!$ref) return;
    $p = $getPatientByRef($pdo, $ref);
    if (!$p || (int)($p['visit_dates_initialized'] ?? 0) !== 1) return;
    $dates = $getLatestTwoVisitDates($pdo, $ref);
    $last = $dates[0] ?? null;
    $prev = $dates[1] ?? null;
    if (($p['last_visit_date'] ?? null) !== $last || ($p['previous_visit_date'] ?? null) !== $prev) {
        dbPatch($pdo, 'patients', $p['_id'], ['last_visit_date' => $last, 'previous_visit_date' => $prev]);
    }
};

$syncBillInTx = static function (PDO $pdo, string $rxId, array $rx, array $billing, ?array $prevRx = null): void {
    if (empty($rx['reference_number']) || empty($billing['patient_id'])) {
        throw new RuntimeException('Patient record is required for billing.');
    }
    $patient = dbGet($pdo, 'patients', (string)$billing['patient_id']);
    if (!$patient || ($patient['reference_number'] ?? '') !== $rx['reference_number']) {
        throw new RuntimeException('Billing patient does not match the prescription.');
    }
    $consultFee = (float)($billing['consultation_fee'] ?? 0);
    $discount = (float)($billing['discount'] ?? 0);
    if (!is_finite($consultFee) || $consultFee < 0 || !is_finite($discount) || $discount < 0) {
        throw new RuntimeException('Invalid consultation fee or discount.');
    }
    $treatments = is_array($rx['treatment_done'] ?? null) ? $rx['treatment_done'] : [];
    $items = [];
    if ($consultFee > 0) {
        $items[] = ['id' => 1, 'description' => 'Consultation Fee', 'quantity' => 1, 'unit_price' => $consultFee, 'total' => $consultFee, 'item_type' => 'consultation'];
    }
    foreach ($treatments as $idx => $entry) {
        $qty = (float)($entry['quantity'] ?? 0);
        $price = (float)($entry['unit_price'] ?? $entry['unitPrice'] ?? -1);
        if (empty($entry['description']) || !is_finite($qty) || $qty <= 0 || !is_finite($price) || $price < 0) {
            throw new RuntimeException('Invalid procedure charge.');
        }
        $it = [
            'id' => $idx + 2,
            'description' => $entry['description'],
            'quantity' => $qty,
            'unit_price' => $price,
            'total' => round($qty * $price, 2),
            'item_type' => 'procedure',
        ];
        if (!empty($entry['date'])) $it['date'] = $entry['date'];
        $items[] = $it;
    }
    $gross = round(array_reduce($items, static fn($s, $i) => $s + $i['total'], 0.0), 2);
    if ($discount > $gross) throw new RuntimeException('Discount cannot exceed the bill total.');
    $total = round($gross - $discount, 2);

    $bStmt = $pdo->prepare("SELECT * FROM `bills` WHERE `prescription_id` = ? LIMIT 1");
    $bStmt->execute([$rxId]);
    $existing = $bStmt->fetch();
    if ($existing) {
        $rxAliases = getReferenceAliases((string)$rx['reference_number']);
        $billAliases = getReferenceAliases((string)$existing['reference_number']);
        if (empty(array_intersect($rxAliases, $billAliases))) {
            throw new RuntimeException('The existing bill belongs to another patient.');
        }
        $oldTreatments = $prevRx['treatment_done'] ?? [];
        if (is_string($oldTreatments)) $oldTreatments = json_decode($oldTreatments, true) ?: [];
        $oldItems = is_string($existing['items']) ? json_decode($existing['items'], true) : ($existing['items'] ?? []);
        if (!is_array($oldItems)) throw new RuntimeException('Saved bill data is invalid. Review the bill before updating.');

        $remaining = is_array($oldTreatments) ? $oldTreatments : [];
        $billOnly = [];
        foreach ($oldItems as $entry) {
            if (($entry['item_type'] ?? '') === 'consultation' || preg_match('/consultation/i', (string)($entry['description'] ?? ''))) continue;
            $name = trim(strtolower((string)($entry['description'] ?? '')));
            $foundIdx = null;
            foreach ($remaining as $k => $t) {
                if (trim(strtolower((string)($t['description'] ?? ''))) === $name) { $foundIdx = $k; break; }
            }
            if ($foundIdx === null) {
                $billOnly[] = $entry;
            } else {
                array_splice($remaining, $foundIdx, 1);
            }
        }
        foreach ($billOnly as $idx => $entry) {
            $entry['id'] = is_numeric($entry['id'] ?? null) ? (int)$entry['id'] : (count($treatments) + $idx + 2);
            $items[] = $entry;
        }
        $paid = (float)$existing['paid_amount'];
        if ($paid > $total) throw new RuntimeException('The updated charges are less than payments already recorded. Review the bill before saving.');
        $balance = round($total - $paid, 2);
        dbPatch($pdo, 'bills', $existing['_id'], [
            'patient_id' => (string)$billing['patient_id'],
            'reference_number' => (string)$rx['reference_number'],
            'items' => $items,
            'total_amount' => $total,
            'discount_amount' => $discount,
            'balance_amount' => $balance,
            'payment_status' => $balance <= 0 ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING'),
        ], ['items']);
    } else {
        if (!empty($rx['opd_visit_id'])) {
            $oStmt = $pdo->prepare("SELECT `_id` FROM `bills` WHERE `prescription_id` = ? LIMIT 1");
            $oStmt->execute(['OPD_VISIT:' . $rx['opd_visit_id']]);
            if ($oStmt->fetch()) {
                throw new RuntimeException('A separate bill already exists for this visit. Review it before saving prescription charges.');
            }
        }
        $prefix = 'CRX-INV-' . date('Y') . '-';
        $allBills = $pdo->query("SELECT `bill_number` FROM `bills`")->fetchAll();
        $maxSeq = 0;
        foreach ($allBills as $b) {
            $bn = (string)($b['bill_number'] ?? '');
            if (str_starts_with($bn, $prefix)) {
                $maxSeq = max($maxSeq, (int)substr($bn, strlen($prefix)));
            }
        }
        dbInsert($pdo, 'bills', [
            'prescription_id' => $rxId,
            'patient_id' => (string)$billing['patient_id'],
            'reference_number' => (string)$rx['reference_number'],
            'bill_number' => $prefix . str_pad((string)($maxSeq + 1), 3, '0', STR_PAD_LEFT),
            'total_amount' => $total,
            'paid_amount' => 0,
            'balance_amount' => $total,
            'payment_status' => $total == 0.0 ? 'PAID' : 'PENDING',
            'items' => $items,
            'discount_amount' => $discount,
        ], ['items']);
    }
};

$recordCatalog = static function (PDO $pdo, string $table, ?string $text): void {
    if (!$text) return;
    $parts = array_values(array_filter(array_map('trim', preg_split('/[\n,;]+/', $text) ?: []), static fn($s) => strlen($s) >= 2));
    if (empty($parts)) return;
    $now = nowMs();
    $sel = $pdo->prepare("SELECT `_id`, `count` FROM `{$table}` WHERE `name` = ? LIMIT 1");
    foreach ($parts as $part) {
        $sel->execute([$part]);
        $ex = $sel->fetch();
        if ($ex) {
            dbPatch($pdo, $table, $ex['_id'], ['count' => ((int)($ex['count'] ?? 1)) + 1, 'last_used_at' => $now]);
        } else {
            dbInsert($pdo, $table, ['name' => $part, 'count' => 1, 'last_used_at' => $now, 'created_at' => $now]);
        }
    }
};

$recordLineCatalog = static function (PDO $pdo, string $table, ?string $text, ?string $category = null): ?string {
    if (!$text) return null;
    $parts = array_values(array_filter(array_map('trim', preg_split('/[\n;]+/', $text) ?: []), static fn($s) => strlen($s) >= 2));
    if (empty($parts)) return null;
    $now = nowMs();
    $lastId = null;
    $sel = $pdo->prepare("SELECT `_id`, `count`, `category` FROM `{$table}` WHERE LOWER(`name`) = LOWER(?) LIMIT 1");
    foreach ($parts as $part) {
        if (strlen($part) > 500) {
            $part = substr($part, 0, 500);
        }
        $sel->execute([$part]);
        $ex = $sel->fetch();
        if ($ex) {
            dbPatch($pdo, $table, $ex['_id'], [
                'count' => ((int)($ex['count'] ?? 1)) + 1,
                'last_used_at' => $now,
                'category' => $category ?? ($ex['category'] ?? null),
            ]);
            $lastId = $ex['_id'];
        } else {
            $lastId = dbInsert($pdo, $table, [
                'name' => $part,
                'count' => 1,
                'category' => $category,
                'last_used_at' => $now,
                'created_at' => $now,
            ]);
        }
    }
    return $lastId;
};

$getLineSuggestions = static function (PDO $pdo, string $catalogTable, string $column, string $sectionKey, array $args): array {
    $limit = max(1, (int)($args['limit'] ?? 30));
    $q = strtolower(trim((string)($args['query'] ?? '')));
    $saved = $pdo->query("SELECT `name`, `count`, `last_used_at`, `created_at` FROM `{$catalogTable}` ORDER BY `_creationTime` DESC LIMIT 120")->fetchAll();
    $recentRx = $pdo->query("SELECT `{$column}`, `_creationTime` FROM `prescriptions` ORDER BY `_creationTime` DESC LIMIT 50")->fetchAll();
    $templates = $pdo->query("SELECT `name`, `{$column}`, `data`, `section_key` FROM `clinical_templates` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll();

    $map = [];
    $addEntry = static function (string $raw, int $weight = 1, int $ts = 0) use (&$map): void {
        $clean = trim($raw);
        if (strlen($clean) < 2) return;
        $k = strtolower($clean);
        if (isset($map[$k])) {
            $map[$k]['count'] += $weight;
            if ($ts > $map[$k]['lastUsed']) $map[$k]['lastUsed'] = $ts;
        } else {
            $map[$k] = ['name' => $clean, 'count' => $weight, 'lastUsed' => $ts];
        }
    };

    foreach ($saved as $it) {
        $addEntry((string)($it['name'] ?? ''), max(1, (int)($it['count'] ?? 1)), (int)($it['last_used_at'] ?? $it['created_at'] ?? 0));
    }
    foreach ($recentRx as $rx) {
        if (empty($rx[$column])) continue;
        $ts = (int)($rx['_creationTime'] ?? 0);
        foreach (preg_split('/[\n;]+/', (string)$rx[$column]) ?: [] as $part) {
            $addEntry($part, 1, $ts);
        }
    }
    foreach ($templates as $tpl) {
        if (!empty($tpl[$column]) && is_string($tpl[$column])) {
            foreach (preg_split('/[\n;]+/', $tpl[$column]) ?: [] as $part) {
                $addEntry($part, 1, 0);
            }
        }
        if (($tpl['section_key'] ?? '') === $sectionKey && !empty($tpl['data'])) {
            $decoded = json_decode((string)$tpl['data'], true);
            $val = is_string($decoded) ? $decoded : (is_string($tpl['data']) ? $tpl['data'] : '');
            foreach (preg_split('/[\n;]+/', $val) ?: [] as $part) {
                $addEntry($part, 1, 0);
            }
        }
    }

    $items = array_values($map);
    if ($q !== '') {
        $items = array_values(array_filter($items, static fn($i) => str_contains(strtolower($i['name']), $q)));
    }
    usort($items, static function ($a, $b) use ($q) {
        if ($q !== '') {
            $an = strtolower($a['name']);
            $bn = strtolower($b['name']);
            if (($an === $q) !== ($bn === $q)) return $an === $q ? -1 : 1;
            if (str_starts_with($an, $q) !== str_starts_with($bn, $q)) return str_starts_with($an, $q) ? -1 : 1;
        }
        return ($b['count'] <=> $a['count']) ?: ($b['lastUsed'] <=> $a['lastUsed']);
    });
    return array_map(static fn($i) => $i['name'], array_slice($items, 0, $limit));
};

$markOpdCompleted = static function (PDO $pdo, array $rxArgs): void {
    $visitId = (string)($rxArgs['opd_visit_id'] ?? '');
    $ref = strtoupper(trim((string)($rxArgs['reference_number'] ?? '')));
    if ($visitId === '' || $ref === '') return;
    $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
    $stmt->execute([$visitId]);
    $item = $stmt->fetch();
    if (!$item || strtoupper(trim((string)($item['uhid'] ?? ''))) !== $ref) return;
    if (($item['status'] ?? '') !== 'Completed' && ($item['status'] ?? '') !== 'Cancelled') {
        dbPatch($pdo, 'opd_queue', $item['_id'], ['status' => 'Completed', 'updated_at' => nowMs()]);
    }
    if (!empty($item['appointmentId'])) {
        $appt = dbGet($pdo, 'appointments', (string)$item['appointmentId']);
        if ($appt && !in_array($appt['status'] ?? '', ['COMPLETED', 'CANCELLED'], true)) {
            dbPatch($pdo, 'appointments', $appt['_id'], ['status' => 'COMPLETED', 'updated_at' => nowMs()]);
        }
    }
};

return [
    'create' => static function (PDO $pdo, array $args) use ($rxJsonFields, $syncBillInTx, $updateCachedVisitDates, $recordCatalog, $recordLineCatalog, $markOpdCompleted): string {
        $billing = $args['billing'] ?? [];
        unset($args['billing']);
        $pdo->beginTransaction();
        try {
            if (!empty($args['opd_visit_id'])) {
                $vs = $pdo->prepare("SELECT `uhid` FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
                $vs->execute([(string)$args['opd_visit_id']]);
                $visit = $vs->fetch();
                if (!$visit || empty($args['reference_number']) || ($visit['uhid'] ?? '') !== $args['reference_number']) {
                    throw new RuntimeException('The OPD visit does not belong to this patient.');
                }
            }
            $rxId = dbInsert($pdo, 'prescriptions', $args, $rxJsonFields);
            $syncBillInTx($pdo, $rxId, $args, $billing);
            $updateCachedVisitDates($pdo, $args['reference_number'] ?? null, $args['prescription_date'] ?? null);
            $recordCatalog($pdo, 'diagnoses', $args['diagnosis'] ?? null);
            $recordCatalog($pdo, 'complaints', $args['chief_complaint'] ?? null);
            $recordLineCatalog($pdo, 'findings_catalog', $args['findings'] ?? null);
            $recordLineCatalog($pdo, 'advice_catalog', $args['advice'] ?? null);
            $markOpdCompleted($pdo, $args);
            $pdo->commit();
            return $rxId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'getById' => static function (PDO $pdo, array $args) use ($castRx): ?array {
        return $castRx(dbGet($pdo, 'prescriptions', (string)($args['id'] ?? '')));
    },

    'update' => static function (PDO $pdo, array $args) use ($rxJsonFields, $castRx, $syncBillInTx, $refreshCachedVisitDates, $recordCatalog, $recordLineCatalog, $markOpdCompleted): array {
        $id = (string)($args['id'] ?? '');
        $billing = $args['billing'] ?? [];
        unset($args['id'], $args['billing']);
        $pdo->beginTransaction();
        try {
            $existing = $castRx(dbGet($pdo, 'prescriptions', $id));
            if (!$existing) throw new RuntimeException('Prescription not found.');
            $visitId = $args['opd_visit_id'] ?? ($existing['opd_visit_id'] ?? null);
            if ($visitId) {
                $vs = $pdo->prepare("SELECT `uhid` FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
                $vs->execute([(string)$visitId]);
                $visit = $vs->fetch();
                $targetRef = $args['reference_number'] ?? ($existing['reference_number'] ?? '');
                if ($visit && ($visit['uhid'] ?? '') !== $targetRef) {
                    throw new RuntimeException('The OPD visit does not belong to this patient.');
                }
                if (!$visit && !empty($args['opd_visit_id']) && $args['opd_visit_id'] !== ($existing['opd_visit_id'] ?? '')) {
                    throw new RuntimeException('The OPD visit was not found.');
                }
            }
            dbPatch($pdo, 'prescriptions', $id, $args, $rxJsonFields);
            $merged = array_merge($existing, $args);
            $syncBillInTx($pdo, $id, $merged, $billing, $existing);
            $rx = $castRx(dbGet($pdo, 'prescriptions', $id));
            foreach (array_unique(array_filter([$existing['reference_number'] ?? null, $rx['reference_number'] ?? null])) as $ref) {
                $refreshCachedVisitDates($pdo, $ref);
            }
            $recordCatalog($pdo, 'diagnoses', $args['diagnosis'] ?? null);
            $recordCatalog($pdo, 'complaints', $args['chief_complaint'] ?? null);
            $recordLineCatalog($pdo, 'findings_catalog', $args['findings'] ?? null);
            $recordLineCatalog($pdo, 'advice_catalog', $args['advice'] ?? null);
            $markOpdCompleted($pdo, $rx ?: $merged);
            $pdo->commit();
            return ['_id' => $id, 'id' => $id];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'list' => static function (PDO $pdo, array $args) use ($castRx): array {
        $limit = max(1, (int)($args['limit'] ?? 100));
        $stmt = $pdo->prepare("SELECT * FROM `prescriptions` ORDER BY `_creationTime` DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map($castRx, $stmt->fetchAll());
    },

    'listPage' => static function (PDO $pdo, array $args) use ($castRx): array {
        $opts = $args['paginationOpts'] ?? [];
        $numItems = max(1, min(200, (int)($opts['numItems'] ?? 100)));
        $offset = isset($opts['cursor']) && is_numeric($opts['cursor']) ? max(0, (int)$opts['cursor']) : 0;
        $stmt = $pdo->prepare("SELECT * FROM `prescriptions` ORDER BY `_creationTime` DESC LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $numItems + 1, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $hasMore = count($rows) > $numItems;
        if ($hasMore) array_pop($rows);
        return [
            'page' => array_map($castRx, $rows),
            'isDone' => !$hasMore,
            'continueCursor' => $hasMore ? (string)($offset + $numItems) : '',
        ];
    },

    'listByPatient' => static function (PDO $pdo, array $args) use ($castRx): array {
        $rawRef = trim((string)($args['reference_number'] ?? ''));
        if ($rawRef === '') return [];
        $aliases = getReferenceAliases($rawRef);
        $ph = implode(',', array_fill(0, count($aliases), '?'));
        $stmt = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `reference_number` IN ({$ph}) ORDER BY `_creationTime` DESC");
        $stmt->execute($aliases);
        return array_map($castRx, $stmt->fetchAll());
    },

    'listByPhone' => static function (PDO $pdo, array $args) use ($castRx): array {
        $phone = normalizePhone10((string)($args['phone_number'] ?? ''));
        if ($phone === '') return [];
        $stmt = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `phone_number` = ? ORDER BY `_creationTime` DESC");
        $stmt->execute([$phone]);
        return array_map($castRx, $stmt->fetchAll());
    },

    'getQueueVisitTracking' => static function (PDO $pdo, array $args) use ($getPatientByRef): array {
        $today = $args['todayDate'] ?? istToday();
        $calcDaysAgo = static function (string $dStr) use ($today): int {
            $d = strtotime($dStr);
            $t = strtotime($today);
            if ($d === false || $t === false) return 0;
            return (int)round(($t - $d) / 86400);
        };

        $lastVisitByUhid = [];
        $lastVisitByPhone = [];
        $todayRxByVisitId = [];
        $todayRxByUhid = [];
        $todayRxByPhone = [];

        $uhids = array_values(array_unique(array_filter(array_map(static fn($u) => strtoupper(trim((string)$u)), $args['uhids'] ?? []))));
        foreach ($uhids as $uhid) {
            $aliases = getReferenceAliases($uhid);
            $ph = implode(',', array_fill(0, count($aliases), '?'));
            $p = $getPatientByRef($pdo, $uhid);
            $cachedLast = null;
            if ($p && !empty($p['last_visit_date']) && $p['last_visit_date'] < $today) {
                $cachedLast = $p['last_visit_date'];
            } elseif ($p && ($p['last_visit_date'] ?? '') === $today && !empty($p['previous_visit_date']) && $p['previous_visit_date'] < $today) {
                $cachedLast = $p['previous_visit_date'];
            }
            $useCache = $p && (int)($p['visit_dates_initialized'] ?? 0) === 1 && (empty($p['last_visit_date']) || $p['last_visit_date'] <= $today);

            $tStmt = $pdo->prepare("SELECT `_id`, `_creationTime`, `prescription_date`, `patient_name`, `doctor_name`, `diagnosis`, `opd_visit_id`, `reference_number` FROM `prescriptions` WHERE `reference_number` IN ({$ph}) AND `prescription_date` = ? ORDER BY `_creationTime` DESC LIMIT 2");
            $tStmt->execute(array_merge($aliases, [$today]));
            $todayDocs = $tStmt->fetchAll();

            $prevDocs = [];
            if (!$useCache) {
                $pStmt = $pdo->prepare("SELECT `_id`, `_creationTime`, `prescription_date`, `patient_name`, `doctor_name`, `diagnosis`, `opd_visit_id`, `reference_number` FROM `prescriptions` WHERE `reference_number` IN ({$ph}) AND `prescription_date` < ? ORDER BY `prescription_date` DESC LIMIT 2");
                $pStmt->execute(array_merge($aliases, [$today]));
                $prevDocs = $pStmt->fetchAll();
            } elseif ($cachedLast) {
                $diff = $calcDaysAgo($cachedLast);
                if ($diff > 0) $lastVisitByUhid[$uhid] = ['date' => $cachedLast, 'daysAgo' => $diff];
            }

            foreach (array_merge($todayDocs, $prevDocs) as $rx) {
                $rxDate = $rx['prescription_date'] ?: gmdate('Y-m-d', (int)($rx['_creationTime'] / 1000));
                $light = [
                    '_id' => $rx['_id'], 'id' => $rx['_id'],
                    'prescription_date' => $rxDate,
                    'patient_name' => $rx['patient_name'],
                    'doctor_name' => $rx['doctor_name'],
                    'diagnosis' => $rx['diagnosis'],
                    'opd_visit_id' => $rx['opd_visit_id'],
                    'reference_number' => $rx['reference_number'],
                ];
                if (!empty($rx['opd_visit_id']) && !isset($todayRxByVisitId[$rx['opd_visit_id']])) {
                    $todayRxByVisitId[$rx['opd_visit_id']] = $light;
                }
                if ($rxDate === $today) {
                    if (!isset($todayRxByUhid[$uhid])) $todayRxByUhid[$uhid] = $light;
                } elseif ($rxDate < $today) {
                    $diff = $calcDaysAgo($rxDate);
                    if ($diff > 0 && !isset($lastVisitByUhid[$uhid])) {
                        $lastVisitByUhid[$uhid] = ['date' => $rxDate, 'daysAgo' => $diff, 'doctor' => $rx['doctor_name'], 'diagnosis' => $rx['diagnosis']];
                    }
                }
            }
        }

        $phones = array_values(array_unique(array_filter(array_map(static fn($p) => normalizePhone10((string)$p), $args['phones'] ?? []), static fn($p) => strlen($p) === 10)));
        foreach ($phones as $phone) {
            $s1 = $pdo->prepare("SELECT `_id`, `_creationTime`, `prescription_date`, `patient_name`, `doctor_name`, `diagnosis`, `opd_visit_id`, `reference_number` FROM `prescriptions` WHERE `phone_number` = ? AND `prescription_date` = ? ORDER BY `_creationTime` DESC LIMIT 3");
            $s1->execute([$phone, $today]);
            $s2 = $pdo->prepare("SELECT `_id`, `_creationTime`, `prescription_date`, `patient_name`, `doctor_name`, `diagnosis`, `opd_visit_id`, `reference_number` FROM `prescriptions` WHERE `phone_number` = ? AND `prescription_date` < ? ORDER BY `prescription_date` DESC LIMIT 3");
            $s2->execute([$phone, $today]);
            foreach (array_merge($s1->fetchAll(), $s2->fetchAll()) as $rx) {
                $rxDate = $rx['prescription_date'] ?: gmdate('Y-m-d', (int)($rx['_creationTime'] / 1000));
                $rxName = trim(strtolower((string)($rx['patient_name'] ?? '')));
                $key = $rxName ? "{$phone}_" . rawurlencode($rxName) : $phone;
                $light = [
                    '_id' => $rx['_id'], 'id' => $rx['_id'],
                    'prescription_date' => $rxDate,
                    'patient_name' => $rx['patient_name'],
                    'doctor_name' => $rx['doctor_name'],
                    'diagnosis' => $rx['diagnosis'],
                    'opd_visit_id' => $rx['opd_visit_id'],
                    'reference_number' => $rx['reference_number'],
                ];
                if (!empty($rx['opd_visit_id']) && !isset($todayRxByVisitId[$rx['opd_visit_id']])) {
                    $todayRxByVisitId[$rx['opd_visit_id']] = $light;
                }
                if ($rxDate === $today) {
                    if ($rxName && !isset($todayRxByPhone[$key])) $todayRxByPhone[$key] = $light;
                    if (!isset($todayRxByPhone[$phone])) $todayRxByPhone[$phone] = $light;
                } elseif ($rxDate < $today) {
                    $diff = $calcDaysAgo($rxDate);
                    if ($diff > 0) {
                        if ($rxName && !isset($lastVisitByPhone[$key])) {
                            $lastVisitByPhone[$key] = ['date' => $rxDate, 'daysAgo' => $diff, 'doctor' => $rx['doctor_name'], 'diagnosis' => $rx['diagnosis']];
                        }
                        if (!isset($lastVisitByPhone[$phone])) {
                            $lastVisitByPhone[$phone] = ['date' => $rxDate, 'daysAgo' => $diff, 'doctor' => $rx['doctor_name'], 'diagnosis' => $rx['diagnosis']];
                        }
                    }
                }
            }
        }

        return [
            'lastVisitByUhid' => empty($lastVisitByUhid) ? new stdClass() : $lastVisitByUhid,
            'lastVisitByPhone' => empty($lastVisitByPhone) ? new stdClass() : $lastVisitByPhone,
            'todayRxByVisitId' => empty($todayRxByVisitId) ? new stdClass() : $todayRxByVisitId,
            'todayRxByUhid' => empty($todayRxByUhid) ? new stdClass() : $todayRxByUhid,
            'todayRxByPhone' => empty($todayRxByPhone) ? new stdClass() : $todayRxByPhone,
        ];
    },

    'getLastVisitsForPatients' => static function (PDO $pdo, array $args): array|stdClass {
        $result = [];
        foreach (array_slice($args['items'] ?? [], 0, 50) as $item) {
            $uhid = strtoupper(trim((string)($item['uhid'] ?? '')));
            $latest = null;
            if ($uhid !== '') {
                $aliases = getReferenceAliases($uhid);
                $ph = implode(',', array_fill(0, count($aliases), '?'));
                $s = $pdo->prepare("SELECT `prescription_date`, `doctor_name`, `_creationTime` FROM `prescriptions` WHERE `reference_number` IN ({$ph}) ORDER BY `prescription_date` DESC LIMIT 1");
                $s->execute($aliases);
                $latest = $s->fetch() ?: null;
            }
            if (!$latest && !empty($item['phone'])) {
                $p10 = normalizePhone10((string)$item['phone']);
                if (strlen($p10) === 10) {
                    $s = $pdo->prepare("SELECT `prescription_date`, `doctor_name`, `_creationTime` FROM `prescriptions` WHERE `phone_number` = ? ORDER BY `prescription_date` DESC LIMIT 1");
                    $s->execute([$p10]);
                    $latest = $s->fetch() ?: null;
                }
            }
            if ($latest) {
                $result[$item['key']] = [
                    'date' => $latest['prescription_date'] ?: gmdate('Y-m-d', (int)($latest['_creationTime'] / 1000)),
                    'doctor' => $latest['doctor_name'] ?? null,
                ];
            }
        }
        return empty($result) ? new stdClass() : $result;
    },

    'getLatestByPhone' => static function (PDO $pdo, array $args) use ($castRx): ?array {
        $cleanPhone = normalizePhone10((string)($args['phone_number'] ?? ''));
        $cleanName = !empty($args['name']) ? normalizeNameForHash((string)$args['name']) : '';
        $targetRef = !empty($args['reference_number']) ? preg_replace('/^CH/i', 'CRX', strtoupper(trim((string)$args['reference_number']))) : '';
        $cands = [];
        if ($targetRef !== '') {
            $aliases = getReferenceAliases($targetRef);
            $ph = implode(',', array_fill(0, count($aliases), '?'));
            $s = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `reference_number` IN ({$ph}) ORDER BY `_creationTime` DESC");
            $s->execute($aliases);
            $cands = $s->fetchAll();
        }
        if (empty($cands) && $cleanPhone !== '') {
            $s = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `phone_number` = ? ORDER BY `_creationTime` DESC");
            $s->execute([$cleanPhone]);
            $cands = $s->fetchAll();
        }
        foreach ($cands as $p) {
            $pRef = !empty($p['reference_number']) ? preg_replace('/^CH/i', 'CRX', strtoupper(trim((string)$p['reference_number']))) : '';
            if ($targetRef !== '' && $pRef !== '') {
                if ($pRef === $targetRef) return $castRx($p);
                continue;
            }
            if (normalizePhone10((string)($p['phone_number'] ?? '')) !== $cleanPhone) continue;
            if ($cleanName !== '') {
                $pName = normalizeNameForHash((string)($p['patient_name'] ?? ''));
                if ($pName === $cleanName || str_contains($pName, $cleanName) || str_contains($cleanName, $pName)) return $castRx($p);
                continue;
            }
            return $castRx($p);
        }
        return null;
    },

    'remove' => static function (PDO $pdo, array $args) use ($refreshCachedVisitDates): void {
        $id = (string)($args['id'] ?? '');
        $rx = dbGet($pdo, 'prescriptions', $id);
        $pdo->prepare("DELETE FROM `crown_cutting_register` WHERE `prescription_id` = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM `prescriptions` WHERE `_id` = ?")->execute([$id]);
        $refreshCachedVisitDates($pdo, $rx['reference_number'] ?? null);
    },

    'saveDiagnosis' => static function (PDO $pdo, array $args): ?string {
        $trimmed = trim((string)($args['name'] ?? ''));
        if (strlen($trimmed) < 2) return null;
        $now = nowMs();
        $stmt = $pdo->prepare("SELECT `_id`, `count`, `category` FROM `diagnoses` WHERE `name` = ? LIMIT 1");
        $stmt->execute([$trimmed]);
        $ex = $stmt->fetch();
        if ($ex) {
            dbPatch($pdo, 'diagnoses', $ex['_id'], [
                'count' => ((int)($ex['count'] ?? 1)) + 1,
                'last_used_at' => $now,
                'category' => $args['category'] ?? $ex['category'],
            ]);
            return $ex['_id'];
        }
        return dbInsert($pdo, 'diagnoses', ['name' => $trimmed, 'count' => 1, 'last_used_at' => $now, 'created_at' => $now, 'category' => $args['category'] ?? null]);
    },

    'saveMultipleDiagnoses' => static function (PDO $pdo, array $args): array {
        $now = nowMs();
        $ids = [];
        $stmt = $pdo->prepare("SELECT `_id`, `count` FROM `diagnoses` WHERE `name` = ? LIMIT 1");
        foreach ($args['names'] ?? [] as $raw) {
            $t = trim((string)$raw);
            if (strlen($t) < 2) continue;
            $stmt->execute([$t]);
            $ex = $stmt->fetch();
            if ($ex) {
                dbPatch($pdo, 'diagnoses', $ex['_id'], ['count' => ((int)($ex['count'] ?? 1)) + 1, 'last_used_at' => $now]);
                $ids[] = $ex['_id'];
            } else {
                $ids[] = dbInsert($pdo, 'diagnoses', ['name' => $t, 'count' => 1, 'last_used_at' => $now, 'created_at' => $now, 'category' => $args['category'] ?? null]);
            }
        }
        return $ids;
    },

    'getDiagnosisSuggestions' => static function (PDO $pdo, array $args): array {
        $limit = max(1, (int)($args['limit'] ?? 30));
        $q = strtolower(trim((string)($args['query'] ?? '')));
        $saved = $pdo->query("SELECT `name`, `count`, `last_used_at`, `created_at` FROM `diagnoses` ORDER BY `_creationTime` DESC LIMIT 120")->fetchAll();
        $recentRx = $pdo->query("SELECT `diagnosis`, `_creationTime` FROM `prescriptions` ORDER BY `_creationTime` DESC LIMIT 40")->fetchAll();
        $map = [];
        foreach ($saved as $it) {
            $n = trim((string)$it['name']);
            if ($n === '') continue;
            $map[strtolower($n)] = ['name' => $n, 'count' => (int)($it['count'] ?? 1), 'lastUsed' => (int)($it['last_used_at'] ?? $it['created_at'] ?? 0)];
        }
        foreach ($recentRx as $rx) {
            if (empty($rx['diagnosis'])) continue;
            foreach (preg_split('/[\n,;]+/', (string)$rx['diagnosis']) ?: [] as $part) {
                $p = trim($part);
                if (strlen($p) < 2) continue;
                $k = strtolower($p);
                if (isset($map[$k])) $map[$k]['count']++;
                else $map[$k] = ['name' => $p, 'count' => 1, 'lastUsed' => (int)$rx['_creationTime']];
            }
        }
        $presets = ["Closed Fracture", "Knee Osteoarthritis", "Lumbar Spondylosis", "Cervical Spondylosis", "ACL Tear", "Ankle Sprain", "Multiple Abrasions", "Soft Tissue Injury", "Dental Caries", "Gingivitis", "Periodontitis"];
        foreach ($presets as $pr) {
            if (!isset($map[strtolower($pr)])) $map[strtolower($pr)] = ['name' => $pr, 'count' => 0, 'lastUsed' => 0];
        }
        $items = array_values($map);
        if ($q !== '') {
            $items = array_values(array_filter($items, static fn($i) => str_contains(strtolower($i['name']), $q)));
        }
        usort($items, static function ($a, $b) use ($q) {
            if ($q !== '') {
                $an = strtolower($a['name']); $bn = strtolower($b['name']);
                if (($an === $q) !== ($bn === $q)) return $an === $q ? -1 : 1;
                if (str_starts_with($an, $q) !== str_starts_with($bn, $q)) return str_starts_with($an, $q) ? -1 : 1;
            }
            return ($b['count'] <=> $a['count']) ?: ($b['lastUsed'] <=> $a['lastUsed']);
        });
        return array_map(static fn($i) => $i['name'], array_slice($items, 0, $limit));
    },

    'autoSavePrescriptionDiagnosis' => static function (PDO $pdo, array $args) use ($recordCatalog): array {
        $id = (string)($args['id'] ?? '');
        if ($id !== '' && dbGet($pdo, 'prescriptions', $id)) {
            dbPatch($pdo, 'prescriptions', $id, ['diagnosis' => (string)($args['diagnosis'] ?? '')]);
        }
        $recordCatalog($pdo, 'diagnoses', (string)($args['diagnosis'] ?? ''));
        return ['success' => true];
    },

    'saveComplaint' => static function (PDO $pdo, array $args): ?string {
        $trimmed = trim((string)($args['name'] ?? ''));
        if (strlen($trimmed) < 2) return null;
        $now = nowMs();
        $stmt = $pdo->prepare("SELECT `_id`, `count`, `category` FROM `complaints` WHERE `name` = ? LIMIT 1");
        $stmt->execute([$trimmed]);
        $ex = $stmt->fetch();
        if ($ex) {
            dbPatch($pdo, 'complaints', $ex['_id'], ['count' => ((int)($ex['count'] ?? 1)) + 1, 'last_used_at' => $now, 'category' => $args['category'] ?? $ex['category']]);
            return $ex['_id'];
        }
        return dbInsert($pdo, 'complaints', ['name' => $trimmed, 'count' => 1, 'last_used_at' => $now, 'created_at' => $now, 'category' => $args['category'] ?? null]);
    },

    'saveMultipleComplaints' => static function (PDO $pdo, array $args): array {
        $now = nowMs();
        $ids = [];
        $stmt = $pdo->prepare("SELECT `_id`, `count` FROM `complaints` WHERE `name` = ? LIMIT 1");
        foreach ($args['names'] ?? [] as $raw) {
            $t = trim((string)$raw);
            if (strlen($t) < 2) continue;
            $stmt->execute([$t]);
            $ex = $stmt->fetch();
            if ($ex) {
                dbPatch($pdo, 'complaints', $ex['_id'], ['count' => ((int)($ex['count'] ?? 1)) + 1, 'last_used_at' => $now]);
                $ids[] = $ex['_id'];
            } else {
                $ids[] = dbInsert($pdo, 'complaints', ['name' => $t, 'count' => 1, 'last_used_at' => $now, 'created_at' => $now, 'category' => $args['category'] ?? null]);
            }
        }
        return $ids;
    },

    'getComplaintSuggestions' => static function (PDO $pdo, array $args): array {
        $limit = max(1, (int)($args['limit'] ?? 30));
        $q = strtolower(trim((string)($args['query'] ?? '')));
        $saved = $pdo->query("SELECT `name`, `count`, `last_used_at`, `created_at` FROM `complaints` ORDER BY `_creationTime` DESC LIMIT 120")->fetchAll();
        $recentRx = $pdo->query("SELECT `chief_complaint`, `_creationTime` FROM `prescriptions` ORDER BY `_creationTime` DESC LIMIT 30")->fetchAll();
        $map = [];
        foreach ($saved as $it) {
            $n = trim((string)$it['name']);
            if ($n === '') continue;
            $map[strtolower($n)] = ['name' => $n, 'count' => (int)($it['count'] ?? 1), 'lastUsed' => (int)($it['last_used_at'] ?? $it['created_at'] ?? 0)];
        }
        foreach ($recentRx as $rx) {
            if (empty($rx['chief_complaint'])) continue;
            foreach (preg_split('/[\n,;]+/', (string)$rx['chief_complaint']) ?: [] as $part) {
                $p = trim($part);
                if (strlen($p) < 2) continue;
                $k = strtolower($p);
                if (isset($map[$k])) $map[$k]['count']++;
                else $map[$k] = ['name' => $p, 'count' => 1, 'lastUsed' => 0];
            }
        }
        $items = array_values($map);
        if ($q !== '') {
            $items = array_values(array_filter($items, static fn($i) => str_contains(strtolower($i['name']), $q)));
        }
        usort($items, static function ($a, $b) use ($q) {
            if ($q !== '') {
                $an = strtolower($a['name']); $bn = strtolower($b['name']);
                if (($an === $q) !== ($bn === $q)) return $an === $q ? -1 : 1;
                if (str_starts_with($an, $q) !== str_starts_with($bn, $q)) return str_starts_with($an, $q) ? -1 : 1;
            }
            return ($b['count'] <=> $a['count']) ?: ($b['lastUsed'] <=> $a['lastUsed']);
        });
        return array_map(static fn($i) => $i['name'], array_slice($items, 0, $limit));
    },

    'autoSavePrescriptionComplaint' => static function (PDO $pdo, array $args) use ($recordCatalog): array {
        $id = (string)($args['id'] ?? '');
        if ($id !== '' && dbGet($pdo, 'prescriptions', $id)) {
            dbPatch($pdo, 'prescriptions', $id, ['chief_complaint' => (string)($args['chief_complaint'] ?? '')]);
        }
        $recordCatalog($pdo, 'complaints', (string)($args['chief_complaint'] ?? ''));
        return ['success' => true];
    },

    'saveFinding' => static function (PDO $pdo, array $args) use ($recordLineCatalog): ?string {
        return $recordLineCatalog($pdo, 'findings_catalog', (string)($args['name'] ?? ''), $args['category'] ?? null);
    },

    'getFindingSuggestions' => static function (PDO $pdo, array $args) use ($getLineSuggestions): array {
        return $getLineSuggestions($pdo, 'findings_catalog', 'findings', 'findings', $args);
    },

    'autoSavePrescriptionFinding' => static function (PDO $pdo, array $args) use ($recordLineCatalog): array {
        $id = (string)($args['id'] ?? '');
        $findings = (string)($args['findings'] ?? '');
        if ($id !== '' && dbGet($pdo, 'prescriptions', $id)) {
            dbPatch($pdo, 'prescriptions', $id, ['findings' => $findings]);
        }
        $recordLineCatalog($pdo, 'findings_catalog', $findings);
        return ['success' => true];
    },

    'autoSavePrescriptionObstetricHistory' => static function (PDO $pdo, array $args): array {
        $id = (string)($args['id'] ?? '');
        if ($id === '' || !dbGet($pdo, 'prescriptions', $id)) throw new RuntimeException('Prescription not found.');
        dbPatch($pdo, 'prescriptions', $id, ['obstetric_history' => (string)($args['obstetric_history'] ?? '')]);
        return ['success' => true];
    },

    'saveAdvice' => static function (PDO $pdo, array $args) use ($recordLineCatalog): ?string {
        return $recordLineCatalog($pdo, 'advice_catalog', (string)($args['name'] ?? ''), $args['category'] ?? null);
    },

    'getAdviceSuggestions' => static function (PDO $pdo, array $args) use ($getLineSuggestions): array {
        return $getLineSuggestions($pdo, 'advice_catalog', 'advice', 'advice', $args);
    },

    'autoSavePrescriptionAdvice' => static function (PDO $pdo, array $args) use ($recordLineCatalog): array {
        $id = (string)($args['id'] ?? '');
        $advice = (string)($args['advice'] ?? '');
        if ($id !== '' && dbGet($pdo, 'prescriptions', $id)) {
            dbPatch($pdo, 'prescriptions', $id, ['advice' => $advice]);
        }
        $recordLineCatalog($pdo, 'advice_catalog', $advice);
        return ['success' => true];
    },

    'syncAllPrescriptionsToCrownRegister' => static fn(): array => ['success' => true, 'syncedCount' => 0],
    'cleanErronousCrownCuttingRecords' => static fn(): array => ['success' => true, 'deletedCount' => 0],
];
