<?php

return [
    'list' => static function (PDO $pdo, array $args): array {
        $staff = $pdo->query("SELECT * FROM `staff_members` ORDER BY `_creationTime` ASC")->fetchAll();
        $month = (string)($args['month'] ?? date('Y-m'));
        if (!empty($args['search'])) {
            $q = strtolower((string)$args['search']);
            $staff = array_values(array_filter($staff, static fn($s) => str_contains(strtolower($s['name']), $q) || str_contains(strtolower($s['role']), $q) || str_contains((string)($s['phone'] ?? ''), $q)));
        }
        $allPay = $pdo->query("SELECT * FROM `staff_payments`")->fetchAll();
        $out = [];
        foreach ($staff as $m) {
            $mLower = trim(strtolower((string)$m['name']));
            $mp = array_values(array_filter($allPay, static fn($p) => ($p['staff_id'] ?? '') === $m['_id'] || trim(strtolower((string)$p['staff_name'])) === $mLower));
            $totAdv = array_reduce($mp, static fn($s, $p) => $s + ($p['payment_type'] === 'Advance' ? (float)$p['amount_paid'] : 0), 0.0);
            $totDed = array_reduce($mp, static fn($s, $p) => $s + (float)($p['advance_deducted'] ?? ($p['payment_type'] === 'Deduction' ? $p['amount_paid'] : 0)), 0.0);
            $mPay = array_values(array_filter($mp, static fn($p) => ($p['salary_month'] ?? '') === $month));
            $salM = array_reduce($mPay, static fn($s, $p) => $s + ($p['payment_type'] === 'Salary' ? (float)$p['amount_paid'] : 0), 0.0);
            $advM = array_reduce($mPay, static fn($s, $p) => $s + ($p['payment_type'] === 'Advance' ? (float)$p['amount_paid'] : 0), 0.0);
            $dedM = array_reduce($mPay, static fn($s, $p) => $s + (float)($p['advance_deducted'] ?? 0), 0.0);
            $totM = array_reduce($mPay, static fn($s, $p) => $s + (float)$p['amount_paid'], 0.0);
            $doc = decodeDoc($m, [], [], ['fixed_salary', 'advance_balance']);
            $doc['id'] = $m['_id'];
            $doc['advance_balance'] = max(0.0, $totAdv - $totDed);
            $doc['total_advances_given'] = $totAdv;
            $doc['total_advances_settled'] = $totDed;
            $doc['salary_paid_this_month'] = $salM;
            $doc['advance_paid_this_month'] = $advM;
            $doc['advance_deducted_this_month'] = $dedM;
            $doc['total_paid_this_month'] = $totM;
            $doc['pending_salary_this_month'] = max(0.0, (float)$m['fixed_salary'] - $salM - $dedM);
            $doc['payments_count'] = count($mp);
            $out[] = $doc;
        }
        return $out;
    },

    'getById' => static function (PDO $pdo, array $args): ?array {
        $m = dbGet($pdo, 'staff_members', (string)($args['id'] ?? ''));
        if (!$m) return null;
        $s = $pdo->prepare("SELECT * FROM `staff_payments` WHERE `staff_name` = ? ORDER BY `payment_date` DESC");
        $s->execute([$m['name']]);
        $pays = $s->fetchAll();
        $totAdv = array_reduce($pays, static fn($sum, $p) => $sum + ($p['payment_type'] === 'Advance' ? (float)$p['amount_paid'] : 0), 0.0);
        $totDed = array_reduce($pays, static fn($sum, $p) => $sum + (float)($p['advance_deducted'] ?? ($p['payment_type'] === 'Deduction' ? $p['amount_paid'] : 0)), 0.0);
        $doc = decodeDoc($m, [], [], ['fixed_salary', 'advance_balance']);
        $doc['id'] = $m['_id'];
        $doc['advance_balance'] = max(0.0, $totAdv - $totDed);
        $doc['payments'] = array_map(static fn($p) => decodeDoc($p), $pays);
        return $doc;
    },

    'create' => static function (PDO $pdo, array $args): string {
        $now = nowMs();
        return dbInsert($pdo, 'staff_members', [
            'name' => trim((string)$args['name']),
            'role' => trim((string)$args['role']),
            'phone' => !empty($args['phone']) ? trim((string)$args['phone']) : null,
            'fixed_salary' => max(0.0, (float)($args['fixed_salary'] ?? 0)),
            'advance_balance' => 0,
            'joining_date' => $args['joining_date'] ?? date('Y-m-d'),
            'status' => 'ACTIVE',
            'notes' => $args['notes'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    },

    'update' => static function (PDO $pdo, array $args): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        $args['updated_at'] = nowMs();
        dbPatch($pdo, 'staff_members', $id, $args);
        return decodeDoc(dbGet($pdo, 'staff_members', $id));
    },

    'remove' => static function (PDO $pdo, array $args): bool {
        $pdo->prepare("DELETE FROM `staff_members` WHERE `_id` = ?")->execute([(string)($args['id'] ?? '')]);
        return true;
    },

    'recordPayment' => static function (PDO $pdo, array $args): string {
        $now = nowMs();
        $staff = !empty($args['staff_id']) ? dbGet($pdo, 'staff_members', (string)$args['staff_id']) : null;
        if (!$staff && !empty($args['staff_name'])) {
            $s = $pdo->prepare("SELECT * FROM `staff_members` WHERE `name` = ? LIMIT 1");
            $s->execute([trim((string)$args['staff_name'])]);
            $staff = $s->fetch() ?: null;
        }
        $pid = dbInsert($pdo, 'staff_payments', [
            'staff_id' => $staff ? $staff['_id'] : ($args['staff_id'] ?? null),
            'staff_name' => trim((string)$args['staff_name']),
            'staff_role' => trim((string)$args['staff_role']),
            'staff_phone' => $args['staff_phone'] ?? ($staff['phone'] ?? null),
            'salary_month' => (string)$args['salary_month'],
            'payment_date' => (string)$args['payment_date'],
            'payment_type' => (string)$args['payment_type'],
            'base_salary' => $args['base_salary'] ?? ($staff['fixed_salary'] ?? 0),
            'amount_paid' => (float)($args['amount_paid'] ?? 0),
            'advance_deducted' => isset($args['advance_deducted']) ? (float)$args['advance_deducted'] : null,
            'pending_balance' => $args['pending_balance'] ?? null,
            'payment_mode' => (string)$args['payment_mode'],
            'transaction_reference' => $args['transaction_reference'] ?? null,
            'paid_by' => $args['paid_by'] ?? 'Admin',
            'notes' => $args['notes'] ?? null,
            'created_at' => $now,
        ]);
        if ($staff) {
            $s = $pdo->prepare("SELECT * FROM `staff_payments` WHERE `staff_name` = ?");
            $s->execute([$staff['name']]);
            $pays = $s->fetchAll();
            $totAdv = array_reduce($pays, static fn($sum, $p) => $sum + ($p['payment_type'] === 'Advance' ? (float)$p['amount_paid'] : 0), 0.0);
            $totDed = array_reduce($pays, static fn($sum, $p) => $sum + (float)($p['advance_deducted'] ?? ($p['payment_type'] === 'Deduction' ? $p['amount_paid'] : 0)), 0.0);
            dbPatch($pdo, 'staff_members', $staff['_id'], ['advance_balance' => max(0.0, $totAdv - $totDed), 'updated_at' => $now]);
        }
        return $pid;
    },

    'migrateExistingStaff' => static fn(): array => ['success' => true, 'createdStaff' => [], 'deletedDummyPayments' => 0],
];
