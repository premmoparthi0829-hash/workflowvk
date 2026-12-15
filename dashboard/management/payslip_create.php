<?php
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/payslip_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'management') {
    header("Location: ../../auth/login.php");
    exit;
}

$db = getDB();
ensurePayrollSchema($db);

$actorId = (int)$_SESSION['user_id'];
$user_name = $_SESSION['full_name'] ?? 'Management';
$settings = getCompanyPayrollSettings($db);

// AJAX prefill endpoint: returns attendance + salary profile for selected user & month
if (isset($_GET['ajax_prefill'])) {
    header('Content-Type: application/json; charset=utf-8');
    $uid = (int)($_GET['user_id'] ?? 0);
    $m = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
    if ($uid <= 0) {
        echo json_encode(['ok' => false, 'message' => 'Select an employee']);
        exit;
    }
    $profile = getOrPrefillPayrollProfile($db, $uid);
    if (!$profile) {
        echo json_encode(['ok' => false, 'message' => 'Employee not found']);
        exit;
    }
    $att = calculateMonthlyAttendanceForUser($db, $uid, $m, $settings);
    $amt = calculatePayslipAmounts($profile, $att, $settings);

    echo json_encode([
        'ok' => true,
        'profile' => $profile,
        'attendance' => $att,
        'amounts' => $amt,
        'pay_date' => date('Y-m-t', strtotime($m . '-01')),
    ]);
    exit;
}

