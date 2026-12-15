<?php
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/payslip_helper.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header("Location: ../../auth/login.php");
    exit;
}

$db = getDB();
ensurePayrollSchema($db);
$settings = getCompanyPayrollSettings($db);

$currentUserId = (int)$_SESSION['user_id'];
$currentRole = (string)$_SESSION['role'];
$isLivePreview = ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['is_preview']));

if ($isLivePreview) {
    if ($currentRole !== 'management') {
        http_response_code(403);
        die('Access denied.');
    }
    $payMonth = preg_match('/^\d{4}-\d{2}$/', $_POST['pay_month'] ?? '') ? $_POST['pay_month'] : date('Y-m');
    $basicSalary = max(0.0, (float)($_POST['basic_salary'] ?? 0));
    $hraSalary = max(0.0, (float)($_POST['hra_salary'] ?? 0));

    $extraFields = [];
    $efLabels = $_POST['extra_field_label'] ?? [];
    $efVals = $_POST['extra_field_value'] ?? [];
    for ($i = 0; $i < count($efLabels); $i++) {
        $l = trim((string)($efLabels[$i] ?? ''));
        $v = trim((string)($efVals[$i] ?? ''));
        if ($l !== '' || $v !== '') {
            $extraFields[] = ['label' => $l, 'value' => $v];
        }
    }

    $extraEarnings = [];
    $eeLabels = $_POST['extra_earn_label'] ?? [];
    $eeAmts = $_POST['extra_earn_amount'] ?? [];
    $extraEarnSum = 0.0;
    for ($i = 0; $i < count($eeLabels); $i++) {
        $l = trim((string)($eeLabels[$i] ?? ''));
        $a = max(0.0, (float)($eeAmts[$i] ?? 0));
        if ($l !== '' || $a > 0) {
            $extraEarnings[] = ['label' => $l ?: 'Allowance', 'amount' => round($a, 2)];
            $extraEarnSum += $a;
        }
    }
    $grossEarnings = round($basicSalary + $hraSalary + $extraEarnSum, 2);

    $ptDed = max(0.0, (float)($_POST['pt_deduction'] ?? 0));
    $pfDed = max(0.0, (float)($_POST['pf_deduction'] ?? 0));
    $esicDed = max(0.0, (float)($_POST['esic_deduction'] ?? 0));
    $extraDeductions = [];
    $edLabels = $_POST['extra_ded_label'] ?? [];
    $edAmts = $_POST['extra_ded_amount'] ?? [];
    $extraDedSum = 0.0;
    for ($i = 0; $i < count($edLabels); $i++) {
        $l = trim((string)($edLabels[$i] ?? ''));
        $a = max(0.0, (float)($edAmts[$i] ?? 0));
        if ($l !== '' || $a > 0) {
            $extraDeductions[] = ['label' => $l ?: 'Deduction', 'amount' => round($a, 2)];
            $extraDedSum += $a;
        }
    }

    $clDays = max(0.0, (float)($_POST['cl_days'] ?? 0));
    $plDays = max(0.0, (float)($_POST['pl_days'] ?? 0));
    $slDays = max(0.0, (float)($_POST['sl_days'] ?? 0));
    $totalLeaves = round($clDays + $plDays + $slDays, 2);
    $lopVal = trim((string)($_POST['loss_of_pay_days'] ?? '0'));
    $lopFloat = ($lopVal === '' || (float)$lopVal <= 0) ? null : round((float)$lopVal, 2);
    $paidDaysVal = max(0.0, (float)($_POST['paid_days'] ?? 0));
    $monthDaysVal = max(0.0, (float)($_POST['month_days'] ?? date('t', strtotime($payMonth . '-01'))));
    $perDaySalaryVal = max(0.0, (float)($_POST['per_day_salary'] ?? 0));
    if ($perDaySalaryVal <= 0 && $grossEarnings > 0) {
        $perDaySalaryVal = calculatePerDaySalary($grossEarnings, $monthDaysVal, $settings);
    }
    $lopDedVal = isset($_POST['lop_deduction'])
        ? max(0.0, round((float)$_POST['lop_deduction'], 2))
        : (($lopFloat !== null && $lopFloat > 0 && $perDaySalaryVal > 0) ? min($grossEarnings, round($lopFloat * $perDaySalaryVal, 2)) : 0.0);
    $grossDeductions = round($ptDed + $pfDed + $esicDed + $lopDedVal + $extraDedSum, 2);
    $netPayable = round(max(0.0, $grossEarnings - $grossDeductions), 2);

    if ($paidDaysVal <= 0) {
        $basicSalary = 0.0;
        $hraSalary = 0.0;
        $extraEarnings = [];
        $grossEarnings = 0.0;
        $lopDedVal = 0.0;
        $ptDed = 0.0;
        $pfDed = 0.0;
        $esicDed = 0.0;
        $extraDeductions = [];
        $grossDeductions = 0.0;
        $netPayable = 0.0;
    }
    $derivedAtt = deriveAttendanceBreakdownIfMissing(
        $db,
        $payMonth,
        $paidDaysVal,
        $lopFloat,
        max(0.0, (float)($_POST['paid_holidays'] ?? 0)),
        max(0.0, (float)($_POST['present_days'] ?? 0)),
        max(0.0, (float)($_POST['absent_days'] ?? 0)),
        $totalLeaves,
        $settings
    );

    $payslip = [
        'id' => (int)($_POST['payslip_id'] ?? 0),
        'user_id' => (int)($_POST['user_id'] ?? 0),
        'pay_month' => $payMonth,
        'company_name' => trim((string)($_POST['company_name'] ?? $settings['company_name'])) ?: $settings['company_name'],
        'company_address' => trim((string)($_POST['company_address'] ?? $settings['company_address'])),
        'employee_name' => trim((string)($_POST['employee_name'] ?? '')) ?: 'Employee Name',
        'employee_code' => trim((string)($_POST['employee_code'] ?? '')),
        'location' => trim((string)($_POST['location'] ?? '')),
        'designation' => trim((string)($_POST['designation'] ?? '')),
        'department_name' => trim((string)($_POST['department_name'] ?? '')),
        'grade' => trim((string)($_POST['grade'] ?? '')),
        'epf_account' => trim((string)($_POST['epf_account'] ?? '')),
        'uan' => trim((string)($_POST['uan'] ?? '')),
        'bank_account_no' => trim((string)($_POST['bank_account_no'] ?? '')),
        'month_days' => max(0.0, (float)($_POST['month_days'] ?? $derivedAtt['month_days'])),
        'paid_holidays' => $derivedAtt['paid_holidays'],
        'present_days' => $derivedAtt['present_days'],
        'absent_days' => $derivedAtt['absent_days'],
        'leave_days' => $lopFloat,
        'paid_days' => $paidDaysVal,
        'cl_days' => $clDays,
        'pl_days' => $plDays,
        'sl_days' => $slDays,
        'total_leaves' => $totalLeaves,
        'gross_salary' => $grossEarnings,
        'basic_salary' => $basicSalary,
        'hra_salary' => $hraSalary,
        'gross_earnings' => $grossEarnings,
        'pf_deduction' => $pfDed,
        'pt_deduction' => $ptDed,
        'esic_deduction' => $esicDed,
        'per_day_salary' => $perDaySalaryVal,
        'lop_deduction' => $lopDedVal,
        'gross_deductions' => $grossDeductions,
        'net_payable' => $netPayable,
        'net_payable_words' => convertIndianCurrencyToWords($netPayable),
        'received_month_label' => trim((string)($_POST['received_month_label'] ?? formatPayslipReceivedMonth($payMonth))),
        'remarks' => trim((string)($_POST['remarks'] ?? '')),
        'pay_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['pay_date'] ?? '') ? $_POST['pay_date'] : date('Y-m-t', strtotime($payMonth . '-01')),
        'custom_logo_data' => trim((string)($_POST['custom_logo_data'] ?? '')),
        'status' => 'preview',
    ];
} else {
    $payslipId = (int)($_GET['id'] ?? 0);

    if ($payslipId <= 0) {
        http_response_code(400);
        die('Invalid payslip ID.');
    }

    $stmt = $db->prepare("SELECT * FROM payslips WHERE id = ?");
    $stmt->execute([$payslipId]);
    $payslip = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payslip) {
        http_response_code(404);
        die('Payslip not found.');
    }

    // Strict access control: management sees all; employees/HODs only see their own published payslips
    if ($currentRole !== 'management') {
        if ((int)$payslip['user_id'] !== $currentUserId || $payslip['status'] !== 'published') {
            http_response_code(403);
            die('Access denied. You are not authorized to view this payslip.');
        }
    }

    $extraFields = json_decode((string)($payslip['extra_fields_json'] ?? '[]'), true) ?: [];
    $extraEarnings = json_decode((string)($payslip['extra_earnings_json'] ?? '[]'), true) ?: [];
    $extraDeductions = json_decode((string)($payslip['extra_deductions_json'] ?? '[]'), true) ?: [];
}

