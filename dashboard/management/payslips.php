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

$selectedMonth = $_GET['month'] ?? ($_POST['pay_month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}
$selectedDept = isset($_GET['department_id']) ? trim((string)$_GET['department_id']) : '';
$selectedStatus = isset($_GET['status_filter']) ? trim((string)$_GET['status_filter']) : '';
$activeTab = $_GET['tab'] ?? 'payslips';

// Flash message handling via session
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $redirectTab = $_POST['redirect_tab'] ?? 'payslips';
    $redirectMonth = preg_match('/^\d{4}-\d{2}$/', $_POST['pay_month'] ?? '') ? $_POST['pay_month'] : $selectedMonth;

    try {
        if ($action === 'save_company_settings') {
            $existingSettings = getCompanyPayrollSettings($db);
            $companyName = trim((string)($_POST['company_name'] ?? ''));
            $companyAddress = trim((string)($_POST['company_address'] ?? ''));
            $includeHolidaysTable = isset($_POST['include_holidays_table']) ? 1 : 0;

            $allowedTokens = ['1', '2', '3', '4', '5', '6', '7', 'sat_2_4'];
            $weeklyOffArr = array_values(array_unique(array_filter(
                array_map('strval', (array)($_POST['weekly_off_days'] ?? [])),
                fn($v) => in_array($v, $allowedTokens, true)
            )));
            $weeklyOffDays = implode(',', $weeklyOffArr);
            $weeklyOffRule = (in_array('6', $weeklyOffArr, true) && in_array('7', $weeklyOffArr, true))
                ? 'sat_sun'
                : (in_array('7', $weeklyOffArr, true) ? 'sundays_only' : 'holidays_only');

            $customRules = [];
            $rNames = (array)($_POST['rule_name'] ?? []);
            $rTypes = (array)($_POST['rule_type'] ?? []);
            $rDates = (array)($_POST['rule_date'] ?? []);
            $rMonthDays = (array)($_POST['rule_month_day'] ?? []);
            $rNths = (array)($_POST['rule_nth'] ?? []);
            $rWeekdays = (array)($_POST['rule_weekday'] ?? []);
            $ruleCount = count($rTypes);
            for ($i = 0; $i < $ruleCount; $i++) {
                $rType = trim((string)($rTypes[$i] ?? ''));
                if (!in_array($rType, ['date', 'annual', 'nth_weekday', 'weekday'], true)) {
                    continue;
                }
                $rName = trim((string)($rNames[$i] ?? ''));
                $rDate = trim((string)($rDates[$i] ?? ''));
                $rMonthDay = trim((string)($rMonthDays[$i] ?? ''));
                $rNth = trim((string)($rNths[$i] ?? '1'));
                $rWeekday = trim((string)($rWeekdays[$i] ?? '6'));

                if ($rType === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rDate)) {
                    continue;
                }
                if ($rType === 'annual') {
                    if ($rMonthDay === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rDate)) {
                        $rMonthDay = substr($rDate, 5, 5);
                    }
                    if (!preg_match('/^\d{2}-\d{2}$/', $rMonthDay)) {
                        continue;
                    }
                }
                if ($rType === 'nth_weekday') {
                    if (!in_array($rNth, ['1', '2', '3', '4', '5', 'last'], true) || !in_array($rWeekday, ['1', '2', '3', '4', '5', '6', '7'], true)) {
                        continue;
                    }
                }
                if ($rType === 'weekday' && !in_array($rWeekday, ['1', '2', '3', '4', '5', '6', '7'], true)) {
                    continue;
                }
                $customRules[] = [
                    'name' => $rName !== '' ? $rName : 'Custom Holiday Rule',
                    'type' => $rType,
                    'date' => $rType === 'date' ? $rDate : '',
                    'month_day' => $rType === 'annual' ? $rMonthDay : '',
                    'nth' => $rType === 'nth_weekday' ? $rNth : '',
                    'weekday' => in_array($rType, ['nth_weekday', 'weekday'], true) ? $rWeekday : '',
                ];
            }
            $customRulesJson = json_encode($customRules);

            // Logo handling: reset > hidden normalized data URI > direct file upload > keep existing
            $companyLogoData = $existingSettings['company_logo_data'] ?? null;
            if (!empty($_POST['reset_company_logo'])) {
                $companyLogoData = null;
            } elseif (!empty($_POST['company_logo_data'])) {
                $postedLogo = trim((string)$_POST['company_logo_data']);
                if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,([A-Za-z0-9+\/=]+)$/', $postedLogo, $m)) {
                    $decoded = base64_decode($m[2], true);
                    if ($decoded !== false && strlen($decoded) <= 1048576) {
                        $companyLogoData = $postedLogo;
                    } else {
                        throw new RuntimeException('Company logo file size must be 1MB or less.');
                    }
                }
            } elseif (!empty($_FILES['company_logo_file']['tmp_name']) && (int)$_FILES['company_logo_file']['error'] === UPLOAD_ERR_OK) {
                $fileSize = (int)($_FILES['company_logo_file']['size'] ?? 0);
                if ($fileSize <= 0 || $fileSize > 1048576) {
                    throw new RuntimeException('Company logo file size must be 1MB or less.');
                }
                $imgInfo = @getimagesize($_FILES['company_logo_file']['tmp_name']);
                $allowedMimes = ['image/png', 'image/jpeg', 'image/webp'];
                if (!$imgInfo || !in_array($imgInfo['mime'], $allowedMimes, true)) {
                    throw new RuntimeException('Company logo must be a valid PNG, JPG, or WebP image.');
                }
                $rawBytes = @file_get_contents($_FILES['company_logo_file']['tmp_name']);
                if ($rawBytes !== false && strlen($rawBytes) > 0) {
                    $companyLogoData = 'data:' . $imgInfo['mime'] . ';base64,' . base64_encode($rawBytes);
                }
            }

            $deductAbsent = isset($_POST['deduct_absent_as_lop']) ? 1 : 0;
            $basicPct = max(0, min(100, (float)($_POST['default_basic_pct'] ?? 50)));
            $hraPct = max(0, min(100, (float)($_POST['default_hra_pct'] ?? 50)));
            $defaultRemarks = trim((string)($_POST['default_remarks'] ?? ''));

            if ($companyName === '' || $companyAddress === '') {
                throw new RuntimeException('Company name and address are required.');
            }

            $stmt = $db->prepare("UPDATE company_payroll_settings SET
                company_name = ?, company_address = ?, company_logo_data = ?,
                weekly_off_rule = ?, include_holidays_table = ?, weekly_off_days = ?, custom_holiday_rules_json = ?,
                deduct_absent_as_lop = ?, default_basic_pct = ?, default_hra_pct = ?, default_remarks = ?, updated_by = ?
                WHERE id = 1");
            $stmt->execute([
                $companyName, $companyAddress, $companyLogoData,
                $weeklyOffRule, $includeHolidaysTable, $weeklyOffDays, $customRulesJson,
                $deductAbsent, $basicPct, $hraPct, $defaultRemarks, $actorId
            ]);
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => 'Company payslip settings saved successfully.'];
            $redirectTab = 'settings';
        } elseif ($action === 'save_profile') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            if ($targetUserId <= 0) {
                throw new RuntimeException('Invalid employee selected.');
            }
            $empCode = trim((string)($_POST['employee_code'] ?? ''));
            $location = trim((string)($_POST['location'] ?? ''));
            $designation = trim((string)($_POST['designation'] ?? ''));
            $grade = trim((string)($_POST['grade'] ?? ''));
            $epfAccount = trim((string)($_POST['epf_account'] ?? ''));
            $uan = trim((string)($_POST['uan'] ?? ''));
            $bankName = trim((string)($_POST['bank_name'] ?? ''));
            $bankAcc = trim((string)($_POST['bank_account_no'] ?? ''));
            $bankIfsc = trim((string)($_POST['bank_ifsc'] ?? ''));
            $monthlyGross = max(0, (float)($_POST['monthly_gross'] ?? 0));
            $basicAmount = max(0, (float)($_POST['basic_amount'] ?? 0));
            $hraAmount = max(0, (float)($_POST['hra_amount'] ?? 0));
            $pfAmount = max(0, (float)($_POST['pf_amount'] ?? 0));
            $ptAmount = max(0, (float)($_POST['pt_amount'] ?? 0));
            $esicAmount = max(0, (float)($_POST['esic_amount'] ?? 0));
            $prorate = isset($_POST['prorate_by_attendance']) ? 1 : 0;

            $stmt = $db->prepare("INSERT INTO employee_payroll_profiles (
                user_id, employee_code, location, designation, grade, epf_account, uan,
                bank_name, bank_account_no, bank_ifsc,
                monthly_gross, basic_amount, hra_amount, pf_amount, pt_amount, esic_amount,
                prorate_by_attendance, updated_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                employee_code = VALUES(employee_code),
                location = VALUES(location),
                designation = VALUES(designation),
                grade = VALUES(grade),
                epf_account = VALUES(epf_account),
                uan = VALUES(uan),
                bank_name = VALUES(bank_name),
                bank_account_no = VALUES(bank_account_no),
                bank_ifsc = VALUES(bank_ifsc),
                monthly_gross = VALUES(monthly_gross),
                basic_amount = VALUES(basic_amount),
                hra_amount = VALUES(hra_amount),
                pf_amount = VALUES(pf_amount),
                pt_amount = VALUES(pt_amount),
                esic_amount = VALUES(esic_amount),
                prorate_by_attendance = VALUES(prorate_by_attendance),
                updated_by = VALUES(updated_by)");
            $stmt->execute([
                $targetUserId, $empCode, $location, $designation, $grade, $epfAccount, $uan,
                $bankName, $bankAcc, $bankIfsc,
                $monthlyGross, $basicAmount, $hraAmount, $pfAmount, $ptAmount, $esicAmount,
                $prorate, $actorId
            ]);
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => 'Employee salary & statutory profile saved.'];
            $redirectTab = 'profiles';
        } elseif ($action === 'sync_from_joining') {
            $users = $db->query("SELECT id, email, position FROM users WHERE is_active = 1 AND role IN ('employee', 'hod')")->fetchAll(PDO::FETCH_ASSOC);
            $synced = 0;
            foreach ($users as $u) {
                $j = getJoiningDataByEmail($db, $u['email'] ?? '');
                if (!$j) {
                    continue;
                }
                $chk = $db->prepare("SELECT id, employee_code, designation, bank_account_no FROM employee_payroll_profiles WHERE user_id = ?");
                $chk->execute([$u['id']]);
                $ex = $chk->fetch(PDO::FETCH_ASSOC);
                if ($ex) {
                    $newCode = $ex['employee_code'] ?: ($j['employee_code'] ?? '');
                    $newDesig = $ex['designation'] ?: ($j['designation'] ?? ($u['position'] ?? ''));
                    $newBank = $ex['bank_account_no'] ?: ($j['bank_account_no'] ?? '');
                    $upd = $db->prepare("UPDATE employee_payroll_profiles SET employee_code = ?, designation = ?, bank_account_no = ?, bank_name = COALESCE(NULLIF(bank_name,''), ?), bank_ifsc = COALESCE(NULLIF(bank_ifsc,''), ?), updated_by = ? WHERE id = ?");
                    $upd->execute([$newCode, $newDesig, $newBank, $j['bank_name'] ?? '', $j['bank_ifsc'] ?? '', $actorId, $ex['id']]);
                } else {
                    $ins = $db->prepare("INSERT INTO employee_payroll_profiles (user_id, employee_code, designation, bank_name, bank_account_no, bank_ifsc, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([
                        $u['id'],
                        $j['employee_code'] ?? '',
                        $j['designation'] ?? ($u['position'] ?? ''),
                        $j['bank_name'] ?? '',
                        $j['bank_account_no'] ?? '',
                        $j['bank_ifsc'] ?? '',
                        $actorId
                    ]);
                }
                $synced++;
            }
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => "Synced joining details for {$synced} employee(s)."];
            $redirectTab = 'profiles';
        } elseif ($action === 'generate_single') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $res = upsertPayslipForUser($db, $targetUserId, $redirectMonth, $actorId, false);
            if ($res['ok']) {
                $msg = ($res['action'] ?? '') === 'updated'
                    ? 'Draft payslip recalculated from attendance records.'
                    : 'Draft payslip generated from attendance records.';
                $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => $msg];
            } else {
                $_SESSION['payslip_flash'] = ['type' => 'warning', 'msg' => $res['message'] ?? 'Could not generate payslip.'];
            }
        } elseif ($action === 'generate_bulk') {
            $selectedIds = $_POST['user_ids'] ?? [];
            if (empty($selectedIds)) {
                // Generate for all active employees/HODs who have a payroll profile with gross > 0
                $q = $db->query("SELECT u.id FROM users u JOIN employee_payroll_profiles ep ON ep.user_id = u.id WHERE u.is_active = 1 AND u.role IN ('employee', 'hod') AND ep.monthly_gross > 0");
                $selectedIds = array_column($q->fetchAll(PDO::FETCH_ASSOC), 'id');
            }
            $generated = 0;
            $skipped = 0;
            foreach ($selectedIds as $uid) {
                $res = upsertPayslipForUser($db, (int)$uid, $redirectMonth, $actorId, false);
                if (!empty($res['ok'])) {
                    $generated++;
                } elseif (!empty($res['skipped'])) {
                    $skipped++;
                }
            }
            if ($generated === 0 && $skipped === 0) {
                $_SESSION['payslip_flash'] = ['type' => 'warning', 'msg' => 'No configured salary profiles found. Configure employee salary profiles first under "Salary & Statutory Profiles".'];
            } else {
                $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => "Generated/refreshed {$generated} draft payslip(s)" . ($skipped ? " ({$skipped} already published, skipped)" : '') . '.'];
            }
        } elseif ($action === 'update_payslip') {
            $payslipId = (int)($_POST['payslip_id'] ?? 0);
            if ($payslipId <= 0) {
                throw new RuntimeException('Invalid payslip ID.');
            }
            $empName = trim((string)($_POST['employee_name'] ?? ''));
            $empCode = trim((string)($_POST['employee_code'] ?? ''));
            $location = trim((string)($_POST['location'] ?? ''));
            $designation = trim((string)($_POST['designation'] ?? ''));
            $deptName = trim((string)($_POST['department_name'] ?? ''));
            $grade = trim((string)($_POST['grade'] ?? ''));
            $epfAcc = trim((string)($_POST['epf_account'] ?? ''));
            $uan = trim((string)($_POST['uan'] ?? ''));
            $bankAcc = trim((string)($_POST['bank_account_no'] ?? ''));

            $monthDays = max(0, (float)($_POST['month_days'] ?? 0));
            $paidHolidays = max(0, (float)($_POST['paid_holidays'] ?? 0));
            $leaveDaysRaw = trim((string)($_POST['leave_days'] ?? ''));
            $leaveDays = $leaveDaysRaw === '' ? null : max(0, (float)$leaveDaysRaw);
            $paidDays = max(0, (float)($_POST['paid_days'] ?? 0));

            $clDays = max(0, (float)($_POST['cl_days'] ?? 0));
            $plDays = max(0, (float)($_POST['pl_days'] ?? 0));
            $slDays = max(0, (float)($_POST['sl_days'] ?? 0));
            $totalLeaves = round($clDays + $plDays + $slDays, 2);

            $grossSalary = max(0, (float)($_POST['gross_salary'] ?? 0));
            $basicSalary = max(0, (float)($_POST['basic_salary'] ?? 0));
            $hraSalary = max(0, (float)($_POST['hra_salary'] ?? 0));
            $grossEarnings = round(max($grossSalary, $basicSalary + $hraSalary), 2);

            $pfDed = max(0, (float)($_POST['pf_deduction'] ?? 0));
            $ptDed = max(0, (float)($_POST['pt_deduction'] ?? 0));
            $esicDed = max(0, (float)($_POST['esic_deduction'] ?? 0));
            $grossDeductions = round($pfDed + $ptDed + $esicDed, 2);

            $netPayable = round(max(0, $grossEarnings - $grossDeductions), 2);
            $netWords = convertIndianCurrencyToWords($netPayable);
            $receivedLabel = trim((string)($_POST['received_month_label'] ?? ''));
            $remarks = trim((string)($_POST['remarks'] ?? ''));
            $newStatus = ($_POST['save_and_publish'] ?? '') === '1' ? 'published' : ($_POST['payslip_status'] ?? 'draft');
            if (!in_array($newStatus, ['draft', 'published'], true)) {
                $newStatus = 'draft';
            }

            $stmt = $db->prepare("UPDATE payslips SET
                employee_name = ?, employee_code = ?, location = ?, designation = ?, department_name = ?,
                grade = ?, epf_account = ?, uan = ?, bank_account_no = ?,
                month_days = ?, paid_holidays = ?, leave_days = ?, paid_days = ?,
                cl_days = ?, pl_days = ?, sl_days = ?, total_leaves = ?,
                gross_salary = ?, basic_salary = ?, hra_salary = ?, gross_earnings = ?,
                pf_deduction = ?, pt_deduction = ?, esic_deduction = ?, gross_deductions = ?,
                net_payable = ?, net_payable_words = ?, received_month_label = ?, remarks = ?,
                status = ?,
                published_by = CASE WHEN ? = 'published' THEN ? ELSE published_by END,
                published_at = CASE WHEN ? = 'published' THEN COALESCE(published_at, NOW()) ELSE NULL END
                WHERE id = ?");
            $stmt->execute([
                $empName, $empCode, $location, $designation, $deptName,
                $grade, $epfAcc, $uan, $bankAcc,
                $monthDays, $paidHolidays, $leaveDays, $paidDays,
                $clDays, $plDays, $slDays, $totalLeaves,
                $grossSalary, $basicSalary, $hraSalary, $grossEarnings,
                $pfDed, $ptDed, $esicDed, $grossDeductions,
                $netPayable, $netWords, $receivedLabel, $remarks,
                $newStatus, $newStatus, $actorId, $newStatus, $payslipId
            ]);
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => 'Payslip updated' . ($newStatus === 'published' ? ' & published!' : '.')];
        } elseif ($action === 'toggle_publish') {
            $payslipId = (int)($_POST['payslip_id'] ?? 0);
            $targetStatus = ($_POST['target_status'] ?? '') === 'published' ? 'published' : 'draft';
            $stmt = $db->prepare("UPDATE payslips SET
                status = ?,
                published_by = CASE WHEN ? = 'published' THEN ? ELSE NULL END,
                published_at = CASE WHEN ? = 'published' THEN NOW() ELSE NULL END
                WHERE id = ?");
            $stmt->execute([$targetStatus, $targetStatus, $actorId, $targetStatus, $payslipId]);
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => $targetStatus === 'published' ? 'Payslip published to employee.' : 'Payslip reverted to draft.'];
        } elseif ($action === 'publish_all_drafts') {
            $stmt = $db->prepare("UPDATE payslips SET status = 'published', published_by = ?, published_at = NOW() WHERE pay_month = ? AND status = 'draft'");
            $stmt->execute([$actorId, $redirectMonth]);
            $cnt = $stmt->rowCount();
            $_SESSION['payslip_flash'] = ['type' => 'success', 'msg' => "Published {$cnt} draft payslip(s) for {$redirectMonth}."];
        } elseif ($action === 'delete_payslip') {
            $payslipId = (int)($_POST['payslip_id'] ?? 0);
            $stmt = $db->prepare("DELETE FROM payslips WHERE id = ?");
            $stmt->execute([$payslipId]);
            $_SESSION['payslip_flash'] = ['type' => 'info', 'msg' => 'Payslip deleted successfully.'];
        }
    } catch (Throwable $e) {
        $_SESSION['payslip_flash'] = ['type' => 'danger', 'msg' => 'Error: ' . $e->getMessage()];
    }

    $qs = http_build_query([
        'month' => $redirectMonth,
        'department_id' => $selectedDept,
        'status_filter' => $selectedStatus,
        'tab' => $redirectTab,
    ]);
    header("Location: payslips.php?{$qs}");
    exit;
}

