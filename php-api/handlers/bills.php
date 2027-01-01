<?php

$castBill = static fn(?array $r): ?array => decodeDoc($r, ['items'], [], ['total_amount', 'paid_amount', 'balance_amount', 'discount_percent', 'discount_amount']);

return [
    'create' => static function (PDO $pdo, array $args): array {
        $total = (float)($args['total_amount'] ?? 0);
        $paid = (float)($args['paid_amount'] ?? 0);
        if (!is_finite($paid) || $paid < 0 || $paid > $total) {
            throw new RuntimeException('Invalid payment amount.');
        }
        if ($paid > 0) {
            requireBillEncounter($pdo, $args);
        }

        $balance = $total - $paid;
        $status = $paid == 0.0 ? 'PENDING' : ($paid < $total ? 'PARTIAL' : 'PAID');
        $year = date('Y');
        $yearPrefix = "CRX-INV-{$year}-";
        $leg1 = "CH-INV-{$year}-";
        $leg2 = "KSD-INV-{$year}-";

        $recent = $pdo->query("SELECT `bill_number` FROM `bills` ORDER BY `_creationTime` DESC LIMIT 25")->fetchAll();
        $maxSeq = 0;
        foreach ($recent as $b) {
            $bn = (string)($b['bill_number'] ?? '');
            if (str_starts_with($bn, $yearPrefix) || str_starts_with($bn, $leg1) || str_starts_with($bn, $leg2)) {
                $parts = explode('-', $bn);
                $num = (int)end($parts);
                if ($num > $maxSeq) $maxSeq = $num;
            }
        }
        $billNumber = $yearPrefix . str_pad((string)($maxSeq + 1), 3, '0', STR_PAD_LEFT);

        $id = dbInsert($pdo, 'bills', [
            'prescription_id' => (string)$args['prescription_id'],
            'patient_id' => (string)$args['patient_id'],
            'reference_number' => (string)$args['reference_number'],
            'bill_number' => $billNumber,
            'total_amount' => $total,
            'paid_amount' => $paid,
            'balance_amount' => $balance,
            'payment_status' => $status,
            'items' => $args['items'] ?? [],
            'notes' => $args['notes'] ?? null,
            'discount_percent' => $args['discount_percent'] ?? null,
            'discount_amount' => $args['discount_amount'] ?? null,
        ], ['items']);

        return ['id' => $id, 'bill_number' => $billNumber];
    },

    'getById' => static function (PDO $pdo, array $args) use ($castBill): ?array {
        $bill = $castBill(dbGet($pdo, 'bills', (string)($args['id'] ?? '')));
        if (!$bill) return null;
        $stmt = $pdo->prepare("SELECT `name`, `phone_number`, `age`, `sex` FROM `patients` WHERE `reference_number` = ? LIMIT 1");
        $stmt->execute([$bill['reference_number']]);
        $p = $stmt->fetch();
        if ($p) {
            $bill['patient_name'] = $p['name'];
            $bill['phone_number'] = $p['phone_number'];
            $bill['patient_age'] = $p['age'];
            $bill['patient_sex'] = $p['sex'];
        }
        return $bill;
    },

    'getByPrescriptionId' => static function (PDO $pdo, array $args) use ($castBill): ?array {
        $stmt = $pdo->prepare("SELECT * FROM `bills` WHERE `prescription_id` = ? LIMIT 1");
        $stmt->execute([(string)($args['prescription_id'] ?? '')]);
        $row = $stmt->fetch();
        return $row ? $castBill($row) : null;
    },

    'update' => static function (PDO $pdo, array $args) use ($castBill): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        $existing = $castBill(dbGet($pdo, 'bills', $id));
        if (!$existing) throw new RuntimeException('Bill not found');

        if (isset($args['total_amount']) || isset($args['paid_amount'])) {
            $newTotal = (float)($args['total_amount'] ?? $existing['total_amount']);
            $newPaid = (float)($args['paid_amount'] ?? $existing['paid_amount']);
            if (!is_finite($newPaid) || $newPaid < 0 || $newPaid > $newTotal) {
                throw new RuntimeException('Invalid payment amount.');
            }
            if ($newPaid > (float)$existing['paid_amount']) {
                requireBillEncounter($pdo, $existing);
            }
            $args['balance_amount'] = $newTotal - $newPaid;
            if (empty($args['payment_status'])) {
                $args['payment_status'] = $newPaid == 0.0 ? 'PENDING' : ($newPaid < $newTotal ? 'PARTIAL' : 'PAID');
            }
        }
        dbPatch($pdo, 'bills', $id, $args, ['items']);
        return $castBill(dbGet($pdo, 'bills', $id));
    },

    'remove' => static function (PDO $pdo, array $args): array {
        $pdo->prepare("DELETE FROM `bills` WHERE `_id` = ?")->execute([(string)($args['id'] ?? '')]);
        return ['success' => true];
    },

    'list' => static function (PDO $pdo, array $args) use ($castBill): array {
        if (!empty($args['startDate']) || !empty($args['endDate'])) {
            $s = (string)($args['startDate'] ?? $args['endDate']);
            $e = (string)($args['endDate'] ?? $args['startDate']);
            [, , $startMs] = istBoundsIso($s);
            [, , , $endMs] = istBoundsIso($e);
            $stmt = $pdo->prepare("SELECT * FROM `bills` WHERE `_creationTime` >= ? AND `_creationTime` <= ? ORDER BY `_creationTime` DESC");
            $stmt->execute([$startMs, $endMs]);
            $bills = $stmt->fetchAll();
        } else {
            $limit = isset($args['limit']) && (int)$args['limit'] > 0 ? (int)$args['limit'] : 100;
            $stmt = $pdo->prepare("SELECT * FROM `bills` ORDER BY `_creationTime` DESC LIMIT ?");
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            $bills = $stmt->fetchAll();
        }

        $refs = array_values(array_unique(array_filter(array_column($bills, 'reference_number'))));
        $patientMap = [];
        if (!empty($refs)) {
            $ph = implode(',', array_fill(0, count($refs), '?'));
            $pStmt = $pdo->prepare("SELECT `reference_number`, `name`, `phone_number` FROM `patients` WHERE `reference_number` IN ({$ph})");
            $pStmt->execute($refs);
            foreach ($pStmt->fetchAll() as $p) {
                $patientMap[$p['reference_number']] = $p;
            }
        }

        $rxIds = array_values(array_unique(array_filter(
            array_column($bills, 'prescription_id'),
            static fn($id) => is_string($id) && strlen($id) > 10 && $id !== 'DIRECT_BILL' && $id !== 'IPD_DIRECT'
        )));
        $rxDocMap = [];
        if (!empty($rxIds)) {
            $ph = implode(',', array_fill(0, count($rxIds), '?'));
            $rStmt = $pdo->prepare("SELECT `_id`, `doctor_name` FROM `prescriptions` WHERE `_id` IN ({$ph})");
            $rStmt->execute($rxIds);
            foreach ($rStmt->fetchAll() as $rx) {
                if (!empty($rx['doctor_name'])) $rxDocMap[$rx['_id']] = $rx['doctor_name'];
            }
        }

        $tz = new DateTimeZone('Asia/Kolkata');
        return array_map(static function ($raw) use ($castBill, $patientMap, $rxDocMap, $tz) {
            $bill = $castBill($raw);
            $dt = (new DateTimeImmutable('@' . (int)floor($bill['_creationTime'] / 1000)))->setTimezone($tz);
            $istDate = $dt->format('Y-m-d');
            $p = $patientMap[$bill['reference_number']] ?? null;
            $doc = $bill['doctor_name'] ?? ($rxDocMap[$bill['prescription_id']] ?? null);
            if (!$doc && !empty($bill['notes']) && preg_match('/Doctor:\s*([^•|\n]+)/i', (string)$bill['notes'], $m)) {
                $doc = trim($m[1]);
            }
            $bill['bill_date'] = $bill['bill_date'] ?? $istDate;
            $bill['created_at'] = $bill['created_at'] ?? $istDate;
            if ($p) {
                $bill['patient_name'] = $p['name'];
                $bill['phone_number'] = $p['phone_number'];
            }
            if ($doc) $bill['doctor_name'] = $doc;
            return $bill;
        }, $bills);
    },
];
