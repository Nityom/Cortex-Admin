<?php

$ipdJsonFields = ['dischargeSummary', 'vitals', 'doctorNotes', 'medications', 'investigations', 'procedures', 'nursingNotes', 'customCharges', 'advances', 'finalSettlement'];
$ipdFloatFields = ['dailyRate', 'nursingRatePerDay', 'doctorRatePerVisit', 'billableDaysOverride', 'bedChargesOverride', 'nursingChargesOverride', 'doctorVisitsCountOverride', 'doctorChargesOverride'];
$castIpd = static fn(?array $r): ?array => decodeDoc($r, $ipdJsonFields, [], $ipdFloatFields, ['created_at', 'updated_at']);

return [
    'list' => static function (PDO $pdo, array $args) use ($castIpd): array {
        $rows = $pdo->query("SELECT * FROM `ipd_admissions` ORDER BY `_creationTime` DESC LIMIT 75")->fetchAll();
        if (!empty($args['status']) && $args['status'] !== 'ALL') {
            $rows = array_values(array_filter($rows, static fn($r) => ($r['status'] ?? '') === $args['status']));
        }
        usort($rows, static fn($a, $b) => ((int)($b['created_at'] ?? 0)) <=> ((int)($a['created_at'] ?? 0)));
        return array_map($castIpd, $rows);
    },

    'getById' => static function (PDO $pdo, array $args) use ($castIpd): ?array {
        $stmt = $pdo->prepare("SELECT * FROM `ipd_admissions` WHERE `admission_id` = ? LIMIT 1");
        $stmt->execute([(string)($args['admission_id'] ?? '')]);
        return $castIpd($stmt->fetch() ?: null);
    },

    'save' => static function (PDO $pdo, array $args) use ($ipdJsonFields): string {
        $adm = $args['admission'] ?? null;
        if (!is_array($adm) || empty($adm['id'])) throw new RuntimeException('Invalid admission data');
        $stmt = $pdo->prepare("SELECT `_id` FROM `ipd_admissions` WHERE `admission_id` = ? LIMIT 1");
        $stmt->execute([(string)$adm['id']]);
        $existing = $stmt->fetch();
        $now = nowMs();
        $payload = [
            'admission_id' => (string)$adm['id'],
            'ipdNumber' => (string)($adm['ipdNumber'] ?? ''),
            'uhid' => (string)($adm['uhid'] ?? ''),
            'patientId' => $adm['patientId'] ?? null,
            'name' => (string)($adm['name'] ?? ''),
            'age' => (string)($adm['age'] ?? ''),
            'sex' => (string)($adm['sex'] ?? 'Male'),
            'phone' => (string)($adm['phone'] ?? ''),
            'address' => (string)($adm['address'] ?? ''),
            'email' => $adm['email'] ?? null,
            'whatsapp_number' => $adm['whatsapp_number'] ?? null,
            'medicalHistory' => $adm['medicalHistory'] ?? null,
            'allergies' => $adm['allergies'] ?? null,
            'provisionalDiagnosis' => (string)($adm['provisionalDiagnosis'] ?? ''),
            'reasonForAdmission' => (string)($adm['reasonForAdmission'] ?? ''),
            'admissionDate' => (string)($adm['admissionDate'] ?? ''),
            'admissionTime' => (string)($adm['admissionTime'] ?? ''),
            'department' => (string)($adm['department'] ?? ''),
            'consultantDoctor' => (string)($adm['consultantDoctor'] ?? ''),
            'referredBy' => $adm['referredBy'] ?? null,
            'paymentCategory' => (string)($adm['paymentCategory'] ?? 'Cash'),
            'ward' => (string)($adm['ward'] ?? ''),
            'bedNumber' => (string)($adm['bedNumber'] ?? ''),
            'dailyRate' => (float)($adm['dailyRate'] ?? 0),
            'nursingRatePerDay' => (float)($adm['nursingRatePerDay'] ?? 0),
            'doctorRatePerVisit' => (float)($adm['doctorRatePerVisit'] ?? 0),
            'billableDaysOverride' => $adm['billableDaysOverride'] ?? null,
            'bedChargesOverride' => $adm['bedChargesOverride'] ?? null,
            'nursingChargesOverride' => $adm['nursingChargesOverride'] ?? null,
            'doctorVisitsCountOverride' => $adm['doctorVisitsCountOverride'] ?? null,
            'doctorChargesOverride' => $adm['doctorChargesOverride'] ?? null,
            'status' => (string)($adm['status'] ?? 'Admitted'),
            'dischargeDate' => $adm['dischargeDate'] ?? null,
            'dischargeTime' => $adm['dischargeTime'] ?? null,
            'dischargeSummary' => $adm['dischargeSummary'] ?? null,
            'vitals' => $adm['vitals'] ?? [],
            'doctorNotes' => $adm['doctorNotes'] ?? [],
            'medications' => $adm['medications'] ?? [],
            'investigations' => $adm['investigations'] ?? [],
            'procedures' => $adm['procedures'] ?? [],
            'nursingNotes' => $adm['nursingNotes'] ?? [],
            'customCharges' => $adm['customCharges'] ?? [],
            'advances' => $adm['advances'] ?? [],
            'finalSettlement' => $adm['finalSettlement'] ?? null,
            'updated_at' => $now,
        ];
        if ($existing) {
            dbPatch($pdo, 'ipd_admissions', $existing['_id'], $payload, $ipdJsonFields);
            return $existing['_id'];
        }
        $payload['created_at'] = $now;
        return dbInsert($pdo, 'ipd_admissions', $payload, $ipdJsonFields);
    },

    'updateStatus' => static function (PDO $pdo, array $args): bool {
        $stmt = $pdo->prepare("SELECT `_id` FROM `ipd_admissions` WHERE `admission_id` = ? LIMIT 1");
        $stmt->execute([(string)($args['admission_id'] ?? '')]);
        $ex = $stmt->fetch();
        if (!$ex) return false;
        $patch = ['status' => (string)$args['status'], 'updated_at' => nowMs()];
        if (!empty($args['dischargeDate'])) $patch['dischargeDate'] = $args['dischargeDate'];
        if (!empty($args['dischargeTime'])) $patch['dischargeTime'] = $args['dischargeTime'];
        if (isset($args['dischargeSummary'])) $patch['dischargeSummary'] = $args['dischargeSummary'];
        dbPatch($pdo, 'ipd_admissions', $ex['_id'], $patch, ['dischargeSummary']);
        return true;
    },

    'remove' => static function (PDO $pdo, array $args): bool {
        $stmt = $pdo->prepare("DELETE FROM `ipd_admissions` WHERE `admission_id` = ?");
        $stmt->execute([(string)($args['admission_id'] ?? '')]);
        return $stmt->rowCount() > 0;
    },

    'getBedConfig' => static function (PDO $pdo): mixed {
        $row = $pdo->query("SELECT `wards` FROM `ipd_bed_config` WHERE `config_key` = 'default' LIMIT 1")->fetch();
        if (!$row || $row['wards'] === null) return null;
        return is_string($row['wards']) ? json_decode($row['wards'], true) : $row['wards'];
    },

    'saveBedConfig' => static function (PDO $pdo, array $args): string {
        $row = $pdo->query("SELECT `_id` FROM `ipd_bed_config` WHERE `config_key` = 'default' LIMIT 1")->fetch();
        $now = nowMs();
        if ($row) {
            dbPatch($pdo, 'ipd_bed_config', $row['_id'], ['wards' => $args['wards'] ?? null, 'updated_at' => $now], ['wards']);
            return $row['_id'];
        }
        return dbInsert($pdo, 'ipd_bed_config', ['config_key' => 'default', 'wards' => $args['wards'] ?? null, 'updated_at' => $now], ['wards']);
    },

    'syncLocalAdmissions' => static function (PDO $pdo, array $args) use ($ipdJsonFields): int {
        $now = nowMs();
        $synced = 0;
        $chk = $pdo->prepare("SELECT `_id` FROM `ipd_admissions` WHERE `admission_id` = ? LIMIT 1");
        foreach ($args['admissions'] ?? [] as $adm) {
            if (!is_array($adm) || empty($adm['id'])) continue;
            $chk->execute([(string)$adm['id']]);
            if ($chk->fetch()) continue;
            $adm['admission_id'] = (string)$adm['id'];
            unset($adm['id']);
            $adm['created_at'] = $now;
            $adm['updated_at'] = $now;
            dbInsert($pdo, 'ipd_admissions', $adm, $ipdJsonFields);
            $synced++;
        }
        return $synced;
    },
];