$flash = $_SESSION['payslip_flash'] ?? null;
unset($_SESSION['payslip_flash']);

$settings = getCompanyPayrollSettings($db);
$departments = $db->query("SELECT id, name FROM departments ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

// Fetch all active employee + HOD users
$where = ["u.is_active = 1", "u.role IN ('employee', 'hod')"];
$params = [];
if ($selectedDept !== '') {
    $where[] = "u.department_id = ?";
    $params[] = (int)$selectedDept;
}
$whereSql = implode(' AND ', $where);

$empStmt = $db->prepare("
    SELECT u.id, u.full_name, u.email, u.role, u.position, u.department_id,
           d.name AS department_name
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE {$whereSql}
    ORDER BY u.full_name ASC
");
$empStmt->execute($params);
$employees = $empStmt->fetchAll(PDO::FETCH_ASSOC);

// Existing payslips for selected month
$psStmt = $db->prepare("SELECT * FROM payslips WHERE pay_month = ? ORDER BY id DESC");
$psStmt->execute([$selectedMonth]);
$payslipsByUser = [];
$manualPayslips = [];
foreach ($psStmt->fetchAll(PDO::FETCH_ASSOC) as $ps) {
    if (!empty($ps['user_id'])) {
        $payslipsByUser[(int)$ps['user_id']] = $ps;
    } else {
        $manualPayslips[] = $ps;
    }
}

// Build combined rows with live attendance preview for ungenerated employees
$rows = [];
$summary = [
    'total_employees' => count($employees),
    'profiles_ready' => 0,
    'draft_count' => 0,
    'published_count' => 0,
    'total_net_payout' => 0.0,
];

foreach ($employees as $emp) {
    $uid = (int)$emp['id'];
    $profile = getOrPrefillPayrollProfile($db, $uid);
    if (!empty($profile['has_profile']) && (float)$profile['monthly_gross'] > 0) {
        $summary['profiles_ready']++;
    }
    $ps = $payslipsByUser[$uid] ?? null;

    if ($ps) {
        if ($ps['status'] === 'published') {
            $summary['published_count']++;
        } else {
            $summary['draft_count']++;
        }
        $summary['total_net_payout'] += (float)$ps['net_payable'];
        $rowStatus = $ps['status'];
    } else {
        $rowStatus = 'not_generated';
    }

    if ($selectedStatus !== '' && $selectedStatus !== $rowStatus) {
        continue;
    }

    $liveAttendance = $ps ? null : calculateMonthlyAttendanceForUser($db, $uid, $selectedMonth, $settings);
    $liveAmounts = $ps ? null : calculatePayslipAmounts($profile, $liveAttendance, $settings);

    $rows[] = [
        'user' => $emp,
        'profile' => $profile,
        'payslip' => $ps,
        'status' => $rowStatus,
        'live_attendance' => $liveAttendance,
        'live_amounts' => $liveAmounts,
        'is_manual' => false,
    ];
}

// Include standalone manual payslips (created without selecting a user account)
foreach ($manualPayslips as $mps) {
    if ($mps['status'] === 'published') {
        $summary['published_count']++;
    } else {
        $summary['draft_count']++;
    }
    $summary['total_net_payout'] += (float)$mps['net_payable'];
    if ($selectedStatus !== '' && $selectedStatus !== $mps['status']) {
        continue;
    }
    if ($selectedDept !== '') {
        continue;
    }
    $rows[] = [
        'user' => [
            'id' => 0,
            'full_name' => $mps['employee_name'],
            'email' => '',
            'department_name' => $mps['department_name'] ?: 'Manual Entry',
        ],
        'profile' => [
            'employee_code' => $mps['employee_code'],
            'designation' => $mps['designation'],
            'grade' => $mps['grade'],
            'monthly_gross' => $mps['gross_earnings'],
        ],
        'payslip' => $mps,
        'status' => $mps['status'],
        'live_attendance' => null,
        'live_amounts' => null,
        'is_manual' => true,
    ];
}

// All active employees for Profiles tab (unfiltered by status)
$allProfiles = [];
$allUsersForProfiles = $db->query("
    SELECT u.id, u.full_name, u.email, u.role, d.name AS department_name
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE u.is_active = 1 AND u.role IN ('employee', 'hod')
    ORDER BY u.full_name ASC
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($allUsersForProfiles as $u) {
    $allProfiles[] = getOrPrefillPayrollProfile($db, (int)$u['id']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payslips Management - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="../../assets/css/style.css" rel="stylesheet">
    <style>
        .stat-card {
            border-radius: 10px;
            border: none;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }
        .table-payslips th {
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }
        .table-payslips td {
            vertical-align: middle;
            font-size: 0.88rem;
        }
        .nav-tabs .nav-link.active {
            font-weight: 600;
            color: #0d6efd;
        }
    </style>
</head>
<body style="background-color: #f8f9fa;">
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
            <!-- Sidebar -->
            <div class="col-md-3 col-lg-2 px-0 sidebar-custom" style="background: #2c3e50; min-height: calc(100vh - 56px); color: white; padding-top: 20px;">
                <div class="text-center mb-4">
                    <h5><i class="fas fa-user-shield"></i> Management</h5>
                    <small><?php echo htmlspecialchars($user_name); ?></small>
                </div>
                <ul class="nav flex-column d-none d-md-block">
                    <li class="nav-item"><a class="nav-link text-white" href="index.php"><i class="fas fa-tachometer-alt"></i> Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="tasks.php"><i class="fas fa-tasks"></i> Tasks</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="departments.php"><i class="fas fa-sitemap"></i> Departments</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="joining_applications.php"><i class="fas fa-file-signature"></i> Joining Form</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="users.php"><i class="fas fa-users"></i> Users</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="performance.php"><i class="fas fa-chart-line"></i> Performance</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="admin_attendance_report.php"><i class="fas fa-chart-bar"></i> Attendance Report</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="manage_holidays.php"><i class="fas fa-calendar-day"></i> Manage Holidays</a></li>
                    <li class="nav-item"><a class="nav-link text-white" href="manage_leaves.php"><i class="fas fa-envelope-open-text"></i> Manage Leaves</a></li>
                    <li class="nav-item"><a class="nav-link text-white active bg-primary rounded" href="payslips.php"><i class="fas fa-file-invoice-dollar"></i> Payslips</a></li>
                </ul>
            </div>

            <!-- Main Content -->
            <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 py-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <h2 class="h3 fw-bold mb-1"><i class="fas fa-file-invoice-dollar text-primary me-2"></i>HR Payroll &amp; Payslips</h2>
                        <p class="text-muted small mb-0">Generate attendance-based payslips, review deductions &amp; leaves, publish to employees, and export/print PDFs.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="payslip_create.php?month=<?php echo urlencode($selectedMonth); ?>" class="btn btn-danger btn-sm">
                            <i class="fas fa-plus-circle me-1"></i> Create Payslip
                        </a>
                        <a href="admin_attendance_report.php?month=<?php echo urlencode($selectedMonth); ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="fas fa-calendar-check me-1"></i> View Attendance Report
                        </a>
                    </div>
                </div>

                <?php if ($flash): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?> alert-dismissible fade show">
                        <?php echo htmlspecialchars($flash['msg']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <!-- Summary KPIs -->
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <div class="card stat-card border-start border-primary border-4">
                            <div class="card-body">
                                <div class="text-muted small">Active Employees</div>
                                <div class="fs-3 fw-bold"><?php echo $summary['total_employees']; ?></div>
                                <small class="text-muted"><?php echo $summary['profiles_ready']; ?> salary profiles configured</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card border-start border-warning border-4">
                            <div class="card-body">
                                <div class="text-muted small">Draft Payslips (<?php echo date('M Y', strtotime($selectedMonth . '-01')); ?>)</div>
                                <div class="fs-3 fw-bold text-warning"><?php echo $summary['draft_count']; ?></div>
                                <small class="text-muted">Awaiting HR review / publish</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card border-start border-success border-4">
                            <div class="card-body">
                                <div class="text-muted small">Published Payslips</div>
                                <div class="fs-3 fw-bold text-success"><?php echo $summary['published_count']; ?></div>
                                <small class="text-muted">Visible to employees</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card stat-card border-start border-info border-4">
                            <div class="card-body">
                                <div class="text-muted small">Total Net Payroll</div>
                                <div class="fs-3 fw-bold text-info">&#8377;<?php echo number_format($summary['total_net_payout'], 2); ?></div>
                                <small class="text-muted">Generated for <?php echo date('M Y', strtotime($selectedMonth . '-01')); ?></small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Navigation Tabs -->
                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab === 'payslips' ? 'active' : ''; ?>"
                           href="payslips.php?month=<?php echo urlencode($selectedMonth); ?>&tab=payslips">
                            <i class="fas fa-receipt me-1"></i> Monthly Payslips
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab === 'profiles' ? 'active' : ''; ?>"
                           href="payslips.php?month=<?php echo urlencode($selectedMonth); ?>&tab=profiles">
                            <i class="fas fa-id-card me-1"></i> Salary &amp; Statutory Profiles
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab === 'settings' ? 'active' : ''; ?>"
                           href="payslips.php?month=<?php echo urlencode($selectedMonth); ?>&tab=settings">
                            <i class="fas fa-cog me-1"></i> Company Payslip Settings
                        </a>
                    </li>
                </ul>

                <?php if ($activeTab === 'payslips'): ?>
                    <!-- Filters & Bulk Actions -->
                    <div class="card mb-3">
                        <div class="card-body">
                            <form method="GET" class="row g-3 align-items-end">
                                <input type="hidden" name="tab" value="payslips">
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Payslip Month</label>
                                    <input type="month" name="month" class="form-control" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Department</label>
                                    <select name="department_id" class="form-select">
                                        <option value="">All Departments</option>
                                        <?php foreach ($departments as $d): ?>
                                            <option value="<?php echo $d['id']; ?>" <?php echo $selectedDept == $d['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($d['name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Status</label>
                                    <select name="status_filter" class="form-select">
                                        <option value="">All Statuses</option>
                                        <option value="not_generated" <?php echo $selectedStatus === 'not_generated' ? 'selected' : ''; ?>>Not Generated</option>
                                        <option value="draft" <?php echo $selectedStatus === 'draft' ? 'selected' : ''; ?>>Draft</option>
                                        <option value="published" <?php echo $selectedStatus === 'published' ? 'selected' : ''; ?>>Published</option>
                                    </select>
                                </div>
                                <div class="col-md-3 d-flex gap-2">
                                    <button type="submit" class="btn btn-primary"><i class="fas fa-filter me-1"></i> Filter</button>
                                    <a href="payslips.php" class="btn btn-outline-secondary">Reset</a>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Monthly Payslips Table -->
                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-bordered table-payslips mb-0">
                                    <thead class="table-dark">
                                        <tr>
                                            <th>Employee</th>
                                            <th>Department</th>
                                            <th style="min-width: 270px;">Attendance &amp; Paid Days</th>
                                            <th class="text-end">Gross (&#8377;)</th>
                                            <th class="text-end">Deductions (&#8377;)</th>
                                            <th class="text-end">Net Pay (&#8377;)</th>
                                            <th class="text-center">Status</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($rows)): ?>
                                            <tr>
                                                <td colspan="8" class="text-center py-4 text-muted">No employees match the selected filters.</td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($rows as $r):
                                                $u = $r['user'];
                                                $prof = $r['profile'];
                                                $ps = $r['payslip'];
                                                $att = $ps ?: $r['live_attendance'];
                                                $amt = $ps ?: $r['live_amounts'];
                                                $empCode = $ps ? $ps['employee_code'] : $prof['employee_code'];
                                            ?>
                                                <tr>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($u['full_name']); ?></strong>
                                                        <?php if ($empCode): ?>
                                                            <span class="badge bg-light text-dark border ms-1"><?php echo htmlspecialchars($empCode); ?></span>
                                                        <?php endif; ?>
                                                        <?php if (!empty($r['is_manual'])): ?>
                                                            <span class="badge bg-info text-dark ms-1">Manual</span>
                                                        <?php endif; ?>
                                                        <br><small class="text-muted"><?php echo htmlspecialchars($ps ? $ps['designation'] : ($prof['designation'] ?: $u['email'])); ?></small>
                                                    </td>
                                                    <td>
                                                        <?php echo htmlspecialchars($u['department_name'] ?? 'N/A'); ?>
                                                    </td>
                                                    <?php
                                                        $fmtNum = function ($n) {
                                                            $f = (float)$n;
                                                            return fmod($f, 1.0) === 0.0 ? (string)(int)$f : rtrim(rtrim(number_format($f, 2), '0'), '.');
                                                        };
                                                        $unpaidVal = (float)($att['leave_days'] ?? 0);
                                                    ?>
                                                    <td style="min-width: 270px; white-space: nowrap;">
                                                        <div class="mb-1">
                                                            <strong class="text-primary">Paid: <?php echo $fmtNum($att['paid_days']); ?></strong>
                                                            <span class="text-muted">/ <?php echo $fmtNum($att['month_days']); ?> days</span>
                                                            &nbsp;&middot;&nbsp;
                                                            <span class="<?php echo $unpaidVal > 0 ? 'text-danger fw-bold' : 'text-muted'; ?>">
                                                                Unpaid: <?php echo $fmtNum($unpaidVal); ?>
                                                            </span>
                                                        </div>
                                                        <small class="text-muted">
                                                            <span class="text-success fw-semibold">Present: <?php echo $fmtNum($att['present_days']); ?></span>
                                                            &nbsp;&middot;&nbsp;
                                                            <span class="text-danger fw-semibold">Absent: <?php echo $fmtNum($att['absent_days'] ?? 0); ?></span>
                                                            &nbsp;&middot;&nbsp;
                                                            Hol: <?php echo $fmtNum($att['paid_holidays']); ?>
                                                        </small>
                                                    </td>
                                                    <td class="text-end">
                                                        <?php if (!$ps && (float)$prof['monthly_gross'] <= 0): ?>
                                                            <span class="badge bg-secondary">Profile Not Set</span>
                                                        <?php else: ?>
                                                            &#8377;<?php echo number_format((float)$amt['gross_earnings'], 2); ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-end">&#8377;<?php echo number_format((float)$amt['gross_deductions'], 2); ?></td>
                                                    <td class="text-end fw-bold text-success">&#8377;<?php echo number_format((float)$amt['net_payable'], 2); ?></td>
                                                    <td class="text-center">
                                                        <?php if ($r['status'] === 'published'): ?>
                                                            <form method="POST" class="d-inline" title="Click to revert to Draft">
                                                                <input type="hidden" name="action" value="toggle_publish">
                                                                <input type="hidden" name="payslip_id" value="<?php echo $ps['id']; ?>">
                                                                <input type="hidden" name="target_status" value="draft">
                                                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                                                <button type="submit" class="badge bg-success border-0" style="cursor:pointer;">
                                                                    <i class="fas fa-check-circle me-1"></i>Published
                                                                </button>
                                                            </form>
                                                        <?php elseif ($r['status'] === 'draft'): ?>
                                                            <form method="POST" class="d-inline" title="Click to Publish to Employee">
                                                                <input type="hidden" name="action" value="toggle_publish">
                                                                <input type="hidden" name="payslip_id" value="<?php echo $ps['id']; ?>">
                                                                <input type="hidden" name="target_status" value="published">
                                                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                                                <button type="submit" class="badge bg-warning text-dark border-0" style="cursor:pointer;">
                                                                    <i class="fas fa-pencil-alt me-1"></i>Draft
                                                                </button>
                                                            </form>
                                                        <?php else: ?>
                                                            <span class="badge bg-light text-secondary border">Not Generated</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center text-nowrap">
                                                        <?php if (!$ps): ?>
                                                            <form method="POST" class="d-inline">
                                                                <input type="hidden" name="action" value="generate_single">
                                                                <input type="hidden" name="user_id" value="<?php echo $u['id']; ?>">
                                                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-primary" title="Generate Draft Payslip">
                                                                    <i class="fas fa-plus-circle"></i> Generate
                                                                </button>
                                                            </form>
                                                        <?php else: ?>
                                                            <a href="payslip_create.php?id=<?php echo $ps['id']; ?>" class="btn btn-sm btn-outline-primary"
                                                               title="Edit Payslip">
                                                                <i class="fas fa-edit"></i>
                                                            </a>
                                                            <a href="payslip_pdf.php?id=<?php echo $ps['id']; ?>" target="_blank"
                                                               class="btn btn-sm btn-outline-danger" title="View / Print / Download PDF">
                                                                <i class="fas fa-file-pdf"></i>
                                                            </a>
                                                            <form method="POST" class="d-inline" onsubmit="return confirm('Delete this payslip?');">
                                                                <input type="hidden" name="action" value="delete_payslip">
                                                                <input type="hidden" name="payslip_id" value="<?php echo $ps['id']; ?>">
                                                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Delete Payslip">
                                                                    <i class="fas fa-trash"></i>
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                <?php elseif ($activeTab === 'profiles'): ?>
                    <!-- Salary & Statutory Profiles -->
                    <div class="card mb-3">
                        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <h5 class="mb-1">Employee Salary &amp; Statutory Profiles</h5>
                                <small class="text-muted">Configure Employee Code, Location, EPF A/C, UAN, Bank A/C, and monthly salary components.</small>
                            </div>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="sync_from_joining">
                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                <input type="hidden" name="redirect_tab" value="profiles">
                                <button type="submit" class="btn btn-outline-primary btn-sm">
                                    <i class="fas fa-file-import me-1"></i> Sync Details from Joining Forms
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover table-bordered table-payslips mb-0">
                                    <thead class="table-dark">
                                        <tr>
                                            <th>Employee</th>
                                            <th>Employee Code</th>
                                            <th>Location / Dept</th>
                                            <th>EPF / UAN / Bank A/C</th>
                                            <th class="text-end">Gross (&#8377;)</th>
                                            <th class="text-end">Basic / HRA</th>
                                            <th class="text-end">PF / PT / ESIC</th>
                                            <th class="text-center">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($allProfiles as $p): ?>
                                            <tr>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($p['full_name']); ?></strong>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($p['designation'] ?: $p['email']); ?></small>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($p['employee_code'] ?: '—'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($p['location'] ?: '—'); ?>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($p['department_name'] ?? 'N/A'); ?></small>
                                                </td>
                                                <td>
                                                    <small>
                                                        EPF: <?php echo htmlspecialchars($p['epf_account'] ?: '—'); ?><br>
                                                        UAN: <?php echo htmlspecialchars($p['uan'] ?: '—'); ?><br>
                                                        Bank: <?php echo htmlspecialchars($p['bank_account_no'] ?: '—'); ?>
                                                    </small>
                                                </td>
                                                <td class="text-end fw-bold">&#8377;<?php echo number_format((float)$p['monthly_gross'], 2); ?></td>
                                                <td class="text-end">
                                                    <small>
                                                        B: &#8377;<?php echo number_format((float)$p['basic_amount'], 2); ?><br>
                                                        H: &#8377;<?php echo number_format((float)$p['hra_amount'], 2); ?>
                                                    </small>
                                                </td>
                                                <td class="text-end">
                                                    <small>
                                                        PF: <?php echo number_format((float)$p['pf_amount'], 2); ?> |
                                                        PT: <?php echo number_format((float)$p['pt_amount'], 2); ?> |
                                                        ESIC: <?php echo number_format((float)$p['esic_amount'], 2); ?>
                                                    </small>
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-sm btn-primary edit-profile-btn"
                                                            data-profile='<?php echo htmlspecialchars(json_encode($p), ENT_QUOTES, 'UTF-8'); ?>'>
                                                        <i class="fas fa-sliders-h me-1"></i> Configure
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                <?php else: ?>
                    <?php
                        $currentWeeklyTokens = getCompanyWeeklyOffTokens($settings);
                        $currentCustomRules = getCustomHolidayRules($settings);
                        $currentCompanyLogo = getPayslipLogoSrc(null, $settings['company_logo_data'] ?? null);
                        $defaultFallbackLogo = getPayslipLogoSrc(null, null);
                        $hasCustomCompanyLogo = !empty($settings['company_logo_data']) && strpos((string)$settings['company_logo_data'], 'data:image/') === 0;
                        $includeHolidaysTable = !isset($settings['include_holidays_table']) || !empty($settings['include_holidays_table']);
                        $weekdayOptions = [
                            '7' => 'Sunday',
                            '6' => 'Saturday (All)',
                            'sat_2_4' => '2nd & 4th Saturday',
                            '1' => 'Monday',
                            '2' => 'Tuesday',
                            '3' => 'Wednesday',
                            '4' => 'Thursday',
                            '5' => 'Friday',
                        ];
                    ?>
                    <!-- Company Payslip Settings -->
                    <div class="card">
                        <div class="card-header bg-light">
                            <h5 class="mb-0"><i class="fas fa-building me-2"></i>Company Header &amp; Attendance Payroll Rules</h5>
                        </div>
                        <div class="card-body">
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="save_company_settings">
                                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                                <input type="hidden" name="redirect_tab" value="settings">
                                <input type="hidden" name="company_logo_data" id="settings_company_logo_data" value="">
                                <input type="hidden" name="reset_company_logo" id="settings_reset_logo" value="0">

                                <div class="row g-4">
                                    <!-- Left: Company Identity & Logo Upload -->
                                    <div class="col-lg-6">
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Company Name (Payslip Header) *</label>
                                            <input type="text" name="company_name" class="form-control" required
                                                   value="<?php echo htmlspecialchars($settings['company_name']); ?>">
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Company Address (Payslip Sub-header) *</label>
                                            <textarea name="company_address" rows="2" class="form-control" required><?php echo htmlspecialchars($settings['company_address']); ?></textarea>
                                        </div>
                                        <div class="p-3 border rounded bg-light">
                                            <label class="form-label fw-bold d-block mb-2">
                                                <i class="fas fa-image me-1 text-primary"></i> Company Logo
                                                <span class="text-muted fw-normal small ms-1">(Dimensions: 240 × 240 pixels)</span>
                                            </label>
                                            <div class="d-flex align-items-center gap-3 flex-wrap">
                                                <div class="border rounded bg-white d-flex align-items-center justify-content-center overflow-hidden"
                                                     style="width: 96px; height: 96px; flex-shrink: 0;">
                                                    <?php if ($currentCompanyLogo !== ''): ?>
                                                        <img id="companyLogoPreview" src="<?php echo htmlspecialchars($currentCompanyLogo); ?>"
                                                             data-default-src="<?php echo htmlspecialchars($defaultFallbackLogo); ?>"
                                                             alt="Company Logo" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                                                    <?php else: ?>
                                                        <span id="companyLogoPlaceholder" class="text-muted small text-center px-2">No Logo</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="flex-grow-1">
                                                    <input type="file" name="company_logo_file" id="companyLogoInput"
                                                           class="form-control form-control-sm mb-2"
                                                           accept="image/png,image/jpeg,image/webp">
                                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                                        <small id="companyLogoMeta" class="text-muted">
                                                            Dimensions: 240 × 240 pixels · Max 1MB (PNG, JPG, WebP)
                                                        </small>
                                                        <button type="button" id="resetCompanyLogoBtn"
                                                                class="btn btn-sm btn-outline-secondary py-0 px-2 <?php echo $hasCustomCompanyLogo ? '' : 'd-none'; ?>">
                                                            <i class="fas fa-undo me-1"></i>Reset to Default
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Right: Paid Holidays / Weekly Off Rules (Custom Rules Builder) -->
                                    <div class="col-lg-6">
                                        <div class="p-3 border rounded bg-light h-100">
                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                <label class="form-label fw-bold mb-0">
                                                    <i class="fas fa-calendar-check me-1 text-primary"></i> Paid Holidays / Weekly Off Rules
                                                </label>
                                                <button type="button" id="addCustomHolidayRuleBtn" class="btn btn-sm btn-outline-primary">
                                                    <i class="fas fa-plus me-1"></i> Add Rule
                                                </button>
                                            </div>
                                            <div class="small text-muted mb-2">
                                                Select recurring weekly offs and add any custom paid holiday rules (replacing fixed dropdown presets).
                                            </div>

                                            <div class="form-check mb-2 pb-2 border-bottom">
                                                <input class="form-check-input" type="checkbox" name="include_holidays_table"
                                                       id="includeHolidaysTable" value="1" <?php echo $includeHolidaysTable ? 'checked' : ''; ?>>
                                                <label class="form-check-label fw-semibold" for="includeHolidaysTable">
                                                    Include Company Holidays Table (<a href="manage_holidays.php">Manage Holidays</a>)
                                                </label>
                                            </div>

                                            <div class="mb-3">
                                                <div class="small fw-bold text-secondary mb-1">Weekly Off Days:</div>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <?php foreach ($weekdayOptions as $tok => $tokLabel): ?>
                                                        <label class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1 bg-white text-dark">
                                                            <input type="checkbox" name="weekly_off_days[]" value="<?php echo htmlspecialchars($tok); ?>"
                                                                   class="form-check-input mt-0"
                                                                   <?php echo in_array((string)$tok, $currentWeeklyTokens, true) ? 'checked' : ''; ?>>
                                                            <span><?php echo htmlspecialchars($tokLabel); ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>

                                            <div>
                                                <div class="small fw-bold text-secondary mb-1">Custom Holiday / Off Rules:</div>
                                                <div id="customHolidayRulesList" class="d-flex flex-column gap-2">
                                                    <?php foreach ($currentCustomRules as $r): ?>
                                                        <div class="custom-rule-row bg-white border rounded p-2 d-flex flex-wrap gap-2 align-items-center">
                                                            <input type="text" name="rule_name[]" class="form-control form-control-sm"
                                                                   style="flex: 1 1 130px;" placeholder="Rule name (e.g. Founder Day)"
                                                                   value="<?php echo htmlspecialchars($r['name']); ?>">
                                                            <select name="rule_type[]" class="form-select form-select-sm rule-type-select" style="width: 155px;">
                                                                <option value="date" <?php echo $r['type'] === 'date' ? 'selected' : ''; ?>>Specific Date</option>
                                                                <option value="annual" <?php echo $r['type'] === 'annual' ? 'selected' : ''; ?>>Every Year (MM-DD)</option>
                                                                <option value="nth_weekday" <?php echo $r['type'] === 'nth_weekday' ? 'selected' : ''; ?>>Nth Weekday/Month</option>
                                                                <option value="weekday" <?php echo $r['type'] === 'weekday' ? 'selected' : ''; ?>>Weekly Day</option>
                                                            </select>
                                                            <input type="date" name="rule_date[]" class="form-control form-control-sm rule-field-date <?php echo $r['type'] === 'date' ? '' : 'd-none'; ?>"
                                                                   style="width: 145px;" value="<?php echo htmlspecialchars($r['date']); ?>">
                                                            <input type="text" name="rule_month_day[]" class="form-control form-control-sm rule-field-annual <?php echo $r['type'] === 'annual' ? '' : 'd-none'; ?>"
                                                                   style="width: 100px;" placeholder="MM-DD" pattern="\d{2}-\d{2}"
                                                                   value="<?php echo htmlspecialchars($r['month_day']); ?>">
                                                            <select name="rule_nth[]" class="form-select form-select-sm rule-field-nth <?php echo $r['type'] === 'nth_weekday' ? '' : 'd-none'; ?>" style="width: 85px;">
                                                                <?php foreach (['1' => '1st', '2' => '2nd', '3' => '3rd', '4' => '4th', '5' => '5th', 'last' => 'Last'] as $nv => $nl): ?>
                                                                    <option value="<?php echo $nv; ?>" <?php echo $r['nth'] === (string)$nv ? 'selected' : ''; ?>><?php echo $nl; ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <select name="rule_weekday[]" class="form-select form-select-sm rule-field-weekday <?php echo in_array($r['type'], ['nth_weekday', 'weekday'], true) ? '' : 'd-none'; ?>" style="width: 115px;">
                                                                <?php foreach (['1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday', '7' => 'Sunday'] as $wv => $wl): ?>
                                                                    <option value="<?php echo $wv; ?>" <?php echo $r['weekday'] === (string)$wv ? 'selected' : ''; ?>><?php echo $wl; ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <button type="button" class="btn btn-sm btn-outline-danger remove-rule-btn" title="Remove rule">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                                <div id="customHolidayRulesEmpty" class="text-muted small fst-italic mt-1 <?php echo empty($currentCustomRules) ? '' : 'd-none'; ?>">
                                                    No custom rules added yet. Click "+ Add Rule" to create custom paid holiday rules.
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="col-md-3">
                                        <label class="form-label fw-bold">Default Basic % of Gross</label>
                                        <input type="number" step="0.01" name="default_basic_pct" class="form-control"
                                               value="<?php echo htmlspecialchars((string)$settings['default_basic_pct']); ?>">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-bold">Default HRA % of Gross</label>
                                        <input type="number" step="0.01" name="default_hra_pct" class="form-control"
                                               value="<?php echo htmlspecialchars((string)$settings['default_hra_pct']); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label fw-bold">Default Remarks</label>
                                        <input type="text" name="default_remarks" class="form-control"
                                               value="<?php echo htmlspecialchars((string)($settings['default_remarks'] ?? '')); ?>"
                                               placeholder="Optional default remarks printed on payslips">
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="deduct_absent_as_lop" id="deductAbsent"
                                                   <?php echo !empty($settings['deduct_absent_as_lop']) ? 'checked' : ''; ?>>
                                            <label class="form-check-label" for="deductAbsent">
                                                Automatically treat unpunched / absent past working days (without approved paid leave) as Leave Without Pay (LOP)
                                            </label>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-save me-1"></i> Save Settings
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <!-- Edit Employee Profile Modal -->
    <div class="modal fade" id="profileModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <form method="POST" class="modal-content">
                <input type="hidden" name="action" value="save_profile">
                <input type="hidden" name="user_id" id="prof_user_id">
                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                <input type="hidden" name="redirect_tab" value="profiles">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-user-cog me-2"></i>Configure Salary Profile: <span id="prof_emp_name"></span></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Employee Code</label>
                            <input type="text" name="employee_code" id="prof_employee_code" class="form-control" placeholder="e.g. OCATS024">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Location</label>
                            <input type="text" name="location" id="prof_location" class="form-control" placeholder="e.g. TELENGANA-OCAPL">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Designation</label>
                            <input type="text" name="designation" id="prof_designation" class="form-control" placeholder="e.g. Operation Executive">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">EPF A/C</label>
                            <input type="text" name="epf_account" id="prof_epf_account" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">UAN</label>
                            <input type="text" name="uan" id="prof_uan" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Bank Name</label>
                            <input type="text" name="bank_name" id="prof_bank_name" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Bank A/C No</label>
                            <input type="text" name="bank_account_no" id="prof_bank_account_no" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Bank IFSC</label>
                            <input type="text" name="bank_ifsc" id="prof_bank_ifsc" class="form-control">
                        </div>

                        <div class="col-12"><hr class="my-1"><strong class="small text-primary">Monthly Earnings (Full Month)</strong></div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Monthly Gross (&#8377;)</label>
                            <div class="input-group">
                                <input type="number" step="0.01" name="monthly_gross" id="prof_monthly_gross" class="form-control" required>
                                <button type="button" class="btn btn-outline-secondary" id="autoSplitBtn" title="Split 50/50 Basic & HRA">50/50</button>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Basic (&#8377;)</label>
                            <input type="number" step="0.01" name="basic_amount" id="prof_basic_amount" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">HRA (&#8377;)</label>
                            <input type="number" step="0.01" name="hra_amount" id="prof_hra_amount" class="form-control" required>
                        </div>

                        <div class="col-12"><hr class="my-1"><strong class="small text-danger">Monthly Deductions</strong></div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Provident Fund (&#8377;)</label>
                            <input type="number" step="0.01" name="pf_amount" id="prof_pf_amount" class="form-control" value="0">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Profession Tax (&#8377;)</label>
                            <input type="number" step="0.01" name="pt_amount" id="prof_pt_amount" class="form-control" value="0">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">ESIC (&#8377;)</label>
                            <input type="number" step="0.01" name="esic_amount" id="prof_esic_amount" class="form-control" value="0">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="prorate_by_attendance" id="prof_prorate" checked>
                                <label class="form-check-label small" for="prof_prorate">
                                    Pro-rate Gross, Basic &amp; HRA automatically based on Paid Days / Month Days
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i> Save Profile</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit / Review Payslip Modal -->
    <div class="modal fade" id="payslipModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <form method="POST" class="modal-content">
                <input type="hidden" name="action" value="update_payslip">
                <input type="hidden" name="payslip_id" id="ps_id">
                <input type="hidden" name="pay_month" value="<?php echo htmlspecialchars($selectedMonth); ?>">
                <input type="hidden" name="redirect_tab" value="payslips">
                <input type="hidden" name="payslip_status" id="ps_status_input">
                <input type="hidden" name="save_and_publish" id="ps_save_publish" value="0">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title"><i class="fas fa-file-invoice-dollar me-2"></i>Review / Edit Payslip (<span id="ps_month_badge"></span>)</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Name</label>
                            <input type="text" name="employee_name" id="ps_employee_name" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Employee Code</label>
                            <input type="text" name="employee_code" id="ps_employee_code" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Location</label>
                            <input type="text" name="location" id="ps_location" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Department</label>
                            <input type="text" name="department_name" id="ps_department_name" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Designation</label>
                            <input type="text" name="designation" id="ps_designation" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">EPF A/C</label>
                            <input type="text" name="epf_account" id="ps_epf_account" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">UAN</label>
                            <input type="text" name="uan" id="ps_uan" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Bank A/C</label>
                            <input type="text" name="bank_account_no" id="ps_bank_account_no" class="form-control form-control-sm">
                        </div>

                        <div class="col-12"><hr class="my-1"><strong class="small text-primary">Attendance &amp; Leaves</strong></div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Month Days</label>
                            <input type="number" step="0.01" name="month_days" id="ps_month_days" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Paid Holidays</label>
                            <input type="number" step="0.01" name="paid_holidays" id="ps_paid_holidays" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Leave Days (LOP)</label>
                            <input type="number" step="0.01" name="leave_days" id="ps_leave_days" class="form-control form-control-sm" placeholder="Blank if 0">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Paid Days</label>
                            <input type="number" step="0.01" name="paid_days" id="ps_paid_days" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold">CL</label>
                            <input type="number" step="0.01" name="cl_days" id="ps_cl_days" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold">PL</label>
                            <input type="number" step="0.01" name="pl_days" id="ps_pl_days" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold">SL</label>
                            <input type="number" step="0.01" name="sl_days" id="ps_sl_days" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold">Total</label>
                            <input type="text" id="ps_total_leaves_disp" class="form-control form-control-sm bg-light" readonly>
                        </div>

                        <div class="col-12"><hr class="my-1"><strong class="small text-success">Earnings &amp; Deductions (Rs.)</strong></div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Gross</label>
                            <input type="number" step="0.01" name="gross_salary" id="ps_gross_salary" class="form-control form-control-sm ps-calc">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Basic</label>
                            <input type="number" step="0.01" name="basic_salary" id="ps_basic_salary" class="form-control form-control-sm ps-calc">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">HRA</label>
                            <input type="number" step="0.01" name="hra_salary" id="ps_hra_salary" class="form-control form-control-sm ps-calc">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Provident Fund</label>
                            <input type="number" step="0.01" name="pf_deduction" id="ps_pf_deduction" class="form-control form-control-sm ps-calc">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Profession Tax</label>
                            <input type="number" step="0.01" name="pt_deduction" id="ps_pt_deduction" class="form-control form-control-sm ps-calc">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">ESIC</label>
                            <input type="number" step="0.01" name="esic_deduction" id="ps_esic_deduction" class="form-control form-control-sm ps-calc">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Received Salary Month Label</label>
                            <input type="text" name="received_month_label" id="ps_received_month_label" class="form-control form-control-sm" placeholder="e.g. April-2025">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label small fw-bold">Remarks</label>
                            <input type="text" name="remarks" id="ps_remarks" class="form-control form-control-sm">
                        </div>

                        <div class="col-12">
                            <div class="alert alert-light border d-flex justify-content-between align-items-center mb-0">
                                <span>Gross Earnings: <strong id="ps_calc_gross">&#8377;0.00</strong></span>
                                <span>Gross Deductions: <strong id="ps_calc_ded" class="text-danger">&#8377;0.00</strong></span>
                                <span>Net Payable: <strong id="ps_calc_net" class="text-success fs-5">&#8377;0.00</strong></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" onclick="document.getElementById('ps_save_publish').value='0'">
                        <i class="fas fa-save me-1"></i> Save Changes
                    </button>
                    <button type="submit" class="btn btn-success" onclick="document.getElementById('ps_save_publish').value='1'">
                        <i class="fas fa-paper-plane me-1"></i> Save &amp; Publish
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            const basicPct = <?php echo json_encode((float)$settings['default_basic_pct']); ?>;

            // Profile modal setup
            const profileModalEl = document.getElementById('profileModal');
            const profileModal = profileModalEl ? new bootstrap.Modal(profileModalEl) : null;

            document.querySelectorAll('.edit-profile-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    const p = JSON.parse(btn.getAttribute('data-profile'));
                    document.getElementById('prof_user_id').value = p.user_id || '';
                    document.getElementById('prof_emp_name').textContent = p.full_name || '';
                    document.getElementById('prof_employee_code').value = p.employee_code || '';
                    document.getElementById('prof_location').value = p.location || '';
                    document.getElementById('prof_designation').value = p.designation || '';
                    document.getElementById('prof_epf_account').value = p.epf_account || '';
                    document.getElementById('prof_uan').value = p.uan || '';
                    document.getElementById('prof_bank_name').value = p.bank_name || '';
                    document.getElementById('prof_bank_account_no').value = p.bank_account_no || '';
                    document.getElementById('prof_bank_ifsc').value = p.bank_ifsc || '';
                    document.getElementById('prof_monthly_gross').value = p.monthly_gross || 0;
                    document.getElementById('prof_basic_amount').value = p.basic_amount || 0;
                    document.getElementById('prof_hra_amount').value = p.hra_amount || 0;
                    document.getElementById('prof_pf_amount').value = p.pf_amount || 0;
                    document.getElementById('prof_pt_amount').value = p.pt_amount || 0;
                    document.getElementById('prof_esic_amount').value = p.esic_amount || 0;
                    document.getElementById('prof_prorate').checked = parseInt(p.prorate_by_attendance ?? 1, 10) === 1;
                    profileModal.show();
                });
            });

            const autoSplitBtn = document.getElementById('autoSplitBtn');
            if (autoSplitBtn) {
                autoSplitBtn.addEventListener('click', () => {
                    const gross = parseFloat(document.getElementById('prof_monthly_gross').value) || 0;
                    const basic = Math.round((gross * (basicPct / 100)) * 100) / 100;
                    const hra = Math.round((gross - basic) * 100) / 100;
                    document.getElementById('prof_basic_amount').value = basic.toFixed(2);
                    document.getElementById('prof_hra_amount').value = hra.toFixed(2);
                });
            }

            // Payslip review modal setup
            const payslipModalEl = document.getElementById('payslipModal');
            const payslipModal = payslipModalEl ? new bootstrap.Modal(payslipModalEl) : null;

            function recalcPayslipPreview() {
                const basic = parseFloat(document.getElementById('ps_basic_salary').value) || 0;
                const hra = parseFloat(document.getElementById('ps_hra_salary').value) || 0;
                const grossField = parseFloat(document.getElementById('ps_gross_salary').value) || 0;
                const gross = Math.max(grossField, basic + hra);
                const pf = parseFloat(document.getElementById('ps_pf_deduction').value) || 0;
                const pt = parseFloat(document.getElementById('ps_pt_deduction').value) || 0;
                const esic = parseFloat(document.getElementById('ps_esic_deduction').value) || 0;
                const ded = pf + pt + esic;
                const net = Math.max(0, gross - ded);

                const cl = parseFloat(document.getElementById('ps_cl_days').value) || 0;
                const pl = parseFloat(document.getElementById('ps_pl_days').value) || 0;
                const sl = parseFloat(document.getElementById('ps_sl_days').value) || 0;
                document.getElementById('ps_total_leaves_disp').value = (cl + pl + sl).toFixed(2);

                document.getElementById('ps_calc_gross').textContent = '₹' + gross.toFixed(2);
                document.getElementById('ps_calc_ded').textContent = '₹' + ded.toFixed(2);
                document.getElementById('ps_calc_net').textContent = '₹' + net.toFixed(2);
            }

            document.querySelectorAll('.ps-calc, #ps_cl_days, #ps_pl_days, #ps_sl_days').forEach(el => {
                el.addEventListener('input', recalcPayslipPreview);
            });

            document.querySelectorAll('.edit-payslip-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    const ps = JSON.parse(btn.getAttribute('data-payslip'));
                    document.getElementById('ps_id').value = ps.id;
                    document.getElementById('ps_month_badge').textContent = ps.pay_month;
                    document.getElementById('ps_status_input').value = ps.status;
                    document.getElementById('ps_employee_name').value = ps.employee_name || '';
                    document.getElementById('ps_employee_code').value = ps.employee_code || '';
                    document.getElementById('ps_location').value = ps.location || '';
                    document.getElementById('ps_department_name').value = ps.department_name || '';
                    document.getElementById('ps_designation').value = ps.designation || '';
                    document.getElementById('ps_epf_account').value = ps.epf_account || '';
                    document.getElementById('ps_uan').value = ps.uan || '';
                    document.getElementById('ps_bank_account_no').value = ps.bank_account_no || '';

                    document.getElementById('ps_month_days').value = ps.month_days ?? 0;
                    document.getElementById('ps_paid_holidays').value = ps.paid_holidays ?? 0;
                    document.getElementById('ps_leave_days').value = ps.leave_days === null ? '' : ps.leave_days;
                    document.getElementById('ps_paid_days').value = ps.paid_days ?? 0;
                    document.getElementById('ps_cl_days').value = ps.cl_days ?? 0;
                    document.getElementById('ps_pl_days').value = ps.pl_days ?? 0;
                    document.getElementById('ps_sl_days').value = ps.sl_days ?? 0;

                    document.getElementById('ps_gross_salary').value = ps.gross_salary ?? 0;
                    document.getElementById('ps_basic_salary').value = ps.basic_salary ?? 0;
                    document.getElementById('ps_hra_salary').value = ps.hra_salary ?? 0;
                    document.getElementById('ps_pf_deduction').value = ps.pf_deduction ?? 0;
                    document.getElementById('ps_pt_deduction').value = ps.pt_deduction ?? 0;
                    document.getElementById('ps_esic_deduction').value = ps.esic_deduction ?? 0;

                    document.getElementById('ps_received_month_label').value = ps.received_month_label || '';
                    document.getElementById('ps_remarks').value = ps.remarks || '';
                    recalcPayslipPreview();
                    payslipModal.show();
                });
            });

            // Company Logo Upload (240 x 240 px normalization + preview + reset)
            const logoInput = document.getElementById('companyLogoInput');
            const logoPreview = document.getElementById('companyLogoPreview');
            const logoDataInput = document.getElementById('settings_company_logo_data');
            const resetLogoInput = document.getElementById('settings_reset_logo');
            const resetLogoBtn = document.getElementById('resetCompanyLogoBtn');
            const logoMeta = document.getElementById('companyLogoMeta');

            if (logoInput && logoDataInput) {
                logoInput.addEventListener('change', (e) => {
                    const file = e.target.files && e.target.files[0];
                    if (!file) return;
                    if (file.size > 1048576) {
                        alert('Logo image must be 1MB or less.');
                        logoInput.value = '';
                        return;
                    }
                    const reader = new FileReader();
                    reader.onload = () => {
                        const rawUrl = String(reader.result || '');
                        const img = new Image();
                        img.onload = () => {
                            let finalUrl = rawUrl;
                            if (img.width !== 240 || img.height !== 240) {
                                const canvas = document.createElement('canvas');
                                canvas.width = 240;
                                canvas.height = 240;
                                const ctx = canvas.getContext('2d');
                                ctx.clearRect(0, 0, 240, 240);
                                const scale = Math.min(240 / img.width, 240 / img.height);
                                const dw = Math.round(img.width * scale);
                                const dh = Math.round(img.height * scale);
                                const dx = Math.floor((240 - dw) / 2);
                                const dy = Math.floor((240 - dh) / 2);
                                ctx.drawImage(img, dx, dy, dw, dh);
                                finalUrl = canvas.toDataURL('image/png');
                                if (logoMeta) {
                                    logoMeta.textContent = `Uploaded (${img.width}×${img.height}) → normalized to 240 × 240 pixels`;
                                }
                            } else if (logoMeta) {
                                logoMeta.textContent = 'Dimensions verified: 240 × 240 pixels';
                            }
                            logoDataInput.value = finalUrl;
                            if (resetLogoInput) resetLogoInput.value = '0';
                            if (logoPreview) logoPreview.src = finalUrl;
                            if (resetLogoBtn) resetLogoBtn.classList.remove('d-none');
                        };
                        img.src = rawUrl;
                    };
                    reader.readAsDataURL(file);
                });
            }

            if (resetLogoBtn && logoPreview) {
                resetLogoBtn.addEventListener('click', () => {
                    const defSrc = logoPreview.getAttribute('data-default-src') || '';
                    if (defSrc) logoPreview.src = defSrc;
                    if (logoDataInput) logoDataInput.value = '';
                    if (resetLogoInput) resetLogoInput.value = '1';
                    if (logoInput) logoInput.value = '';
                    if (logoMeta) logoMeta.textContent = 'Reset to default logo (240 × 240 pixels). Click Save Settings to apply.';
                    resetLogoBtn.classList.add('d-none');
                });
            }

            // Custom Paid Holidays / Weekly Off Rules Builder
            const rulesList = document.getElementById('customHolidayRulesList');
            const rulesEmpty = document.getElementById('customHolidayRulesEmpty');
            const addRuleBtn = document.getElementById('addCustomHolidayRuleBtn');

            function syncRuleRowFields(row) {
                const typeSel = row.querySelector('.rule-type-select');
                const t = typeSel ? typeSel.value : 'date';
                row.querySelector('.rule-field-date')?.classList.toggle('d-none', t !== 'date');
                row.querySelector('.rule-field-annual')?.classList.toggle('d-none', t !== 'annual');
                row.querySelector('.rule-field-nth')?.classList.toggle('d-none', t !== 'nth_weekday');
                row.querySelector('.rule-field-weekday')?.classList.toggle('d-none', t !== 'nth_weekday' && t !== 'weekday');
            }

            function refreshRulesEmptyState() {
                if (!rulesList || !rulesEmpty) return;
                rulesEmpty.classList.toggle('d-none', rulesList.querySelectorAll('.custom-rule-row').length > 0);
            }

            function attachRuleRowEvents(row) {
                const typeSel = row.querySelector('.rule-type-select');
                if (typeSel) {
                    typeSel.addEventListener('change', () => syncRuleRowFields(row));
                }
                const delBtn = row.querySelector('.remove-rule-btn');
                if (delBtn) {
                    delBtn.addEventListener('click', () => {
                        row.remove();
                        refreshRulesEmptyState();
                    });
                }
                syncRuleRowFields(row);
            }

            if (rulesList) {
                rulesList.querySelectorAll('.custom-rule-row').forEach(attachRuleRowEvents);
            }

            if (addRuleBtn && rulesList) {
                addRuleBtn.addEventListener('click', () => {
                    const row = document.createElement('div');
                    row.className = 'custom-rule-row bg-white border rounded p-2 d-flex flex-wrap gap-2 align-items-center';
                    row.innerHTML = `
                        <input type="text" name="rule_name[]" class="form-control form-control-sm" style="flex: 1 1 130px;" placeholder="Rule name (e.g. Founder Day)">
                        <select name="rule_type[]" class="form-select form-select-sm rule-type-select" style="width: 155px;">
                            <option value="date">Specific Date</option>
                            <option value="annual">Every Year (MM-DD)</option>
                            <option value="nth_weekday">Nth Weekday/Month</option>
                            <option value="weekday">Weekly Day</option>
                        </select>
                        <input type="date" name="rule_date[]" class="form-control form-control-sm rule-field-date" style="width: 145px;">
                        <input type="text" name="rule_month_day[]" class="form-control form-control-sm rule-field-annual d-none" style="width: 100px;" placeholder="MM-DD" pattern="\\d{2}-\\d{2}">
                        <select name="rule_nth[]" class="form-select form-select-sm rule-field-nth d-none" style="width: 85px;">
                            <option value="1">1st</option>
                            <option value="2">2nd</option>
                            <option value="3">3rd</option>
                            <option value="4">4th</option>
                            <option value="5">5th</option>
                            <option value="last">Last</option>
                        </select>
                        <select name="rule_weekday[]" class="form-select form-select-sm rule-field-weekday d-none" style="width: 115px;">
                            <option value="1">Monday</option>
                            <option value="2">Tuesday</option>
                            <option value="3">Wednesday</option>
                            <option value="4">Thursday</option>
                            <option value="5">Friday</option>
                            <option value="6" selected>Saturday</option>
                            <option value="7">Sunday</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-danger remove-rule-btn" title="Remove rule">
                            <i class="fas fa-trash"></i>
                        </button>
                    `;
                    rulesList.appendChild(row);
                    attachRuleRowEvents(row);
                    refreshRulesEmptyState();
                });
            }
        })();
    </script>
</body>
</html>
