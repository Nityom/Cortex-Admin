<?php

$canonicalValue = static function ($val) use (&$canonicalValue) {
    if (is_array($val)) {
        $isAssoc = array_keys($val) !== range(0, count($val) - 1);
        if ($isAssoc) {
            ksort($val);
            $out = [];
            foreach ($val as $k => $v) $out[$k] = $canonicalValue($v);
            return $out;
        }
        return array_map($canonicalValue, $val);
    }
    return $val;
};

return [
    'records' => static function (PDO $pdo, array $args): array {
        $ref = (string)($args['reference'] ?? '');
        $phone = (string)($args['phone'] ?? '');
        $name = (string)($args['name'] ?? '');
        if ($ref === '') {
            return ['patient' => null, 'bills' => [], 'payments' => [], 'paymentAudits' => [], 'appointments' => [], 'investigations' => []];
        }

        $pStmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` = ? LIMIT 1");
        $pStmt->execute([$ref]);
        $patient = decodeDoc($pStmt->fetch() ?: null);

        $bStmt = $pdo->prepare("SELECT * FROM `bills` WHERE `reference_number` = ? ORDER BY `_creationTime` DESC");
        $bStmt->execute([$ref]);
        $bills = array_map(static fn($b) => decodeDoc($b, ['items'], [], ['total_amount', 'paid_amount', 'balance_amount', 'discount_percent', 'discount_amount']), $bStmt->fetchAll());

        $billIds = array_column($bills, '_id');
        $payments = [];
        $paymentAudits = [];
        if (!empty($billIds)) {
            $ph = implode(',', array_fill(0, count($billIds), '?'));
            $ptStmt = $pdo->prepare("SELECT * FROM `payment_transactions` WHERE `bill_id` IN ({$ph})");
            $ptStmt->execute($billIds);
            $payments = array_map(static fn($t) => decodeDoc($t, [], [], ['amount']), $ptStmt->fetchAll());

            $paStmt = $pdo->prepare("SELECT * FROM `payment_transaction_audit` WHERE `bill_id` IN ({$ph}) ORDER BY `changed_at` DESC");
            $paStmt->execute($billIds);
            $paymentAudits = array_map(static function ($r) {
                $d = decodeDoc($r, ['before_data', 'after_data'], [], [], ['changed_at']);
                $d['before'] = $d['before_data'] ?? null;
                $d['after'] = $d['after_data'] ?? null;
                unset($d['before_data'], $d['after_data']);
                return $d;
            }, $paStmt->fetchAll());
        }

        $normName = normalizeNameForIndex($name);
        $appointments = [];
        if ($phone !== '') {
            $aStmt = $pdo->prepare("SELECT * FROM `appointments` WHERE `phone` = ?");
            $aStmt->execute([$phone]);
            foreach ($aStmt->fetchAll() as $a) {
                if (normalizeNameForIndex((string)($a['name'] ?? '')) === $normName) {
                    $appointments[] = decodeDoc($a, [], ['is_offline', 'walk_in']);
                }
            }
        }

        $cfg = loadAppConfig();
        $siteUrl = rtrim((string)($cfg['site_url'] ?? ''), '/');
        if (!empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
            $siteUrl = $scheme . $_SERVER['HTTP_HOST'];
        }
        $iStmt = $pdo->prepare("SELECT * FROM `investigations` WHERE `reference_number` = ? ORDER BY `_creationTime` DESC");
        $iStmt->execute([$ref]);
        $investigations = array_map(static function ($inv) use ($siteUrl) {
            $d = decodeDoc($inv, [], [], ['cost'], ['created_at']);
            $d['report_url'] = !empty($d['report_storage_id']) ? "{$siteUrl}/api/uploads/" . $d['report_storage_id'] : null;
            return $d;
        }, $iStmt->fetchAll());

        return [
            'patient' => $patient,
            'bills' => $bills,
            'payments' => $payments,
            'paymentAudits' => $paymentAudits,
            'appointments' => $appointments,
            'investigations' => $investigations,
        ];
    },

    'collect' => static function (PDO $pdo, array $args): void {
        $billId = (string)($args['billId'] ?? '');
        $amount = (float)($args['amount'] ?? 0);
        $mode = (string)($args['mode'] ?? 'Cash');
        $pdo->beginTransaction();
        try {
            $bill = dbGet($pdo, 'bills', $billId);
            if (!$bill) throw new RuntimeException('Bill not found');
            $patient = requireBillEncounter($pdo, $bill);
            $due = max(0.0, (float)$bill['total_amount'] - (float)$bill['paid_amount']);
            if (!is_finite($amount) || $amount <= 0 || $amount > $due) {
                throw new RuntimeException('Amount must be greater than zero and no more than the outstanding balance');
            }
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `payment_transactions` WHERE `bill_id` = ?");
            $cntStmt->execute([$billId]);
            $txCount = (int)$cntStmt->fetchColumn();
            $paid = round((float)$bill['paid_amount'] + $amount, 2);
            dbPatch($pdo, 'bills', $billId, [
                'paid_amount' => $paid,
                'balance_amount' => max(0.0, (float)$bill['total_amount'] - $paid),
                'payment_status' => $paid >= (float)$bill['total_amount'] ? 'PAID' : 'PARTIAL',
            ]);
            dbInsert($pdo, 'payment_transactions', [
                'bill_id' => $billId,
                'patient_id' => $patient['_id'],
                'amount' => $amount,
                'payment_method' => $mode,
                'payment_date' => gmdate('Y-m-d\TH:i:s.000\Z'),
                'receipt_number' => ($bill['bill_number'] ?: $billId) . '-R' . ($txCount + 1),
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'editBill' => static function (PDO $pdo, array $args) use ($canonicalValue): array {
        $billId = (string)($args['billId'] ?? '');
        $ref = (string)($args['reference'] ?? '');
        $expected = $args['expected'] ?? [];
        $rawItems = $args['items'] ?? [];
        $discount = (float)($args['discount'] ?? 0);

        $pdo->beginTransaction();
        try {
            $bill = decodeDoc(dbGet($pdo, 'bills', $billId), ['items'], [], ['total_amount', 'paid_amount', 'balance_amount', 'discount_amount']);
            if (!$bill || ($bill['reference_number'] ?? '') !== $ref) {
                throw new RuntimeException('Bill not found for this patient.');
            }
            if (($bill['prescription_id'] ?? '') === 'IPD_DIRECT') {
                throw new RuntimeException('Edit inpatient bills from the inpatient billing screen.');
            }
            requireBillEncounter($pdo, $bill);

            $snapshot = [
                'items' => $bill['items'],
                'total' => $bill['total_amount'],
                'paid' => $bill['paid_amount'],
                'discount' => $bill['discount_amount'] ?? 0,
            ];
            if (json_encode($canonicalValue($snapshot)) !== json_encode($canonicalValue($expected))) {
                throw new RuntimeException('This bill or its payments changed. Close the editor and reopen it to review the latest amounts.');
            }
            if (empty($rawItems)) throw new RuntimeException('Check the service names, quantities, prices and discounts.');
            $round = static fn(float $n): float => round($n, 2);
            $gross = 0.0;
            $lineDisc = 0.0;
            foreach ($rawItems as $i) {
                $desc = trim((string)($i['description'] ?? ''));
                $type = (string)($i['item_type'] ?? '');
                $qty = (float)($i['quantity'] ?? 0);
                $price = (float)($i['unit_price'] ?? -1);
                $disc = (float)($i['discount'] ?? 0);
                if ($desc === '' || !in_array($type, ['consultation', 'procedure'], true) || $qty <= 0 || $price < 0 || $disc < 0 || $disc > $qty * $price) {
                    throw new RuntimeException('Check the service names, quantities, prices and discounts.');
                }
                $gross += $qty * $price;
                $lineDisc += $disc;
            }
            $gross = $round($gross);
            $lineDisc = $round($lineDisc);
            if (!is_finite($discount) || $discount < $lineDisc || $discount > $gross) {
                throw new RuntimeException('Total discount must include line discounts and cannot exceed the charges.');
            }
            $total = $round($gross - $discount);

            $rx = null;
            $rxLink = (string)($bill['prescription_id'] ?? '');
            if (str_starts_with($rxLink, 'OPD_VISIT:')) {
                $visitId = substr($rxLink, strlen('OPD_VISIT:'));
                $rStmt = $pdo->prepare("SELECT * FROM `prescriptions` WHERE `reference_number` = ? AND `opd_visit_id` = ?");
                $rStmt->execute([$ref, $visitId]);
                $matches = $rStmt->fetchAll();
                if (count($matches) > 1) throw new RuntimeException('Multiple prescriptions are linked to this visit. Resolve the link before editing this bill.');
                $rx = $matches[0] ?? null;
                if ($rx) {
                    $bChk = $pdo->prepare("SELECT COUNT(*) FROM `bills` WHERE `prescription_id` = ?");
                    $bChk->execute([$rx['_id']]);
                    if ((int)$bChk->fetchColumn() > 0) throw new RuntimeException('This prescription has another bill. Resolve the duplicate bills before editing.');
                }
            } else {
                $rx = dbGet($pdo, 'prescriptions', $rxLink);
                if (!$rx || ($rx['reference_number'] ?? '') !== $ref) throw new RuntimeException('The linked prescription could not be verified.');
                $bChk = $pdo->prepare("SELECT COUNT(*) FROM `bills` WHERE `prescription_id` = ?");
                $bChk->execute([$rx['_id']]);
                if ((int)$bChk->fetchColumn() !== 1) throw new RuntimeException('Multiple bills are linked to this prescription. Resolve them before editing.');
            }

            $items = array_map(static function ($i) use ($round) {
                $i['description'] = trim((string)$i['description']);
                $i['total'] = $round((float)$i['quantity'] * (float)$i['unit_price'] - (float)($i['discount'] ?? 0));
                return $i;
            }, $rawItems);

            if ($rx) {
                $rxDec = decodeDoc($rx, ['treatment_done']);
                $oldProcedures = $rxDec['treatment_done'] ?? [];
                $oldItems = is_array($bill['items']) ? $bill['items'] : [];
                $oldNames = [];
                foreach ($oldItems as $oi) {
                    if (($oi['item_type'] ?? '') !== 'consultation' && !preg_match('/consultation/i', (string)($oi['description'] ?? ''))) {
                        $oldNames[] = trim(strtolower((string)($oi['description'] ?? '')));
                    }
                }
                foreach ($oldProcedures as $proc) {
                    $pDesc = trim(strtolower((string)($proc['description'] ?? '')));
                    $idx = array_search($pDesc, $oldNames, true);
                    if ($idx === false) throw new RuntimeException('The prescription and bill contain different procedures. Review them before editing to avoid losing information.');
                    array_splice($oldNames, $idx, 1);
                }
                $procedures = [];
                $pIdx = 0;
                foreach ($items as $it) {
                    if (($it['item_type'] ?? '') !== 'procedure') continue;
                    $oldItem = isset($it['_editOriginalIndex']) && is_int($it['_editOriginalIndex'])
                        ? ($oldItems[$it['_editOriginalIndex']] ?? null)
                        : null;
                    $prev = null;
                    foreach ($oldProcedures as $op) {
                        if (isset($op['id'], $it['id']) && (string)$op['id'] === (string)$it['id']) { $prev = $op; break; }
                    }
                    if (!$prev && $oldItem) {
                        foreach ($oldProcedures as $op) {
                            if (($op['description'] ?? '') === ($oldItem['description'] ?? '')) { $prev = $op; break; }
                        }
                    }
                    $entry = is_array($prev) ? $prev : [];
                    $entry['id'] = (string)($prev['id'] ?? $it['id'] ?? "bill-{$pIdx}");
                    $entry['description'] = $it['description'];
                    $entry['quantity'] = $it['quantity'];
                    $entry['unit_price'] = $it['unit_price'];
                    $entry['total'] = $round((float)$it['quantity'] * (float)$it['unit_price']);
                    if (!empty($it['date'])) $entry['date'] = $it['date'];
                    $procedures[] = $entry;
                    $pIdx++;
                }
                dbPatch($pdo, 'prescriptions', $rx['_id'], ['treatment_done' => $procedures], ['treatment_done']);
            }

            $savedItems = array_map(static function ($entry) {
                unset($entry['_editOriginalIndex']);
                return $entry;
            }, $items);
            $paidAmt = (float)$bill['paid_amount'];
            dbPatch($pdo, 'bills', $bill['_id'], [
                'items' => $savedItems,
                'total_amount' => $total,
                'discount_amount' => $discount,
                'balance_amount' => $round(max(0.0, $total - $paidAmt)),
                'payment_status' => $total <= $paidAmt ? 'PAID' : ($paidAmt > 0 ? 'PARTIAL' : 'PENDING'),
            ], ['items']);
            $pdo->commit();
            return ['prescriptionUpdated' => (bool)$rx];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },

    'uploadUrl' => static function (): string {
        if (!empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
            return $scheme . $_SERVER['HTTP_HOST'] . '/api/upload.php';
        }
        $cfg = loadAppConfig();
        return rtrim((string)($cfg['site_url'] ?? ''), '/') . '/api/upload.php';
    },

    'setReport' => static function (PDO $pdo, array $args): void {
        dbPatch($pdo, 'investigations', (string)($args['id'] ?? ''), [
            'report_storage_id' => (string)($args['storageId'] ?? ''),
            'investigation_status' => 'Completed',
        ]);
    },

    'receipt' => static function (PDO $pdo, array $args): ?array {
        $payment = decodeDoc(dbGet($pdo, 'payment_transactions', (string)($args['id'] ?? '')), [], [], ['amount']);
        if (!$payment) return null;
        $bill = decodeDoc(dbGet($pdo, 'bills', (string)($payment['bill_id'] ?? '')), ['items'], [], ['total_amount', 'paid_amount', 'balance_amount', 'discount_amount']);
        $patient = null;
        if ($bill && !empty($bill['reference_number'])) {
            $s = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` = ? LIMIT 1");
            $s->execute([$bill['reference_number']]);
            $patient = decodeDoc($s->fetch() ?: null);
        }
        return ['payment' => $payment, 'bill' => $bill, 'patient' => $patient];
    },

    'queuePayments' => static function (PDO $pdo, array $args): array {
        $visits = $args['visits'] ?? [];
        if (empty($visits)) return [];
        $out = [];
        $bByRx = $pdo->prepare("SELECT * FROM `bills` WHERE `prescription_id` = ? AND `reference_number` = ?");
        $rxByRef = $pdo->prepare("SELECT `_id` FROM `prescriptions` WHERE `reference_number` = ? AND `opd_visit_id` = ?");
        foreach ($visits as $visit) {
            $vid = (string)($visit['id'] ?? '');
            $vref = (string)($visit['reference'] ?? '');
            $bills = [];
            if ($vref !== '') {
                $bByRx->execute(["OPD_VISIT:{$vid}", $vref]);
                $bills = $bByRx->fetchAll();
                $rxByRef->execute([$vref, $vid]);
                foreach ($rxByRef->fetchAll() as $rx) {
                    $bByRx->execute([$rx['_id'], $vref]);
                    $bills = array_merge($bills, $bByRx->fetchAll());
                }
            }
            $paid = 0.0;
            $due = 0.0;
            foreach ($bills as $b) {
                $paid += max(0.0, (float)$b['paid_amount']);
                $due += max(0.0, (float)$b['total_amount'] - (float)$b['paid_amount']);
            }
            $out[] = ['id' => $vid, 'paid' => $paid, 'due' => $due];
        }
        return $out;
    },

    'settleBills' => static function (PDO $pdo, array $args): array {
        $round = static fn(float $n): float => round($n, 2);
        $ref = (string)($args['reference'] ?? '');
        $visitId = (string)($args['visitId'] ?? '');
        $doctor = (string)($args['doctor'] ?? '');
        $currentBillId = $args['currentBillId'] ?? null;
        $rawItems = $args['items'] ?? [];
        $extraDiscount = (float)($args['extraDiscount'] ?? 0);
        $amount = (float)($args['amount'] ?? 0);
        $mode = (string)($args['mode'] ?? 'Cash');
        $expectedDues = $args['expectedDues'] ?? [];

        $pdo->beginTransaction();
        try {
            $pStmt = $pdo->prepare("SELECT * FROM `patients` WHERE `reference_number` = ? LIMIT 1");
            $pStmt->execute([$ref]);
            $patient = $pStmt->fetch();

            $vStmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
            $vStmt->execute([$visitId]);
            $visit = $vStmt->fetch();

            if (!$patient || !$visit || ($visit['uhid'] ?? '') !== $ref) {
                throw new RuntimeException('A registered patient and matching OPD visit are required.');
            }
            if (!is_finite($amount) || $amount < 0 || !is_finite($extraDiscount) || $extraDiscount < 0) {
                throw new RuntimeException('Enter a valid payment and discount.');
            }

            $allBills = $pdo->query("SELECT * FROM `bills` ORDER BY `_creationTime` DESC")->fetchAll();
            $patientBills = array_values(array_filter($allBills, static fn($b) => ($b['reference_number'] ?? '') === $ref));

            $rxStmt = $pdo->prepare("SELECT `_id` FROM `prescriptions` WHERE `reference_number` = ? AND `opd_visit_id` = ?");
            $rxStmt->execute([$ref, $visitId]);
            $linkedIds = array_column($rxStmt->fetchAll(), '_id');

            $linkedBills = array_values(array_filter($patientBills, static fn($b) => $b['prescription_id'] === "OPD_VISIT:{$visitId}" || in_array($b['prescription_id'], $linkedIds, true)));
            if ($currentBillId && !in_array($currentBillId, array_column($linkedBills, '_id'), true)) {
                throw new RuntimeException('The bill is not linked to this visit. Refresh and try again.');
            }
            if (!$currentBillId && !empty($linkedBills)) {
                throw new RuntimeException('A bill already exists for this visit. Refresh and try again.');
            }

            $current = $currentBillId ? dbGet($pdo, 'bills', (string)$currentBillId) : null;
            $currentId = $current ? $current['_id'] : null;

            if ($current) {
                requireBillEncounter($pdo, $current);
                $updatedTotal = $round((float)$current['total_amount'] - $extraDiscount);
                if ($updatedTotal < (float)$current['paid_amount'] || $extraDiscount > (float)$current['total_amount']) {
                    throw new RuntimeException('Discount cannot exceed the unpaid amount on this bill.');
                }
                if ($extraDiscount > 0) {
                    dbPatch($pdo, 'bills', $current['_id'], [
                        'total_amount' => $updatedTotal,
                        'discount_amount' => $round((float)($current['discount_amount'] ?? 0) + $extraDiscount),
                        'balance_amount' => $round($updatedTotal - (float)$current['paid_amount']),
                        'payment_status' => $updatedTotal <= (float)$current['paid_amount'] ? 'PAID' : ((float)$current['paid_amount'] > 0 ? 'PARTIAL' : 'PENDING'),
                    ]);
                    $current = dbGet($pdo, 'bills', $current['_id']);
                }
            } else {
                if (empty($rawItems)) throw new RuntimeException('Check service quantities, prices and discounts.');
                $items = [];
                $beforeDiscount = 0.0;
                $lineDiscSum = 0.0;
                foreach ($rawItems as $i) {
                    $qty = (float)($i['quantity'] ?? 0);
                    $price = (float)($i['unit_price'] ?? -1);
                    $disc = (float)($i['discount'] ?? 0);
                    if (trim((string)($i['description'] ?? '')) === '' || $qty <= 0 || $price < 0 || $disc < 0 || $disc > $qty * $price) {
                        throw new RuntimeException('Check service quantities, prices and discounts.');
                    }
                    $itTotal = $round($qty * $price - $disc);
                    $i['total'] = $itTotal;
                    $items[] = $i;
                    $beforeDiscount += $itTotal;
                    $lineDiscSum += $disc;
                }
                $beforeDiscount = $round($beforeDiscount);
                if ($extraDiscount > $beforeDiscount) throw new RuntimeException('Discount cannot exceed the current bill.');
                $total = $round($beforeDiscount - $extraDiscount);
                $prefix = 'CRX-INV-' . date('Y') . '-';
                $maxSeq = 0;
                foreach ($allBills as $b) {
                    $bn = (string)($b['bill_number'] ?? '');
                    if (str_starts_with($bn, $prefix)) {
                        $maxSeq = max($maxSeq, (int)substr($bn, strlen($prefix)));
                    }
                }
                $billNumber = $prefix . str_pad((string)($maxSeq + 1), 3, '0', STR_PAD_LEFT);
                $currentId = dbInsert($pdo, 'bills', [
                    'prescription_id' => "OPD_VISIT:{$visitId}",
                    'patient_id' => $patient['_id'],
                    'reference_number' => $ref,
                    'bill_number' => $billNumber,
                    'total_amount' => $total,
                    'paid_amount' => 0,
                    'balance_amount' => $total,
                    'payment_status' => $total == 0.0 ? 'PAID' : 'PENDING',
                    'items' => $items,
                    'discount_amount' => $round($lineDiscSum + $extraDiscount),
                    'notes' => "OPD visit {$visitId} · Doctor: {$doctor}",
                ], ['items']);
                $current = dbGet($pdo, 'bills', $currentId);
            }

            $previous = array_values(array_filter($patientBills, static fn($b) => $b['_id'] !== $currentId && (float)$b['total_amount'] > (float)$b['paid_amount']));
            usort($previous, static fn($a, $b) => (int)$a['_creationTime'] <=> (int)$b['_creationTime']);
            $expectedMap = [];
            foreach ($expectedDues as $d) $expectedMap[(string)$d['id']] = $round((float)$d['due']);
            if (count($previous) !== count($expectedMap)) {
                throw new RuntimeException('Previous balances changed. Review the updated amounts and try again.');
            }
            foreach ($previous as $pb) {
                if (($expectedMap[$pb['_id']] ?? null) !== $round((float)$pb['total_amount'] - (float)$pb['paid_amount'])) {
                    throw new RuntimeException('Previous balances changed. Review the updated amounts and try again.');
                }
            }

            $targets = array_merge([$current], $previous);
            $totalDue = $round(array_reduce($targets, static fn($s, $b) => $s + max(0.0, (float)$b['total_amount'] - (float)$b['paid_amount']), 0.0));
            if ($amount > $totalDue) throw new RuntimeException('Amount received cannot exceed the total due.');

            $remaining = $round($amount);
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `payment_transactions` WHERE `bill_id` = ?");
            foreach ($targets as $b) {
                if ($remaining <= 0) break;
                $due = $round(max(0.0, (float)$b['total_amount'] - (float)$b['paid_amount']));
                $payAmt = min($remaining, $due);
                if ($payAmt <= 0) continue;
                if (($b['reference_number'] ?? '') !== $ref) {
                    throw new RuntimeException('A previous balance does not belong to this patient.');
                }
                $cntStmt->execute([$b['_id']]);
                $txCount = (int)$cntStmt->fetchColumn();
                $paid = $round((float)$b['paid_amount'] + $payAmt);
                dbPatch($pdo, 'bills', $b['_id'], [
                    'paid_amount' => $paid,
                    'balance_amount' => $round(max(0.0, (float)$b['total_amount'] - $paid)),
                    'payment_status' => $paid >= (float)$b['total_amount'] ? 'PAID' : 'PARTIAL',
                ]);
                dbInsert($pdo, 'payment_transactions', [
                    'bill_id' => $b['_id'],
                    'patient_id' => $patient['_id'],
                    'amount' => $payAmt,
                    'payment_method' => $mode,
                    'payment_date' => gmdate('Y-m-d\TH:i:s.000\Z'),
                    'receipt_number' => ($b['bill_number'] ?: $b['_id']) . '-R' . ($txCount + 1),
                ]);
                $remaining = $round($remaining - $payAmt);
            }
            $pdo->commit();
            return ['id' => $currentId, 'billNumber' => $current['bill_number'] ?? null];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },
];
