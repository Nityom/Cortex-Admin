<?php

return [
    'sendPrescriptionEmail' => static function (PDO $pdo, array $args): array {
        $recipient = trim((string)($args['recipientEmail'] ?? ''));
        $patientName = trim((string)($args['patientName'] ?? ''));
        if (!str_contains($recipient, '@')) throw new RuntimeException('Valid recipient email address is required');
        if ($patientName === '') throw new RuntimeException('Patient name is required');

        $cfg = loadAppConfig();
        $token = (string)($cfg['hostinger_mail_api_token'] ?? '');
        $docName = (string)($args['doctorName'] ?? 'Dr. Vipeen Raut');
        $isGynae = str_contains(strtolower($docName), 'shilpa') || str_contains(strtolower($docName), 'shillpa') || str_contains(strtolower($docName), 'gynae');
        $doctorEmail = $isGynae ? 'drshillparaut@cortexhospital.com' : 'drvipeenraut@cortexhospital.com';
        $refClean = !empty($args['referenceNumber']) ? preg_replace('/^CH/i', 'CRX', (string)$args['referenceNumber']) : 'CRX';
        $subject = "Prescription: {$patientName} ({$refClean}) - Cortex Hospital";
        $senderDisplay = "{$docName} (Cortex Hospital)";

        $esc = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $medRows = '';
        $meds = is_string($args['medicines'] ?? null) ? (json_decode($args['medicines'], true) ?: []) : ($args['medicines'] ?? []);
        if (is_array($meds)) {
            foreach ($meds as $i => $m) {
                $medRows .= sprintf(
                    '<tr><td style="padding:8px;border-bottom:1px solid #e2e8f0;">%d</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;font-weight:600;">%s</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;">%s</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;">%s</td></tr>',
                    $i + 1,
                    $esc($m['name'] ?? $m['medicine_name'] ?? ''),
                    $esc($m['dosage'] ?? ''),
                    $esc($m['duration'] ?? '')
                );
            }
        }
        $html = "<div style=\"font-family:Arial,sans-serif;max-width:680px;margin:0 auto;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;\">"
            . "<div style=\"background:#7B1828;color:#fff;padding:18px 24px;\"><h2 style=\"margin:0;font-size:20px;\">Cortex Hospital, Wardha</h2><p style=\"margin:4px 0 0;font-size:13px;opacity:0.9;\">{$esc($docName)}</p></div>"
            . "<div style=\"padding:20px 24px;color:#1e293b;\">"
            . "<p>Dear <strong>{$esc($patientName)}</strong>,</p>"
            . "<p>Please find your digital prescription details below (Ref: <strong>{$esc($refClean)}</strong>, Date: <strong>{$esc($args['prescriptionDate'] ?? '')}</strong>).</p>"
            . (!empty($args['diagnosis']) ? "<p><strong>Diagnosis:</strong> {$esc($args['diagnosis'])}</p>" : '')
            . ($medRows !== '' ? "<table style=\"width:100%;border-collapse:collapse;margin:16px 0;font-size:13px;\"><thead><tr style=\"background:#f8fafc;text-align:left;\"><th style=\"padding:8px;\">#</th><th style=\"padding:8px;\">Medicine</th><th style=\"padding:8px;\">Dosage</th><th style=\"padding:8px;\">Duration</th></tr></thead><tbody>{$medRows}</tbody></table>" : '')
            . (!empty($args['advice']) ? "<p><strong>Advice:</strong><br/>" . nl2br($esc($args['advice'])) . "</p>" : '')
            . (!empty($args['followupDate']) ? "<p><strong>Follow-up Date:</strong> {$esc($args['followupDate'])}</p>" : '')
            . "<hr style=\"border:none;border-top:1px solid #e2e8f0;margin:20px 0;\"/>"
            . "<p style=\"font-size:12px;color:#64748b;\">Cortex Hospital, Aarti Chowk, Nagpur Road, Wardha · 07152-255795 | 9373280505</p>"
            . "</div></div>";
        $text = "Dear {$patientName},\n\nThank you for visiting Cortex Hospital.\nDoctor: {$docName}\nRef: {$refClean}\nDate: " . ($args['prescriptionDate'] ?? '') . "\n\nWarm regards,\nCortex Hospital";

        $attachments = [];
        if (!empty($args['pdfBase64']) && strlen((string)$args['pdfBase64']) > 50) {
            $b64 = preg_replace('/^data:application\/pdf;base64,/', '', (string)$args['pdfBase64']);
            $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $patientName);
            $attachments[] = [
                'filename' => "Prescription-{$safeName}-{$refClean}.pdf",
                'content' => $b64,
                'contentType' => 'application/pdf',
            ];
        }

        if ($token !== '' && function_exists('curl_init')) {
            $ch = curl_init('https://api.mail.hostinger.com/api/v1/me');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}", 'Accept: application/json'],
                CURLOPT_TIMEOUT => 15,
            ]);
            $meResp = curl_exec($ch);
            $meCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($meCode >= 200 && $meCode < 300 && $meResp) {
                $meData = json_decode($meResp, true);
                $mailboxes = $meData['data']['mailboxes'] ?? [];
                $matched = null;
                foreach ($mailboxes as $m) {
                    if (strtolower((string)($m['address'] ?? '')) === strtolower($doctorEmail)) { $matched = $m; break; }
                }
                if (!$matched && !empty($mailboxes)) $matched = $mailboxes[0];
                if (!empty($matched['resourceId'])) {
                    $payload = [
                        'to' => [$recipient],
                        'displayName' => $senderDisplay,
                        'subject' => $subject,
                        'html' => $html,
                        'text' => $text,
                    ];
                    if (!empty($attachments)) $payload['attachments'] = $attachments;
                    $ch2 = curl_init("https://api.mail.hostinger.com/api/v1/mailboxes/{$matched['resourceId']}/send");
                    curl_setopt_array($ch2, [
                        CURLOPT_POST => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}", 'Content-Type: application/json', 'Accept: application/json'],
                        CURLOPT_POSTFIELDS => json_encode($payload),
                        CURLOPT_TIMEOUT => 20,
                    ]);
                    $sendResp = curl_exec($ch2);
                    $sendCode = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                    curl_close($ch2);
                    if ($sendCode >= 200 && $sendCode < 300) {
                        return [
                            'success' => true,
                            'provider' => 'hostinger-mail-api',
                            'senderEmail' => $matched['address'] ?? $doctorEmail,
                            'recipientEmail' => $recipient,
                            'message' => "Prescription successfully emailed to {$recipient} via Hostinger Mail API",
                        ];
                    }
                }
            }
        }

        // Fallback to PHP mail()
        $headers = "MIME-Version: 1.0\r\nContent-type:text/html;charset=UTF-8\r\nFrom: {$senderDisplay} <{$doctorEmail}>\r\n";
        if (@mail($recipient, $subject, $html, $headers)) {
            return [
                'success' => true,
                'provider' => 'php-mail',
                'senderEmail' => $doctorEmail,
                'recipientEmail' => $recipient,
                'message' => "Prescription emailed to {$recipient}",
            ];
        }
        throw new RuntimeException('Unable to send email: Hostinger Mail API and local mail failed.');
    },
];
