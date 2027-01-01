<?php
require_once __DIR__ . '/bootstrap.php';

$id = trim((string)($_GET['id'] ?? $_GET['prescriptionId'] ?? ''));
if ($id === '') {
    http_response_code(400);
    echo 'Missing prescription ID';
    exit;
}

$rx = null;
try {
    $pdo = getDb();
    $rx = decodeDoc(dbGet($pdo, 'prescriptions', $id), ['treatment_plan', 'selected_teeth', 'medicines', 'treatment_done', 'vitals']);
} catch (Throwable $e) {
    $rx = null;
}

$esc = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

if (!$rx) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html><html><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'><title>Prescription Not Found - Cortex Hospital</title><style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;text-align:center;padding:50px 20px;background:#f8fafc;color:#334155}.card{background:#fff;max-width:480px;margin:0 auto;padding:40px 24px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.06)}h2{color:#7B1828;margin-bottom:12px}p{line-height:1.6;color:#64748b}</style></head><body><div class='card'><h2>Prescription Not Found</h2><p>We could not find a prescription with ID: <code>{$esc($id)}</code>.</p><p>Please contact Cortex Hospital reception at <strong>07152-255795</strong>.</p></div></body></html>";
    exit;
}

$docName = trim((string)($rx['doctor_name'] ?? 'Dr. Vipeen Raut'));
$isGyno = (bool)preg_match('/gyne|shillpa|shilpa|obs|maternity/i', $docName);
$doc = $isGyno ? [
    'name' => 'Dr. Shillpa Raut',
    'degrees' => 'M.B.B.S., M.D. (Gynecology & Obstetrics)',
    'reg' => 'Reg. No. 2004/05/1842',
    'diplomate' => 'Consulting Gynecologist & Obstetrician',
    'specialty' => 'Maternity, Infertility & Women Care Specialist',
    'sign' => '/sign1.png',
] : [
    'name' => 'Dr. Vipeen Raut',
    'degrees' => 'M.B.B.S., Dip.Ortho., DNB Ortho',
    'reg' => 'Reg. No. 1692/03/2002',
    'diplomate' => 'Diplomate of National Board (Orthopaedics)',
    'specialty' => 'Consulting Orthopaedic and Joint Replacement Surgeon',
    'sign' => '/sign.png',
];

$rawName = trim((string)($rx['patient_name'] ?? 'PATIENT'));
$salutation = '';
if (!preg_match('/^(mr|mrs|ms|dr|mast|master)\.?\s+/i', $rawName)) {
    $sx = strtolower((string)($rx['sex'] ?? ''));
    if (str_starts_with($sx, 'f')) $salutation = 'MRS./MS. ';
    elseif (str_starts_with($sx, 'm')) $salutation = 'MR. ';
}
$patientName = $salutation . strtoupper($rawName);
$ref = preg_replace('/^CH/i', 'CRX', (string)($rx['reference_number'] ?? '')) ?: 'CRX0000';
$rawAge = trim((string)($rx['age'] ?? ''));
$ageDisp = ($rawAge !== '' && $rawAge !== '-' && $rawAge !== '0' && $rawAge !== 'null') ? preg_replace('/\s*y(ears?)?/i', '', $rawAge) . ' Yrs' : '';
$details = implode(', ', array_filter([$ageDisp, (string)($rx['sex'] ?? '')]));
$detailsText = $details ? "({$details})" : '';
$phoneText = !empty($rx['phone_number']) ? " - {$rx['phone_number']}" : '';