// Handle Form Save & Generate
$errorMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_generated_payslip') {
    try {
        $payslipId = (int)($_POST['payslip_id'] ?? 0);
        $userId = (int)($_POST['user_id'] ?? 0);
        $payMonth = trim((string)($_POST['pay_month'] ?? date('Y-m')));
        if (!preg_match('/^\d{4}-\d{2}$/', $payMonth)) {
            $payMonth = date('Y-m');
        }
        $empName = trim((string)($_POST['employee_name'] ?? ''));
        if ($empName === '') {
            throw new RuntimeException('Employee Name is required.');
        }
        $dbUserId = null;
        if ($userId > 0) {
            $dbUserId = $userId;
        } else {
            $matchStmt = $db->prepare("SELECT id FROM users WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) LIMIT 1");
            $matchStmt->execute([$empName]);
            $matchedId = $matchStmt->fetchColumn();
            if ($matchedId) {
                $dbUserId = (int)$matchedId;
            }
        }
        $companyName = trim((string)($_POST['company_name'] ?? $settings['company_name']));
        $fullAddress = trim((string)($_POST['company_address'] ?? $settings['company_address']));
        $empCode = trim((string)($_POST['employee_code'] ?? ''));
        $paidDays = max(0.0, (float)($_POST['paid_days'] ?? 0));
        $lopDays = trim((string)($_POST['loss_of_pay_days'] ?? '0'));
        $leaveDaysVal = ($lopDays === '' || (float)$lopDays <= 0) ? null : round((float)$lopDays, 2);
        $payDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['pay_date'] ?? '') ? $_POST['pay_date'] : date('Y-m-t', strtotime($payMonth . '-01'));

        $monthDays = max(0.0, (float)($_POST['month_days'] ?? date('t', strtotime($payMonth . '-01'))));
        $paidHolidays = max(0.0, (float)($_POST['paid_holidays'] ?? 0));
        $presentDays = max(0.0, (float)($_POST['present_days'] ?? 0));
        $absentDays = max(0.0, (float)($_POST['absent_days'] ?? 0));
        $clDays = max(0.0, (float)($_POST['cl_days'] ?? 0));
        $plDays = max(0.0, (float)($_POST['pl_days'] ?? 0));
        $slDays = max(0.0, (float)($_POST['sl_days'] ?? 0));
        $totalLeaves = round($clDays + $plDays + $slDays, 2);

        $derivedAtt = deriveAttendanceBreakdownIfMissing(
            $db, $payMonth, $paidDays, $leaveDaysVal, $paidHolidays, $presentDays, $absentDays, $totalLeaves, $settings
        );
        $monthDays = max($monthDays, $derivedAtt['month_days']);
        $paidHolidays = $derivedAtt['paid_holidays'];
        $presentDays = $derivedAtt['present_days'];
        $absentDays = $derivedAtt['absent_days'];

        $designation = trim((string)($_POST['designation'] ?? ''));
        $departmentName = trim((string)($_POST['department_name'] ?? ''));
        $location = trim((string)($_POST['location'] ?? ''));
        $grade = trim((string)($_POST['grade'] ?? ''));
        $epfAcc = trim((string)($_POST['epf_account'] ?? ''));
        $uan = trim((string)($_POST['uan'] ?? ''));
        $bankAcc = trim((string)($_POST['bank_account_no'] ?? ''));

        // Extra summary fields
        $extraLabels = $_POST['extra_field_label'] ?? [];
        $extraValues = $_POST['extra_field_value'] ?? [];
        $extraFields = [];
        for ($i = 0; $i < count($extraLabels); $i++) {
            $lbl = trim((string)($extraLabels[$i] ?? ''));
            $val = trim((string)($extraValues[$i] ?? ''));
            if ($lbl !== '' || $val !== '') {
                $extraFields[] = ['label' => $lbl, 'value' => $val];
            }
        }

        // Core Earnings + Extra Earnings
        $basicSalary = max(0.0, (float)($_POST['basic_salary'] ?? 0));
        $hraSalary = max(0.0, (float)($_POST['hra_salary'] ?? 0));
        $extraEarnLabels = $_POST['extra_earn_label'] ?? [];
        $extraEarnAmts = $_POST['extra_earn_amount'] ?? [];
        $extraEarnings = [];
        $extraEarnSum = 0.0;
        for ($i = 0; $i < count($extraEarnLabels); $i++) {
            $lbl = trim((string)($extraEarnLabels[$i] ?? ''));
            $amt = max(0.0, (float)($extraEarnAmts[$i] ?? 0));
            if ($lbl !== '' || $amt > 0) {
                $extraEarnings[] = ['label' => $lbl ?: 'Allowance', 'amount' => round($amt, 2)];
                $extraEarnSum += $amt;
            }
        }
        $grossEarnings = round($basicSalary + $hraSalary + $extraEarnSum, 2);
        $grossSalary = $grossEarnings;
        $perDaySalary = calculatePerDaySalary($grossEarnings, $monthDays, $settings);

        // Core Deductions + Auto/Posted LOP Deduction + Extra Deductions
        $ptDeduction = max(0.0, (float)($_POST['pt_deduction'] ?? 0));
        $pfDeduction = max(0.0, (float)($_POST['pf_deduction'] ?? 0));
        $esicDeduction = max(0.0, (float)($_POST['esic_deduction'] ?? 0));
        $lopDedPosted = isset($_POST['lop_deduction']) ? max(0.0, (float)$_POST['lop_deduction']) : null;
        $lopDeduction = $lopDedPosted !== null
            ? round($lopDedPosted, 2)
            : (($leaveDaysVal > 0 && $perDaySalary > 0) ? min($grossEarnings, round($leaveDaysVal * $perDaySalary, 2)) : 0.0);
        $extraDedLabels = $_POST['extra_ded_label'] ?? [];
        $extraDedAmts = $_POST['extra_ded_amount'] ?? [];
        $extraDeductions = [];
        $extraDedSum = 0.0;
        for ($i = 0; $i < count($extraDedLabels); $i++) {
            $lbl = trim((string)($extraDedLabels[$i] ?? ''));
            $amt = max(0.0, (float)($extraDedAmts[$i] ?? 0));
            if ($lbl !== '' || $amt > 0) {
                $extraDeductions[] = ['label' => $lbl ?: 'Deduction', 'amount' => round($amt, 2)];
                $extraDedSum += $amt;
            }
        }
        $grossDeductions = round($ptDeduction + $pfDeduction + $esicDeduction + $lopDeduction + $extraDedSum, 2);

        if ($paidDays <= 0) {
            $basicSalary = 0.0;
            $hraSalary = 0.0;
            $extraEarnings = [];
            $grossEarnings = 0.0;
            $grossSalary = 0.0;
            $lopDeduction = 0.0;
            $ptDeduction = 0.0;
            $pfDeduction = 0.0;
            $esicDeduction = 0.0;
            $extraDeductions = [];
            $grossDeductions = 0.0;
            $netPayable = 0.0;
        } else {
            $netPayable = round(max(0.0, $grossEarnings - $grossDeductions), 2);
        }
        $netPayableWords = convertIndianCurrencyToWords($netPayable);
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $receivedLabel = trim((string)($_POST['received_month_label'] ?? formatPayslipReceivedMonth($payMonth)));
        $status = (($_POST['publish_now'] ?? '') === '1') ? 'published' : 'draft';

        // Optional uploaded logo (data URL <= 1.4MB)
        $customLogoData = trim((string)($_POST['custom_logo_data'] ?? ''));
        if ($customLogoData !== '' && strpos($customLogoData, 'data:image/') !== 0) {
            $customLogoData = '';
        }

        // Upsert by (user_id, pay_month) or payslip_id
        if ($payslipId > 0) {
            $stmt = $db->prepare("UPDATE payslips SET
                user_id = ?, pay_month = ?, company_name = ?, company_address = ?,
                employee_name = ?, employee_code = ?, location = ?, designation = ?, department_name = ?,
                grade = ?, epf_account = ?, uan = ?, bank_account_no = ?,
                month_days = ?, paid_holidays = ?, present_days = ?, absent_days = ?, leave_days = ?, paid_days = ?,
                cl_days = ?, pl_days = ?, sl_days = ?, total_leaves = ?,
                gross_salary = ?, basic_salary = ?, hra_salary = ?, gross_earnings = ?,
                pf_deduction = ?, pt_deduction = ?, esic_deduction = ?, per_day_salary = ?, lop_deduction = ?, gross_deductions = ?,
                net_payable = ?, net_payable_words = ?, received_month_label = ?, remarks = ?,
                pay_date = ?, extra_fields_json = ?, extra_earnings_json = ?, extra_deductions_json = ?,
                custom_logo_data = NULLIF(?, ''),
                status = ?,
                published_by = CASE WHEN ? = 'published' THEN ? ELSE NULL END,
                published_at = CASE WHEN ? = 'published' THEN COALESCE(published_at, NOW()) ELSE NULL END
                WHERE id = ?");
            $stmt->execute([
                $dbUserId, $payMonth, $companyName, $fullAddress,
                $empName, $empCode, $location, $designation, $departmentName,
                $grade, $epfAcc, $uan, $bankAcc,
                $monthDays, $paidHolidays, $presentDays, $absentDays, $leaveDaysVal, $paidDays,
                $clDays, $plDays, $slDays, $totalLeaves,
                $grossSalary, $basicSalary, $hraSalary, $grossEarnings,
                $pfDeduction, $ptDeduction, $esicDeduction, $perDaySalary, $lopDeduction, $grossDeductions,
                $netPayable, $netPayableWords, $receivedLabel, $remarks,
                $payDate,
                json_encode($extraFields), json_encode($extraEarnings), json_encode($extraDeductions),
                $customLogoData,
                $status, $status, $actorId, $status,
                $payslipId
            ]);
            $savedId = $payslipId;
        } elseif ($dbUserId !== null) {
            $stmt = $db->prepare("INSERT INTO payslips (
                user_id, pay_month, company_name, company_address,
                employee_name, employee_code, location, designation, department_name,
                grade, epf_account, uan, bank_account_no,
                month_days, paid_holidays, present_days, absent_days, leave_days, paid_days,
                cl_days, pl_days, sl_days, total_leaves,
                gross_salary, basic_salary, hra_salary, gross_earnings,
                pf_deduction, pt_deduction, esic_deduction, per_day_salary, lop_deduction, gross_deductions,
                net_payable, net_payable_words, received_month_label, remarks,
                pay_date, extra_fields_json, extra_earnings_json, extra_deductions_json, custom_logo_data,
                status, generated_by, published_by, published_at
            ) VALUES (
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, NULLIF(?, ''),
                ?, ?, ?, CASE WHEN ? = 'published' THEN NOW() ELSE NULL END
            ) ON DUPLICATE KEY UPDATE
                company_name = VALUES(company_name),
                company_address = VALUES(company_address),
                employee_name = VALUES(employee_name),
                employee_code = VALUES(employee_code),
                location = VALUES(location),
                designation = VALUES(designation),
                department_name = VALUES(department_name),
                grade = VALUES(grade),
                epf_account = VALUES(epf_account),
                uan = VALUES(uan),
                bank_account_no = VALUES(bank_account_no),
                month_days = VALUES(month_days),
                paid_holidays = VALUES(paid_holidays),
                present_days = VALUES(present_days),
                absent_days = VALUES(absent_days),
                leave_days = VALUES(leave_days),
                paid_days = VALUES(paid_days),
                cl_days = VALUES(cl_days),
                pl_days = VALUES(pl_days),
                sl_days = VALUES(sl_days),
                total_leaves = VALUES(total_leaves),
                gross_salary = VALUES(gross_salary),
                basic_salary = VALUES(basic_salary),
                hra_salary = VALUES(hra_salary),
                gross_earnings = VALUES(gross_earnings),
                pf_deduction = VALUES(pf_deduction),
                pt_deduction = VALUES(pt_deduction),
                esic_deduction = VALUES(esic_deduction),
                per_day_salary = VALUES(per_day_salary),
                lop_deduction = VALUES(lop_deduction),
                gross_deductions = VALUES(gross_deductions),
                net_payable = VALUES(net_payable),
                net_payable_words = VALUES(net_payable_words),
                received_month_label = VALUES(received_month_label),
                remarks = VALUES(remarks),
                pay_date = VALUES(pay_date),
                extra_fields_json = VALUES(extra_fields_json),
                extra_earnings_json = VALUES(extra_earnings_json),
                extra_deductions_json = VALUES(extra_deductions_json),
                custom_logo_data = COALESCE(VALUES(custom_logo_data), custom_logo_data),
                status = VALUES(status),
                published_by = VALUES(published_by),
                published_at = CASE WHEN VALUES(status) = 'published' THEN COALESCE(published_at, NOW()) ELSE NULL END");
            $stmt->execute([
                $dbUserId, $payMonth, $companyName, $fullAddress,
                $empName, $empCode, $location, $designation, $departmentName,
                $grade, $epfAcc, $uan, $bankAcc,
                $monthDays, $paidHolidays, $presentDays, $absentDays, $leaveDaysVal, $paidDays,
                $clDays, $plDays, $slDays, $totalLeaves,
                $grossSalary, $basicSalary, $hraSalary, $grossEarnings,
                $pfDeduction, $ptDeduction, $esicDeduction, $perDaySalary, $lopDeduction, $grossDeductions,
                $netPayable, $netPayableWords, $receivedLabel, $remarks,
                $payDate,
                json_encode($extraFields), json_encode($extraEarnings), json_encode($extraDeductions),
                $customLogoData,
                $status, $actorId, $status === 'published' ? $actorId : null, $status
            ]);
            $idStmt = $db->prepare("SELECT id FROM payslips WHERE user_id = ? AND pay_month = ?");
            $idStmt->execute([$dbUserId, $payMonth]);
            $savedId = (int)$idStmt->fetchColumn();
        } else {
            // Standalone manual payslip (no linked user account)
            $stmt = $db->prepare("INSERT INTO payslips (
                user_id, pay_month, company_name, company_address,
                employee_name, employee_code, location, designation, department_name,
                grade, epf_account, uan, bank_account_no,
                month_days, paid_holidays, present_days, absent_days, leave_days, paid_days,
                cl_days, pl_days, sl_days, total_leaves,
                gross_salary, basic_salary, hra_salary, gross_earnings,
                pf_deduction, pt_deduction, esic_deduction, per_day_salary, lop_deduction, gross_deductions,
                net_payable, net_payable_words, received_month_label, remarks,
                pay_date, extra_fields_json, extra_earnings_json, extra_deductions_json, custom_logo_data,
                status, generated_by, published_by, published_at
            ) VALUES (
                NULL, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, NULLIF(?, ''),
                ?, ?, ?, CASE WHEN ? = 'published' THEN NOW() ELSE NULL END
            )");
            $stmt->execute([
                $payMonth, $companyName, $fullAddress,
                $empName, $empCode, $location, $designation, $departmentName,
                $grade, $epfAcc, $uan, $bankAcc,
                $monthDays, $paidHolidays, $presentDays, $absentDays, $leaveDaysVal, $paidDays,
                $clDays, $plDays, $slDays, $totalLeaves,
                $grossSalary, $basicSalary, $hraSalary, $grossEarnings,
                $pfDeduction, $ptDeduction, $esicDeduction, $perDaySalary, $lopDeduction, $grossDeductions,
                $netPayable, $netPayableWords, $receivedLabel, $remarks,
                $payDate,
                json_encode($extraFields), json_encode($extraEarnings), json_encode($extraDeductions),
                $customLogoData,
                $status, $actorId, $status === 'published' ? $actorId : null, $status
            ]);
            $savedId = (int)$db->lastInsertId();
        }

        $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => "Payslip saved ({$status}) for {$empName} ({$payMonth})."];
        header("Location: payslip_pdf.php?id=" . $savedId);
        exit;
    } catch (Throwable $e) {
        $errorMsg = $e->getMessage();
    }
}

