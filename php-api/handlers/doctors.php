<?php

$defaultMainDoctors = [
    [
        'name' => 'Dr. Vipeen Raut',
        'doctor_type' => 'MAIN',
        'phone' => '9917606732',
        'status' => 'ACTIVE',
        'joining_date' => '2024-01-01',
        'signature_url' => '/sign.png',
        'notes' => 'Consulting Orthopaedic and Joint Replacement Surgeon',
        'first_visit_fee' => 400,
        'followup_fee' => 300,
        'followup_validity_days' => 30,
    ],
    [
        'name' => 'Dr. Shillpa Raut',
        'doctor_type' => 'MAIN',
        'phone' => '9917606732',
        'status' => 'ACTIVE',
        'joining_date' => '2024-01-01',
        'signature_url' => '/sign1.png',
        'notes' => 'Consulting Gynecologist & Obstetrician',
        'first_visit_fee' => 200,
        'followup_fee' => 100,
        'followup_validity_days' => 10,
    ],
];

$getDefaultFees = static function (string $name): array {
    if (preg_match('/gyne|swati|shillpa|shilpa|obs|maternity/i', $name)) {
        return ['first_visit_fee' => 200, 'followup_fee' => 100, 'followup_validity_days' => 10];
    }
    return ['first_visit_fee' => 400, 'followup_fee' => 300, 'followup_validity_days' => 30];
};

$castDoc = static fn(?array $r): ?array => decodeDoc($r, [], [], ['commission_percentage', 'first_visit_fee', 'followup_fee'], ['followup_validity_days', 'created_at', 'updated_at']);

