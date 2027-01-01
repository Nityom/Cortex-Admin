<?php

$castTx = static fn(?array $r): ?array => decodeDoc($r, [], [], ['amount']);
$castAudit = static function (?array $r): ?array {
    if (!$r) return null;
    $d = decodeDoc($r, ['before_data', 'after_data'], [], [], ['changed_at']);
    $d['before'] = $d['before_data'] ?? null;
    $d['after'] = $d['after_data'] ?? null;
    unset($d['before_data'], $d['after_data']);
    return $d;
};

return [
    'create' => static function (PDO $pdo, array $args): string {
        $billId = (string)($args['bill_id'] ?? '');
        $bill = dbGet($pdo, 'bills', $billId);
        if (!$bill) throw new RuntimeException('A valid patient bill is required before taking payment.');
        $patient = requireBillEncounter($pdo, $bill);
        $amount = (float)($args['amount'] ?? 0);
        $due = max(0.0, (float)$bill['total_amount'] - (float)$bill['paid_amount']);
        if (!is_finite($amount) || $amount <= 0 || $amount > $due) {
            throw new RuntimeException('Payment must be greater than zero and no more than the outstanding balance.');
        }
        $pdo->beginTransaction();
        try {
            $txId = dbInsert($pdo, 'payment_transactions', [
                'bill_id' => $billId,
                'patient_id' => $patient['_id'],
                'amount' => $amount,
                'payment_method' => $args['payment_method'] ?? null,
                'payment_date' => (string)$args['payment_date'],
                'receipt_number' => $args['receipt_number'] ?? null,
                'notes' => $args['notes'] ?? null,
                'created_by' => $args['created_by'] ?? null,
            ]);
            $newPaid = round((float)$bill['paid_amount'] + $amount, 2);
            dbPatch($pdo, 'bills', $billId, [
                'paid_amount' => $newPaid,
                'balance_amount' => max(0.0, (float)$bill['total_amount'] - $newPaid),
                'payment_status' => $newPaid >= (float)$bill['total_amount'] ? 'PAID' : 'PARTIAL',
            ]);
            $pdo->commit();
            return $txId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'recordBillTransactions' => static function (PDO $pdo, array $args): array {
        $billId = (string)($args['bill_id'] ?? '');
        $bill = dbGet($pdo, 'bills', $billId);
        if (!$bill) throw new RuntimeException('A valid patient bill is required before taking payment.');
        $patient = requireBillEncounter($pdo, $bill);
        $txns = $args['transactions'] ?? [];
        foreach ($txns as $t) {
            if (!is_finite((float)($t['amount'] ?? 0)) || (float)$t['amount'] <= 0) {
                throw new RuntimeException('Payment amounts must be positive.');
            }
        }
        $numbers = array_values(array_filter(array_map(static fn($t) => trim((string)($t['receipt_number'] ?? '')), $txns)));
        if (count(array_unique($numbers)) !== count($numbers)) {
            throw new RuntimeException('Duplicate receipt numbers cannot be synced.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM `payment_transactions` WHERE `bill_id` = ?");
            $stmt->execute([$billId]);
            $existing = $stmt->fetchAll();
            $unmatched = array_flip(array_column($existing, '_id'));
            $ids = [];

            foreach ($txns as $txn) {
                $match = null;
                foreach ($existing as $ex) {
                    if (!isset($unmatched[$ex['_id']])) continue;
                    $r1 = $txn['receipt_number'] ?? null;
                    $r2 = $ex['receipt_number'] ?? null;
                    if ($r1 && $r2) {
                        if ($r1 === $r2) { $match = $ex; break; }
                    } elseif (!$r1 && !$r2 && (float)$ex['amount'] === (float)$txn['amount'] && ($ex['payment_date'] ?? '') === ($txn['payment_date'] ?? '') && ($ex['payment_method'] ?? '') === ($txn['payment_method'] ?? '')) {
                        $match = $ex;
                        break;
                    }
                }
                if ($match) {
                    unset($unmatched[$match['_id']]);
                    $changed = (float)$match['amount'] !== (float)$txn['amount']
                        || ($match['payment_date'] ?? '') !== ($txn['payment_date'] ?? '')
                        || ($match['payment_method'] ?? '') !== ($txn['payment_method'] ?? '')
                        || ($match['notes'] ?? '') !== ($txn['notes'] ?? '');
                    if ($changed) {
                        $reason = trim((string)($args['correction_reason'] ?? ''));
                        if ($reason === '') throw new RuntimeException('A correction reason is required to change an existing payment receipt.');
                        $before = [
                            'amount' => (float)$match['amount'],
                            'payment_date' => $match['payment_date'],
                            'payment_method' => $match['payment_method'] ?? '',
                            'receipt_number' => $match['receipt_number'] ?? '',
                            'notes' => $match['notes'] ?? '',
                        ];
                        $after = [
                            'amount' => (float)$txn['amount'],
                            'payment_date' => $txn['payment_date'],
                            'payment_method' => $txn['payment_method'] ?? '',
                            'receipt_number' => $txn['receipt_number'] ?? '',
                            'notes' => $txn['notes'] ?? '',
                        ];
                        dbInsert($pdo, 'payment_transaction_audit', [
                            'bill_id' => $billId,
                            'transaction_id' => $match['_id'],
                            'action' => 'CORRECTED',
                            'reason' => $reason,
                            'before_data' => $before,
                            'after_data' => $after,
                            'changed_at' => nowMs(),
                        ], ['before_data', 'after_data']);
                        dbPatch($pdo, 'payment_transactions', $match['_id'], [
                            'amount' => (float)$txn['amount'],
                            'payment_date' => $txn['payment_date'],
                            'payment_method' => $txn['payment_method'] ?? null,
                            'notes' => $txn['notes'] ?? null,
                        ]);
                    }
                    $ids[] = $match['_id'];
                } else {
                    $ids[] = dbInsert($pdo, 'payment_transactions', [
                        'bill_id' => $billId,
                        'patient_id' => $patient['_id'],
                        'amount' => (float)$txn['amount'],
                        'payment_method' => $txn['payment_method'] ?? null,
                        'payment_date' => $txn['payment_date'],
                        'receipt_number' => $txn['receipt_number'] ?? null,
                        'notes' => $txn['notes'] ?? null,
                    ]);
                }
            }

            if (!empty($unmatched)) {
                throw new RuntimeException('Existing payment receipts cannot be removed by syncing a bill. Review payment history first.');
            }
            $paid = round(array_reduce($txns, static fn($s, $t) => $s + (float)$t['amount'], 0.0), 2);
            if ($paid > (float)$bill['total_amount']) {
                throw new RuntimeException('Receipt total exceeds the bill total. Review payment history first.');
            }
            if ($paid < (float)$bill['paid_amount'] && trim((string)($args['correction_reason'] ?? '')) === '') {
                throw new RuntimeException('A correction reason is required to reduce the recorded bill payment.');
            }
            dbPatch($pdo, 'bills', $billId, [
                'paid_amount' => $paid,
                'balance_amount' => round((float)$bill['total_amount'] - $paid, 2),
                'payment_status' => $paid >= (float)$bill['total_amount'] ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING'),
            ]);
            $pdo->commit();
            return $ids;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'listByBill' => static function (PDO $pdo, array $args) use ($castTx): array {
        $stmt = $pdo->prepare("SELECT * FROM `payment_transactions` WHERE `bill_id` = ? ORDER BY `_creationTime` DESC");
        $stmt->execute([(string)($args['bill_id'] ?? '')]);
        return array_map($castTx, $stmt->fetchAll());
    },

    'listAuditByBill' => static function (PDO $pdo, array $args) use ($castAudit): array {
        $stmt = $pdo->prepare("SELECT * FROM `payment_transaction_audit` WHERE `bill_id` = ? ORDER BY `_creationTime` DESC");
        $stmt->execute([(string)($args['bill_id'] ?? '')]);
        return array_map($castAudit, $stmt->fetchAll());
    },

    'list' => static function (PDO $pdo) use ($castTx): array {
        $rows = $pdo->query("SELECT * FROM `payment_transactions` ORDER BY `_creationTime` DESC LIMIT 200")->fetchAll();
        return array_map($castTx, $rows);
    },
];
