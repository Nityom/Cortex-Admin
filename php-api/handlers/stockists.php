<?php

$castBill = static fn(?array $r): ?array => decodeDoc($r, ['items'], ['has_physical_copy'], ['total_amount', 'paid_amount', 'balance_amount']);
$castPay = static fn(?array $r): ?array => decodeDoc($r, [], ['noted_on_physical_copy'], ['amount']);

return [
    'listStockists' => static function (PDO $pdo, array $a): array {
        $stockists = array_map(static fn($r) => decodeDoc($r), $pdo->query("SELECT * FROM `stockists` ORDER BY `_creationTime` DESC")->fetchAll());
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $stockists = array_values(array_filter($stockists, static fn($s) => str_contains(strtolower($s['name']), $q) || str_contains(strtolower((string)($s['contact_person'] ?? '')), $q) || str_contains((string)($s['phone'] ?? ''), $q)));
        }
        $allBills = $pdo->query("SELECT * FROM `stockist_bills`")->fetchAll();
        return array_map(static function ($s) use ($allBills) {
            $bills = array_values(array_filter($allBills, static fn($b) => ($b['stockist_id'] ?? '') === $s['_id'] || strtolower($b['stockist_name']) === strtolower($s['name'])));
            $s['total_billed'] = array_reduce($bills, static fn($sum, $b) => $sum + (float)($b['total_amount'] ?? 0), 0.0);
            $s['total_paid'] = array_reduce($bills, static fn($sum, $b) => $sum + (float)($b['paid_amount'] ?? 0), 0.0);
            $s['total_balance'] = array_reduce($bills, static fn($sum, $b) => $sum + (float)($b['balance_amount'] ?? 0), 0.0);
            $s['bills_count'] = count($bills);
            $s['open_bills_count'] = count(array_filter($bills, static fn($b) => ($b['payment_status'] ?? '') !== 'PAID'));
            return $s;
        }, $stockists);
    },
    'createStockist' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'stockists', $a + ['created_at' => nowMs(), 'updated_at' => nowMs()]),
    'updateStockist' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'stockists', $id, $a + ['updated_at' => nowMs()]);
        return decodeDoc(dbGet($pdo, 'stockists', $id));
    },
    'deleteStockist' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `stockists` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },

    'listBills' => static function (PDO $pdo, array $a) use ($castBill): array {
        $bills = array_map($castBill, $pdo->query("SELECT * FROM `stockist_bills` ORDER BY `bill_date` DESC LIMIT 100")->fetchAll());
        if (!empty($a['stockist_name']) && $a['stockist_name'] !== 'ALL') $bills = array_values(array_filter($bills, static fn($b) => strtolower($b['stockist_name']) === strtolower((string)$a['stockist_name'])));
        if (!empty($a['stockist_id'])) $bills = array_values(array_filter($bills, static fn($b) => ($b['stockist_id'] ?? '') === $a['stockist_id']));
        if (!empty($a['payment_status']) && $a['payment_status'] !== 'ALL') $bills = array_values(array_filter($bills, static fn($b) => $b['payment_status'] === $a['payment_status']));
        if (!empty($a['startDate'])) $bills = array_values(array_filter($bills, static fn($b) => $b['bill_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $bills = array_values(array_filter($bills, static fn($b) => $b['bill_date'] <= $a['endDate']));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $bills = array_values(array_filter($bills, static fn($b) => str_contains(strtolower($b['bill_number']), $q) || str_contains(strtolower($b['stockist_name']), $q) || str_contains(strtolower((string)($b['notes'] ?? '')), $q)));
        }
        return $bills;
    },
    'getBillById' => static function (PDO $pdo, array $a) use ($castBill, $castPay): ?array {
        $bill = $castBill(dbGet($pdo, 'stockist_bills', (string)$a['id']));
        if (!$bill) return null;
        $s = $pdo->prepare("SELECT * FROM `stockist_payments` WHERE `stockist_bill_id` = ? ORDER BY `payment_date` ASC");
        $s->execute([$bill['_id']]);
        $bill['payments'] = array_map($castPay, $s->fetchAll());
        return $bill;
    },
    'createBill' => static function (PDO $pdo, array $a): string {
        $now = nowMs();
        $name = trim((string)$a['stockist_name']);
        $sid = $a['stockist_id'] ?? null;
        if (!$sid) {
            $s = $pdo->prepare("SELECT `_id` FROM `stockists` WHERE `name` = ? LIMIT 1");
            $s->execute([$name]);
            $sid = $s->fetchColumn() ?: dbInsert($pdo, 'stockists', ['name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }
        $tot = (float)$a['total_amount'];
        $paid = max(0.0, (float)($a['initial_paid_amount'] ?? 0));
        $bal = max(0.0, $tot - $paid);
        $status = $bal <= 0 ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING');
        $bid = dbInsert($pdo, 'stockist_bills', [
            'stockist_id' => $sid, 'stockist_name' => $name, 'bill_number' => trim((string)$a['bill_number']),
            'bill_date' => (string)$a['bill_date'], 'due_date' => $a['due_date'] ?? null,
            'total_amount' => $tot, 'paid_amount' => $paid, 'balance_amount' => $bal, 'payment_status' => $status,
            'items' => $a['items'] ?? [], 'has_physical_copy' => ($a['has_physical_copy'] ?? true) ? 1 : 0,
            'physical_copy_notes' => $a['physical_copy_notes'] ?? null, 'notes' => $a['notes'] ?? null,
            'created_at' => $now, 'updated_at' => $now,
        ], ['items'], ['has_physical_copy']);
        if ($paid > 0) {
            dbInsert($pdo, 'stockist_payments', [
                'stockist_bill_id' => $bid, 'stockist_id' => $sid, 'stockist_name' => $name,
                'bill_number' => trim((string)$a['bill_number']), 'payment_date' => (string)$a['bill_date'],
                'amount' => $paid, 'payment_mode' => $a['initial_payment_mode'] ?? 'Cash',
                'transaction_reference' => $a['initial_payment_ref'] ?? null, 'noted_on_physical_copy' => 1,
                'notes' => 'Initial payment on delivery', 'created_at' => $now,
            ], [], ['noted_on_physical_copy']);
        }
        return $bid;
    },
    'updateBill' => static function (PDO $pdo, array $a) use ($castBill): ?array {
        $id = (string)$a['id']; unset($a['id']);
        $cur = dbGet($pdo, 'stockist_bills', $id);
        if (!$cur) throw new RuntimeException('Bill not found');
        $tot = isset($a['total_amount']) ? (float)$a['total_amount'] : (float)$cur['total_amount'];
        $paid = (float)($cur['paid_amount'] ?? 0);
        $bal = max(0.0, $tot - $paid);
        $a['total_amount'] = $tot;
        $a['balance_amount'] = $bal;
        $a['payment_status'] = $bal <= 0 ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING');
        $a['updated_at'] = nowMs();
        dbPatch($pdo, 'stockist_bills', $id, $a, ['items'], ['has_physical_copy']);
        return $castBill(dbGet($pdo, 'stockist_bills', $id));
    },
    'deleteBill' => static function (PDO $pdo, array $a): bool {
        $id = (string)$a['id'];
        $pdo->prepare("DELETE FROM `stockist_payments` WHERE `stockist_bill_id` = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM `stockist_bills` WHERE `_id` = ?")->execute([$id]);
        return true;
    },
    'recordPayment' => static function (PDO $pdo, array $a): string {
        $bill = dbGet($pdo, 'stockist_bills', (string)$a['stockist_bill_id']);
        if (!$bill) throw new RuntimeException('Stockist bill not found');
        $amt = (float)$a['amount'];
        if ($amt <= 0) throw new RuntimeException('Payment amount must be greater than zero');
        $now = nowMs();
        $newPaid = (float)($bill['paid_amount'] ?? 0) + $amt;
        $newBal = max(0.0, (float)$bill['total_amount'] - $newPaid);
        $pid = dbInsert($pdo, 'stockist_payments', [
            'stockist_bill_id' => $bill['_id'], 'stockist_id' => $bill['stockist_id'] ?? null,
            'stockist_name' => $bill['stockist_name'], 'bill_number' => $bill['bill_number'],
            'payment_date' => (string)$a['payment_date'], 'amount' => $amt, 'payment_mode' => (string)$a['payment_mode'],
            'transaction_reference' => $a['transaction_reference'] ?? null,
            'noted_on_physical_copy' => ($a['noted_on_physical_copy'] ?? true) ? 1 : 0,
            'collected_by' => $a['collected_by'] ?? null, 'paid_by' => $a['paid_by'] ?? null,
            'notes' => $a['notes'] ?? null, 'created_at' => $now,
        ], [], ['noted_on_physical_copy']);
        dbPatch($pdo, 'stockist_bills', $bill['_id'], [
            'paid_amount' => $newPaid, 'balance_amount' => $newBal,
            'payment_status' => $newBal <= 0 ? 'PAID' : 'PARTIAL', 'updated_at' => $now,
        ]);
        return $pid;
    },
    'deletePayment' => static function (PDO $pdo, array $a): bool {
        $pay = dbGet($pdo, 'stockist_payments', (string)$a['id']);
        if (!$pay) throw new RuntimeException('Payment not found');
        $bill = dbGet($pdo, 'stockist_bills', (string)$pay['stockist_bill_id']);
        if ($bill) {
            $paid = max(0.0, (float)$bill['paid_amount'] - (float)$pay['amount']);
            $bal = max(0.0, (float)$bill['total_amount'] - $paid);
            dbPatch($pdo, 'stockist_bills', $bill['_id'], [
                'paid_amount' => $paid, 'balance_amount' => $bal,
                'payment_status' => $bal <= 0 ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING'), 'updated_at' => nowMs(),
            ]);
        }
        $pdo->prepare("DELETE FROM `stockist_payments` WHERE `_id` = ?")->execute([(string)$a['id']]);
        return true;
    },
    'listPayments' => static function (PDO $pdo, array $a) use ($castPay): array {
        if (!empty($a['stockist_bill_id'])) {
            $s = $pdo->prepare("SELECT * FROM `stockist_payments` WHERE `stockist_bill_id` = ? ORDER BY `payment_date` DESC");
            $s->execute([(string)$a['stockist_bill_id']]);
            $rows = $s->fetchAll();
        } elseif (!empty($a['stockist_name']) && $a['stockist_name'] !== 'ALL') {
            $s = $pdo->prepare("SELECT * FROM `stockist_payments` WHERE `stockist_name` = ? ORDER BY `payment_date` DESC");
            $s->execute([(string)$a['stockist_name']]);
            $rows = $s->fetchAll();
        } else {
            $rows = $pdo->query("SELECT * FROM `stockist_payments` ORDER BY `payment_date` DESC LIMIT 100")->fetchAll();
        }
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($p) => $p['payment_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($p) => $p['payment_date'] <= $a['endDate']));
        return array_map($castPay, $rows);
    },
    'getDashboardSummary' => static function (PDO $pdo): array {
        $bills = $pdo->query("SELECT `total_amount`, `paid_amount`, `balance_amount`, `payment_status` FROM `stockist_bills`")->fetchAll();
        $stockistsCount = (int)$pdo->query("SELECT COUNT(*) FROM `stockists`")->fetchColumn();
        $paymentsCount = (int)$pdo->query("SELECT COUNT(*) FROM `stockist_payments`")->fetchColumn();
        return [
            'stockists_count' => $stockistsCount,
            'total_bills_count' => count($bills),
            'total_billed' => array_reduce($bills, static fn($s, $b) => $s + (float)($b['total_amount'] ?? 0), 0.0),
            'total_paid' => array_reduce($bills, static fn($s, $b) => $s + (float)($b['paid_amount'] ?? 0), 0.0),
            'total_balance' => array_reduce($bills, static fn($s, $b) => $s + (float)($b['balance_amount'] ?? 0), 0.0),
            'pending_bills_count' => count(array_filter($bills, static fn($b) => $b['payment_status'] === 'PENDING')),
            'partial_bills_count' => count(array_filter($bills, static fn($b) => $b['payment_status'] === 'PARTIAL')),
            'fully_paid_bills_count' => count(array_filter($bills, static fn($b) => $b['payment_status'] === 'PAID')),
            'total_payments_count' => $paymentsCount,
        ];
    },
];
