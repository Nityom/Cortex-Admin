<?php

$stripInternal = static function (?array $doc): ?array {
    if ($doc === null) return null;
    $doc = decodeDoc($doc, [], ['visit_dates_initialized']);
    unset($doc['search_terms'], $doc['name_lower'], $doc['identity_hash'], $doc['visit_dates_initialized']);
    return $doc;
};

$buildSearchTerms = static function (string $name, string $phone, string $ref): string {
    $source = preg_replace('/[^a-z0-9]/', '', strtolower($name . $phone . $ref)) ?? '';
    $len = min(strlen($source), 64);
    $terms = [];
    for ($s = 0; $s < $len; $s++) {
        for ($e = $s + 1; $e <= $len; $e++) {
            $terms[substr($source, $s, $e - $s)] = true;
        }
    }
    return implode(' ', array_keys($terms));
};

$syncPatientSearch = static function (PDO $pdo, string $patientId, string $terms): void {
    $stmt = $pdo->prepare("SELECT `_id` FROM `patient_search` WHERE `patient_id` = ? LIMIT 1");
    $stmt->execute([$patientId]);
    $existing = $stmt->fetch();
    if ($existing) {
        dbPatch($pdo, 'patient_search', $existing['_id'], ['search_terms' => $terms]);
    } else {
        dbInsert($pdo, 'patient_search', ['patient_id' => $patientId, 'search_terms' => $terms]);
    }
};

