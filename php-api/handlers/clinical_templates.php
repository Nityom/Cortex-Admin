<?php

$ctJson = ['medicines', 'complaints', 'tests_requested', 'data'];
$castCt = static fn(?array $r): ?array => decodeDoc($r, $ctJson, ['is_preset'], [], ['created_at', 'updated_at']);

return [
    'list' => static function (PDO $pdo, array $args) use ($castCt): array {
        $limit = max(1, (int)($args['limit'] ?? 150));
        $stmt = $pdo->prepare("SELECT * FROM `clinical_templates` ORDER BY `_creationTime` DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map($castCt, $stmt->fetchAll());
    },

    'getByTemplateId' => static function (PDO $pdo, array $args) use ($castCt): ?array {
        $stmt = $pdo->prepare("SELECT * FROM `clinical_templates` WHERE `template_id` = ? LIMIT 1");
        $stmt->execute([(string)($args['template_id'] ?? '')]);
        return $castCt($stmt->fetch() ?: null);
    },

    'upsert' => static function (PDO $pdo, array $args) use ($ctJson): string {
        $tid = (string)($args['template_id'] ?? '');
        $stmt = $pdo->prepare("SELECT `_id` FROM `clinical_templates` WHERE `template_id` = ? LIMIT 1");
        $stmt->execute([$tid]);
        $ex = $stmt->fetch();
        $now = nowMs();
        $args['updated_at'] = $now;
        if ($ex) {
            dbPatch($pdo, 'clinical_templates', $ex['_id'], $args, $ctJson, ['is_preset']);
            return $ex['_id'];
        }
        $args['created_at'] = $now;
        return dbInsert($pdo, 'clinical_templates', $args, $ctJson, ['is_preset']);
    },

    'remove' => static function (PDO $pdo, array $args): bool {
        $stmt = $pdo->prepare("DELETE FROM `clinical_templates` WHERE `template_id` = ?");
        $stmt->execute([(string)($args['template_id'] ?? '')]);
        return $stmt->rowCount() > 0;
    },

    'bulkSync' => static function (PDO $pdo, array $args) use ($ctJson): bool {
        $now = nowMs();
        $chk = $pdo->prepare("SELECT `_id` FROM `clinical_templates` WHERE `template_id` = ? LIMIT 1");
        foreach ($args['templates'] ?? [] as $item) {
            $chk->execute([(string)$item['template_id']]);
            $ex = $chk->fetch();
            $item['updated_at'] = $now;
            if ($ex) {
                dbPatch($pdo, 'clinical_templates', $ex['_id'], $item, $ctJson, ['is_preset']);
            } else {
                $item['created_at'] = $now;
                dbInsert($pdo, 'clinical_templates', $item, $ctJson, ['is_preset']);
            }
        }
        return true;
    },
];
