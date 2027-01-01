<?php

$castInvg = static fn(?array $r): ?array => decodeDoc($r, [], [], ['cost'], ['created_at']);

return [
    'create' => static fn(PDO $pdo, array $args): string => dbInsert($pdo, 'investigations', $args + ['created_at' => nowMs()]),
    'update' => static function (PDO $pdo, array $args) use ($castInvg): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        dbPatch($pdo, 'investigations', $id, $args);
        return $castInvg(dbGet($pdo, 'investigations', $id));
    },
    'remove' => static function (PDO $pdo, array $args): bool {
        $pdo->prepare("DELETE FROM `investigations` WHERE `_id` = ?")->execute([(string)($args['id'] ?? '')]);
        return true;
    },
    'getById' => static fn(PDO $pdo, array $args): ?array => $castInvg(dbGet($pdo, 'investigations', (string)($args['id'] ?? ''))),
    'list' => static function (PDO $pdo, array $args) use ($castInvg): array {
        $rows = array_map($castInvg, $pdo->query("SELECT * FROM `investigations` ORDER BY `_creationTime` DESC")->fetchAll());
        if (!empty($args['investigationType']) && $args['investigationType'] !== 'ALL') {
            $t = strtolower((string)$args['investigationType']);
            $rows = array_values(array_filter($rows, static fn($i) => strtolower($i['investigation_type']) === $t));
        }
        if (!empty($args['startDate'])) $rows = array_values(array_filter($rows, static fn($i) => $i['investigation_date'] >= $args['startDate']));
        if (!empty($args['endDate'])) $rows = array_values(array_filter($rows, static fn($i) => $i['investigation_date'] <= $args['endDate']));
        if (!empty($args['doctorName']) && $args['doctorName'] !== 'ALL') {
            $d = strtolower((string)$args['doctorName']);
            $rows = array_values(array_filter($rows, static fn($i) => strtolower((string)($i['doctor_name'] ?? '')) === $d));
        }
        if (!empty($args['search'])) {
            $q = strtolower((string)$args['search']);
            $rows = array_values(array_filter($rows, static fn($i) => str_contains(strtolower($i['patient_name']), $q) || str_contains($i['phone_number'], $q) || str_contains(strtolower((string)($i['reference_number'] ?? '')), $q) || str_contains(strtolower((string)($i['indication'] ?? '')), $q) || str_contains(strtolower((string)($i['findings'] ?? '')), $q) || str_contains(strtolower($i['investigation_type']), $q)));
        }
        return $rows;
    },

    'getAutomaticInvestigationReport' => static function (PDO $pdo, array $args): array {
        $allRx = $pdo->query("SELECT * FROM `prescriptions` ORDER BY `prescription_date` DESC")->fetchAll();
        $records = [];
        $totalOpg = $totalIopar = $totalBlood = $totalSugar = 0;
        $totalIoparRev = $totalBloodRev = $totalSugarRev = $totalRev = 0.0;
        $dateMap = [];

        foreach ($allRx as $rx) {
            $invText = trim((string)($rx['investigation'] ?? ''));
            $treatments = is_string($rx['treatment_done'] ?? null) ? (json_decode($rx['treatment_done'], true) ?: []) : [];
            $tText = is_array($treatments) ? implode(' ', array_map(static fn($t) => (string)($t['description'] ?? $t['name'] ?? ''), $treatments)) : '';
            $comb = strtolower($invText . ' ' . $tText);

            $hasOpg = str_contains($comb, 'opg');
            $hasIopar = str_contains($comb, 'iopar') || str_contains($comb, 'x-ray') || str_contains($comb, 'xray');
            $hasBlood = str_contains($comb, 'blood test') || str_contains($comb, 'cbc') || str_contains($comb, 'hemogram');
            $hasSugar = str_contains($comb, 'sugar test') || str_contains($comb, 'rbs') || str_contains($comb, 'fbs') || str_contains($comb, 'blood sugar');
            if (!$hasOpg && !$hasIopar && !$hasBlood && !$hasSugar && $invText === '') continue;

            if (!empty($args['startDate']) && $rx['prescription_date'] < $args['startDate']) continue;
            if (!empty($args['endDate']) && $rx['prescription_date'] > $args['endDate']) continue;
            if (!empty($args['doctorName']) && $args['doctorName'] !== 'ALL' && strtolower((string)($rx['doctor_name'] ?? '')) !== strtolower((string)$args['doctorName'])) continue;
            if (!empty($args['search'])) {
                $q = strtolower((string)$args['search']);
                $m = str_contains(strtolower((string)$rx['patient_name']), $q) || str_contains((string)$rx['phone_number'], $q) || str_contains(strtolower((string)($rx['reference_number'] ?? '')), $q) || str_contains(strtolower((string)($rx['doctor_name'] ?? '')), $q) || str_contains(strtolower($invText), $q);
                if (!$m) continue;
            }
            $typeFilter = $args['investigationType'] ?? 'ALL';
            if (($typeFilter === 'OPG' && !$hasOpg) || ($typeFilter === 'IOPAR' && !$hasIopar) || ($typeFilter === 'BLOOD' && !$hasBlood) || ($typeFilter === 'SUGAR' && !$hasSugar)) continue;

            $rxIopar = $rxBlood = $rxSugar = 0.0;
            foreach ($treatments as $t) {
                $d = strtolower((string)($t['description'] ?? $t['name'] ?? ''));
                $c = (float)($t['cost'] ?? 0);
                if (str_contains($d, 'iopar') || str_contains($d, 'x-ray') || str_contains($d, 'xray')) $rxIopar += $c > 0 ? $c : 200;
                if (str_contains($d, 'blood test') || str_contains($d, 'cbc') || str_contains($d, 'hemogram')) $rxBlood += $c > 0 ? $c : 50;
                if (str_contains($d, 'sugar test') || str_contains($d, 'rbs') || str_contains($d, 'fbs') || str_contains($d, 'blood sugar')) $rxSugar += $c > 0 ? $c : 50;
            }
            if ($hasIopar && $rxIopar == 0.0) $rxIopar = 200;
            if ($hasBlood && $rxBlood == 0.0) $rxBlood = 50;
            if ($hasSugar && $rxSugar == 0.0) $rxSugar = 50;

            $types = [];
            if ($hasOpg) { $types[] = 'OPG'; $totalOpg++; }
            if ($hasIopar) { $types[] = 'IOPAR (₹' . $rxIopar . ')'; $totalIopar++; $totalIoparRev += $rxIopar; }
            if ($hasBlood) { $types[] = 'Blood Test (₹' . $rxBlood . ')'; $totalBlood++; $totalBloodRev += $rxBlood; }
            if ($hasSugar) { $types[] = 'Sugar Test (₹' . $rxSugar . ')'; $totalSugar++; $totalSugarRev += $rxSugar; }

            $rxRev = $rxIopar + $rxBlood + $rxSugar;
            $totalRev += $rxRev;
            $dKey = $rx['prescription_date'];
            if (!isset($dateMap[$dKey])) $dateMap[$dKey] = ['date' => $dKey, 'opgCount' => 0, 'ioparCount' => 0, 'bloodCount' => 0, 'sugarCount' => 0, 'totalCount' => 0, 'totalAmount' => 0.0];
            if ($hasOpg) $dateMap[$dKey]['opgCount']++;
            if ($hasIopar) $dateMap[$dKey]['ioparCount']++;
            if ($hasBlood) $dateMap[$dKey]['bloodCount']++;
            if ($hasSugar) $dateMap[$dKey]['sugarCount']++;
            $dateMap[$dKey]['totalCount'] += ($hasOpg ? 1 : 0) + ($hasIopar ? 1 : 0) + ($hasBlood ? 1 : 0) + ($hasSugar ? 1 : 0);
            $dateMap[$dKey]['totalAmount'] += $rxRev;

            $records[] = [
                'id' => $rx['_id'],
                'prescription_id' => $rx['_id'],
                'patient_name' => $rx['patient_name'],
                'phone_number' => $rx['phone_number'],
                'reference_number' => $rx['reference_number'] ?? null,
                'prescription_date' => $dKey,
                'doctor_name' => $rx['doctor_name'] ?: 'Dr. Vipeen Raut',
                'investigation_text' => $invText ?: implode(', ', $types),
                'has_opg' => $hasOpg,
                'has_iopar' => $hasIopar,
                'has_blood' => $hasBlood,
                'has_sugar' => $hasSugar,
                'investigation_types' => $types,
                'total_amount' => $rxRev,
            ];
        }
        $dateWise = array_values($dateMap);
        usort($dateWise, static fn($a, $b) => strcmp($b['date'], $a['date']));
        return [
            'totalOpg' => $totalOpg,
            'totalIopar' => $totalIopar,
            'totalBlood' => $totalBlood,
            'totalSugar' => $totalSugar,
            'totalCount' => $totalOpg + $totalIopar + $totalBlood + $totalSugar,
            'totalIoparRevenue' => $totalIoparRev,
            'totalBloodRevenue' => $totalBloodRev,
            'totalSugarRevenue' => $totalSugarRev,
            'totalRevenue' => $totalRev,
            'dateWiseBreakdown' => $dateWise,
            'records' => $records,
        ];
    },

    'getOpgAnalytics' => static function (PDO $pdo, array $args): array {
        $rows = $pdo->query("SELECT * FROM `investigations` ORDER BY `investigation_date` DESC")->fetchAll();
        $dateCounts = [];
        foreach ($rows as $r) {
            $d = $r['investigation_date'];
            $dateCounts[$d] = ($dateCounts[$d] ?? 0) + 1;
        }
        $dw = [];
        foreach ($dateCounts as $d => $c) $dw[] = ['date' => $d, 'count' => $c];
        return ['totalCount' => count($rows), 'dateWiseCounts' => $dw, 'records' => array_map(static fn($r) => decodeDoc($r), $rows)];
    },
];