$findPatientByRefAlias = static function (PDO $pdo, string $ref): ?array {
    $aliases = getReferenceAliases($ref);
    $ph = implode(',', array_fill(0, count($aliases), '?'));
    $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` IN ({$ph}) LIMIT 1");
    $stmt->execute($aliases);
    return $stmt->fetch() ?: null;
};

$getMaxCrxNumber = static function (PDO $pdo): int {
    $maxExisting = 2;
    $rows = $pdo->query("SELECT `reference_number` FROM `patients` WHERE `reference_number` LIKE 'CRX%' OR `reference_number` LIKE 'CH%'")->fetchAll();
    foreach ($rows as $p) {
        if (preg_match('/^(?:CRX|CH)(\d+)$/i', trim((string)($p['reference_number'] ?? '')), $m)) {
            $maxExisting = max($maxExisting, (int)$m[1]);
        }
    }
    return $maxExisting;
};

return [
    'create' => static function (PDO $pdo, array $args) use ($buildSearchTerms, $syncPatientSearch, $findPatientByRefAlias, $getMaxCrxNumber): string {
        $name = (string)($args['name'] ?? '');
        $phone = (string)($args['phone_number'] ?? '');
        $cleanName = trim(strtolower($name));

        $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` = ?");
        $stmt->execute([$phone]);
        $cands = $stmt->fetchAll();
        if (empty($cands) && strlen(normalizePhone10($phone)) === 10) {
            $stmt->execute([normalizePhone10($phone)]);
            $cands = $stmt->fetchAll();
        }
        foreach ($cands as $cand) {
            if (trim(strtolower((string)$cand['name'])) === $cleanName || isFuzzySamePersonName((string)$cand['name'], $name)) {
                $patches = [
                    'name_lower' => normalizeNameForIndex((string)$cand['name']),
                    'identity_hash' => computeIdentityHash((string)$cand['phone_number'], (string)$cand['name']),
                ];
                if (!empty($args['email']) && trim((string)$args['email']) !== ($cand['email'] ?? '')) {
                    $patches['email'] = trim((string)$args['email']);
                }
                if (!empty($args['address']) && empty($cand['address'])) {
                    $patches['address'] = trim((string)$args['address']);
                }
                dbPatch($pdo, 'patients', $cand['_id'], $patches);
                $syncPatientSearch($pdo, $cand['_id'], $buildSearchTerms((string)$cand['name'], (string)$cand['phone_number'], (string)($cand['reference_number'] ?? '')));
                return $cand['_id'];
            }
        }

        $pdo->beginTransaction();
        try {
            $cStmt = $pdo->query("SELECT * FROM `reference_counter` WHERE `counter_id` = 1 FOR UPDATE");
            $counter = $cStmt->fetch();
            $maxExisting = $getMaxCrxNumber($pdo);
            $nextNumber = ($counter && isset($counter['current_number']))
                ? max((int)$counter['current_number'], $maxExisting) + 1
                : $maxExisting + 1;

            // Never reuse an existing CRX/CH reference number even if reference_counter lagged behind.
            while ($findPatientByRefAlias($pdo, 'CRX' . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT))) {
                $nextNumber++;
            }

            if ($counter) {
                $pdo->prepare("UPDATE `reference_counter` SET `current_number` = ? WHERE `_id` = ?")
                    ->execute([$nextNumber, $counter['_id']]);
            } else {
                dbInsert($pdo, 'reference_counter', ['counter_id' => 1, 'current_number' => $nextNumber]);
            }

            $ref = 'CRX' . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT);
            $newId = dbInsert($pdo, 'patients', [
                'reference_number' => $ref,
                'name' => $name,
                'name_lower' => normalizeNameForIndex($name),
                'age' => (string)($args['age'] ?? ''),
                'sex' => (string)($args['sex'] ?? 'Male'),
                'phone_number' => $phone,
                'address' => $args['address'] ?? null,
                'email' => $args['email'] ?? null,
                'whatsapp_number' => $args['whatsapp_number'] ?? null,
                'identity_hash' => computeIdentityHash($phone, $name),
                'visit_dates_initialized' => 1,
            ]);
            $syncPatientSearch($pdo, $newId, $buildSearchTerms($name, $phone, $ref));
            $pdo->commit();
            return $newId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'getNextReferenceNumber' => static function (PDO $pdo) use ($findPatientByRefAlias, $getMaxCrxNumber): string {
        $counter = $pdo->query("SELECT `current_number` FROM `reference_counter` WHERE `counter_id` = 1 LIMIT 1")->fetch();
        $maxExisting = $getMaxCrxNumber($pdo);
        $next = max($maxExisting, (int)($counter['current_number'] ?? 0)) + 1;
        while ($findPatientByRefAlias($pdo, 'CRX' . str_pad((string)$next, 4, '0', STR_PAD_LEFT))) {
            $next++;
        }
        return 'CRX' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    },

    'migratePrefixToCRX' => static function (PDO $pdo) use ($buildSearchTerms, $syncPatientSearch): bool {
        $rows = $pdo->query("SELECT * FROM `patients` WHERE `reference_number` LIKE 'CH%'")->fetchAll();
        foreach ($rows as $p) {
            $newRef = preg_replace('/^CH/i', 'CRX', (string)$p['reference_number']);
            dbPatch($pdo, 'patients', $p['_id'], [
                'reference_number' => $newRef,
                'name_lower' => normalizeNameForIndex((string)$p['name']),
                'identity_hash' => computeIdentityHash((string)$p['phone_number'], (string)$p['name']),
            ]);
            $syncPatientSearch($pdo, $p['_id'], $buildSearchTerms((string)$p['name'], (string)$p['phone_number'], (string)$newRef));
        }
        return true;
    },

    'getByPhoneAndName' => static function (PDO $pdo, array $args) use ($stripInternal): ?array {
        $phone = (string)($args['phone_number'] ?? '');
        $name = isset($args['name']) ? (string)$args['name'] : '';
        if (trim($name) !== '') {
            $hash = computeIdentityHash($phone, $name);
            $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `identity_hash` = ? LIMIT 1");
            $stmt->execute([$hash]);
            if ($row = $stmt->fetch()) return $stripInternal($row);
        }
        $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` = ?");
        $stmt->execute([$phone]);
        $cands = $stmt->fetchAll();
        if (empty($cands)) return null;
        if (trim($name) === '') return $stripInternal($cands[0]);
        foreach ($cands as $p) {
            if (isFuzzySamePersonName((string)$p['name'], $name)) {
                return $stripInternal($p);
            }
        }
        return null;
    },

    'getByPhoneNumber' => static function (PDO $pdo, array $args) use ($stripInternal): ?array {
        $phone = (string)($args['phone_number'] ?? '');
        $name = isset($args['name']) ? (string)$args['name'] : '';
        if (trim($name) !== '') {
            $hash = computeIdentityHash($phone, $name);
            $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `identity_hash` = ? LIMIT 1");
            $stmt->execute([$hash]);
            if ($row = $stmt->fetch()) return $stripInternal($row);
        }
        $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` = ?");
        $stmt->execute([$phone]);
        $cands = $stmt->fetchAll();
        if (empty($cands)) return null;
        if (trim($name) === '') return $stripInternal($cands[0]);
        foreach ($cands as $p) {
            if (isFuzzySamePersonName((string)$p['name'], $name)) {
                return $stripInternal($p);
            }
        }
        return $stripInternal($cands[0]);
    },

    'getById' => static function (PDO $pdo, array $args) use ($stripInternal): ?array {
        $row = dbGet($pdo, 'patients', (string)($args['id'] ?? ''));
        return $stripInternal($row);
    },

    'getByReference' => static function (PDO $pdo, array $args) use ($stripInternal): ?array {
        $rawRef = (string)($args['reference_number'] ?? '');
        foreach (array_unique(array_merge([$rawRef], getReferenceAliases($rawRef))) as $ref) {
            $stmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` = ? LIMIT 1");
            $stmt->execute([$ref]);
            if ($row = $stmt->fetch()) return $stripInternal($row);
        }
        return null;
    },

    'getPhoneRefMap' => static function (PDO $pdo, array $args): array|stdClass {
        $phones = array_slice(array_values(array_unique(array_filter(array_map('trim', $args['phones'] ?? [])))), 0, 100);
        if (empty($phones)) return new stdClass();
        $result = [];
        $stmt = $pdo->prepare("SELECT `reference_number` FROM `patients` WHERE `phone_number` = ? LIMIT 1");
        foreach ($phones as $phone) {
            $stmt->execute([$phone]);
            $ref = $stmt->fetchColumn();
            if ($ref) {
                $result[$phone] = preg_replace('/^CH/i', 'CRX', (string)$ref);
            }
        }
        return empty($result) ? new stdClass() : $result;
    },

    'list' => static function (PDO $pdo, array $args) use ($stripInternal): array {
        $limit = isset($args['limit']) && (int)$args['limit'] > 0 ? (int)$args['limit'] : 100;
        $stmt = $pdo->prepare("SELECT * FROM `patients` ORDER BY `_creationTime` DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map($stripInternal, $stmt->fetchAll());
    },

    'listPage' => static function (PDO $pdo, array $args) use ($stripInternal): array {
        $opts = $args['paginationOpts'] ?? [];
        $numItems = max(1, min(200, (int)($opts['numItems'] ?? 100)));
        $offset = isset($opts['cursor']) && is_numeric($opts['cursor']) ? max(0, (int)$opts['cursor']) : 0;

        $stmt = $pdo->prepare("SELECT * FROM `patients` ORDER BY `_creationTime` DESC LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $numItems + 1, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $hasMore = count($rows) > $numItems;
        if ($hasMore) array_pop($rows);

        return [
            'page' => array_map($stripInternal, $rows),
            'isDone' => !$hasMore,
            'continueCursor' => $hasMore ? (string)($offset + $numItems) : '',
        ];
    },

    'search' => static function (PDO $pdo, array $args) use ($stripInternal): array {
        $limit = max(1, min(50, (int)($args['limit'] ?? 50)));
        $rawTerm = trim((string)($args['searchTerm'] ?? ''));
        $includeLastVisit = !empty($args['includeLastVisit']);

        $attachLastVisits = static function (array $rows) use ($pdo, $includeLastVisit): array {
            if (!$includeLastVisit || empty($rows)) return $rows;
            $head = array_slice($rows, 0, 15);
            foreach ($head as &$row) {
                $uhid = strtoupper(trim((string)($row['reference_number'] ?? '')));
                $latestRx = null;
                if ($uhid !== '') {
                    $aliases = getReferenceAliases($uhid);
                    $ph = implode(',', array_fill(0, count($aliases), '?'));
                    $s = $pdo->prepare("SELECT `prescription_date`, `_creationTime` FROM `prescriptions` WHERE `reference_number` IN ({$ph}) ORDER BY `prescription_date` DESC LIMIT 1");
                    $s->execute($aliases);
                    $latestRx = $s->fetch() ?: null;
                }
                if (!$latestRx && !empty($row['phone_number'])) {
                    $p10 = normalizePhone10((string)$row['phone_number']);
                    if (strlen($p10) === 10) {
                        $s = $pdo->prepare("SELECT `prescription_date`, `_creationTime` FROM `prescriptions` WHERE `phone_number` = ? ORDER BY `prescription_date` DESC LIMIT 1");
                        $s->execute([$p10]);
                        $latestRx = $s->fetch() ?: null;
                    }
                }
                if ($latestRx) {
                    $row['last_visit_date'] = $latestRx['prescription_date'] ?: gmdate('Y-m-d', (int)($latestRx['_creationTime'] / 1000));
                }
            }
            unset($row);
            return count($rows) <= 15 ? $head : array_merge($head, array_slice($rows, 15));
        };

        if ($rawTerm === '') {
            $stmt = $pdo->prepare("SELECT * FROM `patients` ORDER BY `_creationTime` DESC LIMIT ?");
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $attachLastVisits(array_map($stripInternal, $stmt->fetchAll()));
        }

        $results = [];
        $seen = [];
        $addRows = static function (array $rows) use (&$results, &$seen, $limit, $stripInternal): void {
            foreach ($rows as $row) {
                if (!$row) continue;
                $id = (string)$row['_id'];
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $results[] = $stripInternal($row);
                    if (count($results) >= $limit) break;
                }
            }
        };

        $upper = strtoupper($rawTerm);
        if (str_starts_with($upper, 'CRX') || str_starts_with($upper, 'CH')) {
            $aliases = getReferenceAliases($upper);
            $ph = implode(',', array_fill(0, count($aliases), '?'));
            $s = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` IN ({$ph}) LIMIT ?");
            foreach ($aliases as $i => $a) $s->bindValue($i + 1, $a);
            $s->bindValue(count($aliases) + 1, $limit, PDO::PARAM_INT);
            $s->execute();
            $addRows($s->fetchAll());

            if (count($results) < $limit && preg_match('/^(CRX|CH)\d*$/', $upper)) {
                $s2 = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` LIKE ? LIMIT ?");
                $s2->bindValue(1, $upper . '%');
                $s2->bindValue(2, $limit, PDO::PARAM_INT);
                $s2->execute();
                $addRows($s2->fetchAll());
            }
            if (preg_match('/^(CRX|CH)\d+$/', $upper) && !empty($results)) {
                return $attachLastVisits($results);
            }
        }

        $digits = preg_replace('/\D+/', '', $rawTerm) ?? '';
        if (strlen($digits) >= 10) {
            $s = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` = ? LIMIT ?");
            $s->bindValue(1, $digits);
            $s->bindValue(2, $limit, PDO::PARAM_INT);
            $s->execute();
            $addRows($s->fetchAll());
            if (!empty($results)) return $attachLastVisits($results);
        } elseif (strlen($digits) >= 2 && strlen($digits) === strlen(preg_replace('/[\s+\-]/', '', $rawTerm))) {
            $s = $pdo->prepare("SELECT * FROM `patients` WHERE `phone_number` LIKE ? LIMIT ?");
            $s->bindValue(1, '%' . $digits . '%');
            $s->bindValue(2, $limit, PDO::PARAM_INT);
            $s->execute();
            $addRows($s->fetchAll());
            if (count($results) >= $limit) return $attachLastVisits($results);
        }

        $lower = normalizeNameForIndex($rawTerm);
        if ($lower !== '' && !ctype_digit($lower)) {
            $s = $pdo->prepare("SELECT * FROM `patients` WHERE `name_lower` LIKE ? OR `name_lower` LIKE ? OR `reference_number` LIKE ? ORDER BY (`name_lower` LIKE ?) DESC, `_creationTime` DESC LIMIT ?");
            $s->bindValue(1, $lower . '%');
            $s->bindValue(2, '%' . $lower . '%');
            $s->bindValue(3, '%' . $upper . '%');
            $s->bindValue(4, $lower . '%');
            $s->bindValue(5, $limit, PDO::PARAM_INT);
            $s->execute();
            $addRows($s->fetchAll());
        }

        return $attachLastVisits($results);
    },

    'update' => static function (PDO $pdo, array $args) use ($stripInternal, $buildSearchTerms, $syncPatientSearch): ?array {
        $id = (string)($args['id'] ?? '');
        $current = dbGet($pdo, 'patients', $id);
        if (!$current) return null;
        unset($args['id']);
        $nextName = (string)($args['name'] ?? $current['name']);
        $nextPhone = (string)($args['phone_number'] ?? $current['phone_number']);
        $nextRef = (string)($args['reference_number'] ?? $current['reference_number'] ?? '');
        $args['name_lower'] = normalizeNameForIndex($nextName);
        $args['identity_hash'] = computeIdentityHash($nextPhone, $nextName);
        dbPatch($pdo, 'patients', $id, $args);
        $syncPatientSearch($pdo, $id, $buildSearchTerms($nextName, $nextPhone, $nextRef));
        $updated = dbGet($pdo, 'patients', $id);
        syncRelatedPatientRecordsSql($pdo, [
            'patientDoc' => $updated ?: $current,
            'oldName' => $current['name'] ?? '',
            'oldPhone' => $current['phone_number'] ?? '',
            'referenceNumber' => $current['reference_number'] ?? '',
            'name' => $args['name'] ?? null,
            'phone_number' => $args['phone_number'] ?? null,
            'age' => $args['age'] ?? null,
            'sex' => $args['sex'] ?? null,
            'address' => $args['address'] ?? null,
            'email' => $args['email'] ?? null,
            'syncAppointments' => true,
        ]);
        return $stripInternal($updated);
    },

    'remove' => static function (PDO $pdo, array $args): bool {
        $id = (string)($args['id'] ?? '');
        $pdo->prepare("DELETE FROM `patient_search` WHERE `patient_id` = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM `patients` WHERE `_id` = ?")->execute([$id]);
        return true;
    },

    'repairCrx1376AndCrx1460' => static function (PDO $pdo, array $args) use ($buildSearchTerms, $syncPatientSearch, $getMaxCrxNumber): array {
        $isPrathna = static function (?string $name, ?string $phone): bool {
            $n = strtolower(trim((string)$name));
            $p = normalizePhone10((string)$phone);
            return $p === '9834645332' || (str_contains($n, 'prathna') && str_contains($n, 'kamb'));
        };
        $isDeepa = static function (?string $name, ?string $phone): bool {
            $n = strtolower(trim((string)$name));
            $p = normalizePhone10((string)$phone);
            return $p === '8390965239' || $p === '9390965239' || (str_contains($n, 'deepa') && str_contains($n, 'fating'));
        };

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->query("SELECT * FROM `patients` WHERE `reference_number` IN ('CRX1376', 'CRX1460', 'CH1376', 'CH1460') OR `phone_number` LIKE '%9834645332%' OR `phone_number` LIKE '%8390965239%' OR `phone_number` LIKE '%9390965239%'");
            $candidates = $stmt->fetchAll();

            $prathnaRows = [];
            $deepaRows = [];
            foreach ($candidates as $row) {
                if ($isPrathna($row['name'] ?? '', $row['phone_number'] ?? '')) {
                    $prathnaRows[] = $row;
                } elseif ($isDeepa($row['name'] ?? '', $row['phone_number'] ?? '')) {
                    $deepaRows[] = $row;
                } elseif (in_array(strtoupper((string)($row['reference_number'] ?? '')), ['CRX1376', 'CRX1460'], true)) {
                    throw new RuntimeException('Unexpected third patient found on CRX1376/CRX1460: ' . ($row['name'] ?? $row['_id']));
                }
            }

            if (empty($prathnaRows) && empty($deepaRows)) {
                $pdo->rollBack();
                return ['success' => false, 'reason' => 'No matching rows found for Prathna Kambale or Deepa Fating.'];
            }

            $refTables = ['bills', 'investigations', 'review_register', 'patient_recalls', 'crown_cutting_register'];

            // 1. Move/create Prathna Kambale on CRX1460
            $prathnaId = null;
            foreach ($prathnaRows as $idx => $pRow) {
                if ($idx === 0) {
                    $prathnaId = $pRow['_id'];
                    dbPatch($pdo, 'patients', $prathnaId, [
                        'reference_number' => 'CRX1460',
                        'name_lower' => normalizeNameForIndex((string)$pRow['name']),
                        'identity_hash' => computeIdentityHash((string)$pRow['phone_number'], (string)$pRow['name']),
                    ]);
                    $syncPatientSearch($pdo, $prathnaId, $buildSearchTerms((string)$pRow['name'], (string)$pRow['phone_number'], 'CRX1460'));
                } else {
                    $pdo->prepare("DELETE FROM `patient_search` WHERE `patient_id` = ?")->execute([$pRow['_id']]);
                    $pdo->prepare("DELETE FROM `patients` WHERE `_id` = ?")->execute([$pRow['_id']]);
                }
            }

            if ($prathnaId === null) {
                $qPrathnaStmt = $pdo->query("SELECT * FROM `opd_queue` WHERE `phone` LIKE '%9834645332%' AND LOWER(`name`) LIKE '%prathna%' LIMIT 1");
                $qPrathna = $qPrathnaStmt->fetch();
                if ($qPrathna) {
                    $pName = (string)($qPrathna['name'] ?? 'Prathna Kambale');
                    $pPhone = (string)($qPrathna['phone'] ?? '9834645332');
                    $prathnaId = dbInsert($pdo, 'patients', [
                        'reference_number' => 'CRX1460',
                        'name' => $pName,
                        'name_lower' => normalizeNameForIndex($pName),
                        'age' => (string)($qPrathna['age'] ?? '65'),
                        'sex' => (string)($qPrathna['sex'] ?? 'Female'),
                        'phone_number' => $pPhone,
                        'address' => $qPrathna['address'] ?? null,
                        'identity_hash' => computeIdentityHash($pPhone, $pName),
                        'visit_dates_initialized' => 1,
                    ]);
                    $syncPatientSearch($pdo, $prathnaId, $buildSearchTerms($pName, $pPhone, 'CRX1460'));
                }
            }

            if ($prathnaId !== null) {
                $pdo->prepare("UPDATE `opd_queue` SET `uhid` = 'CRX1460', `patientId` = ? WHERE (`uhid` IN ('CRX1376', 'CH1376') AND (`phone` LIKE '%9834645332%' OR LOWER(`name`) LIKE '%prathna%'))")
                    ->execute([$prathnaId]);
                $pdo->prepare("UPDATE `prescriptions` SET `reference_number` = 'CRX1460' WHERE `reference_number` IN ('CRX1376', 'CH1376') AND (`phone_number` LIKE '%9834645332%' OR LOWER(`patient_name`) LIKE '%prathna%')")
                    ->execute();
                $pdo->prepare("UPDATE `ipd_admissions` SET `uhid` = 'CRX1460', `patientId` = COALESCE(`patientId`, ?) WHERE `patientId` = ? OR (`uhid` IN ('CRX1376', 'CH1376') AND (`phone` LIKE '%9834645332%' OR LOWER(`name`) LIKE '%prathna%'))")
                    ->execute([$prathnaId, $prathnaId]);
                foreach (['bills', 'investigations'] as $tbl) {
                    $pdo->prepare("UPDATE `{$tbl}` SET `reference_number` = 'CRX1460' WHERE `patient_id` = ? OR (`reference_number` IN ('CRX1376', 'CH1376') AND " . ($tbl === 'investigations' ? "(`phone_number` LIKE '%9834645332%' OR LOWER(`patient_name`) LIKE '%prathna%')" : "0") . ")")
                        ->execute([$prathnaId]);
                }
                foreach (['review_register', 'patient_recalls', 'crown_cutting_register'] as $tbl) {
                    $pdo->prepare("UPDATE `{$tbl}` SET `reference_number` = 'CRX1460' WHERE `reference_number` IN ('CRX1376', 'CH1376') AND (`phone_number` LIKE '%9834645332%' OR LOWER(`patient_name`) LIKE '%prathna%')")
                        ->execute();
                }
            }

            // 2. Consolidate Deepa Fating onto CRX1376
            $primaryDeepa = null;
            foreach ($deepaRows as $dRow) {
                if (normalizePhone10((string)($dRow['phone_number'] ?? '')) === '8390965239') {
                    $primaryDeepa = $dRow;
                    break;
                }
            }
            if (!$primaryDeepa && !empty($deepaRows)) {
                $primaryDeepa = $deepaRows[0];
            }

            $deepaId = null;
            if ($primaryDeepa) {
                $deepaId = $primaryDeepa['_id'];
                $deepaPhone = normalizePhone10((string)($primaryDeepa['phone_number'] ?? '')) === '8390965239'
                    ? '8390965239'
                    : (string)($primaryDeepa['phone_number'] ?? '8390965239');
                dbPatch($pdo, 'patients', $deepaId, [
                    'reference_number' => 'CRX1376',
                    'phone_number' => $deepaPhone,
                    'name_lower' => normalizeNameForIndex((string)$primaryDeepa['name']),
                    'identity_hash' => computeIdentityHash($deepaPhone, (string)$primaryDeepa['name']),
                ]);
                $syncPatientSearch($pdo, $deepaId, $buildSearchTerms((string)$primaryDeepa['name'], $deepaPhone, 'CRX1376'));

                foreach ($deepaRows as $dRow) {
                    if ($dRow['_id'] === $deepaId) continue;
                    $pdo->prepare("UPDATE `bills` SET `patient_id` = ? WHERE `patient_id` = ?")->execute([$deepaId, $dRow['_id']]);
                    $pdo->prepare("UPDATE `opd_queue` SET `patientId` = ? WHERE `patientId` = ?")->execute([$deepaId, $dRow['_id']]);
                    $pdo->prepare("DELETE FROM `patient_search` WHERE `patient_id` = ?")->execute([$dRow['_id']]);
                    $pdo->prepare("DELETE FROM `patients` WHERE `_id` = ?")->execute([$dRow['_id']]);
                }
            }

            // Repoint Deepa's OPD queue, prescriptions, and billing/clinical records to CRX1376
            $pdo->prepare("UPDATE `opd_queue` SET `uhid` = 'CRX1376', `patientId` = COALESCE(?, `patientId`) WHERE (`uhid` IN ('CRX1460', 'CH1460', 'CRX1376', 'CH1376') AND (`phone` LIKE '%8390965239%' OR `phone` LIKE '%9390965239%' OR LOWER(`name`) LIKE '%deepa%fating%'))")
                ->execute([$deepaId]);
            $pdo->prepare("UPDATE `prescriptions` SET `reference_number` = 'CRX1376' WHERE (`reference_number` IN ('CRX1460', 'CH1460', 'CRX1376', 'CH1376') AND (`phone_number` LIKE '%8390965239%' OR `phone_number` LIKE '%9390965239%' OR LOWER(`patient_name`) LIKE '%deepa%fating%'))")
                ->execute();
            $pdo->prepare("UPDATE `ipd_admissions` SET `uhid` = 'CRX1376', `patientId` = COALESCE(?, `patientId`) WHERE (`uhid` IN ('CRX1460', 'CH1460') AND (`phone` LIKE '%8390965239%' OR `phone` LIKE '%9390965239%' OR LOWER(`name`) LIKE '%deepa%fating%'))")
                ->execute([$deepaId]);
            if ($deepaId) {
                $pdo->prepare("UPDATE `bills` SET `reference_number` = 'CRX1376', `patient_id` = ? WHERE `reference_number` IN ('CRX1460', 'CH1460') OR `patient_id` = ?")
                    ->execute([$deepaId, $deepaId]);
                $pdo->prepare("UPDATE `investigations` SET `reference_number` = 'CRX1376', `patient_id` = COALESCE(NULLIF(`patient_id`, ''), ?) WHERE `patient_id` = ? OR (`reference_number` IN ('CRX1460', 'CH1460') AND (`phone_number` LIKE '%8390965239%' OR `phone_number` LIKE '%9390965239%' OR LOWER(`patient_name`) LIKE '%deepa%fating%'))")
                    ->execute([$deepaId, $deepaId]);
            }
            foreach (['review_register', 'patient_recalls', 'crown_cutting_register'] as $tbl) {
                $pdo->prepare("UPDATE `{$tbl}` SET `reference_number` = 'CRX1376' WHERE `reference_number` IN ('CRX1460', 'CH1460') AND (`phone_number` LIKE '%8390965239%' OR `phone_number` LIKE '%9390965239%' OR LOWER(`patient_name`) LIKE '%deepa%fating%')")
                    ->execute();
            }

            // Keep reference_counter >= max existing CRX number
            $maxCrx = max(1460, $getMaxCrxNumber($pdo));
            $cStmt = $pdo->query("SELECT * FROM `reference_counter` WHERE `counter_id` = 1 FOR UPDATE");
            $counter = $cStmt->fetch();
            if ($counter && (int)$counter['current_number'] < $maxCrx) {
                $pdo->prepare("UPDATE `reference_counter` SET `current_number` = ? WHERE `_id` = ?")->execute([$maxCrx, $counter['_id']]);
            }

            $pdo->commit();
            return ['success' => true, 'deepaId' => $deepaId, 'prathnaId' => $prathnaId, 'maxCrx' => $maxCrx];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },
];
