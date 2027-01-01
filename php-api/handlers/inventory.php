<?php

$castInv = static fn(?array $r): ?array => decodeDoc($r, [], ['is_consumable', 'enabled'], ['quantity', 'rate', 'min_stock_level', 'deduction_qty']);

return [
    'create' => static fn(PDO $pdo, array $args): string => dbInsert($pdo, 'inventory', $args, [], ['is_consumable', 'enabled']),
    'list' => static fn(PDO $pdo) => array_map($castInv, $pdo->query("SELECT * FROM `inventory` ORDER BY `_creationTime` DESC LIMIT 150")->fetchAll()),
    'getById' => static fn(PDO $pdo, array $args): ?array => $castInv(dbGet($pdo, 'inventory', (string)($args['id'] ?? ''))),
    'update' => static function (PDO $pdo, array $args) use ($castInv): ?array {
        $id = (string)($args['id'] ?? '');
        unset($args['id']);
        dbPatch($pdo, 'inventory', $id, $args, [], ['is_consumable', 'enabled']);
        return $castInv(dbGet($pdo, 'inventory', $id));
    },
    'remove' => static function (PDO $pdo, array $args): void {
        $pdo->prepare("DELETE FROM `inventory` WHERE `_id` = ?")->execute([(string)($args['id'] ?? '')]);
    },
    'restoreAutoDeductedStock' => static fn(): array => ['success' => true, 'restoredItems' => [], 'deletedSalesCount' => 0],
];