$formatDate = static function (?string $d): string {
    if (!$d) return '';
    $ts = strtotime($d);
    return $ts ? date('d-M-Y', $ts) : $d;
};
$getTiming = static function (?string $dosage, ?string $when): string {
    if (!$dosage) return (string)$when;
    $clean = preg_replace('/\s+/', '', strtolower(trim($dosage)));
    $wl = strtolower((string)$when);
    $isBefore = str_contains($wl, 'before') || str_contains((string)$when, 'आधी');
    if (str_contains($wl, 'empty') || str_contains((string)$when, 'उपाशी')) return 'सकाळी उपाशीपोटी (Empty Stomach)';
    if (str_contains($wl, 'bedtime') || str_contains((string)$when, 'झोपण्या')) return 'रात्री झोपण्यापूर्वी (Bedtime)';
    $map = [
        '1-0-0' => $isBefore ? 'सकाळी नाश्त्याआधी' : 'सकाळी नाश्त्यानंतर',
        '0-1-0' => $isBefore ? 'दुपारी जेवणाआधी' : 'दुपारी जेवणानंतर',
        '0-0-1' => $isBefore ? 'रात्री जेवणाआधी' : 'रात्री जेवणानंतर',
        '1-0-1' => $isBefore ? 'सकाळी नाश्त्याआधी आणि रात्री जेवणाआधी' : 'सकाळी नाश्त्यानंतर आणि रात्री जेवणानंतर',
        '1-1-1' => $isBefore ? 'सकाळी, दुपारी आणि रात्री जेवणाआधी' : 'सकाळी, दुपारी आणि रात्री जेवणानंतर',
        '1-1-0' => $isBefore ? 'सकाळी आणि दुपारी जेवणाआधी' : 'सकाळी आणि दुपारी जेवणानंतर',
        '0-1-1' => $isBefore ? 'दुपारी आणि रात्री जेवणाआधी' : 'दुपारी आणि रात्री जेवणानंतर',
        'stat' => 'तातडीने (STAT)',
        'sos' => 'गरज भासल्यास (SOS)',
    ];
    $mr = $map[$clean] ?? ($when ?: 'As directed');
    return ($when && !str_contains(strtolower($mr), strtolower($when))) ? "{$mr} ({$when})" : $mr;
};

$vitals = is_array($rx['vitals'] ?? null) ? $rx['vitals'] : [];
$bp = $vitals['bp'] ?? ((!empty($vitals['bp_systolic']) && !empty($vitals['bp_diastolic'])) ? "{$vitals['bp_systolic']}/{$vitals['bp_diastolic']}" : '');
$meds = is_array($rx['medicines'] ?? null) ? $rx['medicines'] : [];

