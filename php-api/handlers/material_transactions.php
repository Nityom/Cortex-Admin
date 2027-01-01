<?php

return [
    'recordTransaction' => static function (PDO $pdo, array $args): array {
        $qty = (float)$args['quantity'];
        $rate = (float)$args['rate'];
        $totalCost = $qty * $rate;
        $balanceAfter = null;

        $inv = !empty($args['material_id']) ? dbGet($pdo, 'inventory', (string)$args['material_id']) : null;
        if (!$inv && !empty($args['material_name'])) {
            $s = $pdo->prepare("SELECT * FROM `inventory` WHERE `name` = ? LIMIT 1");
            $s->execute([(string)$args['material_name']]);
            $inv = $s->fetch() ?: null;
        }
        if ($inv) {
            $newQty = (float)$inv['quantity'];
            $type = (string)$args['transaction_type'];
            if ($type === 'PURCHASE') $newQty += $qty;
            elseif ($type === 'INITIAL_STOCK' || $type === 'ADJUSTMENT') $newQty = $qty;
            elseif ($type === 'USAGE' || $type === 'SCRAP') $newQty = max(0.0, $newQty - $qty);
            dbPatch($pdo, 'inventory', $inv['_id'], [
                'quantity' => $newQty,
                'rate' => $rate > 0 ? $rate : (float)$inv['rate'],
                'subdivision' => $args['subdivision'],
                'unit' => $args['unit'] ?? $inv['unit'],
            ]);
            $balanceAfter = $newQty;
        }
        $txId = dbInsert($pdo, 'material_transactions', [
            'material_id' => $inv ? $inv['_id'] : ($args['material_id'] ?? null),
            'material_name' => (string)$args['material_name'],
            'subdivision' => (string)$args['subdivision'],
            'transaction_type' => (string)$args['transaction_type'],
            'quantity' => $qty,
            'unit' => $args['unit'] ?? null,
            'rate' => $rate,
            'total_cost' => $totalCost,
            'vendor_name' => $args['vendor_name'] ?? null,
            'invoice_no' => $args['invoice_no'] ?? null,
            'transaction_date' => (string)$args['transaction_date'],
            'recorded_by' => $args['recorded_by'] ?? null,
            'balance_after' => $balanceAfter,
            'notes' => $args['notes'] ?? null,
            'created_at' => nowMs(),
        ]);
        return ['transactionId' => $txId, 'balance_after' => $balanceAfter];
    },

    'list' => static function (PDO $pdo, array $args): array {
        $rows = array_map(static fn($r) => decodeDoc($r, [], [], ['quantity', 'rate', 'total_cost', 'balance_after']),
            $pdo->query("SELECT * FROM `material_transactions` ORDER BY `_creationTime` DESC LIMIT 100")->fetchAll());
        if (!empty($args['subdivision']) && $args['subdivision'] !== 'ALL') {
            $rows = array_values(array_filter($rows, static fn($l) => $l['subdivision'] === $args['subdivision']));
        }
        if (!empty($args['transaction_type']) && $args['transaction_type'] !== 'ALL') {
            $rows = array_values(array_filter($rows, static fn($l) => $l['transaction_type'] === $args['transaction_type']));
        }
        if (!empty($args['startDate'])) $rows = array_values(array_filter($rows, static fn($l) => $l['transaction_date'] >= $args['startDate']));
        if (!empty($args['endDate'])) $rows = array_values(array_filter($rows, static fn($l) => $l['transaction_date'] <= $args['endDate']));
        if (!empty($args['search'])) {
            $q = strtolower((string)$args['search']);
            $rows = array_values(array_filter($rows, static fn($l) => str_contains(strtolower($l['material_name']), $q) || str_contains(strtolower((string)($l['vendor_name'] ?? '')), $q) || str_contains(strtolower((string)($l['invoice_no'] ?? '')), $q) || str_contains(strtolower((string)($l['notes'] ?? '')), $q)));
        }
        return $rows;
    },

    'getSubdivisionSummary' => static function (PDO $pdo): array {
        $subs = ['One-Time Material', 'Consumable', 'Non-Dental / Cleaning Consumable', 'Record Maintenance Material', 'Unassigned'];
        $summary = [];
        foreach ($subs as $s) $summary[$s] = ['count' => 0, 'totalQuantity' => 0.0, 'totalValue' => 0.0];
        foreach ($pdo->query("SELECT * FROM `inventory`")->fetchAll() as $item) {
            $key = $item['subdivision'] ?: (!empty($item['is_consumable']) ? 'Consumable' : 'Unassigned');
            if (!isset($summary[$key])) $summary[$key] = ['count' => 0, 'totalQuantity' => 0.0, 'totalValue' => 0.0];
            $summary[$key]['count']++;
            $q = (float)($item['quantity'] ?? 0);
            $r = (float)($item['rate'] ?? 0);
            $summary[$key]['totalQuantity'] += $q;
            $summary[$key]['totalValue'] += $q * $r;
        }
        return $summary;
    },
];