$monthTitle = formatPayslipMonthTitle($payslip['pay_month']);
$displayMonthYear = date('F Y', strtotime($payslip['pay_month'] . '-01'));
$payDateDisplay = !empty($payslip['pay_date'])
    ? date('d/m/Y', strtotime($payslip['pay_date']))
    : date('d/m/Y', strtotime(date('Y-m-t', strtotime($payslip['pay_month'] . '-01'))));
$pdfUserSlug = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)($payslip['employee_name'] ?? ''))), '_');
if ($pdfUserSlug === '') {
    $pdfUserSlug = 'employee';
}
$pdfMonthSlug = strtolower($monthTitle);
$pdfFilename = "payslip_{$pdfUserSlug}_{$pdfMonthSlug}.pdf";
$autoPrint = !empty($_GET['auto_print']);
$autoDownload = !empty($_GET['download']);

$backUrl = $currentRole === 'management'
    ? 'payslips.php?month=' . urlencode($payslip['pay_month'])
    : ($currentRole === 'hod' ? '../hod/payslips.php' : '../employee/payslips.php');

$logoSrc = getPayslipLogoSrc($payslip['custom_logo_data'] ?? '', $settings['company_logo_data'] ?? null);

$fmtMoney = function ($v): string {
    return '₹' . number_format((float)$v, 2);
};
$fmtDays = function ($v): string {
    $f = (float)$v;
    return fmod($f, 1.0) === 0.0 ? (string)(int)$f : number_format($f, 2);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pathinfo($pdfFilename, PATHINFO_FILENAME)); ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 0;
        }

        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }

        body {
            margin: 0;
            padding: 0;
            background: #1e293b;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            color: #0f172a;
            font-size: 9.5pt;
            line-height: 1.45;
        }

        /* Clean White Preview Toolbar */
        .no-print-bar {
            position: sticky;
            top: 0;
            z-index: 9999;
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            padding: 12px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .preview-heading {
            font-size: 18px;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .draft-pill {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 9px;
            border-radius: 12px;
        }

        .toolbar-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .toolbar-btn {
            border-radius: 6px;
            padding: 8px 16px;
            font-weight: 600;
            font-size: 13.5px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            text-decoration: none;
            font-family: inherit;
            transition: opacity 0.15s, background 0.15s;
        }

        .btn-back {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
        }
        .btn-back:hover { background: #f8fafc; }

        .btn-edit {
            background: #ffffff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
        }
        .btn-edit:hover { background: #eff6ff; }

        .btn-print {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
        }
        .btn-print:hover { background: #f8fafc; }

        .btn-download {
            background: #f04438;
            color: #ffffff;
            border: 1px solid #f04438;
        }
        .btn-download:hover { background: #d92d20; }

        /* Stage wrapper allows horizontal scroll on narrow screens without shrinking A4 frame */
        .sheet-stage {
            width: 100%;
            overflow-x: auto;
            padding: 24px 16px 40px;
        }

        /* Exact A4 Portrait Sheet (210mm x 297mm = 794px x 1122px @ 96DPI) */
        .sheet-wrap {
            width: 794px;
            max-width: 794px;
            min-height: 1116px;
            margin: 0 auto;
            background: #ffffff;
            padding: 24px 26px;
            box-shadow: 0 14px 36px rgba(0, 0, 0, 0.35);
            position: relative;
            display: flex;
            flex-direction: column;
        }

        .sheet-border-box {
            flex: 1;
            display: flex;
            flex-direction: column;
            border: 1.5px solid #94a3b8;
            border-radius: 6px;
            padding: 34px 36px 24px;
            background: #ffffff;
            position: relative;
        }

        .draft-watermark {
            position: absolute;
            top: 43%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-28deg);
            font-size: 62pt;
            font-weight: 800;
            color: rgba(240, 68, 56, 0.10);
            pointer-events: none;
            user-select: none;
            letter-spacing: 8px;
        }

        /* Header */
        .card-top {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: center;
            gap: 20px;
            padding-bottom: 18px;
            border-bottom: 1px solid #e2e8f0;
            margin-bottom: 24px;
        }

        .company-brand {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }

        .company-logo {
            height: 60px;
            width: auto;
            max-width: 220px;
            flex-shrink: 0;
        }

        .company-text {
            min-width: 0;
        }

        .company-name {
            font-size: 19pt;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: 0.2px;
            margin-bottom: 3px;
            overflow-wrap: break-word;
        }

        .company-address {
            font-size: 9.8pt;
            color: #64748b;
            line-height: 1.45;
            overflow-wrap: break-word;
        }

        .month-badge-top {
            text-align: right;
            flex-shrink: 0;
            white-space: nowrap;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .month-badge-top .lbl {
            font-size: 11.5pt;
            line-height: 1.25;
            color: #64748b;
            margin-bottom: 4px;
        }

        .month-badge-top .val {
            font-size: 15pt;
            line-height: 1.15;
            font-weight: 700;
            color: #0f172a;
        }

        /* Top 2-Col: Employee Summary (Left) | Green Net Pay Card (Right) */
        .summary-hero-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.32fr) minmax(0, 1fr);
            gap: 24px;
            align-items: start;
            margin-bottom: 24px;
        }

        .summary-title {
            font-size: 8.4pt;
            font-weight: 700;
            color: #64748b;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            margin-bottom: 10px;
        }

        .emp-summary-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.2pt;
            table-layout: fixed;
        }

        .emp-summary-table td {
            padding: 5px 2px;
            vertical-align: top;
        }

        .emp-summary-table td.lbl {
            width: 38%;
            color: #64748b;
            font-weight: 500;
            white-space: nowrap;
        }

        .emp-summary-table td.colon {
            width: 14px;
            color: #64748b;
            text-align: center;
        }

        .emp-summary-table td.val {
            color: #0f172a;
            font-weight: 500;
            word-break: break-word;
        }

        /* Mint-Green Net Pay Summary Card (Right) */
        .net-card-top {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            overflow: hidden;
            background: #ffffff;
        }

        .net-card-green {
            background: #edf9f0;
            padding: 16px 18px;
            border-bottom: 1px solid #e2e8f0;
        }

        .net-card-green-inner {
            border-left: 3px solid #22c55e;
            padding-left: 12px;
        }

        .net-card-amount {
            font-size: 18pt;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            font-variant-numeric: tabular-nums;
        }

        .net-card-sub {
            font-size: 8.8pt;
            font-weight: 500;
            color: #16a34a;
            margin-top: 3px;
        }

        .net-card-days {
            padding: 12px 18px;
        }

        .net-days-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9pt;
        }

        .net-days-table td {
            padding: 4px 0;
        }

        .net-days-table td.d-lbl {
            color: #64748b;
            width: 58%;
        }

        .net-days-table td.d-col {
            color: #64748b;
            width: 14px;
            text-align: center;
        }

        .net-days-table td.d-val {
            color: #0f172a;
            font-weight: 600;
            text-align: right;
            font-variant-numeric: tabular-nums;
        }

        /* Rounded Income Details Box */
        .income-box {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 18px 20px;
            margin-bottom: 20px;
            background: #ffffff;
        }

        .income-panes {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            gap: 0;
            align-items: stretch;
        }

        .income-pane {
            display: flex;
            flex-direction: column;
            min-width: 0;
        }

        .income-pane-left {
            padding-right: 20px;
        }

        .income-pane-right {
            padding-left: 20px;
            border-left: 1px solid #e2e8f0;
        }

        .pane-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.2pt;
        }

        .pane-table thead th {
            font-size: 8.4pt;
            font-weight: 700;
            color: #0f172a;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding-bottom: 9px;
            border-bottom: 1px dashed #cbd5e1;
            text-align: left;
        }

        .pane-table thead th:last-child {
            text-align: right;
        }

        .pane-table tbody td {
            padding: 9px 0;
            color: #1e293b;
            vertical-align: top;
            word-break: break-word;
        }

        .pane-table tbody td:last-child {
            text-align: right;
            font-weight: 600;
            color: #0f172a;
            white-space: nowrap;
            padding-left: 10px;
            font-variant-numeric: tabular-nums;
        }

        .pane-total-row {
            margin-top: auto;
            padding-top: 11px;
            border-top: 1px dashed #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: 700;
            color: #0f172a;
            font-size: 9.4pt;
            font-variant-numeric: tabular-nums;
        }

        /* Bottom Total Net Payable Bar */
        .net-pay-banner {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            display: flex;
            justify-content: space-between;
            align-items: stretch;
            overflow: hidden;
            margin-bottom: 12px;
        }

        .net-pay-banner-left {
            padding: 14px 18px;
            flex: 1;
            min-width: 0;
        }

        .net-pay-banner-left .title {
            font-size: 9.8pt;
            font-weight: 700;
            color: #0f172a;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .net-pay-banner-left .sub {
            font-size: 8.4pt;
            color: #64748b;
            margin-top: 2px;
        }

        .net-pay-banner-right {
            background: #edf9f0;
            border-left: 1px solid #dcfce7;
            min-width: 170px;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            font-size: 13pt;
            font-weight: 700;
            color: #0f172a;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .words-line {
            text-align: right;
            font-size: 8.8pt;
            color: #475569;
            line-height: 1.5;
            padding-bottom: 14px;
            border-bottom: 1px solid #e2e8f0;
            margin-bottom: 14px;
            word-break: break-word;
        }

        .words-line strong {
            color: #0f172a;
            font-weight: 600;
        }

        .remarks-note {
            font-size: 8.5pt;
            color: #475569;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 9px 12px;
            margin-bottom: 14px;
            word-break: break-word;
        }

        .system-note {
            text-align: center;
            font-size: 8.2pt;
            color: #64748b;
            margin-top: 2px;
            margin-bottom: 16px;
        }

        .payslip-footer {
            margin-top: auto;
            padding-top: 14px;
            border-top: 1px solid #f1f5f9;
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 8.6pt;
            color: #475569;
        }

        .footer-powered {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            color: #64748b;
        }

        .footer-mini-logo {
            height: 20px;
            width: auto;
            max-width: 90px;
            vertical-align: middle;
        }

        .footer-sep {
            color: #cbd5e1;
            font-weight: 400;
        }

        .footer-contact a,
        .footer-highlight {
            color: #2563eb;
            font-weight: 500;
            text-decoration: none;
        }

        /* Ensure html2pdf export container sits flush at (0,0) with exact 100% A4 width */
        .html2pdf__overlay {
            overflow: visible !important;
        }
        .html2pdf__container {
            left: 0 !important;
            right: auto !important;
            margin: 0 !important;
        }
        .html2pdf__container .sheet-wrap {
            width: 100% !important;
            max-width: 100% !important;
            min-height: 295.5mm !important;
            margin: 0 !important;
            box-shadow: none !important;
            border-radius: 0 !important;
        }

        @media print {
            body {
                background: #ffffff;
            }
            .no-print-bar {
                display: none !important;
            }
            .sheet-stage {
                padding: 0;
                overflow: visible;
            }
            .sheet-wrap {
                margin: 0;
                width: 210mm;
                max-width: 210mm;
                min-height: 295mm;
                box-shadow: none;
                padding: 7mm 7mm;
            }
        }
    </style>
</head>
<body>
    <div class="no-print-bar">
        <div class="preview-heading">
            <span>Payslip Preview</span>
            <?php if ($isLivePreview): ?>
                <span class="draft-pill" style="background:#dbeafe; color:#1d4ed8; border-color:#93c5fd;">LIVE PREVIEW</span>
            <?php elseif ($payslip['status'] === 'draft'): ?>
                <span class="draft-pill">DRAFT</span>
            <?php endif; ?>
        </div>
        <div class="toolbar-actions">
            <?php if ($isLivePreview): ?>
                <button type="button" class="toolbar-btn btn-back" id="goBackBtn" onclick="goBackFromPreview()">
                    <i class="fas fa-arrow-left"></i> Go Back
                </button>
            <?php else: ?>
                <a href="<?php echo htmlspecialchars($backUrl); ?>" class="toolbar-btn btn-back" id="goBackBtn"
                   onclick="if (window.parent && window.parent !== window) { event.preventDefault(); goBackFromPreview(); }">
                    <i class="fas fa-arrow-left"></i> Go Back
                </a>
                <?php if ($currentRole === 'management'): ?>
                    <a href="payslip_create.php?id=<?php echo $payslip['id']; ?>" class="toolbar-btn btn-edit" target="_top">
                        <i class="fas fa-pen"></i> Edit
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <button type="button" class="toolbar-btn btn-print" id="printPayslipBtn" onclick="printPayslipDoc()">
                <i class="fas fa-print"></i> Print
            </button>
            <button type="button" class="toolbar-btn btn-download" id="downloadPdfBtn" onclick="downloadPayslipPDF()">
                <i class="fas fa-download"></i> Download
            </button>
        </div>
    </div>

    <div class="sheet-stage">
    <div class="sheet-wrap" id="payslipSheet">
        <div class="sheet-border-box">
        <?php if ($payslip['status'] === 'draft'): ?>
            <div class="draft-watermark">DRAFT</div>
        <?php endif; ?>

        <!-- Header -->
        <div class="card-top">
            <div class="company-brand">
                <?php if ($logoSrc !== ''): ?>
                    <img src="<?php echo $logoSrc; ?>" alt="<?php echo htmlspecialchars($payslip['company_name']); ?>" class="company-logo">
                <?php endif; ?>
            </div>
            <div class="month-badge-top">
                <div class="lbl">Payslip For the Month</div>
                <div class="val"><?php echo htmlspecialchars($displayMonthYear); ?></div>
            </div>
        </div>

        <!-- Employee Summary (Left) + Green Net Pay Card (Right) -->
        <div class="summary-hero-grid">
            <div>
                <div class="summary-title">Employee Summary</div>
                <table class="emp-summary-table">
                    <tr>
                        <td class="lbl">Employee Name</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['employee_name']); ?></td>
                    </tr>
                    <tr>
                        <td class="lbl">Employee ID</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars((string)($payslip['employee_code'] ?: '—')); ?></td>
                    </tr>
                    <?php if (!empty($payslip['company_name'])): ?>
                    <tr>
                        <td class="lbl">Company</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['company_name']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="lbl">Pay Period</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($displayMonthYear); ?></td>
                    </tr>
                    <tr>
                        <td class="lbl">Pay Date</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payDateDisplay); ?></td>
                    </tr>
                    <?php if (!empty($payslip['designation'])): ?>
                    <tr>
                        <td class="lbl">Designation</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['designation']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($payslip['department_name'])): ?>
                    <tr>
                        <td class="lbl">Department</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['department_name']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($payslip['location'])): ?>
                    <tr>
                        <td class="lbl">Location</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['location']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($payslip['uan'])): ?>
                    <tr>
                        <td class="lbl">UAN</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['uan']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if (!empty($payslip['bank_account_no'])): ?>
                    <tr>
                        <td class="lbl">Bank A/C</td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars($payslip['bank_account_no']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($extraFields as $ef): ?>
                    <tr>
                        <td class="lbl"><?php echo htmlspecialchars((string)($ef['label'] ?? '')); ?></td>
                        <td class="colon">:</td>
                        <td class="val"><?php echo htmlspecialchars((string)($ef['value'] ?? '')); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>

            <div class="net-card-top">
                <div class="net-card-green">
                    <div class="net-card-green-inner">
                        <div class="net-card-amount"><?php echo $fmtMoney($payslip['net_payable']); ?></div>
                        <div class="net-card-sub">Total Net Pay</div>
                    </div>
                </div>
                <div class="net-card-days">
                    <table class="net-days-table">
                        <tr>
                            <td class="d-lbl">Paid Days</td>
                            <td class="d-col">:</td>
                            <td class="d-val"><?php echo $fmtDays($payslip['paid_days']); ?></td>
                        </tr>
                        <tr>
                            <td class="d-lbl">Present Days</td>
                            <td class="d-col">:</td>
                            <td class="d-val"><?php echo $fmtDays($payslip['present_days'] ?? 0); ?></td>
                        </tr>
                        <tr>
                            <td class="d-lbl">Absent Days</td>
                            <td class="d-col">:</td>
                            <td class="d-val"><?php echo $fmtDays($payslip['absent_days'] ?? 0); ?></td>
                        </tr>
                        <tr>
                            <td class="d-lbl">LOP Days</td>
                            <td class="d-col">:</td>
                            <td class="d-val"><?php echo $fmtDays($payslip['leave_days'] ?? 0); ?></td>
                        </tr>
                        <?php if ((float)$payslip['paid_holidays'] > 0): ?>
                        <tr>
                            <td class="d-lbl">Paid Holidays</td>
                            <td class="d-col">:</td>
                            <td class="d-val"><?php echo $fmtDays($payslip['paid_holidays']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php $dispLopDed = (float)($payslip['lop_deduction'] ?? 0); ?>
                        <?php if ((float)$payslip['total_leaves'] > 0): ?>
                        <tr>
                            <td class="d-lbl">Leaves (CL/PL/SL)</td>
                            <td class="d-col">:</td>
                            <td class="d-val">
                                <?php echo $fmtDays($payslip['cl_days']); ?> /
                                <?php echo $fmtDays($payslip['pl_days']); ?> /
                                <?php echo $fmtDays($payslip['sl_days']); ?>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- Rounded Earnings & Deductions Box -->
        <div class="income-box">
            <div class="income-panes">
                <div class="income-pane income-pane-left">
                    <table class="pane-table">
                        <thead>
                            <tr>
                                <th>Earnings</th>
                                <th>Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Basic</td>
                                <td><?php echo $fmtMoney($payslip['basic_salary']); ?></td>
                            </tr>
                            <?php if ((float)$payslip['hra_salary'] > 0): ?>
                            <tr>
                                <td>House Rent Allowance</td>
                                <td><?php echo $fmtMoney($payslip['hra_salary']); ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php foreach ($extraEarnings as $ee): ?>
                            <tr>
                                <td><?php echo htmlspecialchars((string)($ee['label'] ?? 'Allowance')); ?></td>
                                <td><?php echo $fmtMoney($ee['amount'] ?? 0); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="pane-total-row">
                        <span>Gross Earnings</span>
                        <span><?php echo $fmtMoney($payslip['gross_earnings']); ?></span>
                    </div>
                </div>

                <div class="income-pane income-pane-right">
                    <table class="pane-table">
                        <thead>
                            <tr>
                                <th>Deductions</th>
                                <th>Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Profession Tax</td>
                                <td><?php echo $fmtMoney($payslip['pt_deduction']); ?></td>
                            </tr>
                            <tr>
                                <td>Provident Fund</td>
                                <td><?php echo $fmtMoney($payslip['pf_deduction']); ?></td>
                            </tr>
                            <?php if ((float)$payslip['esic_deduction'] > 0): ?>
                            <tr>
                                <td>ESIC</td>
                                <td><?php echo $fmtMoney($payslip['esic_deduction']); ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($dispLopDed > 0): ?>
                            <tr>
                                <td>Loss of Pay (LOP)</td>
                                <td><?php echo $fmtMoney($dispLopDed); ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php foreach ($extraDeductions as $ed): ?>
                            <tr>
                                <td><?php echo htmlspecialchars((string)($ed['label'] ?? 'Deduction')); ?></td>
                                <td><?php echo $fmtMoney($ed['amount'] ?? 0); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="pane-total-row">
                        <span>Total Deductions</span>
                        <span><?php echo $fmtMoney($payslip['gross_deductions']); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Total Net Payable Banner -->
        <div class="net-pay-banner">
            <div class="net-pay-banner-left">
                <div class="title">Total Net Payable</div>
                <div class="sub">Gross Earnings - Total Deductions</div>
            </div>
            <div class="net-pay-banner-right"><?php echo $fmtMoney($payslip['net_payable']); ?></div>
        </div>

        <div class="words-line">
            Amount In Words : <strong><?php echo htmlspecialchars($payslip['net_payable_words']); ?></strong>
        </div>

        <?php if (!empty($payslip['remarks'])): ?>
        <div class="remarks-note">
            <strong>Remarks:</strong> <?php echo nl2br(htmlspecialchars((string)$payslip['remarks'])); ?>
        </div>
        <?php endif; ?>

        <div class="system-note">
            -- This is a system-generated document. --
        </div>

        <div class="payslip-footer">
            <?php if ($logoSrc !== ''): ?>
                <span class="footer-powered">
                    <span>Powered by</span>
                    <img src="<?php echo $logoSrc; ?>" alt="Logo" class="footer-mini-logo">
                </span>
                <?php if (!empty($payslip['company_address'])): ?>
                    <span class="footer-sep">|</span>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($payslip['company_address'])): ?>
                <?php
                    $addrSafe = htmlspecialchars((string)$payslip['company_address']);
                    $addrFormatted = preg_replace(
                        '/([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|(?:https?:\/\/|www\.)[^\s<]+)/i',
                        '<span class="footer-highlight">$1</span>',
                        $addrSafe
                    );
                ?>
                <span class="footer-contact"><?php echo $addrFormatted; ?></span>
            <?php endif; ?>
        </div>
        </div>
    </div>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script>
        function goBackFromPreview() {
            if (window.parent && window.parent !== window) {
                window.parent.postMessage({ type: 'vk_close_payslip_preview' }, '*');
                return;
            }
            if (window.opener && !window.opener.closed) {
                window.close();
            }
            if (window.history.length > 1) {
                window.history.back();
                return;
            }
            window.location.href = <?php echo json_encode($isLivePreview ? 'payslip_create.php' : $backUrl); ?>;
        }

        function printPayslipDoc() {
            try {
                window.focus();
                window.print();
            } catch (e) {
                alert('Unable to trigger print automatically. Please press Ctrl+P / Cmd+P.');
            }
        }

        function downloadPayslipPDF() {
            const btn = document.getElementById('downloadPdfBtn');
            const element = document.getElementById('payslipSheet');
            if (typeof html2pdf === 'undefined') {
                alert('PDF download library could not load. Opening Print / Save as PDF instead.');
                printPayslipDoc();
                return;
            }
            const origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
            }
            const origScrollX = window.scrollX || 0;
            const origScrollY = window.scrollY || 0;
            window.scrollTo(0, 0);
            const opt = {
                margin: 0,
                filename: <?php echo json_encode($pdfFilename); ?>,
                image: { type: 'jpeg', quality: 0.98 },
                pagebreak: { mode: ['avoid-all', 'css', 'legacy'] },
                html2canvas: {
                    scale: 2,
                    useCORS: true,
                    backgroundColor: '#ffffff',
                    logging: false,
                    scrollX: 0,
                    scrollY: 0
                },
                jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
            };
            html2pdf().set(opt).from(element).save()
                .then(function() {
                    window.scrollTo(origScrollX, origScrollY);
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = origHtml;
                    }
                })
                .catch(function(err) {
                    window.scrollTo(origScrollX, origScrollY);
                    console.error('PDF export error:', err);
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = origHtml;
                    }
                    alert('Direct PDF download encountered an issue. Opening Print / Save as PDF instead.');
                    printPayslipDoc();
                });
        }

        window.addEventListener('load', function() {
            <?php if ($autoDownload): ?>
                (function waitAndDownload(attempt) {
                    if (typeof html2pdf !== 'undefined' || attempt >= 10) {
                        downloadPayslipPDF();
                    } else {
                        setTimeout(function() { waitAndDownload(attempt + 1); }, 200);
                    }
                })(0);
            <?php elseif ($autoPrint): ?>
                setTimeout(printPayslipDoc, 350);
            <?php endif; ?>
        });
    </script>
</body>
</html>
