<?php
require_once __DIR__ . '/../convex_sync.php';

$castOpd = static fn(?array $r): ?array => decodeDoc($r, ['vitals'], [], ['consultationFee'], ['created_at', 'updated_at']);

return [
    'list' => static function (PDO $pdo, array $args) use ($castOpd): array {
        if (!empty($args['date'])) {
            [$startIso, $endIso] = istBoundsIso((string)$args['date']);
            $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `registeredAt` >= ? AND `registeredAt` < ? ORDER BY `registeredAt` DESC");
            $stmt->execute([$startIso, $endIso]);
            $items = $stmt->fetchAll();
        } elseif (!empty($args['status']) && $args['status'] !== 'ALL') {
            $limit = max(1, (int)($args['limit'] ?? 100));
            $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `status` = ? ORDER BY `_creationTime` DESC LIMIT ?");
            $stmt->bindValue(1, (string)$args['status']);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
            $items = $stmt->fetchAll();
        } else {
            $limit = max(1, (int)($args['limit'] ?? 50));
            $stmt = $pdo->prepare("SELECT * FROM `opd_queue` ORDER BY `_creationTime` DESC LIMIT ?");
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            $items = $stmt->fetchAll();
        }

        if (!empty($args['doctor']) && $args['doctor'] !== 'ALL') {
            $qDoc = preg_replace('/l+/', 'l', strtolower((string)$args['doctor']));
            $items = array_values(array_filter($items, static function ($it) use ($qDoc) {
                $d = preg_replace('/l+/', 'l', strtolower((string)($it['doctor'] ?? '')));
                return str_contains($d, $qDoc);
            }));
        }

        usort($items, static function ($a, $b) {
            $ta = strtotime((string)($a['registeredAt'] ?? '')) ?: ((int)($a['_creationTime'] ?? 0) / 1000);
            $tb = strtotime((string)($b['registeredAt'] ?? '')) ?: ((int)($b['_creationTime'] ?? 0) / 1000);
            return $tb <=> $ta;
        });

        return array_map($castOpd, $items);
    },

    'upsert' => static function (PDO $pdo, array $args): string {
        $queueId = (string)($args['id'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
        $stmt->execute([$queueId]);
        $existing = $stmt->fetch();

        $now = nowMs();
        $appointmentId = $args['appointmentId'] ?? null;

        if (!$existing && !empty($args['walkInAppointment'])) {
            $walkIn = $args['walkInAppointment'];
            $date = (string)($walkIn['date'] ?? istToday());
            $time = (string)($walkIn['time'] ?? '');
            $cleanPhone = normalizePhone10((string)($args['phone'] ?? ''));
            $cleanName = trim(strtolower((string)($args['name'] ?? '')));

            $aStmt = $pdo->prepare("SELECT * FROM `appointments` WHERE `date` = ?");
            $aStmt->execute([$date]);
            $matchedAppt = null;
            foreach ($aStmt->fetchAll() as $appt) {
                if (
                    ($appt['status'] ?? '') !== 'CANCELLED' &&
                    ($appt['status'] ?? '') !== 'COMPLETED' &&
                    ($appt['doctor_name'] ?? '') === ($args['doctor'] ?? '') &&
                    normalizePhone10((string)($appt['phone'] ?? '')) === $cleanPhone &&
                    trim(strtolower((string)($appt['name'] ?? ''))) === $cleanName
                ) {
                    $matchedAppt = $appt;
                    break;
                }
            }
            if ($matchedAppt) {
                $appointmentId = $matchedAppt['_id'];
            } else {
                $appointmentId = dbInsert($pdo, 'appointments', [
                    'name' => $args['name'],
                    'phone' => $args['phone'],
                    'age' => (string)($args['age'] ?? ''),
                    'address' => $args['address'] ?? null,
                    'date' => $date,
                    'time' => $time,
                    'doctor_name' => $args['doctor'],
                    'status' => 'CONFIRMED',
                    'is_offline' => 1,
                    'walk_in' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                adjustDailyAppointmentCount($pdo, $date, 1);
            }
        } elseif ($existing) {
            $appointmentId = $appointmentId ?? ($existing['appointmentId'] ?? null);
        }

        $payload = [
            'queue_id' => $queueId,
            'token' => (string)($args['token'] ?? ''),
            'uhid' => (string)($args['uhid'] ?? ''),
            'patientId' => $args['patientId'] ?? null,
            'appointmentId' => $appointmentId,
            'name' => (string)($args['name'] ?? ''),
            'age' => (string)($args['age'] ?? ''),
            'ageUnit' => $args['ageUnit'] ?? null,
            'sex' => (string)($args['sex'] ?? 'Male'),
            'phone' => (string)($args['phone'] ?? ''),
            'address' => $args['address'] ?? null,
            'email' => $args['email'] ?? null,
            'whatsapp_number' => $args['whatsapp_number'] ?? null,
            'doctor' => (string)($args['doctor'] ?? ''),
            'department' => (string)($args['department'] ?? ''),
            'priority' => (string)($args['priority'] ?? 'Normal'),
            'visitType' => (string)($args['visitType'] ?? ''),
            'status' => (string)($args['status'] ?? 'Waiting'),
            'vitals' => $args['vitals'] ?? null,
            'consultationFee' => $args['consultationFee'] ?? null,
            'paymentMode' => $args['paymentMode'] ?? null,
            'paymentStatus' => $args['paymentStatus'] ?? null,
            'registeredAt' => (string)($args['registeredAt'] ?? ''),
            'time' => (string)($args['time'] ?? ''),
            'updated_at' => $now,
        ];

        if ($existing) {
            dbPatch($pdo, 'opd_queue', $existing['_id'], $payload, ['vitals']);
            $recordId = $existing['_id'];
        } else {
            $payload['created_at'] = $now;
            $recordId = dbInsert($pdo, 'opd_queue', $payload, ['vitals']);
        }

        if (str_starts_with($queueId, 'opd_')) {
            if ($appointmentId) {
                $pdo->prepare("DELETE FROM `opd_queue` WHERE `queue_id` = ?")->execute(['appointment_' . $appointmentId]);
            } else {
                $cleanPhone = normalizePhone10((string)($args['phone'] ?? ''));
                $cleanName = trim(strtolower((string)($args['name'] ?? '')));
                $targetDate = explode('T', (string)($args['registeredAt'] ?? ''))[0];
                if (strlen($cleanPhone) === 10) {
                    $pStmt = $pdo->query("SELECT `_id`, `queue_id`, `phone`, `name`, `registeredAt` FROM `opd_queue` WHERE `queue_id` LIKE 'appointment_%' AND `status` = 'Waiting' ORDER BY `_creationTime` DESC LIMIT 20");
                    foreach ($pStmt->fetchAll() as $it) {
                        $pPhone = normalizePhone10((string)$it['phone']);
                        $pName = trim(strtolower((string)$it['name']));
                        $pDate = explode('T', (string)$it['registeredAt'])[0];
                        if ($pPhone === $cleanPhone && ($cleanName === $pName || $pDate === $targetDate)) {
                            $pdo->prepare("DELETE FROM `opd_queue` WHERE `_id` = ?")->execute([$it['_id']]);
                        }
                    }
                }
            }
        }

        return $recordId;
    },

    'updateStatus' => static function (PDO $pdo, array $args): bool {
        $qId = (string)($args['queue_id'] ?? '');
        $status = (string)($args['status'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? OR `_id` = ? OR `appointmentId` = ? OR `queue_id` = ? LIMIT 1");
        $stmt->execute([$qId, $qId, $qId, 'appointment_' . $qId]);
        $existing = $stmt->fetch();
        if (!$existing) return false;

        dbPatch($pdo, 'opd_queue', $existing['_id'], ['status' => $status, 'updated_at' => nowMs()]);
        if ($status === 'Completed') {
            $apptId = $existing['appointmentId'] ?? (str_starts_with((string)$existing['queue_id'], 'appointment_') ? substr((string)$existing['queue_id'], 12) : null);
            if ($apptId) {
                $pdo->prepare("UPDATE `appointments` SET `status` = 'COMPLETED', `updated_at` = ? WHERE `_id` = ? AND (`status` IS NULL OR `status` != 'COMPLETED')")
                    ->execute([nowMs(), $apptId]);
            }
        }
        return true;
    },

    'remove' => static function (PDO $pdo, array $args): bool {
        $qId = (string)($args['queue_id'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM `opd_queue` WHERE `queue_id` = ? OR `_id` = ? LIMIT 1");
        $stmt->execute([$qId, $qId]);
        $existing = $stmt->fetch();
        if (!$existing) return false;

        $apptId = $existing['appointmentId'] ?? (str_starts_with((string)$existing['queue_id'], 'appointment_') ? substr((string)$existing['queue_id'], 12) : null);
        if ($apptId) {
            $pdo->prepare("UPDATE `appointments` SET `status` = 'CANCELLED', `updated_at` = ? WHERE `_id` = ?")
                ->execute([nowMs(), $apptId]);
            $pdo->prepare("DELETE FROM `opd_queue` WHERE (`appointmentId` = ? OR `queue_id` = ?) AND `_id` != ?")
                ->execute([$apptId, 'appointment_' . $apptId, $existing['_id']]);
        }

        $cleanPhone = normalizePhone10((string)($existing['phone'] ?? ''));
        $cleanName = trim(strtolower((string)($existing['name'] ?? '')));
        $targetDate = explode('T', (string)($existing['registeredAt'] ?? ''))[0];
        if (strlen($cleanPhone) === 10 && $targetDate !== '') {
            $sameDay = $pdo->prepare("SELECT `_id`, `phone`, `name`, `registeredAt` FROM `opd_queue` WHERE `_id` != ? AND `registeredAt` LIKE ?");
            $sameDay->execute([$existing['_id'], $targetDate . '%']);
            foreach ($sameDay->fetchAll() as $it) {
                if (normalizePhone10((string)$it['phone']) === $cleanPhone && trim(strtolower((string)$it['name'])) === $cleanName) {
                    $pdo->prepare("DELETE FROM `opd_queue` WHERE `_id` = ?")->execute([$it['_id']]);
                }
            }
        }

        $pdo->prepare("DELETE FROM `opd_queue` WHERE `_id` = ?")->execute([$existing['_id']]);
        markExternalIgnored($pdo, 'opd_queue', (string)($existing['queue_id'] ?? $qId));
        if ($apptId) {
            markExternalIgnored($pdo, 'opd_queue', 'opd_wa_' . $apptId);
        }
        return true;
    },

    'clearAll' => static function (PDO $pdo): int {
        $items = $pdo->query("SELECT `_id`, `queue_id`, `appointmentId` FROM `opd_queue`")->fetchAll();
        foreach ($items as $it) {
            $apptId = $it['appointmentId'] ?? (str_starts_with((string)$it['queue_id'], 'appointment_') ? substr((string)$it['queue_id'], 12) : null);
            if ($apptId) {
                $pdo->prepare("UPDATE `appointments` SET `status` = 'CANCELLED' WHERE `_id` = ?")->execute([$apptId]);
            }
        }
        $pdo->exec("DELETE FROM `opd_queue`");
        return count($items);
    },

    'syncLocalItems' => static function (PDO $pdo, array $args): int {
        $now = nowMs();
        $synced = 0;
        $chk = $pdo->prepare("SELECT `_id` FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
        foreach ($args['items'] ?? [] as $item) {
            if (!is_array($item) || empty($item['id'])) continue;
            $chk->execute([$item['id']]);
            if ($chk->fetch()) continue;
            dbInsert($pdo, 'opd_queue', [
                'queue_id' => $item['id'],
                'token' => $item['token'] ?? '01',
                'uhid' => $item['uhid'] ?? '',
                'patientId' => $item['patientId'] ?? null,
                'appointmentId' => $item['appointmentId'] ?? null,
                'name' => $item['name'] ?? 'Patient',
                'age' => (string)($item['age'] ?? ''),
                'ageUnit' => $item['ageUnit'] ?? null,
                'sex' => $item['sex'] ?? 'Male',
                'phone' => $item['phone'] ?? '',
                'address' => $item['address'] ?? null,
                'email' => $item['email'] ?? null,
                'whatsapp_number' => $item['whatsapp_number'] ?? null,
                'doctor' => $item['doctor'] ?? 'Dr. Vipeen Raut',
                'department' => $item['department'] ?? 'General',
                'priority' => $item['priority'] ?? 'Normal',
                'visitType' => $item['visitType'] ?? 'New Registration',
                'status' => $item['status'] ?? 'Waiting',
                'vitals' => $item['vitals'] ?? null,
                'consultationFee' => $item['consultationFee'] ?? null,
                'paymentMode' => $item['paymentMode'] ?? null,
                'paymentStatus' => $item['paymentStatus'] ?? null,
                'registeredAt' => $item['registeredAt'] ?? gmdate('Y-m-d\TH:i:s.000\Z'),
                'time' => $item['time'] ?? '',
                'created_at' => $now,
                'updated_at' => $now,
            ], ['vitals']);
            $synced++;
        }
        return $synced;
    },

    'updateVitals' => static function (PDO $pdo, array $args): void {
        $stmt = $pdo->prepare("SELECT `_id` FROM `opd_queue` WHERE `queue_id` = ? LIMIT 1");
        $stmt->execute([(string)($args['queue_id'] ?? '')]);
        $row = $stmt->fetch();
        if (!$row) throw new RuntimeException('Queue entry not found');
        dbPatch($pdo, 'opd_queue', $row['_id'], ['vitals' => $args['vitals'] ?? null, 'updated_at' => nowMs()], ['vitals']);
    },

    'checkInAppointment' => static function (PDO $pdo, array $args): array {
        $appointmentId = (string)($args['appointmentId'] ?? '');
        $item = $args['item'] ?? [];
        $pdo->beginTransaction();
        try {
            $appt = dbGet($pdo, 'appointments', $appointmentId);
            if (!$appt || ($appt['status'] ?? '') === 'CANCELLED' || ($appt['status'] ?? '') === 'COMPLETED') {
                throw new RuntimeException('This appointment cannot be checked in.');
            }

            $pStmt = $pdo->prepare("SELECT `queue_id`, `token` FROM `opd_queue` WHERE `appointmentId` = ? AND `queue_id` NOT LIKE 'appointment_%' LIMIT 1");
            $pStmt->execute([$appointmentId]);
            if ($prior = $pStmt->fetch()) {
                $pdo->commit();
                return ['queue_id' => $prior['queue_id'], 'token' => $prior['token'], 'already' => true];
            }

            [$startIso, $endIso] = istBoundsIso(istToday());
            $tStmt = $pdo->prepare("SELECT `_id`, `queue_id`, `token`, `uhid`, `appointmentId` FROM `opd_queue` WHERE `registeredAt` >= ? AND `registeredAt` < ? AND `queue_id` NOT LIKE 'appointment_%' AND `doctor` = ?");
            $tStmt->execute([$startIso, $endIso, (string)($item['doctor'] ?? '')]);
            $todays = $tStmt->fetchAll();

            $uhid = (string)($item['uhid'] ?? '');
            foreach ($todays as $q) {
                if ($uhid !== '' && ($q['uhid'] ?? '') === $uhid) {
                    if (!empty($q['appointmentId']) && $q['appointmentId'] !== $appointmentId) {
                        throw new RuntimeException("Patient is already in this doctor's queue (Token #{$q['token']}).");
                    }
                    dbPatch($pdo, 'opd_queue', $q['_id'], ['appointmentId' => $appointmentId, 'updated_at' => nowMs()]);
                    $pdo->prepare("DELETE FROM `opd_queue` WHERE `queue_id` = ?")->execute(['appointment_' . $appointmentId]);
                    dbPatch($pdo, 'appointments', $appointmentId, ['status' => 'CONFIRMED', 'updated_at' => nowMs()]);
                    $pdo->commit();
                    return ['queue_id' => $q['queue_id'], 'token' => $q['token'], 'already' => true];
                }
            }

            $maxToken = 0;
            foreach ($todays as $q) {
                $maxToken = max($maxToken, (int)($q['token'] ?? 0));
            }
            $token = str_pad((string)($maxToken + 1), 2, '0', STR_PAD_LEFT);
            $queueId = (string)$item['id'];
            unset($item['id']);
            $item['queue_id'] = $queueId;
            $item['appointmentId'] = $appointmentId;
            $item['token'] = $token;
            $item['created_at'] = nowMs();
            $item['updated_at'] = nowMs();
            dbInsert($pdo, 'opd_queue', $item, ['vitals']);

            $pdo->prepare("DELETE FROM `opd_queue` WHERE `queue_id` = ?")->execute(['appointment_' . $appointmentId]);
            dbPatch($pdo, 'appointments', $appointmentId, ['status' => 'CONFIRMED', 'updated_at' => nowMs()]);
            $pdo->commit();
            return ['queue_id' => $queueId, 'token' => $token, 'already' => false];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    },
];