header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Prescription - <?= $esc($rx['patient_name'] ?? 'Patient') ?> - Cortex Hospital</title>
  <style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{background:#e2e8f0;padding:12px 8px 24px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#000;line-height:1.35}
    .bar{max-width:820px;margin:0 auto 10px;background:#0f172a;color:#fff;padding:10px 14px;border-radius:8px;display:flex;justify-content:space-between;align-items:center;font-size:13px}
    .btn{background:#7B1828;color:#fff;border:none;padding:7px 14px;border-radius:6px;font-weight:600;cursor:pointer}
    .sheet{max-width:820px;margin:0 auto;background:#fff;border-radius:8px;padding:20px 24px;box-shadow:0 4px 25px rgba(0,0,0,.1);position:relative}
    .hdr{display:flex;justify-content:space-between;align-items:flex-start;padding-bottom:8px;border-bottom:1.5px solid #d1d5db}
    .hdr img{height:52px}
    .doc{text-align:right}.doc h1{font-size:16pt;color:#7B1828;margin-bottom:2px}.doc p{font-size:8.5pt;color:#374151}
    .pbar{display:flex;justify-content:space-between;padding:8px 0;font-size:10.5pt;font-weight:600;border-bottom:1px dashed #cbd5e1}
    .strip{padding:6px 0;font-size:9.5pt;border-bottom:1px solid #d1d5db}
    table{width:100%;border-collapse:collapse;margin:12px 0;font-size:9.5pt}
    th{text-align:left;padding:7px 6px;border-bottom:1.5px solid #334155;background:#f8fafc;font-size:8.5pt;text-transform:uppercase}
    td{padding:8px 6px;border-bottom:1px solid #e2e8f0;vertical-align:top}
    .foot{margin-top:20px;display:flex;justify-content:space-between;align-items:flex-end;border-top:1px solid #cbd5e1;padding-top:12px;font-size:8.5pt;color:#374151}
    .sig{text-align:right}.sig img{height:44px;display:block;margin-left:auto}
    @media print{.bar{display:none}body{background:#fff;padding:0}.sheet{box-shadow:none}}
  </style>
</head>
<body>
  <div class="bar">
    <span>Cortex Hospital Digital Prescription</span>
    <button class="btn" onclick="window.print()">Print / Save PDF</button>
  </div>
  <div class="sheet">
    <div class="hdr">
      <img src="/cortex_logo.png" alt="Cortex Hospital" />
      <div class="doc">
        <h1><?= $esc($doc['name']) ?></h1>
        <p><?= $esc($doc['degrees']) ?> · <?= $esc($doc['reg']) ?></p>
        <p><?= $esc($doc['diplomate']) ?></p>
        <p><?= $esc($doc['specialty']) ?></p>
      </div>
    </div>
    <div class="pbar">
      <span><?= $esc($ref) ?> | <?= $esc($patientName) ?> <?= $esc($detailsText) ?><?= $esc($phoneText) ?></span>
      <span>Date: <?= $esc($formatDate($rx['prescription_date'] ?? '')) ?></span>
    </div>
    <?php if ($bp || !empty($vitals['pulse']) || !empty($vitals['spo2']) || !empty($vitals['temperature']) || !empty($vitals['weight'])): ?>
      <div class="strip">
        <strong>Vitals:</strong>
        <?php if ($bp): ?> BP: <?= $esc($bp) ?> &nbsp;<?php endif; ?>
        <?php if (!empty($vitals['pulse'])): ?> Pulse: <?= $esc($vitals['pulse']) ?> &nbsp;<?php endif; ?>
        <?php if (!empty($vitals['spo2'])): ?> SpO2: <?= $esc($vitals['spo2']) ?>% &nbsp;<?php endif; ?>
        <?php if (!empty($vitals['temperature'])): ?> Temp: <?= $esc($vitals['temperature']) ?> &nbsp;<?php endif; ?>
        <?php if (!empty($vitals['weight'])): ?> Wt: <?= $esc($vitals['weight']) ?> kg<?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if (!empty($rx['chief_complaint']) || !empty($rx['diagnosis']) || !empty($rx['findings'])): ?>
      <div class="strip">
        <?php if (!empty($rx['chief_complaint'])): ?><div><strong>Chief Complaint:</strong> <?= $esc($rx['chief_complaint']) ?></div><?php endif; ?>
        <?php if (!empty($rx['findings'])): ?><div><strong>Clinical Findings:</strong> <?= nl2br($esc($rx['findings'])) ?></div><?php endif; ?>
        <?php if (!empty($rx['diagnosis'])): ?><div><strong>Diagnosis:</strong> <?= $esc($rx['diagnosis']) ?></div><?php endif; ?>
      </div>
    <?php endif; ?>

    <table>
      <thead><tr><th>Medicine (Rx)</th><th>Dosage</th><th>Timing</th><th>Duration</th></tr></thead>
      <tbody>
        <?php if (empty($meds)): ?>
          <tr><td colspan="4" style="text-align:center;color:#64748b;padding:14px;">No oral medicines prescribed.</td></tr>
        <?php else: foreach ($meds as $m): ?>
          <tr>
            <td>
              <strong><?= $esc(strtoupper((string)($m['name'] ?? 'Medicine'))) ?></strong>
              <?php if (!empty($m['composition'])): ?><div style="font-size:8pt;color:#475569;">Comp: <?= $esc($m['composition']) ?></div><?php endif; ?>
              <?php if (!empty($m['note'])): ?><div style="font-size:8pt;color:#7B1828;">Note: <?= $esc($m['note']) ?></div><?php endif; ?>
            </td>
            <td><?= $esc($m['dosage'] ?? '-') ?></td>
            <td><?= $esc($getTiming($m['dosage'] ?? null, $m['when'] ?? ($m['frequency'] ?? null))) ?></td>
            <td><?= $esc($m['duration'] ?? '-') ?><?= !empty($m['quantity']) ? '<br><small>(Qty: ' . $esc($m['quantity']) . ')</small>' : '' ?></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>

    <?php if (!empty($rx['advice'])): ?><div class="strip"><strong>Advice:</strong><br><?= nl2br($esc($rx['advice'])) ?></div><?php endif; ?>
    <?php if (!empty($rx['investigation'])): ?><div class="strip"><strong>Investigations:</strong> <?= $esc($rx['investigation']) ?></div><?php endif; ?>
    <?php if (!empty($rx['followup_date'])): ?><div class="strip"><strong>Next Follow-up:</strong> <?= $esc($formatDate($rx['followup_date'])) ?></div><?php endif; ?>

    <div class="foot">
      <div>
        <strong>Cortex Hospital</strong><br>
        Aarti Chowk, Nagpur Road, Wardha - 442001<br>
        Ph: 07152-255795 | 9373280505
      </div>
      <div class="sig">
        <img src="<?= $esc($doc['sign']) ?>" alt="Signature" />
        <strong><?= $esc($doc['name']) ?></strong>
      </div>
    </div>
  </div>
</body>
</html>
<?php
