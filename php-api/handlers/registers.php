<?php

return [
    'createReview' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'review_register', $a + ['created_at' => nowMs(), 'updated_at' => nowMs()]),
    'updateReview' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'review_register', $id, $a + ['updated_at' => nowMs()]);
        return decodeDoc(dbGet($pdo, 'review_register', $id));
    },
    'deleteReview' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `review_register` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listReviews' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r), $pdo->query("SELECT * FROM `review_register` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['review_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['review_date'] <= $a['endDate']));
        if (!empty($a['status']) && $a['status'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => $r['status'] === $a['status']));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($r) => str_contains(strtolower($r['patient_name']), $q) || str_contains($r['phone_number'], $q) || str_contains(strtolower((string)($r['reference_number'] ?? '')), $q) || str_contains(strtolower((string)($r['doctor_name'] ?? '')), $q)));
        }
        return $rows;
    },

    'createRecall' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'patient_recalls', $a + ['created_at' => nowMs(), 'updated_at' => nowMs()]),
    'updateRecall' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'patient_recalls', $id, $a + ['updated_at' => nowMs()]);
        return decodeDoc(dbGet($pdo, 'patient_recalls', $id));
    },
    'deleteRecall' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `patient_recalls` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listRecalls' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r), $pdo->query("SELECT * FROM `patient_recalls` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['due_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['due_date'] <= $a['endDate']));
        if (!empty($a['status']) && $a['status'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => $r['status'] === $a['status']));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($r) => str_contains(strtolower($r['patient_name']), $q) || str_contains($r['phone_number'], $q) || str_contains(strtolower((string)($r['reference_number'] ?? '')), $q) || str_contains(strtolower($r['recall_type']), $q)));
        }
        return $rows;
    },

    'createFollowup' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'patient_followups', $a + ['created_at' => nowMs(), 'updated_at' => nowMs()]),
    'updateFollowup' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'patient_followups', $id, $a + ['updated_at' => nowMs()]);
        return decodeDoc(dbGet($pdo, 'patient_followups', $id));
    },
    'deleteFollowup' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `patient_followups` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listFollowups' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r), $pdo->query("SELECT * FROM `patient_followups` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['followup_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['followup_date'] <= $a['endDate']));
        if (!empty($a['status']) && $a['status'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => $r['status'] === $a['status']));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($r) => str_contains(strtolower($r['patient_name']), $q) || str_contains($r['phone_number'], $q) || str_contains(strtolower((string)($r['reference_number'] ?? '')), $q) || str_contains(strtolower((string)($r['treatment_summary'] ?? '')), $q)));
        }
        return $rows;
    },

    'createCrownCutting' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'crown_cutting_register', $a + ['created_at' => nowMs(), 'updated_at' => nowMs()]),
    'updateCrownCutting' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'crown_cutting_register', $id, $a + ['updated_at' => nowMs()]);
        return decodeDoc(dbGet($pdo, 'crown_cutting_register', $id), [], [], ['lab_cost', 'patient_cost']);
    },
    'deleteCrownCutting' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `crown_cutting_register` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listCrownCutting' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r, [], [], ['lab_cost', 'patient_cost']), $pdo->query("SELECT * FROM `crown_cutting_register` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        $isFixed = ($a['dateFilterType'] ?? '') === 'fixed_date';
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($c) => ($isFixed ? ($c['fixed_date'] ?? '') : ($c['cutting_date'] ?? '')) >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($c) => ($isFixed ? ($c['fixed_date'] ?? '') : ($c['cutting_date'] ?? '')) !== '' && ($isFixed ? $c['fixed_date'] : $c['cutting_date']) <= $a['endDate']));
        if (!empty($a['status']) && $a['status'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($c) => $c['status'] === $a['status']));
        if (!empty($a['crownStatus']) && $a['crownStatus'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($c) => ($c['crown_status'] ?? '') === $a['crownStatus'] || $c['status'] === $a['crownStatus']));
        if (!empty($a['labName']) && $a['labName'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($c) => strtolower((string)($c['lab_name'] ?? '')) === strtolower((string)$a['labName'])));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($c) => str_contains(strtolower($c['patient_name']), $q) || str_contains($c['phone_number'], $q) || str_contains(strtolower((string)($c['reference_number'] ?? '')), $q) || str_contains(strtolower($c['tooth_numbers']), $q) || str_contains(strtolower((string)($c['crown_type'] ?? '')), $q)));
        }
        return $rows;
    },

    'createCrownReceived' => static function (PDO $pdo, array $a): string {
        $now = nowMs();
        $id = dbInsert($pdo, 'crown_received_register', $a + ['created_at' => $now, 'updated_at' => $now]);
        if (!empty($a['crown_cutting_id'])) dbPatch($pdo, 'crown_cutting_register', (string)$a['crown_cutting_id'], ['status' => 'Received', 'updated_at' => $now]);
        return $id;
    },
    'updateCrownReceived' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        $now = nowMs();
        dbPatch($pdo, 'crown_received_register', $id, $a + ['updated_at' => $now]);
        if (!empty($a['status']) && !empty($a['crown_cutting_id'])) {
            if ($a['status'] === 'Cemented / Delivered') dbPatch($pdo, 'crown_cutting_register', (string)$a['crown_cutting_id'], ['status' => 'Cemented / Completed', 'updated_at' => $now]);
            elseif ($a['status'] === 'Rejected / Redo Needed') dbPatch($pdo, 'crown_cutting_register', (string)$a['crown_cutting_id'], ['status' => 'Sent for Redo', 'updated_at' => $now]);
        }
        return decodeDoc(dbGet($pdo, 'crown_received_register', $id), [], [], ['lab_amount']);
    },
    'deleteCrownReceived' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `crown_received_register` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listCrownReceived' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r, [], [], ['lab_amount']), $pdo->query("SELECT * FROM `crown_received_register` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['received_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($r) => $r['received_date'] <= $a['endDate']));
        if (!empty($a['status']) && $a['status'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => $r['status'] === $a['status']));
        if (!empty($a['labName']) && $a['labName'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($r) => strtolower((string)($r['lab_name'] ?? '')) === strtolower((string)$a['labName'])));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($r) => str_contains(strtolower($r['patient_name']), $q) || str_contains($r['phone_number'], $q) || str_contains(strtolower((string)($r['reference_number'] ?? '')), $q) || str_contains(strtolower($r['tooth_numbers']), $q)));
        }
        return $rows;
    },

    'createStaffPayment' => static fn(PDO $pdo, array $a): string => dbInsert($pdo, 'staff_payments', $a + ['created_at' => nowMs()]),
    'updateStaffPayment' => static function (PDO $pdo, array $a): ?array {
        $id = (string)$a['id']; unset($a['id']);
        dbPatch($pdo, 'staff_payments', $id, $a);
        return decodeDoc(dbGet($pdo, 'staff_payments', $id), [], [], ['base_salary', 'amount_paid', 'advance_deducted', 'previous_payments_total', 'pending_balance']);
    },
    'deleteStaffPayment' => static function (PDO $pdo, array $a): bool { $pdo->prepare("DELETE FROM `staff_payments` WHERE `_id` = ?")->execute([(string)$a['id']]); return true; },
    'listStaffPayments' => static function (PDO $pdo, array $a): array {
        $rows = array_map(static fn($r) => decodeDoc($r, [], [], ['base_salary', 'amount_paid', 'advance_deducted', 'previous_payments_total', 'pending_balance']), $pdo->query("SELECT * FROM `staff_payments` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($a['staffName']) && $a['staffName'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($p) => strtolower($p['staff_name']) === strtolower((string)$a['staffName'])));
        if (!empty($a['salaryMonth']) && $a['salaryMonth'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($p) => $p['salary_month'] === $a['salaryMonth']));
        if (!empty($a['paymentType']) && $a['paymentType'] !== 'ALL') $rows = array_values(array_filter($rows, static fn($p) => $p['payment_type'] === $a['paymentType']));
        if (!empty($a['startDate'])) $rows = array_values(array_filter($rows, static fn($p) => $p['payment_date'] >= $a['startDate']));
        if (!empty($a['endDate'])) $rows = array_values(array_filter($rows, static fn($p) => $p['payment_date'] <= $a['endDate']));
        if (!empty($a['search'])) {
            $q = strtolower((string)$a['search']);
            $rows = array_values(array_filter($rows, static fn($p) => str_contains(strtolower($p['staff_name']), $q) || str_contains(strtolower($p['staff_role']), $q) || str_contains(strtolower((string)($p['transaction_reference'] ?? '')), $q) || str_contains(strtolower((string)($p['notes'] ?? '')), $q)));
        }
        return $rows;
    },
    'getStaffLedgerSummary' => static function (PDO $pdo, array $a): array {
        $s = $pdo->prepare("SELECT * FROM `staff_payments` WHERE `staff_name` = ? ORDER BY `payment_date` DESC");
        $s->execute([(string)$a['staffName']]);
        $pays = array_map(static fn($r) => decodeDoc($r, [], [], ['base_salary', 'amount_paid', 'advance_deducted', 'previous_payments_total', 'pending_balance']), $s->fetchAll());
        $sumBy = static fn(string $type) => array_reduce($pays, static fn($sum, $p) => $sum + ($p['payment_type'] === $type ? (float)$p['amount_paid'] : 0.0), 0.0);
        $sal = $sumBy('Salary'); $adv = $sumBy('Advance'); $inc = $sumBy('Incentive / Bonus'); $reimb = $sumBy('Reimbursement'); $ded = $sumBy('Deduction');
        return [
            'staffName' => $a['staffName'],
            'totalPaymentsCount' => count($pays),
            'totalSalaryPaid' => $sal,
            'totalAdvancePaid' => $adv,
            'totalIncentives' => $inc,
            'totalReimbursements' => $reimb,
            'totalDeductions' => $ded,
            'netPaid' => $sal + $adv + $inc + $reimb - $ded,
            'payments' => $pays,
        ];
    },
];