// Load employees for selector
$employees = $db->query("
    SELECT u.id, u.full_name, u.username, u.role, d.name AS department_name
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE u.is_active = 1 AND u.role IN ('employee', 'hod')
    ORDER BY u.full_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Edit existing payslip if ?id=... is provided, or prefill if ?user_id=...&month=...
$editId = (int)($_GET['id'] ?? 0);
$editingPayslip = null;
if ($editId > 0) {
    $psStmt = $db->prepare("SELECT * FROM payslips WHERE id = ?");
    $psStmt->execute([$editId]);
    $editingPayslip = $psStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$initMonth = $editingPayslip['pay_month'] ?? ($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $initMonth)) {
    $initMonth = date('Y-m');
}
$initUserId = (int)($editingPayslip['user_id'] ?? ($_GET['user_id'] ?? 0));

if ($editingPayslip) {
    $form = $editingPayslip;
    $form['basic_salary'] = round((float)$form['basic_salary'] + (float)$form['hra_salary'], 2);
    $form['hra_salary'] = 0.00;
    $form['per_day_salary'] = (float)($editingPayslip['per_day_salary'] ?? 0);
    $form['lop_deduction'] = (float)($editingPayslip['lop_deduction'] ?? 0);
    $extraFields = json_decode((string)($editingPayslip['extra_fields_json'] ?? '[]'), true) ?: [];
    $extraEarnings = json_decode((string)($editingPayslip['extra_earnings_json'] ?? '[]'), true) ?: [];
    $extraDeductions = json_decode((string)($editingPayslip['extra_deductions_json'] ?? '[]'), true) ?: [];
} else {
    $prefillProfile = $initUserId > 0 ? getOrPrefillPayrollProfile($db, $initUserId) : null;
    $prefillAtt = $initUserId > 0 ? calculateMonthlyAttendanceForUser($db, $initUserId, $initMonth, $settings) : [
        'month_days' => (float)date('t', strtotime($initMonth . '-01')),
        'paid_holidays' => 0,
        'present_days' => 0,
        'absent_days' => 0,
        'leave_days' => null,
        'paid_days' => (float)date('t', strtotime($initMonth . '-01')),
        'cl_days' => 0, 'pl_days' => 0, 'sl_days' => 0, 'total_leaves' => 0,
    ];
    $prefillAmt = $prefillProfile ? calculatePayslipAmounts($prefillProfile, $prefillAtt, $settings) : [
        'basic_salary' => 0, 'hra_salary' => 0, 'per_day_salary' => 0, 'lop_deduction' => 0, 'pf_deduction' => 0, 'pt_deduction' => 0, 'esic_deduction' => 0,
    ];
    $form = [
        'id' => 0,
        'user_id' => $initUserId,
        'pay_month' => $initMonth,
        'company_name' => $settings['company_name'],
        'company_address' => $settings['company_address'],
        'employee_name' => $prefillProfile['full_name'] ?? '',
        'employee_code' => $prefillProfile['employee_code'] ?? '',
        'designation' => $prefillProfile['designation'] ?? '',
        'department_name' => $prefillProfile['department_name'] ?? '',
        'location' => $prefillProfile['location'] ?? '',
        'grade' => $prefillProfile['grade'] ?? '',
        'epf_account' => $prefillProfile['epf_account'] ?? '',
        'uan' => $prefillProfile['uan'] ?? '',
        'bank_account_no' => $prefillProfile['bank_account_no'] ?? '',
        'month_days' => $prefillAtt['month_days'],
        'paid_holidays' => $prefillAtt['paid_holidays'],
        'present_days' => $prefillAtt['present_days'] ?? 0,
        'absent_days' => $prefillAtt['absent_days'] ?? 0,
        'leave_days' => $prefillAtt['leave_days'],
        'paid_days' => $prefillAtt['paid_days'],
        'cl_days' => $prefillAtt['cl_days'],
        'pl_days' => $prefillAtt['pl_days'],
        'sl_days' => $prefillAtt['sl_days'],
        'basic_salary' => round((float)$prefillAmt['basic_salary'] + (float)$prefillAmt['hra_salary'], 2),
        'hra_salary' => 0.00,
        'per_day_salary' => $prefillAmt['per_day_salary'] ?? 0,
        'lop_deduction' => $prefillAmt['lop_deduction'] ?? 0,
        'pf_deduction' => $prefillAmt['pf_deduction'],
        'pt_deduction' => $prefillAmt['pt_deduction'],
        'esic_deduction' => $prefillAmt['esic_deduction'],
        'pay_date' => date('Y-m-t', strtotime($initMonth . '-01')),
        'remarks' => $settings['default_remarks'] ?? '',
        'received_month_label' => formatPayslipReceivedMonth($initMonth),
        'status' => 'published',
        'custom_logo_data' => '',
    ];
    $extraFields = [];
    $extraEarnings = [];
    $extraDeductions = [];
}

$logoSrc = getPayslipLogoSrc($form['custom_logo_data'] ?? '', $settings['company_logo_data'] ?? null);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $editId ? 'Edit' : 'Create'; ?> Payslip - <?php echo htmlspecialchars($form['company_name']); ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="../../assets/css/style.css" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            background: #f8fafc;
            color: #1e293b;
        }

        /* Sub-toolbar inside main content (Clean High-Contrast Light Bar) */
        .top-nav {
            background: #ffffff;
            color: #0f172a;
            border-bottom: 1px solid #e2e8f0;
            padding: 12px 24px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .top-nav a.back-pill {
            color: #0f172a;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 7px 14px;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .top-nav a.back-pill:hover { background: #f1f5f9; color: #0f172a; }
        .emp-selector-bar {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .emp-selector-bar select,
        .emp-selector-bar input[type="month"] {
            background: #f8fafc;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 7px 12px;
            font-size: 14px;
            font-weight: 500;
            font-family: inherit;
            color-scheme: light;
        }
        .emp-selector-bar select:focus,
        .emp-selector-bar input[type="month"]:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
            background: #ffffff;
        }
        .btn-autofill {
            background: #2563eb;
            color: #fff;
            border: none;
            border-radius: 6px;
            padding: 8px 16px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-autofill:hover { background: #1d4ed8; }

        /* Compact Peach Hero Banner */
        .hero-band {
            background: #fdf1ea;
            padding: 14px 24px 38px;
            text-align: center;
        }
        .hero-title {
            color: #e03e36;
            font-size: 22px;
            font-weight: 700;
            margin: 0 0 2px;
            letter-spacing: -0.3px;
        }
        .hero-subtitle {
            color: #475569;
            font-size: 12.5px;
            max-width: 680px;
            margin: 0 auto;
            line-height: 1.4;
        }

        /* Full-Width Edge-to-Edge Payslip Card */
        .generator-container {
            width: 100%;
            max-width: 100%;
            margin: -22px 0 32px;
            padding: 0 20px;
        }
        .payslip-card {
            width: 100%;
            background: #ffffff;
            border-radius: 12px;
            padding: 34px 44px;
            box-shadow: 0 10px 35px rgba(15, 23, 42, 0.08);
            border: 1px solid #e2e8f0;
        }

        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
            padding: 10px 14px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 13px;
        }

        /* Card Top Header: Logo + Company Details | Payslip Month */
        .card-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 24px;
            padding-bottom: 20px;
            border-bottom: 1px solid #f1f5f9;
            margin-bottom: 22px;
        }
        .logo-upload-wrap {
            display: flex;
            align-items: center;
            gap: 18px;
            flex: 1;
        }
        .logo-box {
            width: 100px;
            height: 76px;
            flex-shrink: 0;
            border: 1.5px dashed #cbd5e1;
            border-radius: 8px;
            background: #f8fafc;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            overflow: hidden;
            position: relative;
        }
        .logo-box img {
            max-width: 94%;
            max-height: 70px;
            object-fit: contain;
        }
        .month-badge-top {
            text-align: right;
            flex-shrink: 0;
            position: relative;
        }
        .month-badge-top .lbl {
            font-size: 13.5px;
            color: #64748b;
            margin-bottom: 6px;
        }
        .month-picker-trigger {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            background: transparent;
            border: none;
            border-bottom: 1.5px dashed #cbd5e1;
            padding: 3px 4px 5px;
            font-size: 22px;
            font-weight: 600;
            color: #0f172a;
            cursor: pointer;
            font-family: inherit;
            transition: border-color 0.15s;
        }
        .month-picker-trigger:hover,
        .month-picker-trigger.open {
            border-bottom-color: #3b82f6;
        }
        .month-picker-trigger i {
            color: #64748b;
            font-size: 19px;
        }

        /* Custom Month Picker Popover (matching screenshot) */
        .month-popover {
            position: absolute;
            right: 0;
            top: calc(100% + 10px);
            width: 268px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.14);
            padding: 14px 14px 16px;
            z-index: 2000;
            display: none;
            text-align: center;
        }
        .month-popover.show {
            display: block;
        }
        .month-popover::before {
            content: '';
            position: absolute;
            top: -7px;
            right: 48px;
            width: 12px;
            height: 12px;
            background: #ffffff;
            border-left: 1px solid #cbd5e1;
            border-top: 1px solid #cbd5e1;
            transform: rotate(45deg);
        }
        .mp-year-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
            padding: 0 6px;
        }
        .mp-year-btn {
            background: none;
            border: none;
            color: #334155;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            padding: 4px 10px;
            border-radius: 6px;
        }
        .mp-year-btn:hover { background: #f1f5f9; }
        .mp-year-lbl {
            font-size: 16px;
            font-weight: 700;
            color: #1e293b;
        }
        .mp-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px 6px;
        }
        .mp-month-btn {
            background: transparent;
            border: none;
            border-radius: 6px;
            padding: 10px 4px;
            font-size: 14px;
            font-weight: 500;
            color: #334155;
            cursor: pointer;
            font-family: inherit;
            transition: background 0.12s, color 0.12s;
        }
        .mp-month-btn:hover {
            background: #eff6ff;
            color: #1d4ed8;
        }
        .mp-month-btn.active {
            background: #1d6fb8;
            color: #ffffff;
            font-weight: 600;
        }

        /* Company Name & Address inside Header */
        .company-inputs {
            flex: 1;
            max-width: 680px;
            margin-bottom: 0;
        }
        .line-input {
            width: 100%;
            border: none;
            border-bottom: 1px dashed #e2e8f0;
            padding: 8px 8px;
            font-size: 15.5px;
            font-family: inherit;
            color: #0f172a;
            outline: none;
            border-radius: 4px 4px 0 0;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .line-input:focus {
            border-bottom: 1.5px solid #3b82f6;
            box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.12);
        }
        .line-input.company-name-inp {
            font-size: 20px;
            font-weight: 700;
            color: #0f172a;
        }

        /* Section Titles */
        .section-heading {
            font-size: 17.5px;
            font-weight: 700;
            color: #0f172a;
            padding-bottom: 9px;
            border-bottom: 1px solid #f1f5f9;
            margin: 26px 0 18px;
        }
        .section-heading .req { color: #ef4444; }

        /* Employee Pay Summary 2-Col Grid */
        .summary-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px 48px;
        }
        .summary-field {
            display: grid;
            grid-template-columns: 170px 16px 1fr;
            align-items: center;
            font-size: 15px;
        }
        .summary-field .f-lbl {
            color: #475569;
            font-weight: 500;
        }
        .summary-field .f-colon {
            color: #94a3b8;
            text-align: center;
        }
        .summary-field input {
            width: 100%;
            border: none;
            border-bottom: 1px dashed #cbd5e1;
            padding: 7px 6px;
            font-size: 15.5px;
            font-family: inherit;
            color: #0f172a;
            font-weight: 500;
            outline: none;
        }
        .summary-field input:focus {
            border-bottom: 1.5px solid #3b82f6;
        }

        .extra-summary-row {
            display: grid;
            grid-template-columns: 170px 16px 1fr 26px;
            align-items: center;
            font-size: 15px;
            gap: 2px;
        }
        .extra-summary-row input {
            width: 100%;
            border: none;
            border-bottom: 1px dashed #cbd5e1;
            padding: 7px 6px;
            font-size: 15.5px;
            font-family: inherit;
            color: #0f172a;
            outline: none;
        }
        .extra-summary-row input.lbl-inp { color: #475569; font-weight: 500; }

        .add-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #3b82f6;
            font-size: 14px;
            font-weight: 600;
            background: none;
            border: none;
            padding: 8px 0;
            cursor: pointer;
            margin-top: 8px;
            font-family: inherit;
        }
        .add-link:hover { color: #1d4ed8; text-decoration: underline; }

        .btn-remove-row {
            background: none;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            font-size: 13px;
            padding: 2px 4px;
        }
        .btn-remove-row:hover { color: #ef4444; }

        /* Income Details Rounded 2-Pane Table */
        .income-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 18px;
        }
        .income-panes {
            display: grid;
            grid-template-columns: 1fr 1fr;
        }
        .income-pane {
            display: flex;
            flex-direction: column;
        }
        .income-pane:first-child {
            border-right: 1px solid #e2e8f0;
        }
        .pane-hdr {
            display: flex;
            justify-content: space-between;
            padding: 12px 20px;
            font-size: 15px;
            font-weight: 600;
            color: #334155;
            border-bottom: 1px solid #f1f5f9;
        }
        .pane-body {
            padding: 10px 20px 12px;
            flex: 1;
        }
        .income-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 9px 0;
            font-size: 15px;
        }
        .income-row .item-lbl {
            color: #1e293b;
            flex: 1;
        }
        .income-row input.item-lbl-inp {
            border: none;
            border-bottom: 1px dashed #cbd5e1;
            padding: 4px 2px;
            font-size: 15px;
            font-family: inherit;
            color: #1e293b;
            width: 55%;
            outline: none;
        }
        .income-row input.amt-inp {
            width: 130px;
            text-align: right;
            border: none;
            border-bottom: 1px dashed #cbd5e1;
            padding: 5px 2px;
            font-size: 16px;
            font-weight: 600;
            font-family: inherit;
            color: #0f172a;
            outline: none;
        }
        .income-row input.amt-inp:focus { border-bottom: 1.5px solid #3b82f6; }
        .pane-footer {
            background: #f4f6f9;
            padding: 13px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 15.5px;
            font-weight: 700;
            color: #0f172a;
            border-top: 1px solid #e2e8f0;
        }

        /* Total Net Payable Banner */
        .net-pay-card {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            display: flex;
            justify-content: space-between;
            align-items: stretch;
            overflow: hidden;
            margin-bottom: 10px;
        }
        .net-pay-left {
            padding: 18px 22px;
        }
        .net-pay-left .title {
            font-size: 16.5px;
            font-weight: 600;
            color: #0f172a;
        }
        .net-pay-left .sub {
            font-size: 13.5px;
            color: #64748b;
            margin-top: 2px;
        }
        .net-pay-right {
            background: #f4f6f9;
            min-width: 260px;
            padding: 18px 24px;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            font-size: 24px;
            font-weight: 700;
            color: #0f172a;
        }
        .words-line {
            text-align: right;
            font-size: 14px;
            color: #475569;
            padding-bottom: 18px;
            border-bottom: 1px solid #f1f5f9;
            margin-bottom: 20px;
        }

        /* Optional HR Options Row */
        .hr-options-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin-bottom: 24px;
            font-size: 14.5px;
        }
        .hr-options-row .remarks-wrap {
            flex: 1;
            min-width: 240px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .hr-options-row input[type="text"] {
            flex: 1;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 9px 12px;
            font-size: 14.5px;
            font-family: inherit;
        }
        .publish-toggle {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #166534;
            padding: 9px 14px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }

        /* Bottom Buttons */
        .action-buttons {
            display: flex;
            justify-content: center;
            gap: 14px;
        }
        .btn-generate {
            background: #f04438;
            color: #ffffff;
            border: none;
            border-radius: 6px;
            padding: 12px 32px;
            font-size: 15.5px;
            font-weight: 600;
            cursor: pointer;
            font-family: inherit;
            box-shadow: 0 3px 10px rgba(240, 68, 56, 0.25);
        }
        .btn-generate:hover { background: #d92d20; }
        .btn-preview {
            background: #0f172a;
            color: #ffffff;
            border: none;
            border-radius: 6px;
            padding: 12px 28px;
            font-size: 15.5px;
            font-weight: 600;
            cursor: pointer;
            font-family: inherit;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .btn-preview:hover { background: #1e293b; }
        .btn-reset {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 12px 26px;
            font-size: 15.5px;
            font-weight: 600;
            cursor: pointer;
            font-family: inherit;
        }
        .btn-reset:hover { background: #f8fafc; }

        @media (max-width: 720px) {
            .payslip-card { padding: 22px 18px; }
            .card-top { flex-direction: column; }
            .month-badge-top { text-align: left; }
            .summary-grid, .income-panes { grid-template-columns: 1fr; }
            .income-pane:first-child { border-right: none; border-bottom: 1px solid #e2e8f0; }
            .net-pay-card { flex-direction: column; }
            .net-pay-right { justify-content: flex-start; }
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-light bg-primary sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand text-white" href="index.php">
                <i class="fas fa-tasks"></i> <?php echo APP_NAME; ?>
            </a>
            <div class="d-flex align-items-center text-white">
                <i class="fas fa-user-circle me-2"></i>
                <?php echo htmlspecialchars($user_name); ?> (Management)
                <a href="../../auth/logout.php" class="btn btn-outline-light btn-sm ms-3">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <div class="container-fluid">
        <div class="row">
            <!-- Management Left Sidebar -->
            <?php include __DIR__ . "/includes_sidebar.php"; ?>

            <!-- Main Content -->
            <main class="col-md-9 ms-sm-auto col-lg-10 px-0">
                <!-- Sub-toolbar: Back + Quick Auto-Fill -->
                <div class="top-nav">
                    <div style="display: flex; align-items: center; gap: 14px;">
                        <a href="payslips.php?month=<?php echo urlencode($form['pay_month']); ?>" class="back-pill">
                            <i class="fas fa-arrow-left"></i> Back to Payslips
                        </a>
                        <span style="font-size: 14px; font-weight: 600; color: #475569;">Create / Edit Payslip</span>
                    </div>

                    <div class="emp-selector-bar">
                        <select id="quickEmpSelect" title="Select Employee to Auto-Fill from Attendance & Salary Profile">
                            <option value="">-- Select Employee --</option>
                            <?php foreach ($employees as $emp): ?>
                                <option value="<?php echo $emp['id']; ?>" <?php echo (int)$form['user_id'] === (int)$emp['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($emp['full_name'] . ' (' . $emp['username'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="month" id="quickMonthSelect" value="<?php echo htmlspecialchars($form['pay_month']); ?>">
                        <button type="button" class="btn-autofill" id="autoFillBtn">
                            <i class="fas fa-magic"></i> Auto-Fill from Attendance
                        </button>
                    </div>
                </div>

    <!-- Peach Hero Banner -->
    <div class="hero-band">
        <h1 class="hero-title">Payslip Generator</h1>
        <p class="hero-subtitle">
            Create attendance-based, print-ready payslips for <?php echo htmlspecialchars($form['company_name']); ?> right away!
            Easy to use and customisable for HR &amp; Payroll.
        </p>
    </div>

    <!-- Floating White Card -->
    <div class="generator-container">
        <form method="POST" class="payslip-card" id="payslipForm">
            <input type="hidden" name="action" value="save_generated_payslip">
            <input type="hidden" name="payslip_id" value="<?php echo (int)($form['id'] ?? 0); ?>">
            <input type="hidden" name="user_id" id="formUserId" value="<?php echo (int)$form['user_id']; ?>">
            <input type="hidden" name="month_days" id="hidMonthDays" value="<?php echo htmlspecialchars((string)$form['month_days']); ?>">
            <input type="hidden" name="paid_holidays" id="hidPaidHolidays" value="<?php echo htmlspecialchars((string)$form['paid_holidays']); ?>">
            <input type="hidden" name="present_days" id="hidPresentDays" value="<?php echo htmlspecialchars((string)($form['present_days'] ?? 0)); ?>">
            <input type="hidden" name="absent_days" id="hidAbsentDays" value="<?php echo htmlspecialchars((string)($form['absent_days'] ?? 0)); ?>">
            <input type="hidden" name="cl_days" id="hidClDays" value="<?php echo htmlspecialchars((string)$form['cl_days']); ?>">
            <input type="hidden" name="pl_days" id="hidPlDays" value="<?php echo htmlspecialchars((string)$form['pl_days']); ?>">
            <input type="hidden" name="sl_days" id="hidSlDays" value="<?php echo htmlspecialchars((string)$form['sl_days']); ?>">
            <input type="hidden" name="designation" id="hidDesignation" value="<?php echo htmlspecialchars((string)$form['designation']); ?>">
            <input type="hidden" name="department_name" id="hidDepartment" value="<?php echo htmlspecialchars((string)$form['department_name']); ?>">
            <input type="hidden" name="location" id="hidLocation" value="<?php echo htmlspecialchars((string)$form['location']); ?>">
            <input type="hidden" name="grade" id="hidGrade" value="<?php echo htmlspecialchars((string)$form['grade']); ?>">
            <input type="hidden" name="epf_account" id="hidEpf" value="<?php echo htmlspecialchars((string)$form['epf_account']); ?>">
            <input type="hidden" name="uan" id="hidUan" value="<?php echo htmlspecialchars((string)$form['uan']); ?>">
            <input type="hidden" name="bank_account_no" id="hidBankAcc" value="<?php echo htmlspecialchars((string)$form['bank_account_no']); ?>">
            <input type="hidden" name="received_month_label" id="hidReceivedLabel" value="<?php echo htmlspecialchars((string)$form['received_month_label']); ?>">
            <input type="hidden" name="per_day_salary" id="hidPerDaySalary" value="<?php echo htmlspecialchars((string)($form['per_day_salary'] ?? 0)); ?>">
            <input type="hidden" name="custom_logo_data" id="customLogoData" value="<?php echo htmlspecialchars((string)($form['custom_logo_data'] ?? '')); ?>">

            <?php if ($errorMsg !== ''): ?>
                <div class="alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($errorMsg); ?></div>
            <?php endif; ?>

            <!-- Top Company Header & Month -->
            <div class="card-top">
                <div class="logo-upload-wrap">
                    <label class="logo-box" for="logoFileInput" title="Click to change company logo">
                        <img id="logoPreviewImg" src="<?php echo $logoSrc; ?>" alt="Logo" style="<?php echo $logoSrc ? '' : 'display:none;'; ?>">
                        <span id="logoPlaceholder" style="<?php echo $logoSrc ? 'display:none;' : ''; ?> color:#3b82f6; font-size:12px; font-weight:600; text-align:center;">
                            <i class="fas fa-arrow-up-from-bracket" style="display:block; font-size:18px; margin-bottom:4px;"></i>Upload
                        </span>
                    </label>
                    <input type="file" id="logoFileInput" accept="image/png,image/jpeg,image/webp" style="display:none;">
                    <div class="company-inputs">
                        <input type="text" name="company_name" class="line-input company-name-inp" required
                               placeholder="Company Name*" value="<?php echo htmlspecialchars((string)$form['company_name']); ?>">
                        <input type="text" name="company_address" class="line-input" required
                               placeholder="Company Address" value="<?php echo htmlspecialchars((string)$form['company_address']); ?>">
                    </div>
                </div>

                <div class="month-badge-top" id="monthPickerWrap">
                    <div class="lbl">Payslip For the Month</div>
                    <button type="button" class="month-picker-trigger" id="monthPickerTrigger" title="Click to choose month and year">
                        <i class="far fa-calendar"></i>
                        <span id="headerMonthDisplay"><?php echo date('F Y', strtotime($form['pay_month'] . '-01')); ?></span>
                    </button>
                    <div class="month-popover" id="monthPopover">
                        <div class="mp-year-bar">
                            <button type="button" class="mp-year-btn" id="mpPrevYear" title="Previous Year">&laquo;</button>
                            <span class="mp-year-lbl" id="mpYearLabel"><?php echo date('Y', strtotime($form['pay_month'] . '-01')); ?></span>
                            <button type="button" class="mp-year-btn" id="mpNextYear" title="Next Year">&raquo;</button>
                        </div>
                        <div class="mp-grid" id="mpMonthGrid"></div>
                    </div>
                </div>
            </div>

            <!-- Employee Pay Summary -->
            <div class="section-heading">Employee Pay Summary <span class="req">*</span></div>
            <div class="summary-grid" id="summaryGrid">
                <div class="summary-field">
                    <span class="f-lbl">Employee Name</span>
                    <span class="f-colon">:</span>
                    <input type="text" name="employee_name" id="inpEmpName" required placeholder="Eg: Test Employee"
                           value="<?php echo htmlspecialchars((string)$form['employee_name']); ?>">
                </div>
                <div class="summary-field">
                    <span class="f-lbl">Employee ID</span>
                    <span class="f-colon">:</span>
                    <input type="text" name="employee_code" id="inpEmpCode" placeholder="Eg: OCATS024"
                           value="<?php echo htmlspecialchars((string)$form['employee_code']); ?>">
                </div>
                <div class="summary-field">
                    <span class="f-lbl">Pay Period</span>
                    <span class="f-colon">:</span>
                    <input type="month" name="pay_month" id="inpPayMonth" required
                           value="<?php echo htmlspecialchars((string)$form['pay_month']); ?>">
                </div>
                <div class="summary-field">
                    <span class="f-lbl">Paid Days</span>
                    <span class="f-colon">:</span>
                    <input type="number" step="0.01" name="paid_days" id="inpPaidDays" placeholder="Eg: 28"
                           value="<?php echo htmlspecialchars((string)$form['paid_days']); ?>">
                </div>
                <div class="summary-field">
                    <span class="f-lbl">Loss of Pay Days</span>
                    <span class="f-colon">:</span>
                    <input type="number" step="0.01" name="loss_of_pay_days" id="inpLopDays" placeholder="0"
                           value="<?php echo htmlspecialchars((string)($form['leave_days'] ?? 0)); ?>">
                </div>
                <div class="summary-field">
                    <span class="f-lbl">Pay Date</span>
                    <span class="f-colon">:</span>
                    <input type="date" name="pay_date" id="inpPayDate"
                           value="<?php echo htmlspecialchars((string)($form['pay_date'] ?: date('Y-m-t', strtotime($form['pay_month'] . '-01')))); ?>">
                </div>

                <?php foreach ($extraFields as $ef): ?>
                    <div class="extra-summary-row">
                        <input type="text" name="extra_field_label[]" class="lbl-inp" placeholder="Field Name" value="<?php echo htmlspecialchars((string)($ef['label'] ?? '')); ?>">
                        <span class="f-colon">:</span>
                        <input type="text" name="extra_field_value[]" placeholder="Value" value="<?php echo htmlspecialchars((string)($ef['value'] ?? '')); ?>">
                        <button type="button" class="btn-remove-row" onclick="this.parentElement.remove()" title="Remove">&times;</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="add-link" id="addFieldBtn">
                <i class="fas fa-plus-circle"></i> Add another field
            </button>

            <!-- Income Details -->
            <div class="section-heading">Income Details <span class="req">*</span></div>
            <div class="income-box">
                <div class="income-panes">
                    <!-- Earnings Pane -->
                    <div class="income-pane">
                        <div class="pane-hdr">
                            <span>Earnings</span>
                            <span>Amount</span>
                        </div>
                        <div class="pane-body" id="earningsList">
                            <div class="income-row">
                                <span class="item-lbl">Basic</span>
                                <input type="number" step="0.01" name="basic_salary" id="inpBasic" class="amt-inp calc-trigger earn-amt"
                                       value="<?php echo htmlspecialchars((string)$form['basic_salary']); ?>">
                            </div>
                            <?php foreach ($extraEarnings as $ee): ?>
                                <div class="income-row">
                                    <input type="text" name="extra_earn_label[]" class="item-lbl-inp" placeholder="Earning Name" value="<?php echo htmlspecialchars((string)($ee['label'] ?? '')); ?>">
                                    <div style="display:flex; align-items:center; gap:4px;">
                                        <input type="number" step="0.01" name="extra_earn_amount[]" class="amt-inp calc-trigger earn-amt" value="<?php echo htmlspecialchars((string)($ee['amount'] ?? 0)); ?>">
                                        <button type="button" class="btn-remove-row" onclick="this.closest('.income-row').remove(); syncLopAndRecalc('earn');">&times;</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div style="padding: 0 18px 8px;">
                            <button type="button" class="add-link" id="addEarningBtn">
                                <i class="fas fa-plus-circle"></i> Add Earnings
                            </button>
                        </div>
                        <div class="pane-footer">
                            <span>Gross Earnings</span>
                            <span id="dispGrossEarnings">&#8377;0</span>
                        </div>
                    </div>

                    <!-- Deductions Pane -->
                    <div class="income-pane">
                        <div class="pane-hdr">
                            <span>Deductions</span>
                            <span>Amount</span>
                        </div>
                        <div class="pane-body" id="deductionsList">
                            <div class="income-row">
                                <span class="item-lbl">Profession Tax</span>
                                <input type="number" step="0.01" name="pt_deduction" id="inpPt" class="amt-inp calc-trigger ded-amt"
                                       value="<?php echo htmlspecialchars((string)$form['pt_deduction']); ?>">
                            </div>
                            <div class="income-row">
                                <span class="item-lbl">Provident Fund</span>
                                <input type="number" step="0.01" name="pf_deduction" id="inpPf" class="amt-inp calc-trigger ded-amt"
                                       value="<?php echo htmlspecialchars((string)$form['pf_deduction']); ?>">
                            </div>
                            <div class="income-row">
                                <span class="item-lbl">ESIC</span>
                                <input type="number" step="0.01" name="esic_deduction" id="inpEsic" class="amt-inp calc-trigger ded-amt"
                                       value="<?php echo htmlspecialchars((string)$form['esic_deduction']); ?>">
                            </div>
                            <div class="income-row" id="lopDedRow">
                                <span class="item-lbl">
                                    Loss of Pay (LOP)
                                    <small id="lopRowSub" style="display:block; font-size:11px; color:#dc2626; font-weight:500;"></small>
                                </span>
                                <input type="number" step="0.01" name="lop_deduction" id="inpLopDed" class="amt-inp calc-trigger ded-amt"
                                       value="<?php echo htmlspecialchars((string)($form['lop_deduction'] ?? 0)); ?>">
                            </div>
                            <?php foreach ($extraDeductions as $ed): ?>
                                <div class="income-row">
                                    <input type="text" name="extra_ded_label[]" class="item-lbl-inp" placeholder="Deduction Name" value="<?php echo htmlspecialchars((string)($ed['label'] ?? '')); ?>">
                                    <div style="display:flex; align-items:center; gap:4px;">
                                        <input type="number" step="0.01" name="extra_ded_amount[]" class="amt-inp calc-trigger ded-amt" value="<?php echo htmlspecialchars((string)($ed['amount'] ?? 0)); ?>">
                                        <button type="button" class="btn-remove-row" onclick="this.closest('.income-row').remove(); recalcAll();">&times;</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div style="padding: 0 18px 8px;">
                            <button type="button" class="add-link" id="addDeductionBtn">
                                <i class="fas fa-plus-circle"></i> Add Deductions
                            </button>
                        </div>
                        <div class="pane-footer">
                            <span>Total Deductions</span>
                            <span id="dispTotalDeductions">&#8377;0</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Total Net Payable -->
            <div class="net-pay-card">
                <div class="net-pay-left">
                    <div class="title">Total Net Payable</div>
                    <div class="sub">Gross Earnings - Total Deductions</div>
                </div>
                <div class="net-pay-right" id="dispNetPayable">&#8377;0</div>
            </div>
            <div class="words-line">
                Amount in words : <strong id="dispAmountWords">Rupees Zero Only</strong>
            </div>

            <!-- Remarks & Publish Option -->
            <div class="hr-options-row">
                <div class="remarks-wrap">
                    <label style="font-weight:600; color:#475569;" for="inpRemarks">Remarks:</label>
                    <input type="text" name="remarks" id="inpRemarks" placeholder="Optional HR remarks / UTR / notes"
                           value="<?php echo htmlspecialchars((string)($form['remarks'] ?? '')); ?>">
                </div>
                <label class="publish-toggle">
                    <input type="checkbox" name="publish_now" value="1" <?php echo ($form['status'] ?? 'published') === 'published' ? 'checked' : ''; ?>>
                    <span>Publish to Employee immediately</span>
                </label>
            </div>

            <!-- Action Buttons -->
            <div class="action-buttons">
                <button type="button" class="btn-preview" onclick="openLivePreview()">
                    <i class="fas fa-eye"></i> Preview Payslip
                </button>
                <button type="submit" class="btn-generate">
                    Generate &amp; Save Payslip
                </button>
                <button type="reset" class="btn-reset" onclick="setTimeout(recalcAll, 20);">
                    <i class="fas fa-rotate-right"></i> Reset
                </button>
            </div>
        </form>
    </div>
            </main>
        </div>
    </div>

    <!-- Fullscreen Live Preview Overlay -->
    <div id="payslipPreviewModal" style="display:none; position:fixed; inset:0; z-index:99999; background:rgba(15,23,42,0.85);">
        <iframe id="payslipPreviewFrame" style="width:100%; height:100%; border:0; background:#2b2b2b;"></iframe>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function formatINR(num) {
            return '₹' + Number(num || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function indianChunkToWords(n) {
            if (n === 0) return '';
            const ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
                'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
            const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
            const parts = [];
            const crore = Math.floor(n / 10000000); n %= 10000000;
            const lakh = Math.floor(n / 100000); n %= 100000;
            const thousand = Math.floor(n / 1000); n %= 1000;
            const hundred = Math.floor(n / 100);
            const rem = n % 100;
            if (crore > 0) parts.push(indianChunkToWords(crore) + ' Crore');
            if (lakh > 0) parts.push(indianChunkToWords(lakh) + ' Lakh');
            if (thousand > 0) parts.push(indianChunkToWords(thousand) + ' Thousand');
            if (hundred > 0) parts.push(ones[hundred] + ' Hundred');
            if (rem > 0) {
                if (rem < 20) parts.push(ones[rem]);
                else parts.push(tens[Math.floor(rem / 10)] + (rem % 10 ? ' ' + ones[rem % 10] : ''));
            }
            return parts.join(' ');
        }

        function amountToIndianWords(amount) {
            const val = Math.max(0, Math.round((Number(amount) || 0) * 100) / 100);
            let rupees = Math.floor(val);
            let paise = Math.round((val - rupees) * 100);
            if (paise === 100) { rupees++; paise = 0; }
            if (rupees === 0 && paise === 0) return 'Rupees Zero Only';
            let res = 'Rupees ' + (rupees > 0 ? indianChunkToWords(rupees) : 'Zero');
            if (paise > 0) res += ' and Paise ' + indianChunkToWords(paise);
            return res + ' Only';
        }

        const PER_DAY_BASIS = <?php echo json_encode($settings['per_day_basis'] ?? 'month_days'); ?>;
        let lopDedManuallyEdited = <?php echo ($editingPayslip && (float)($form['lop_deduction'] ?? 0) > 0) ? 'true' : 'false'; ?>;

        function getBasisDays() {
            if (PER_DAY_BASIS === 'fixed_30') return 30;
            const hidM = parseFloat(document.getElementById('hidMonthDays')?.value || 0);
            if (hidM > 0) return hidM;
            const ym = document.getElementById('inpPayMonth')?.value || '';
            if (/^\d{4}-\d{2}$/.test(ym)) {
                const [y, m] = ym.split('-').map(Number);
                return new Date(y, m, 0).getDate();
            }
            return 30;
        }

        function syncLopAndRecalc(source) {
            const paidInp = document.getElementById('inpPaidDays');
            const lopDaysInp = document.getElementById('inpLopDays');
            const lopDedInp = document.getElementById('inpLopDed');
            const perDayHid = document.getElementById('hidPerDaySalary');
            const lopRowSub = document.getElementById('lopRowSub');

            if (source === 'manual_lop_ded') {
                lopDedManuallyEdited = true;
            } else if (source === 'earn' || source === 'lop_days' || source === 'paid_days' || source === 'prefill' || source === 'month') {
                lopDedManuallyEdited = false;
            }

            let gross = 0;
            document.querySelectorAll('.earn-amt').forEach(el => {
                gross += Math.max(0, parseFloat(el.value) || 0);
            });

            const basisDays = getBasisDays();
            const perDay = gross > 0 ? Math.round((gross / basisDays) * 100) / 100 : 0;
            if (perDayHid) perDayHid.value = perDay.toFixed(2);

            let lopDays = Math.max(0, parseFloat(lopDaysInp?.value) || 0);
            const monthDaysVal = parseFloat(document.getElementById('hidMonthDays')?.value || 0) || basisDays;

            if (source === 'lop_days' && paidInp) {
                const syncedPaid = Math.max(0, Math.round((monthDaysVal - lopDays) * 100) / 100);
                paidInp.value = syncedPaid;
                const absHid = document.getElementById('hidAbsentDays');
                if (absHid) absHid.value = lopDays;
            } else if (source === 'paid_days' && paidInp && lopDaysInp) {
                const curPaid = Math.max(0, parseFloat(paidInp.value) || 0);
                if (curPaid <= monthDaysVal) {
                    lopDays = Math.max(0, Math.round((monthDaysVal - curPaid) * 100) / 100);
                    lopDaysInp.value = lopDays;
                    const absHid = document.getElementById('hidAbsentDays');
                    if (absHid) absHid.value = lopDays;
                }
            }

            const paidDays = Math.max(0, parseFloat(paidInp?.value) || 0);
            if (!lopDedManuallyEdited && lopDedInp) {
                const autoDed = (paidDays > 0 && lopDays > 0 && perDay > 0)
                    ? Math.min(gross, Math.round((lopDays * perDay) * 100) / 100)
                    : 0;
                lopDedInp.value = autoDed.toFixed(2);
            }

            const curLopDed = parseFloat(lopDedInp?.value) || 0;
            const showLopDays = (lopDays > 0 || curLopDed > 0);
            if (lopRowSub) {
                lopRowSub.textContent = (showLopDays && lopDays > 0) ? `(${lopDays} days)` : '';
            }

            recalcAll();
        }

        function recalcAll() {
            const paidDays = parseFloat(document.getElementById('inpPaidDays').value) || 0;
            let gross = 0;
            document.querySelectorAll('.earn-amt').forEach(el => {
                gross += Math.max(0, parseFloat(el.value) || 0);
            });
            let ded = 0;
            document.querySelectorAll('.ded-amt').forEach(el => {
                ded += Math.max(0, parseFloat(el.value) || 0);
            });
            if (paidDays <= 0) {
                gross = 0;
                ded = 0;
            }
            const net = Math.max(0, gross - ded);

            document.getElementById('dispGrossEarnings').textContent = formatINR(gross);
            document.getElementById('dispTotalDeductions').textContent = formatINR(ded);
            document.getElementById('dispNetPayable').textContent = formatINR(net);
            document.getElementById('dispAmountWords').textContent = amountToIndianWords(net);
        }

        document.getElementById('inpPaidDays').addEventListener('input', () => syncLopAndRecalc('paid_days'));
        document.getElementById('inpLopDays').addEventListener('input', () => syncLopAndRecalc('lop_days'));

        document.addEventListener('input', function(e) {
            if (e.target.classList.contains('calc-trigger')) {
                if (e.target.id === 'inpLopDed') {
                    syncLopAndRecalc('manual_lop_ded');
                } else if (e.target.classList.contains('earn-amt')) {
                    syncLopAndRecalc('earn');
                } else {
                    recalcAll();
                }
            }
        });

        // Custom Month Picker Popover + Sync with Pay Period
        const inpPayMonth = document.getElementById('inpPayMonth');
        const monthTrigger = document.getElementById('monthPickerTrigger');
        const monthPopover = document.getElementById('monthPopover');
        const mpYearLabel = document.getElementById('mpYearLabel');
        const mpMonthGrid = document.getElementById('mpMonthGrid');
        const shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        let pickerYear = Number((inpPayMonth.value || '<?php echo date('Y-m'); ?>').split('-')[0]) || <?php echo (int)date('Y'); ?>;

        function syncMonthDisplay(ym) {
            if (!/^\d{4}-\d{2}$/.test(ym)) return;
            const [y, m] = ym.split('-');
            const dt = new Date(Number(y), Number(m) - 1, 1);
            document.getElementById('headerMonthDisplay').textContent = dt.toLocaleString('en-US', { month: 'long', year: 'numeric' });
            document.getElementById('quickMonthSelect').value = ym;
            pickerYear = Number(y);
            renderMonthGrid();
        }

        function renderMonthGrid() {
            mpYearLabel.textContent = pickerYear;
            const activeVal = inpPayMonth.value;
            mpMonthGrid.innerHTML = '';
            shortMonths.forEach((name, idx) => {
                const mm = String(idx + 1).padStart(2, '0');
                const ym = `${pickerYear}-${mm}`;
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'mp-month-btn' + (ym === activeVal ? ' active' : '');
                btn.textContent = name;
                btn.addEventListener('click', () => {
                    inpPayMonth.value = ym;
                    syncMonthDisplay(ym);
                    monthPopover.classList.remove('show');
                    monthTrigger.classList.remove('open');
                    if (document.getElementById('quickEmpSelect').value) {
                        fetchEmployeePrefill();
                    }
                });
                mpMonthGrid.appendChild(btn);
            });
        }

        monthTrigger.addEventListener('click', (e) => {
            e.stopPropagation();
            pickerYear = Number((inpPayMonth.value || '<?php echo date('Y-m'); ?>').split('-')[0]) || pickerYear;
            renderMonthGrid();
            monthPopover.classList.toggle('show');
            monthTrigger.classList.toggle('open');
        });

        document.getElementById('mpPrevYear').addEventListener('click', (e) => {
            e.stopPropagation();
            pickerYear--;
            renderMonthGrid();
        });

        document.getElementById('mpNextYear').addEventListener('click', (e) => {
            e.stopPropagation();
            pickerYear++;
            renderMonthGrid();
        });

        monthPopover.addEventListener('click', (e) => e.stopPropagation());
        document.addEventListener('click', () => {
            monthPopover.classList.remove('show');
            monthTrigger.classList.remove('open');
        });

        inpPayMonth.addEventListener('change', function() {
            syncMonthDisplay(this.value);
            if (/^\d{4}-\d{2}$/.test(this.value)) {
                const [y, m] = this.value.split('-').map(Number);
                const hidM = document.getElementById('hidMonthDays');
                if (hidM) hidM.value = new Date(y, m, 0).getDate();
                syncLopAndRecalc('month');
            }
        });
        renderMonthGrid();

        // Add another Employee Pay Summary field
        document.getElementById('addFieldBtn').addEventListener('click', function() {
            const div = document.createElement('div');
            div.className = 'extra-summary-row';
            div.innerHTML = `
                <input type="text" name="extra_field_label[]" class="lbl-inp" placeholder="Label (e.g. Department)">
                <span class="f-colon">:</span>
                <input type="text" name="extra_field_value[]" placeholder="Value">
                <button type="button" class="btn-remove-row" onclick="this.parentElement.remove()" title="Remove">&times;</button>
            `;
            document.getElementById('summaryGrid').appendChild(div);
        });

        // Add extra earning row
        document.getElementById('addEarningBtn').addEventListener('click', function() {
            const div = document.createElement('div');
            div.className = 'income-row';
            div.innerHTML = `
                <input type="text" name="extra_earn_label[]" class="item-lbl-inp" placeholder="Earning Name">
                <div style="display:flex; align-items:center; gap:4px;">
                    <input type="number" step="0.01" name="extra_earn_amount[]" class="amt-inp calc-trigger earn-amt" value="0">
                    <button type="button" class="btn-remove-row" onclick="this.closest('.income-row').remove(); syncLopAndRecalc('earn');" title="Remove">&times;</button>
                </div>
            `;
            document.getElementById('earningsList').appendChild(div);
        });

        // Add extra deduction row
        document.getElementById('addDeductionBtn').addEventListener('click', function() {
            const div = document.createElement('div');
            div.className = 'income-row';
            div.innerHTML = `
                <input type="text" name="extra_ded_label[]" class="item-lbl-inp" placeholder="Deduction Name">
                <div style="display:flex; align-items:center; gap:4px;">
                    <input type="number" step="0.01" name="extra_ded_amount[]" class="amt-inp calc-trigger ded-amt" value="0">
                    <button type="button" class="btn-remove-row" onclick="this.closest('.income-row').remove(); recalcAll();" title="Remove">&times;</button>
                </div>
            `;
            document.getElementById('deductionsList').appendChild(div);
        });

        // Logo file upload preview (client base64)
        document.getElementById('logoFileInput').addEventListener('change', function() {
            const file = this.files[0];
            if (!file) return;
            if (file.size > 1024 * 1024) {
                alert('Please choose a logo image under 1MB.');
                return;
            }
            const reader = new FileReader();
            reader.onload = function(ev) {
                document.getElementById('customLogoData').value = ev.target.result;
                const img = document.getElementById('logoPreviewImg');
                img.src = ev.target.result;
                img.style.display = 'block';
                document.getElementById('logoPlaceholder').style.display = 'none';
            };
            reader.readAsDataURL(file);
        });

        // Auto-fill from Employee Attendance & Salary Profile
        async function fetchEmployeePrefill() {
            const uid = document.getElementById('quickEmpSelect').value;
            const month = document.getElementById('quickMonthSelect').value;
            if (!uid) {
                alert('Please select an employee first.');
                return;
            }
            const res = await fetch(`payslip_create.php?ajax_prefill=1&user_id=${encodeURIComponent(uid)}&month=${encodeURIComponent(month)}`);
            const data = await res.json();
            if (!data.ok) {
                alert(data.message || 'Unable to load employee attendance.');
                return;
            }
            const p = data.profile;
            const a = data.attendance;
            const m = data.amounts;

            document.getElementById('formUserId').value = p.user_id;
            document.getElementById('inpEmpName').value = p.full_name || '';
            document.getElementById('inpEmpCode').value = p.employee_code || '';
            document.getElementById('inpPayMonth').value = month;
            document.getElementById('inpPayMonth').dispatchEvent(new Event('change'));
            document.getElementById('inpPaidDays').value = a.paid_days ?? 0;
            document.getElementById('inpLopDays').value = a.leave_days ?? 0;
            document.getElementById('inpPayDate').value = data.pay_date || '';

            document.getElementById('hidMonthDays').value = a.month_days ?? 0;
            document.getElementById('hidPaidHolidays').value = a.paid_holidays ?? 0;
            document.getElementById('hidPresentDays').value = a.present_days ?? 0;
            document.getElementById('hidAbsentDays').value = a.absent_days ?? 0;
            document.getElementById('hidClDays').value = a.cl_days ?? 0;
            document.getElementById('hidPlDays').value = a.pl_days ?? 0;
            document.getElementById('hidSlDays').value = a.sl_days ?? 0;
            document.getElementById('hidDesignation').value = p.designation || '';
            document.getElementById('hidDepartment').value = p.department_name || '';
            document.getElementById('hidLocation').value = p.location || '';
            document.getElementById('hidGrade').value = p.grade || '';
            document.getElementById('hidEpf').value = p.epf_account || '';
            document.getElementById('hidUan').value = p.uan || '';
            document.getElementById('hidBankAcc').value = p.bank_account_no || '';

            const totalBasic = (parseFloat(m.basic_salary || 0) + parseFloat(m.hra_salary || 0)).toFixed(2);
            document.getElementById('inpBasic').value = totalBasic;
            document.getElementById('inpPt').value = m.pt_deduction ?? 0;
            document.getElementById('inpPf').value = m.pf_deduction ?? 0;
            document.getElementById('inpEsic').value = m.esic_deduction ?? 0;
            const lopDedInp = document.getElementById('inpLopDed');
            if (lopDedInp) lopDedInp.value = (parseFloat(m.lop_deduction || 0)).toFixed(2);
            const perDayHid = document.getElementById('hidPerDaySalary');
            if (perDayHid) perDayHid.value = (parseFloat(m.per_day_salary || 0)).toFixed(2);
            syncLopAndRecalc('prefill');
        }

        document.getElementById('autoFillBtn').addEventListener('click', fetchEmployeePrefill);
        document.getElementById('quickEmpSelect').addEventListener('change', function() {
            if (this.value) fetchEmployeePrefill();
        });

        function openLivePreview() {
            const form = document.getElementById('payslipForm');
            const fd = new FormData(form);
            fd.set('is_preview', '1');

            const modal = document.getElementById('payslipPreviewModal');
            const frame = document.getElementById('payslipPreviewFrame');
            frame.srcdoc = '<div style="font-family:sans-serif;color:#fff;text-align:center;padding-top:120px;font-size:16px;">Loading Payslip Preview...</div>';
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';

            fetch('payslip_pdf.php', {
                method: 'POST',
                body: fd
            })
            .then(res => {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.text();
            })
            .then(html => {
                frame.srcdoc = html;
            })
            .catch(err => {
                frame.srcdoc = '<div style="font-family:sans-serif;color:#fecaca;text-align:center;padding-top:100px;"><h3>Unable to load preview</h3><p>' + err.message + '</p></div>';
            });
        }

        function closeLivePreview() {
            const modal = document.getElementById('payslipPreviewModal');
            const frame = document.getElementById('payslipPreviewFrame');
            modal.style.display = 'none';
            frame.srcdoc = '';
            document.body.style.overflow = '';
        }

        window.addEventListener('message', function(e) {
            if (e.data && e.data.type === 'vk_close_payslip_preview') {
                closeLivePreview();
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && document.getElementById('payslipPreviewModal').style.display === 'block') {
                closeLivePreview();
            }
        });

        syncLopAndRecalc('init');
    </script>
</body>
</html>
