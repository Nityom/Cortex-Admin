<?php

return [
    'list' => static function (PDO $pdo): array {
        $links = array_map(static fn($r) => decodeDoc($r, ['items'], ['enabled']), $pdo->query("SELECT * FROM `treatment_inventory_links`")->fetchAll());
        $inventory = $pdo->query("SELECT * FROM `inventory`")->fetchAll();
        $invById = [];
        $invByName = [];
        foreach ($inventory as $i) {
            $invById[$i['_id']] = $i;
            $invByName[trim(strtolower((string)$i['name']))] = $i;
        }
        foreach ($links as &$link) {
            $enriched = [];
            foreach ($link['items'] ?? [] as $it) {
                $m = !empty($it['inventory_id']) ? ($invById[$it['inventory_id']] ?? null) : null;
                if (!$m && !empty($it['inventory_name'])) {
                    $m = $invByName[trim(strtolower((string)$it['inventory_name']))] ?? null;
                }
                $enriched[] = array_merge($it, [
                    'current_stock' => $m ? (float)$m['quantity'] : null,
                    'inventory_id' => $m ? $m['_id'] : ($it['inventory_id'] ?? null),
                    'unit' => $it['unit'] ?? ($m['unit'] ?? 'pcs'),
                    'rate' => $m ? (float)$m['rate'] : 0,
                    'subdivision' => $m['subdivision'] ?? (!empty($m['is_consumable']) ? 'Consumable' : 'One-Time Material'),
                ]);
            }
            $link['items'] = $enriched;
        }
        unset($link);
        return $links;
    },

    'save' => static function (PDO $pdo, array $args): string {
        $name = trim((string)($args['treatment_name'] ?? ''));
        if ($name === '') throw new RuntimeException('Treatment name cannot be empty');
        if (empty($args['items'])) throw new RuntimeException('At least one inventory item must be linked');
        $cleanItems = array_map(static fn($i) => [
            'inventory_id' => !empty($i['inventory_id']) ? trim((string)$i['inventory_id']) : null,
            'inventory_name' => trim((string)$i['inventory_name']),
            'quantity' => max(1.0, (float)($i['quantity'] ?? 1)),
            'unit' => !empty($i['unit']) ? trim((string)$i['unit']) : 'pcs',
        ], $args['items']);
        $now = nowMs();
        if (!empty($args['id'])) {
            dbPatch($pdo, 'treatment_inventory_links', (string)$args['id'], [
                'treatment_name' => $name,
                'items' => $cleanItems,
                'enabled' => !empty($args['enabled']),
                'notes' => !empty($args['notes']) ? trim((string)$args['notes']) : null,
                'updated_at' => $now,
            ], ['items'], ['enabled']);
            return (string)$args['id'];
        }
        $s = $pdo->prepare("SELECT `_id` FROM `treatment_inventory_links` WHERE `treatment_name` = ? LIMIT 1");
        $s->execute([$name]);
        if ($ex = $s->fetch()) {
            dbPatch($pdo, 'treatment_inventory_links', $ex['_id'], [
                'items' => $cleanItems,
                'enabled' => !empty($args['enabled']),
                'notes' => !empty($args['notes']) ? trim((string)$args['notes']) : null,
                'updated_at' => $now,
            ], ['items'], ['enabled']);
            return $ex['_id'];
        }
        return dbInsert($pdo, 'treatment_inventory_links', [
            'treatment_name' => $name,
            'items' => $cleanItems,
            'enabled' => !empty($args['enabled']) ? 1 : 0,
            'notes' => !empty($args['notes']) ? trim((string)$args['notes']) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['items'], ['enabled']);
    },

    'remove' => static function (PDO $pdo, array $args): array {
        $pdo->prepare("DELETE FROM `treatment_inventory_links` WHERE `_id` = ?")->execute([(string)$args['id']]);
        return ['success' => true];
    },

    'toggleEnabled' => static function (PDO $pdo, array $args): array {
        dbPatch($pdo, 'treatment_inventory_links', (string)$args['id'], ['enabled' => !empty($args['enabled']) ? 1 : 0, 'updated_at' => nowMs()], [], ['enabled']);
        return ['success' => true];
    },

    'deductForTreatments' => static function (PDO $pdo, array $args): array {
        $treatments = $args['treatments'] ?? [];
        if (empty($treatments)) return ['totalDeductedCount' => 0, 'results' => []];
        $txDate = $args['date'] ?? istToday();
        $links = array_map(static fn($r) => decodeDoc($r, ['items'], ['enabled']), $pdo->query("SELECT * FROM `treatment_inventory_links` WHERE `enabled` = 1")->fetchAll());
        if (empty($links)) return ['totalDeductedCount' => 0, 'results' => []];

        $inventory = $pdo->query("SELECT * FROM `inventory`")->fetchAll();
        $invById = [];
        $invByName = [];
        foreach ($inventory as &$i) {
            $invById[$i['_id']] = &$i;
            $invByName[trim(strtolower((string)$i['name']))] = &$i;
        }
        unset($i);

        $matches = static function (string $desc, string $ruleName): bool {
            $a = trim(strtolower($desc));
            $b = trim(strtolower($ruleName));
            if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) return true;
            return (str_contains($a, 'extraction') && str_contains($b, 'extraction'))
                || ((str_contains($a, 'rct') || str_contains($a, 'root canal')) && (str_contains($b, 'rct') || str_contains($b, 'root canal')))
                || ((str_contains($a, 'scaling') || str_contains($a, 'cleaning')) && (str_contains($b, 'scaling') || str_contains($b, 'cleaning')))
                || (str_contains($a, 'filling') && str_contains($b, 'filling'))
                || (str_contains($a, 'crown') && str_contains($b, 'crown'));
        };

        $results = [];
        $totalDeducted = 0;
        foreach ($treatments as $t) {
            $tName = trim((string)($t['name'] ?? ''));
            $tQty = max(1.0, (float)($t['quantity'] ?? 1));
            foreach ($links as $rule) {
                if (!$matches($tName, (string)$rule['treatment_name'])) continue;
                foreach ($rule['items'] ?? [] as $item) {
                    $reqQty = (float)$item['quantity'] * $tQty;
                    $inv = !empty($item['inventory_id']) ? ($invById[$item['inventory_id']] ?? null) : null;
                    if (!$inv && !empty($item['inventory_name'])) {
                        $inv = $invByName[trim(strtolower((string)$item['inventory_name']))] ?? null;
                    }
                    if (!$inv) {
                        $results[] = ['treatmentName' => $tName, 'itemName' => $item['inventory_name'], 'deductedQty' => 0, 'remainingStock' => 0, 'status' => 'error', 'message' => "Inventory item \"{$item['inventory_name']}\" not found in database."];
                        continue;
                    }
                    $newStock = max(0.0, (float)$inv['quantity'] - $reqQty);
                    dbPatch($pdo, 'inventory', $inv['_id'], ['quantity' => $newStock]);
                    $inv['quantity'] = $newStock;
                    $sub = $inv['subdivision'] ?: (!empty($inv['is_consumable']) ? 'Consumable' : 'One-Time Material');
                    dbInsert($pdo, 'material_transactions', [
                        'material_id' => $inv['_id'],
                        'material_name' => $inv['name'],
                        'subdivision' => $sub,
                        'transaction_type' => 'USAGE',
                        'quantity' => $reqQty,
                        'unit' => $item['unit'] ?? $inv['unit'] ?? 'pcs',
                        'rate' => (float)($inv['rate'] ?? 0),
                        'total_cost' => $reqQty * (float)($inv['rate'] ?? 0),
                        'transaction_date' => $txDate,
                        'recorded_by' => 'System (Auto-Link)',
                        'balance_after' => $newStock,
                        'notes' => "Auto-deducted for [{$rule['treatment_name']}] - Patient: " . ($args['patientName'] ?? '') . (!empty($args['prescriptionId']) ? " (Rx: {$args['prescriptionId']})" : ''),
                        'created_at' => nowMs(),
                    ]);
                    $totalDeducted += $reqQty;
                    $low = $newStock <= (float)($inv['min_stock_level'] ?? 5);
                    $results[] = [
                        'treatmentName' => $tName,
                        'itemName' => $inv['name'],
                        'deductedQty' => $reqQty,
                        'remainingStock' => $newStock,
                        'status' => $low ? 'warning' : 'success',
                        'message' => $low ? "Deducted {$reqQty}. Remaining stock is low: {$newStock}!" : "Deducted {$reqQty}. Current stock: {$newStock}.",
                    ];
                }
            }
        }
        return ['totalDeductedCount' => $totalDeducted, 'results' => $results];
    },
];