return [
    'list' => static function (PDO $pdo, array $args) use ($defaultMainDoctors, $getDefaultFees, $castDoc): array {
        $rows = array_map($castDoc, $pdo->query("SELECT * FROM `doctors` ORDER BY `_creationTime` ASC")->fetchAll());
        if (empty($rows)) {
            foreach ($defaultMainDoctors as $i => $d) {
                $d['_id'] = "default_{$i}";
                $d['_creationTime'] = nowMs();
                $rows[] = $d;
            }
        }
        if (!empty($args['doctorType']) && $args['doctorType'] !== 'ALL') {
            $rows = array_values(array_filter($rows, static fn($d) => ($d['doctor_type'] ?? '') === $args['doctorType']));
        }
        if (!empty($args['status']) && $args['status'] !== 'ALL') {
            $rows = array_values(array_filter($rows, static fn($d) => ($d['status'] ?? '') === $args['status']));
        }
        if (!empty($args['search'])) {
            $q = strtolower((string)$args['search']);
            $rows = array_values(array_filter($rows, static fn($d) => str_contains(strtolower((string)$d['name']), $q) || str_contains((string)($d['phone'] ?? ''), $q) || str_contains(strtolower((string)($d['notes'] ?? '')), $q)));
        }
        return array_map(static function ($d) use ($getDefaultFees) {
            $def = $getDefaultFees((string)$d['name']);
            $d['first_visit_fee'] = $d['first_visit_fee'] ?? $def['first_visit_fee'];
            $d['followup_fee'] = $d['followup_fee'] ?? $def['followup_fee'];
            $d['followup_validity_days'] = $d['followup_validity_days'] ?? $def['followup_validity_days'];
            return $d;
        }, $rows);
    },

    'updateFeeSettings' => static function (PDO $pdo, array $args) use ($defaultMainDoctors): array {
        $now = nowMs();
        $existing = $pdo->query("SELECT * FROM `doctors`")->fetchAll();
        if (empty($existing)) {
            foreach ($defaultMainDoctors as $d) {
                dbInsert($pdo, 'doctors', $d + ['created_at' => $now, 'updated_at' => $now]);
            }
            $existing = $pdo->query("SELECT * FROM `doctors`")->fetchAll();
        }
        $target = null;
        if (!empty($args['id']) && !str_starts_with((string)$args['id'], 'default_')) {
            $target = dbGet($pdo, 'doctors', (string)$args['id']);
        }
        if (!$target) {
            $clean = trim(strtolower((string)($args['name'] ?? '')));
            foreach ($existing as $d) {
                if (trim(strtolower((string)$d['name'])) === $clean) { $target = $d; break; }
            }
        }
        if ($target) {
            dbPatch($pdo, 'doctors', $target['_id'], [
                'first_visit_fee' => max(0, (float)$args['first_visit_fee']),
                'followup_fee' => max(0, (float)$args['followup_fee']),
                'followup_validity_days' => max(0, (int)$args['followup_validity_days']),
                'updated_at' => $now,
            ]);
            return ['success' => true, 'id' => $target['_id']];
        }
        $newId = dbInsert($pdo, 'doctors', [
            'name' => trim((string)$args['name']),
            'doctor_type' => 'MAIN',
            'status' => 'ACTIVE',
            'joining_date' => date('Y-m-d'),
            'first_visit_fee' => max(0, (float)$args['first_visit_fee']),
            'followup_fee' => max(0, (float)$args['followup_fee']),
            'followup_validity_days' => max(0, (int)$args['followup_validity_days']),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return ['success' => true, 'id' => $newId];
    },

    'getById' => static fn(PDO $pdo, array $args): ?array => $castDoc(dbGet($pdo, 'doctors', (string)($args['id'] ?? ''))),

    'seedDefaults' => static function (PDO $pdo) use ($defaultMainDoctors): bool {
        if ((int)$pdo->query("SELECT COUNT(*) FROM `doctors`")->fetchColumn() === 0) {
            $now = nowMs();
            foreach ($defaultMainDoctors as $d) {
                dbInsert($pdo, 'doctors', $d + ['created_at' => $now, 'updated_at' => $now]);
            }
            return true;
        }
        return false;
    },

    'create' => static function (PDO $pdo, array $args) use ($defaultMainDoctors): string {
        $now = nowMs();
        if ((int)$pdo->query("SELECT COUNT(*) FROM `doctors`")->fetchColumn() === 0) {
            foreach ($defaultMainDoctors as $d) {
                if (strtolower($d['name']) !== strtolower((string)$args['name'])) {
                    dbInsert($pdo, 'doctors', $d + ['created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
        return dbInsert($pdo, 'doctors', $args + ['created_at' => $now, 'updated_at' => $now]);
    },

    'update' => static function (PDO $pdo, array $args) use ($castDoc): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        $args['updated_at'] = nowMs();
        dbPatch($pdo, 'doctors', $id, $args);
        return $castDoc(dbGet($pdo, 'doctors', $id));
    },

    'remove' => static function (PDO $pdo, array $args) use ($defaultMainDoctors): bool {
        $id = (string)($args['id'] ?? '');
        if (!str_starts_with($id, 'default_') && dbGet($pdo, 'doctors', $id)) {
            $pdo->prepare("DELETE FROM `doctor_payouts` WHERE `doctor_id` = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM `doctors` WHERE `_id` = ?")->execute([$id]);
            return true;
        }
        if (str_starts_with($id, 'default_') && (int)$pdo->query("SELECT COUNT(*) FROM `doctors`")->fetchColumn() === 0) {
            $idx = (int)substr($id, 8);
            $now = nowMs();
            foreach ($defaultMainDoctors as $i => $d) {
                if ($i !== $idx) dbInsert($pdo, 'doctors', $d + ['created_at' => $now, 'updated_at' => $now]);
            }
            return true;
        }
        return false;
    },

    'getDoctorMonthlyRevenue' => static function (PDO $pdo, array $args): array {
        $month = (string)($args['month'] ?? date('Y-m'));
        $doctor = !empty($args['doctorId']) ? dbGet($pdo, 'doctors', (string)$args['doctorId']) : null;
        if (!$doctor && !empty($args['doctorName'])) {
            $s = $pdo->prepare("SELECT * FROM `doctors` WHERE LOWER(`name`) = LOWER(?) LIMIT 1");
            $s->execute([(string)$args['doctorName']]);
            $doctor = $s->fetch() ?: null;
        }
        $docName = $doctor ? $doctor['name'] : (string)($args['doctorName'] ?? '');
        $commission = (float)($doctor['commission_percentage'] ?? 0);
        $isAssistant = ($doctor['doctor_type'] ?? '') === 'ASSISTANT';

        $rxStmt = $pdo->prepare("SELECT * FROM `prescriptions` WHERE LOWER(`doctor_name`) = LOWER(?) AND `prescription_date` LIKE ?");
        $rxStmt->execute([$docName, $month . '%']);
        $docRx = $rxStmt->fetchAll();

        $allSales = $pdo->query("SELECT * FROM `medicine_sales`")->fetchAll();
        $allBills = $pdo->query("SELECT `_id`, `prescription_id`, `total_amount` FROM `bills`")->fetchAll();
        $billByRx = [];
        foreach ($allBills as $b) $billByRx[$b['prescription_id']] = $b;

        $totalRev = $medCost = $crownCost = $xrayCost = $consultCost = $bracesCost = $prosthoCost = 0.0;
        $breakdowns = [];
        foreach ($docRx as $rx) {
            $rxId = $rx['_id'];
            $bill = $billByRx[$rxId] ?? null;
            $rxRev = $rxMed = $rxCrown = $rxXray = $rxCons = $rxBrace = $rxProstho = 0.0;
            $treatments = is_string($rx['treatment_done'] ?? null) ? (json_decode($rx['treatment_done'], true) ?: []) : [];
            foreach ($treatments as $item) {
                $amt = (float)($item['total'] ?? ((float)($item['quantity'] ?? 1) * (float)($item['unit_price'] ?? $item['price'] ?? 0)));
                $d = strtolower((string)($item['description'] ?? $item['name'] ?? ''));
                $rxRev += $amt;
                if (preg_match('/crown|cap|pfm|zirconia|emax|e-max|monolithic|cutting/', $d)) $rxCrown += $amt;
                elseif (preg_match('/rpd|denture|bridge|cantilever|implant|impant|abutment|prosthesis|fpd/', $d)) $rxProstho += $amt;
                elseif (preg_match('/iopar|opg|x-ray|xray|radiograph|rvg|cbct|lateral ceph/', $d)) $rxXray += $amt;
                elseif (preg_match('/consultation|consult|checkup|check up|examination|opd/', $d)) $rxCons += $amt;
                elseif (preg_match('/brace|ortho|aligner|retainer/', $d)) $rxBrace += $amt;
                elseif (preg_match('/tab |cap |syr |ointment|mouthwash|gel|medicine/', $d)) $rxMed += $amt;
            }
            $rxSales = array_values(array_filter($allSales, static fn($s) => ($s['prescription_id'] ?? '') === $rxId));
            foreach ($rxSales as $s) { $amt = (float)($s['total_amount'] ?? 0); $rxRev += $amt; $rxMed += $amt; }
            if (empty($rxSales) && !empty($rx['medicines'])) {
                $meds = is_string($rx['medicines']) ? (json_decode($rx['medicines'], true) ?: []) : [];
                foreach ($meds as $m) {
                    $amt = (float)($m['total_price'] ?? (((float)($m['quantity'] ?? 0)) * ((float)($m['price'] ?? 0))));
                    if ($amt > 0) { $rxRev += $amt; $rxMed += $amt; }
                }
            }
            if ($bill && (float)$bill['total_amount'] > $rxRev && $rxRev == 0.0) $rxRev = (float)$bill['total_amount'];

            $rxExcl = $rxMed + $rxCrown + $rxXray + $rxCons + $rxBrace + $rxProstho;
            $rxElig = max(0.0, $rxRev - $rxExcl);
            $totalRev += $rxRev; $medCost += $rxMed; $crownCost += $rxCrown; $xrayCost += $rxXray;
            $consultCost += $rxCons; $bracesCost += $rxBrace; $prosthoCost += $rxProstho;

            $breakdowns[] = [
                'prescription_id' => $rxId,
                'prescription_date' => $rx['prescription_date'],
                'patient_name' => $rx['patient_name'],
                'phone_number' => $rx['phone_number'],
                'reference_number' => $rx['reference_number'] ?? null,
                'total_revenue' => $rxRev,
                'medicine_cost' => $rxMed,
                'crown_cap_cost' => $rxCrown,
                'xray_cost' => $rxXray,
                'consultation_cost' => $rxCons,
                'braces_cost' => $rxBrace,
                'prostho_implant_cost' => $rxProstho,
                'total_excluded' => $rxExcl,
                'eligible_revenue' => $rxElig,
                'payable_commission' => round($rxElig * ($commission / 100)),
            ];
        }
        usort($breakdowns, static fn($a, $b) => strcmp($b['prescription_date'], $a['prescription_date']));

        $totalExcl = $medCost + $crownCost + $xrayCost + $consultCost + $bracesCost + $prosthoCost;
        $eligible = max(0.0, $totalRev - $totalExcl);
        $existingPayout = null;
        if (!empty($doctor['_id'])) {
            $ps = $pdo->prepare("SELECT * FROM `doctor_payouts` WHERE `doctor_id` = ? AND `month` = ? LIMIT 1");
            $ps->execute([$doctor['_id'], $month]);
            $existingPayout = decodeDoc($ps->fetch() ?: null);
        }

        return [
            'doctorId' => $doctor['_id'] ?? null,
            'doctorName' => $docName,
            'doctorType' => $doctor['doctor_type'] ?? 'MAIN',
            'isAssistant' => $isAssistant,
            'commissionPercentage' => $commission,
            'month' => $month,
            'totalPrescriptionsCount' => count($docRx),
            'totalRevenue' => $totalRev,
            'medicineCost' => $medCost,
            'crownCapCost' => $crownCost,
            'xrayCost' => $xrayCost,
            'consultationCost' => $consultCost,
            'bracesCost' => $bracesCost,
            'prosthoImplantCost' => $prosthoCost,
            'totalExcluded' => $totalExcl,
            'eligibleRevenue' => $eligible,
            'amountPayable' => $isAssistant ? round($eligible * ($commission / 100)) : 0,
            'payoutRecord' => $existingPayout,
            'prescriptions' => $breakdowns,
        ];
    },

    'getAssistantDoctorsMonthlySummary' => static function (PDO $pdo, array $args): array {
        $month = (string)($args['month'] ?? date('Y-m'));
        $assistants = $pdo->query("SELECT * FROM `doctors` WHERE `doctor_type` = 'ASSISTANT' AND `status` = 'ACTIVE'")->fetchAll();
        $rxRows = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `prescription_date` LIKE ?");
        $rxRows->execute([$month . '%']);
        $monthRx = $rxRows->fetchAll();
        $sales = $pdo->query("SELECT * FROM `medicine_sales`")->fetchAll();
        $out = [];
        foreach ($assistants as $doc) {
            $docRx = array_values(array_filter($monthRx, static fn($r) => strtolower((string)($r['doctor_name'] ?? '')) === strtolower($doc['name'])));
            $comm = (float)($doc['commission_percentage'] ?? 0);
            $rev = $med = $crown = $xray = $cons = $brace = $prostho = 0.0;
            foreach ($docRx as $rx) {
                $treatments = is_string($rx['treatment_done'] ?? null) ? (json_decode($rx['treatment_done'], true) ?: []) : [];
                foreach ($treatments as $item) {
                    $amt = (float)($item['total'] ?? ((float)($item['quantity'] ?? 1) * (float)($item['unit_price'] ?? $item['price'] ?? 0)));
                    $d = strtolower((string)($item['description'] ?? $item['name'] ?? ''));
                    $rev += $amt;
                    if (preg_match('/crown|cap|pfm|zirconia|emax|e-max|monolithic|cutting/', $d)) $crown += $amt;
                    elseif (preg_match('/rpd|denture|bridge|cantilever|implant|impant|abutment|prosthesis|fpd/', $d)) $prostho += $amt;
                    elseif (preg_match('/iopar|opg|x-ray|xray|radiograph|rvg|cbct|lateral ceph/', $d)) $xray += $amt;
                    elseif (preg_match('/consultation|consult|checkup|check up|examination|opd/', $d)) $cons += $amt;
                    elseif (preg_match('/brace|ortho|aligner|retainer/', $d)) $brace += $amt;
                    elseif (preg_match('/tab |cap |syr |ointment|mouthwash|gel|medicine/', $d)) $med += $amt;
                }
                foreach ($sales as $s) {
                    if (($s['prescription_id'] ?? '') === $rx['_id']) {
                        $rev += (float)($s['total_amount'] ?? 0);
                        $med += (float)($s['total_amount'] ?? 0);
                    }
                }
            }
            $excl = $med + $crown + $xray + $cons + $brace + $prostho;
            $elig = max(0.0, $rev - $excl);
            $ps = $pdo->prepare("SELECT `payment_status`, `paid_amount` FROM `doctor_payouts` WHERE `doctor_id` = ? AND `month` = ? LIMIT 1");
            $ps->execute([$doc['_id'], $month]);
            $p = $ps->fetch();
            $out[] = [
                'doctorId' => $doc['_id'],
                'doctorName' => $doc['name'],
                'phone' => $doc['phone'] ?? null,
                'commissionPercentage' => $comm,
                'totalPrescriptions' => count($docRx),
                'totalRevenue' => $rev,
                'medicineCost' => $med,
                'crownCapCost' => $crown,
                'xrayCost' => $xray,
                'consultationCost' => $cons,
                'bracesCost' => $brace,
                'prosthoImplantCost' => $prostho,
                'totalExcluded' => $excl,
                'eligibleRevenue' => $elig,
                'amountPayable' => round($elig * ($comm / 100)),
                'payoutStatus' => $p['payment_status'] ?? 'PENDING',
                'paidAmount' => (float)($p['paid_amount'] ?? 0),
            ];
        }
        return $out;
    },

    'recordDoctorPayout' => static function (PDO $pdo, array $args): string {
        $ps = $pdo->prepare("SELECT `_id` FROM `doctor_payouts` WHERE `doctor_id` = ? AND `month` = ? LIMIT 1");
        $ps->execute([(string)$args['doctor_id'], (string)$args['month']]);
        $ex = $ps->fetch();
        $now = nowMs();
        if ($ex) {
            dbPatch($pdo, 'doctor_payouts', $ex['_id'], $args + ['updated_at' => $now]);
            return $ex['_id'];
        }
        return dbInsert($pdo, 'doctor_payouts', $args + ['created_at' => $now, 'updated_at' => $now]);
    },

    'listDoctorPayouts' => static function (PDO $pdo, array $args): array {
        $rows = $pdo->query("SELECT * FROM `doctor_payouts` ORDER BY `_creationTime` DESC")->fetchAll();
        if (!empty($args['doctorId'])) $rows = array_values(array_filter($rows, static fn($r) => $r['doctor_id'] === $args['doctorId']));
        if (!empty($args['month']) && $args['month'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => $r['month'] === $args['month']));
        return array_map(static fn($r) => decodeDoc($r), $rows);
    },

    'deleteDoctorPayout' => static function (PDO $pdo, array $args): bool {
        $stmt = $pdo->prepare("DELETE FROM `doctor_payouts` WHERE `_id` = ?");
        $stmt->execute([(string)($args['id'] ?? '')]);
        return $stmt->rowCount() > 0;
    },
];
