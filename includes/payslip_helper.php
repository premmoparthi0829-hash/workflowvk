<?php
/**
 * VK Logistics Hub - Payroll & Payslip Helper Functions
 * Centralizes schema provisioning, attendance/leave aggregation,
 * pro-rated salary calculation, joining form prefill, and Indian currency-to-words.
 */

if (!function_exists('ensurePayrollSchema')) {
    /**
     * Idempotently create payroll & payslip tables if they do not exist yet.
     */
    function ensurePayrollSchema(PDO $db): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $db->exec("CREATE TABLE IF NOT EXISTS `company_payroll_settings` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `company_name` VARCHAR(200) NOT NULL DEFAULT 'VK Logistics Hub',
            `company_address` TEXT NOT NULL,
            `company_logo_data` LONGTEXT NULL,
            `weekly_off_rule` ENUM('sundays_only', 'sat_sun', 'holidays_only') NOT NULL DEFAULT 'sundays_only',
            `include_holidays_table` TINYINT(1) NOT NULL DEFAULT 1,
            `weekly_off_days` VARCHAR(100) NOT NULL DEFAULT '7',
            `custom_holiday_rules_json` LONGTEXT NULL,
            `deduct_absent_as_lop` TINYINT(1) NOT NULL DEFAULT 1,
            `per_day_basis` ENUM('month_days', 'fixed_30') NOT NULL DEFAULT 'month_days',
            `default_basic_pct` DECIMAL(5,2) NOT NULL DEFAULT 50.00,
            `default_hra_pct` DECIMAL(5,2) NOT NULL DEFAULT 50.00,
            `default_pf_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `default_esic_pct` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `default_pt_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `default_remarks` VARCHAR(255) NULL,
            `updated_by` INT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $stmt = $db->prepare("INSERT IGNORE INTO `company_payroll_settings` (
            `id`, `company_name`, `company_address`, `weekly_off_rule`, `deduct_absent_as_lop`,
            `default_basic_pct`, `default_hra_pct`, `default_pf_pct`, `default_esic_pct`, `default_pt_amount`, `default_remarks`
        ) VALUES (
            1,
            'VK Logistics Hub',
            'www.vklogisticshub.com | Human Resources: hr@vkinnect.com',
            'sundays_only',
            1,
            50.00,
            50.00,
            0.00,
            0.00,
            0.00,
            ''
        )");
        $stmt->execute();

        $db->exec("CREATE TABLE IF NOT EXISTS `employee_payroll_profiles` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL UNIQUE,
            `employee_code` VARCHAR(50) NULL,
            `location` VARCHAR(150) NULL,
            `designation` VARCHAR(150) NULL,
            `grade` VARCHAR(50) NULL,
            `epf_account` VARCHAR(100) NULL,
            `uan` VARCHAR(50) NULL,
            `bank_name` VARCHAR(100) NULL,
            `bank_account_no` VARCHAR(60) NULL,
            `bank_ifsc` VARCHAR(30) NULL,
            `monthly_gross` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `basic_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `hra_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `pf_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `pt_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `esic_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `prorate_by_attendance` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_by` INT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (`employee_code`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `payslips` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NULL DEFAULT NULL,
            `pay_month` VARCHAR(7) NOT NULL,
            `company_name` VARCHAR(200) NOT NULL,
            `company_address` TEXT NOT NULL,
            `employee_name` VARCHAR(150) NOT NULL,
            `employee_code` VARCHAR(50) NULL,
            `location` VARCHAR(150) NULL,
            `designation` VARCHAR(150) NULL,
            `department_name` VARCHAR(150) NULL,
            `grade` VARCHAR(50) NULL,
            `epf_account` VARCHAR(100) NULL,
            `uan` VARCHAR(50) NULL,
            `bank_account_no` VARCHAR(60) NULL,
            `month_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `paid_holidays` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `present_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `half_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `absent_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `leave_days` DECIMAL(6,2) NULL DEFAULT NULL,
            `paid_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `cl_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `pl_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `sl_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `total_leaves` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            `gross_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `basic_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `hra_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `gross_earnings` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `pf_deduction` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `pt_deduction` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `esic_deduction` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `per_day_salary` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `lop_deduction` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `gross_deductions` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `net_payable` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `net_payable_words` VARCHAR(255) NOT NULL,
            `received_month_label` VARCHAR(50) NULL,
            `remarks` TEXT NULL,
            `pay_date` DATE NULL,
            `extra_fields_json` LONGTEXT NULL,
            `extra_earnings_json` LONGTEXT NULL,
            `extra_deductions_json` LONGTEXT NULL,
            `custom_logo_data` LONGTEXT NULL,
            `status` ENUM('draft', 'published') NOT NULL DEFAULT 'draft',
            `generated_by` INT NULL,
            `published_by` INT NULL,
            `published_at` DATETIME NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_user_month` (`user_id`, `pay_month`),
            INDEX `idx_pay_month` (`pay_month`),
            INDEX `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Idempotent column upgrades for company_payroll_settings
        $settingsCols = $db->query("SHOW COLUMNS FROM `company_payroll_settings`")->fetchAll(PDO::FETCH_COLUMN);
        $addedWeeklyOffDays = !in_array('weekly_off_days', $settingsCols, true);
        $settingsUpgrades = [
            'company_logo_data' => "ALTER TABLE `company_payroll_settings` ADD COLUMN `company_logo_data` LONGTEXT NULL AFTER `company_address`",
            'include_holidays_table' => "ALTER TABLE `company_payroll_settings` ADD COLUMN `include_holidays_table` TINYINT(1) NOT NULL DEFAULT 1 AFTER `weekly_off_rule`",
            'weekly_off_days' => "ALTER TABLE `company_payroll_settings` ADD COLUMN `weekly_off_days` VARCHAR(100) NOT NULL DEFAULT '7' AFTER `include_holidays_table`",
            'custom_holiday_rules_json' => "ALTER TABLE `company_payroll_settings` ADD COLUMN `custom_holiday_rules_json` LONGTEXT NULL AFTER `weekly_off_days`",
            'per_day_basis' => "ALTER TABLE `company_payroll_settings` ADD COLUMN `per_day_basis` ENUM('month_days', 'fixed_30') NOT NULL DEFAULT 'month_days' AFTER `deduct_absent_as_lop`",
        ];
        foreach ($settingsUpgrades as $col => $sql) {
            if (!in_array($col, $settingsCols, true)) {
                $db->exec($sql);
            }
        }
        if ($addedWeeklyOffDays) {
            $db->exec("UPDATE `company_payroll_settings` SET `weekly_off_days` = CASE
                WHEN `weekly_off_rule` = 'sat_sun' THEN '6,7'
                WHEN `weekly_off_rule` = 'holidays_only' THEN ''
                ELSE '7'
            END");
        }

        // Idempotent column upgrades for existing installations
        $existingCols = $db->query("SHOW COLUMNS FROM `payslips`")->fetchAll(PDO::FETCH_COLUMN);
        $upgrades = [
            'per_day_salary' => "ALTER TABLE `payslips` ADD COLUMN `per_day_salary` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `esic_deduction`",
            'lop_deduction' => "ALTER TABLE `payslips` ADD COLUMN `lop_deduction` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `per_day_salary`",
            'pay_date' => "ALTER TABLE `payslips` ADD COLUMN `pay_date` DATE NULL AFTER `remarks`",
            'extra_fields_json' => "ALTER TABLE `payslips` ADD COLUMN `extra_fields_json` LONGTEXT NULL AFTER `pay_date`",
            'extra_earnings_json' => "ALTER TABLE `payslips` ADD COLUMN `extra_earnings_json` LONGTEXT NULL AFTER `extra_fields_json`",
            'extra_deductions_json' => "ALTER TABLE `payslips` ADD COLUMN `extra_deductions_json` LONGTEXT NULL AFTER `extra_earnings_json`",
            'custom_logo_data' => "ALTER TABLE `payslips` ADD COLUMN `custom_logo_data` LONGTEXT NULL AFTER `extra_deductions_json`",
        ];
        foreach ($upgrades as $col => $sql) {
            if (!in_array($col, $existingCols, true)) {
                $db->exec($sql);
            }
        }
        // Allow NULL user_id for manual/direct-entry payslips
        $uidCol = $db->query("SHOW COLUMNS FROM `payslips` LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
        if ($uidCol && strtoupper((string)($uidCol['Null'] ?? '')) === 'NO') {
            $db->exec("ALTER TABLE `payslips` MODIFY COLUMN `user_id` INT NULL DEFAULT NULL");
        }
    }
}

if (!function_exists('getPayslipLogoSrc')) {
    function getPayslipLogoSrc(?string $customLogoData = null, ?string $companyLogoData = null): string
    {
        if (!empty($customLogoData) && strpos($customLogoData, 'data:image/') === 0) {
            return $customLogoData;
        }
        if (!empty($companyLogoData) && strpos($companyLogoData, 'data:image/') === 0) {
            return $companyLogoData;
        }
        $logoPath = __DIR__ . '/../assets/images/vk-logo.jpg';
        if (is_file($logoPath)) {
            $bytes = @file_get_contents($logoPath);
            if ($bytes !== false && strlen($bytes) > 0) {
                return 'data:image/jpeg;base64,' . base64_encode($bytes);
            }
        }
        return '';
    }
}

if (!function_exists('getCompanyPayrollSettings')) {
    function getCompanyPayrollSettings(PDO $db): array
    {
        ensurePayrollSchema($db);
        $row = $db->query("SELECT * FROM `company_payroll_settings` WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'id' => 1,
                'company_name' => 'VK Logistics Hub',
                'company_address' => 'www.vklogisticshub.com | Human Resources: hr@vkinnect.com',
                'company_logo_data' => null,
                'weekly_off_rule' => 'sundays_only',
                'include_holidays_table' => 1,
                'weekly_off_days' => '7',
                'custom_holiday_rules_json' => '[]',
                'deduct_absent_as_lop' => 1,
                'per_day_basis' => 'month_days',
                'default_basic_pct' => 50.00,
                'default_hra_pct' => 50.00,
                'default_pf_pct' => 0.00,
                'default_esic_pct' => 0.00,
                'default_pt_amount' => 0.00,
                'default_remarks' => '',
            ];
        }
        if (!array_key_exists('include_holidays_table', $row) || $row['include_holidays_table'] === null) {
            $row['include_holidays_table'] = 1;
        }
        if (!array_key_exists('weekly_off_days', $row) || $row['weekly_off_days'] === null) {
            $rule = $row['weekly_off_rule'] ?? 'sundays_only';
            $row['weekly_off_days'] = $rule === 'sat_sun' ? '6,7' : ($rule === 'holidays_only' ? '' : '7');
        }
        if (!isset($row['custom_holiday_rules_json'])) {
            $row['custom_holiday_rules_json'] = '[]';
        }
        if (empty($row['per_day_basis']) || !in_array($row['per_day_basis'], ['month_days', 'fixed_30'], true)) {
            $row['per_day_basis'] = 'month_days';
        }
        return $row;
    }
}

if (!function_exists('getJoiningDataByEmail')) {
    /**
     * Fetch employee code, designation, bank details, and signature from joining form records by email.
     */
    function getJoiningDataByEmail(PDO $db, ?string $email): array
    {
        if (empty($email)) {
            return [];
        }
        try {
            $stmt = $db->prepare("
                SELECT
                    p.employee_id,
                    p.designation,
                    i.bank_name,
                    i.bank_account_no,
                    i.bank_ifsc,
                    s.signature_image_path,
                    ap.employee_id_assigned
                FROM employee_personal_details p
                JOIN employee_joining_applications a ON a.id = p.application_id
                LEFT JOIN employee_identity_documents i ON i.application_id = a.id
                LEFT JOIN employee_signatures s ON s.application_id = a.id
                LEFT JOIN employee_joining_approvals ap ON ap.application_id = a.id
                WHERE p.email = ?
                ORDER BY (a.status = 'approved') DESC, a.id DESC
                LIMIT 1
            ");
            $stmt->execute([$email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['employee_code'] = !empty($row['employee_id_assigned'])
                    ? $row['employee_id_assigned']
                    : ($row['employee_id'] ?? '');
                return $row;
            }
        } catch (Throwable $e) {
            // Joining tables may not exist in minimal installations; fail gracefully.
        }
        return [];
    }
}

if (!function_exists('getOrPrefillPayrollProfile')) {
    /**
     * Load user + department + payroll profile, prefilling from joining data where fields are blank.
     */
    function getOrPrefillPayrollProfile(PDO $db, int $userId): ?array
    {
        ensurePayrollSchema($db);
        $stmt = $db->prepare("
            SELECT u.id AS user_id, u.full_name, u.email, u.role, u.position, u.department_id,
                   d.name AS department_name,
                   ep.id AS profile_id, ep.employee_code, ep.location, ep.designation, ep.grade,
                   ep.epf_account, ep.uan, ep.bank_name, ep.bank_account_no, ep.bank_ifsc,
                   ep.monthly_gross, ep.basic_amount, ep.hra_amount,
                   ep.pf_amount, ep.pt_amount, ep.esic_amount, ep.prorate_by_attendance
            FROM users u
            LEFT JOIN departments d ON u.department_id = d.id
            LEFT JOIN employee_payroll_profiles ep ON ep.user_id = u.id
            WHERE u.id = ?
        ");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $joining = getJoiningDataByEmail($db, $row['email'] ?? '');
        $row['has_profile'] = !empty($row['profile_id']);
        $row['employee_code'] = $row['employee_code'] ?: ($joining['employee_code'] ?? '');
        $row['designation'] = $row['designation'] ?: ($joining['designation'] ?? ($row['position'] ?? ''));
        $row['bank_name'] = $row['bank_name'] ?: ($joining['bank_name'] ?? '');
        $row['bank_account_no'] = $row['bank_account_no'] ?: ($joining['bank_account_no'] ?? '');
        $row['bank_ifsc'] = $row['bank_ifsc'] ?: ($joining['bank_ifsc'] ?? '');
        $row['signature_image_path'] = $joining['signature_image_path'] ?? '';
        $row['prorate_by_attendance'] = isset($row['prorate_by_attendance']) ? (int)$row['prorate_by_attendance'] : 1;

        return $row;
    }
}

if (!function_exists('getCompanyWeeklyOffTokens')) {
    /**
     * Parse configured weekly off tokens ('1'..'7' for Mon..Sun, 'sat_2_4' for 2nd & 4th Saturdays).
     */
    function getCompanyWeeklyOffTokens(array $settings): array
    {
        if (array_key_exists('weekly_off_days', $settings) && $settings['weekly_off_days'] !== null) {
            $raw = trim((string)$settings['weekly_off_days']);
            if ($raw === '') {
                return [];
            }
            $valid = ['1', '2', '3', '4', '5', '6', '7', 'sat_2_4'];
            $tokens = array_values(array_unique(array_filter(
                array_map('trim', explode(',', $raw)),
                fn($t) => in_array($t, $valid, true)
            )));
            return $tokens;
        }
        $legacy = $settings['weekly_off_rule'] ?? 'sundays_only';
        if ($legacy === 'sat_sun') {
            return ['6', '7'];
        }
        if ($legacy === 'holidays_only') {
            return [];
        }
        return ['7'];
    }
}

if (!function_exists('getCustomHolidayRules')) {
    /**
     * Decode custom Paid Holiday / Weekly Off rules stored in company_payroll_settings.
     */
    function getCustomHolidayRules(array $settings): array
    {
        $raw = (string)($settings['custom_holiday_rules_json'] ?? '');
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $r) {
            if (!is_array($r)) {
                continue;
            }
            $type = (string)($r['type'] ?? '');
            if (!in_array($type, ['date', 'annual', 'nth_weekday', 'weekday'], true)) {
                continue;
            }
            $out[] = [
                'name' => trim((string)($r['name'] ?? '')),
                'type' => $type,
                'date' => trim((string)($r['date'] ?? '')),
                'month_day' => trim((string)($r['month_day'] ?? '')),
                'nth' => trim((string)($r['nth'] ?? '')),
                'weekday' => trim((string)($r['weekday'] ?? '')),
            ];
        }
        return $out;
    }
}

if (!function_exists('isPaidHolidayBySettings')) {
    /**
     * Determine whether a date (YYYY-MM-DD) is a paid holiday or weekly off under company settings.
     */
    function isPaidHolidayBySettings(string $dateStr, array $settings, array $holidayMap = []): bool
    {
        $includeTable = !array_key_exists('include_holidays_table', $settings) || !empty($settings['include_holidays_table']);
        if ($includeTable && isset($holidayMap[$dateStr])) {
            return true;
        }

        $ts = strtotime($dateStr);
        if ($ts === false) {
            return false;
        }
        $dow = (int)date('N', $ts); // 1=Mon .. 7=Sun
        $dayOfMonth = (int)date('j', $ts);
        $daysInMonth = (int)date('t', $ts);
        $weekOccurrence = (int)ceil($dayOfMonth / 7);
        $isLastOfWeekday = ($dayOfMonth + 7 > $daysInMonth);

        foreach (getCompanyWeeklyOffTokens($settings) as $tok) {
            if ($tok === 'sat_2_4') {
                if ($dow === 6 && in_array($weekOccurrence, [2, 4], true)) {
                    return true;
                }
            } elseif ((string)$dow === $tok) {
                return true;
            }
        }

        foreach (getCustomHolidayRules($settings) as $rule) {
            switch ($rule['type']) {
                case 'date':
                    if ($rule['date'] === $dateStr) {
                        return true;
                    }
                    break;
                case 'annual':
                    $mmdd = $rule['month_day'] !== '' ? $rule['month_day'] : substr($rule['date'], 5, 5);
                    if ($mmdd !== '' && substr($dateStr, 5, 5) === $mmdd) {
                        return true;
                    }
                    break;
                case 'nth_weekday':
                    if ((string)$dow === $rule['weekday']) {
                        if ($rule['nth'] === 'last' && $isLastOfWeekday) {
                            return true;
                        }
                        if ((string)$weekOccurrence === $rule['nth']) {
                            return true;
                        }
                    }
                    break;
                case 'weekday':
                    if ((string)$dow === $rule['weekday']) {
                        return true;
                    }
                    break;
            }
        }

        return false;
    }
}

if (!function_exists('isWeeklyOffDate')) {
    function isWeeklyOffDate(string $dateStr, string $weeklyOffRule): bool
    {
        return isPaidHolidayBySettings($dateStr, [
            'weekly_off_rule' => $weeklyOffRule,
            'include_holidays_table' => 0,
        ]);
    }
}

if (!function_exists('calculateMonthlyAttendanceForUser')) {
    /**
     * Aggregate month_days, paid_holidays, CL/PL/SL leaves, present/half/absent days, and paid_days.
     */
    function calculateMonthlyAttendanceForUser(PDO $db, int $userId, string $payMonth, array $settings): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $payMonth)) {
            $payMonth = date('Y-m');
        }

        $startDate = $payMonth . '-01';
        $monthDays = (int)date('t', strtotime($startDate));
        $endDate = $payMonth . '-' . str_pad((string)$monthDays, 2, '0', STR_PAD_LEFT);
        $today = date('Y-m-d');
        $deductAbsentAsLop = !empty($settings['deduct_absent_as_lop']);

        // 1. Holidays in month
        $hStmt = $db->prepare("SELECT date, name FROM holidays WHERE date BETWEEN ? AND ?");
        $hStmt->execute([$startDate, $endDate]);
        $holidayMap = [];
        foreach ($hStmt->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $holidayMap[$h['date']] = $h['name'];
        }

        // 2. Approved leaves overlapping month
        $lStmt = $db->prepare("
            SELECT leave_type, start_date, end_date, total_days
            FROM employee_leaves
            WHERE user_id = ?
              AND status = 'approved'
              AND start_date <= ?
              AND end_date >= ?
        ");
        $lStmt->execute([$userId, $endDate, $startDate]);
        $leaves = $lStmt->fetchAll(PDO::FETCH_ASSOC);

        // Map date => ['type' => string, 'weight' => float]
        $leaveDayMap = [];
        foreach ($leaves as $lv) {
            $lvType = strtolower(trim((string)$lv['leave_type']));
            $lvStart = max($startDate, $lv['start_date']);
            $lvEnd = min($endDate, $lv['end_date']);
            $isSingleHalfDay = ($lv['start_date'] === $lv['end_date'] && (float)$lv['total_days'] > 0 && (float)$lv['total_days'] < 1.0);
            $weight = $isSingleHalfDay ? (float)$lv['total_days'] : 1.0;

            $cursor = new DateTime($lvStart);
            $limit = new DateTime($lvEnd);
            $limit->modify('+1 day');
            while ($cursor < $limit) {
                $dStr = $cursor->format('Y-m-d');
                // Skip holidays and weekly offs so they don't double-count as leave days
                if (!isPaidHolidayBySettings($dStr, $settings, $holidayMap)) {
                    $leaveDayMap[$dStr] = [
                        'type' => $lvType,
                        'weight' => $weight,
                    ];
                }
                $cursor->modify('+1 day');
            }
        }

        // 3. Daily attendance summary records
        $aStmt = $db->prepare("SELECT date, status FROM attendance_summary WHERE user_id = ? AND date BETWEEN ? AND ?");
        $aStmt->execute([$userId, $startDate, $endDate]);
        $attMap = [];
        foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $attMap[$a['date']] = strtolower(trim((string)$a['status']));
        }

        $paidHolidays = 0.0;
        $elapsedPaidHolidays = 0.0;
        $presentDays = 0.0;
        $halfDays = 0.0;
        $absentDays = 0.0;
        $clDays = 0.0;
        $plDays = 0.0;
        $slDays = 0.0;
        $unpaidLeaveDays = 0.0;

        for ($day = 1; $day <= $monthDays; $day++) {
            $dateStr = $payMonth . '-' . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
            $isHolidayOrOff = isPaidHolidayBySettings($dateStr, $settings, $holidayMap);

            if ($isHolidayOrOff) {
                $paidHolidays += 1.0;
                if ($dateStr <= $today) {
                    $elapsedPaidHolidays += 1.0;
                }
                continue;
            }

            // Check approved leave first
            if (isset($leaveDayMap[$dateStr])) {
                $lvInfo = $leaveDayMap[$dateStr];
                $w = (float)$lvInfo['weight'];
                switch ($lvInfo['type']) {
                    case 'casual':
                        $clDays += $w;
                        $presentDays += $w; // Paid leave counts toward paid/present days
                        break;
                    case 'earned':
                    case 'maternity':
                    case 'paternity':
                        $plDays += $w;
                        $presentDays += $w; // Paid leave counts toward paid/present days
                        break;
                    case 'sick':
                        $slDays += $w;
                        $presentDays += $w; // Paid leave counts toward paid/present days
                        break;
                    case 'unpaid':
                    default:
                        $unpaidLeaveDays += $w;
                        $absentDays += $w;
                        break;
                }

                // If half-day leave, check attendance for the other half
                if ($w < 1.0 && isset($attMap[$dateStr])) {
                    $rem = 1.0 - $w;
                    if ($attMap[$dateStr] === 'present' || $attMap[$dateStr] === 'half_day') {
                        $presentDays += $rem;
                    } elseif ($dateStr <= $today) {
                        $absentDays += $rem;
                    }
                }
                continue;
            }

            // Regular working day
            if (isset($attMap[$dateStr])) {
                $st = $attMap[$dateStr];
                if ($st === 'present') {
                    $presentDays += 1.0;
                } elseif ($st === 'half_day') {
                    $halfDays += 1.0;
                    $presentDays += 0.5;
                    $absentDays += 0.5;
                } elseif ($dateStr <= $today) {
                    $absentDays += 1.0;
                }
            } elseif ($dateStr <= $today) {
                // No punch on past/today working day
                $absentDays += 1.0;
            }
        }

        $totalLeaves = round($clDays + $plDays + $slDays, 2);

        // If current/future month has zero attendance punches and zero leaves so far,
        // avoid showing confusing partial-month LOP or phantom future Paid Days.
        $isCurrentOrFutureMonth = ($endDate >= $today);
        if ($isCurrentOrFutureMonth && empty($attMap) && empty($leaveDayMap)) {
            $absentDays = 0.0;
            $lopDays = 0.0;
            $paidDays = 0.0;
        } else {
            $lopDays = round($deductAbsentAsLop ? $absentDays : $unpaidLeaveDays, 2);
            if ($deductAbsentAsLop) {
                $paidDays = round(min((float)$monthDays, $presentDays + $elapsedPaidHolidays), 2);
            } else {
                $elapsedDays = ($endDate < $today) ? (float)$monthDays : (float)date('j', strtotime($today));
                $paidDays = round(max(0.0, min((float)$monthDays, $elapsedDays - $unpaidLeaveDays)), 2);
            }
        }

        return [
            'month_days' => round((float)$monthDays, 2),
            'paid_holidays' => round($paidHolidays, 2),
            'present_days' => round($presentDays, 2),
            'half_days' => round($halfDays, 2),
            'absent_days' => round($absentDays, 2),
            'leave_days' => $lopDays > 0 ? $lopDays : null,
            'paid_days' => $paidDays,
            'cl_days' => round($clDays, 2),
            'pl_days' => round($plDays, 2),
            'sl_days' => round($slDays, 2),
            'total_leaves' => $totalLeaves,
        ];
    }
}

if (!function_exists('deriveAttendanceBreakdownIfMissing')) {
    /**
     * When HR manually enters Paid Days / LOP Days without running attendance auto-fill,
     * compute the month's Paid Holidays, Present Days, and Absent Days cleanly.
     */
    function deriveAttendanceBreakdownIfMissing(
        PDO $db,
        string $payMonth,
        float $paidDays,
        ?float $lopDays,
        float $paidHolidays,
        float $presentDays,
        float $absentDays,
        float $totalLeaves,
        array $settings
    ): array {
        if (!preg_match('/^\d{4}-\d{2}$/', $payMonth)) {
            $payMonth = date('Y-m');
        }
        $monthDays = (float)date('t', strtotime($payMonth . '-01'));
        if ($paidHolidays <= 0) {
            $startDate = $payMonth . '-01';
            $endDate = $payMonth . '-' . str_pad((string)(int)$monthDays, 2, '0', STR_PAD_LEFT);
            $hStmt = $db->prepare("SELECT date FROM holidays WHERE date BETWEEN ? AND ?");
            $hStmt->execute([$startDate, $endDate]);
            $hMap = array_flip($hStmt->fetchAll(PDO::FETCH_COLUMN));
            $hol = 0.0;
            for ($d = 1; $d <= (int)$monthDays; $d++) {
                $ds = $payMonth . '-' . str_pad((string)$d, 2, '0', STR_PAD_LEFT);
                if (isPaidHolidayBySettings($ds, $settings, $hMap)) {
                    $hol += 1.0;
                }
            }
            $paidHolidays = $hol;
        }
        if ($presentDays <= 0 && $paidDays > 0) {
            $presentDays = round(max(0.0, $paidDays - $paidHolidays - $totalLeaves), 2);
        }
        if ($absentDays <= 0 && $lopDays !== null && $lopDays > 0) {
            $absentDays = round($lopDays, 2);
        }
        return [
            'month_days' => $monthDays,
            'paid_holidays' => round($paidHolidays, 2),
            'present_days' => round($presentDays, 2),
            'absent_days' => round($absentDays, 2),
        ];
    }
}

if (!function_exists('calculatePerDaySalary')) {
    /**
     * Compute per-day salary from fixed monthly gross using company per_day_basis ('month_days' or 'fixed_30').
     */
    function calculatePerDaySalary(float $monthlyGross, float $monthDays, ?array $settings = null): float
    {
        if ($monthlyGross <= 0) {
            return 0.0;
        }
        $basis = $settings['per_day_basis'] ?? 'month_days';
        $divisor = ($basis === 'fixed_30') ? 30.0 : max(1.0, $monthDays);
        return round($monthlyGross / $divisor, 2);
    }
}

if (!function_exists('calculatePayslipAmounts')) {
    /**
     * Calculate fixed earnings, per-day rate, LOP deduction, statutory deductions, net payable, and Indian words.
     */
    function calculatePayslipAmounts(array $profile, array $attendance, ?array $settings = null): array
    {
        $monthDays = (float)($attendance['month_days'] ?? 0);
        $paidDays = (float)($attendance['paid_days'] ?? 0);
        $lopDays = max(0.0, (float)($attendance['leave_days'] ?? 0));
        $prorate = !isset($profile['prorate_by_attendance']) || !empty($profile['prorate_by_attendance']);

        $monthlyGross = (float)($profile['monthly_gross'] ?? 0);
        $baseBasic = (float)($profile['basic_amount'] ?? 0);
        $baseHra = (float)($profile['hra_amount'] ?? 0);

        if ($monthlyGross > 0 && $baseBasic == 0.0 && $baseHra == 0.0) {
            $basicPct = (float)($settings['default_basic_pct'] ?? 50.0);
            $baseBasic = round($monthlyGross * ($basicPct / 100.0), 2);
            $baseHra = round($monthlyGross - $baseBasic, 2);
        } elseif ($monthlyGross == 0.0 && ($baseBasic > 0 || $baseHra > 0)) {
            $monthlyGross = round($baseBasic + $baseHra, 2);
        }

        $perDaySalary = calculatePerDaySalary($monthlyGross, $monthDays, $settings);

        if ($paidDays <= 0) {
            $grossSalary = 0.0;
            $basicSalary = 0.0;
            $hraSalary = 0.0;
            $grossEarnings = 0.0;
            $lopDeduction = 0.0;
            $pf = 0.0;
            $pt = 0.0;
            $esic = 0.0;
            $grossDeductions = 0.0;
            $netPayable = 0.0;
        } else {
            // Keep fixed monthly salary in Earnings; reflect absent/LOP days as an explicit LOP Deduction.
            $grossSalary = round($monthlyGross, 2);
            $basicSalary = round($baseBasic, 2);
            $hraSalary = (abs(($baseBasic + $baseHra) - $monthlyGross) < 0.05)
                ? round($grossSalary - $basicSalary, 2)
                : round($baseHra, 2);

            $grossEarnings = round(max($grossSalary, $basicSalary + $hraSalary), 2);
            if ($grossSalary <= 0 && ($basicSalary + $hraSalary) > 0) {
                $grossSalary = $grossEarnings;
            }

            $lopDeduction = ($prorate && $lopDays > 0 && $perDaySalary > 0)
                ? min($grossEarnings, round($lopDays * $perDaySalary, 2))
                : 0.0;

            $pf = round((float)($profile['pf_amount'] ?? 0), 2);
            $pt = round((float)($profile['pt_amount'] ?? 0), 2);
            $esic = round((float)($profile['esic_amount'] ?? 0), 2);

            $grossDeductions = round($pf + $pt + $esic + $lopDeduction, 2);
            $netPayable = round(max(0.0, $grossEarnings - $grossDeductions), 2);
        }

        return [
            'gross_salary' => $grossSalary,
            'basic_salary' => $basicSalary,
            'hra_salary' => $hraSalary,
            'gross_earnings' => $grossEarnings,
            'per_day_salary' => $perDaySalary,
            'lop_deduction' => $lopDeduction,
            'pf_deduction' => $pf,
            'pt_deduction' => $pt,
            'esic_deduction' => $esic,
            'gross_deductions' => $grossDeductions,
            'net_payable' => $netPayable,
            'net_payable_words' => convertIndianCurrencyToWords($netPayable),
        ];
    }
}

if (!function_exists('convertIndianNumberChunk')) {
    function convertIndianNumberChunk(int $number): string
    {
        if ($number === 0) {
            return '';
        }
        $ones = [
            '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
            'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
            'Seventeen', 'Eighteen', 'Nineteen'
        ];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $parts = [];
        $crore = intdiv($number, 10000000);
        $number %= 10000000;
        $lakh = intdiv($number, 100000);
        $number %= 100000;
        $thousand = intdiv($number, 1000);
        $number %= 1000;
        $hundred = intdiv($number, 100);
        $remainder = $number % 100;

        if ($crore > 0) {
            $parts[] = convertIndianNumberChunk($crore) . ' Crore';
        }
        if ($lakh > 0) {
            $parts[] = convertIndianNumberChunk($lakh) . ' Lakh';
        }
        if ($thousand > 0) {
            $parts[] = convertIndianNumberChunk($thousand) . ' Thousand';
        }
        if ($hundred > 0) {
            $parts[] = $ones[$hundred] . ' Hundred';
        }
        if ($remainder > 0) {
            if ($remainder < 20) {
                $parts[] = $ones[$remainder];
            } else {
                $str = $tens[intdiv($remainder, 10)];
                if ($remainder % 10 > 0) {
                    $str .= ' ' . $ones[$remainder % 10];
                }
                $parts[] = $str;
            }
        }

        return implode(' ', $parts);
    }
}

if (!function_exists('convertIndianCurrencyToWords')) {
    /**
     * Format currency in Indian words, e.g. "Rupees Twenty Five Thousand Only".
     */
    function convertIndianCurrencyToWords(float $amount): string
    {
        $amount = max(0.0, round($amount, 2));
        $rupees = (int)floor($amount);
        $paise = (int)round(($amount - $rupees) * 100);

        if ($paise === 100) {
            $rupees++;
            $paise = 0;
        }

        if ($rupees === 0 && $paise === 0) {
            return 'Rupees Zero Only';
        }

        $result = 'Rupees ' . ($rupees > 0 ? convertIndianNumberChunk($rupees) : 'Zero');
        if ($paise > 0) {
            $result .= ' and Paise ' . convertIndianNumberChunk($paise);
        }
        return $result . ' Only';
    }
}

if (!function_exists('formatPayslipMonthTitle')) {
    function formatPayslipMonthTitle(string $payMonth): string
    {
        $ts = strtotime($payMonth . '-01');
        return $ts ? date('M_Y', $ts) : $payMonth;
    }
}

if (!function_exists('formatPayslipReceivedMonth')) {
    function formatPayslipReceivedMonth(string $payMonth): string
    {
        $ts = strtotime($payMonth . '-01');
        return $ts ? date('F-Y', $ts) : $payMonth;
    }
}

if (!function_exists('upsertPayslipForUser')) {
    /**
     * Generate or refresh a draft payslip for a user from their payroll profile + monthly attendance.
     * Existing published payslips are preserved unless $overwritePublished is true.
     */
    function upsertPayslipForUser(PDO $db, int $userId, string $payMonth, int $actorUserId, bool $overwritePublished = false): array
    {
        ensurePayrollSchema($db);
        $settings = getCompanyPayrollSettings($db);
        $profile = getOrPrefillPayrollProfile($db, $userId);
        if (!$profile) {
            return ['ok' => false, 'message' => 'User not found'];
        }

        // Check existing payslip
        $chk = $db->prepare("SELECT * FROM payslips WHERE user_id = ? AND pay_month = ?");
        $chk->execute([$userId, $payMonth]);
        $existing = $chk->fetch(PDO::FETCH_ASSOC);

        if ($existing && $existing['status'] === 'published' && !$overwritePublished) {
            return ['ok' => false, 'skipped' => true, 'message' => 'Already published'];
        }

        $attendance = calculateMonthlyAttendanceForUser($db, $userId, $payMonth, $settings);
        $amounts = calculatePayslipAmounts($profile, $attendance, $settings);

        // If recalculating a draft whose profile has no monthly_gross yet, keep manually entered salary amounts only when paid_days > 0
        if ($existing && (float)$attendance['paid_days'] > 0 && (float)($profile['monthly_gross'] ?? 0) <= 0 && (float)$existing['gross_earnings'] > 0) {
            $amounts = [
                'gross_salary' => (float)$existing['gross_salary'],
                'basic_salary' => (float)$existing['basic_salary'],
                'hra_salary' => (float)$existing['hra_salary'],
                'gross_earnings' => (float)$existing['gross_earnings'],
                'pf_deduction' => (float)$existing['pf_deduction'],
                'pt_deduction' => (float)$existing['pt_deduction'],
                'esic_deduction' => (float)$existing['esic_deduction'],
                'per_day_salary' => (float)($existing['per_day_salary'] ?? 0),
                'lop_deduction' => (float)($existing['lop_deduction'] ?? 0),
                'gross_deductions' => (float)$existing['gross_deductions'],
                'net_payable' => (float)$existing['net_payable'],
                'net_payable_words' => $existing['net_payable_words'],
            ];
        }

        $receivedLabel = formatPayslipReceivedMonth($payMonth);
        $remarks = $settings['default_remarks'] ?? '';

        if ($existing) {
            $stmt = $db->prepare("UPDATE payslips SET
                company_name = ?, company_address = ?,
                employee_name = ?, employee_code = ?, location = ?, designation = ?, department_name = ?,
                grade = ?, epf_account = ?, uan = ?, bank_account_no = ?,
                month_days = ?, paid_holidays = ?, present_days = ?, half_days = ?, absent_days = ?,
                leave_days = ?, paid_days = ?, cl_days = ?, pl_days = ?, sl_days = ?, total_leaves = ?,
                gross_salary = ?, basic_salary = ?, hra_salary = ?, gross_earnings = ?,
                pf_deduction = ?, pt_deduction = ?, esic_deduction = ?, per_day_salary = ?, lop_deduction = ?, gross_deductions = ?,
                net_payable = ?, net_payable_words = ?,
                received_month_label = COALESCE(NULLIF(received_month_label, ''), ?),
                remarks = COALESCE(remarks, ?),
                generated_by = ?, updated_at = NOW()
                WHERE id = ?");
            $stmt->execute([
                $settings['company_name'], $settings['company_address'],
                $profile['full_name'], $profile['employee_code'], $profile['location'], $profile['designation'], $profile['department_name'],
                $profile['grade'], $profile['epf_account'], $profile['uan'], $profile['bank_account_no'],
                $attendance['month_days'], $attendance['paid_holidays'], $attendance['present_days'], $attendance['half_days'], $attendance['absent_days'],
                $attendance['leave_days'], $attendance['paid_days'], $attendance['cl_days'], $attendance['pl_days'], $attendance['sl_days'], $attendance['total_leaves'],
                $amounts['gross_salary'], $amounts['basic_salary'], $amounts['hra_salary'], $amounts['gross_earnings'],
                $amounts['pf_deduction'], $amounts['pt_deduction'], $amounts['esic_deduction'], $amounts['per_day_salary'], $amounts['lop_deduction'], $amounts['gross_deductions'],
                $amounts['net_payable'], $amounts['net_payable_words'],
                $receivedLabel, $remarks,
                $actorUserId, $existing['id']
            ]);
            return ['ok' => true, 'payslip_id' => (int)$existing['id'], 'action' => 'updated'];
        }

        $stmt = $db->prepare("INSERT INTO payslips (
            user_id, pay_month, company_name, company_address,
            employee_name, employee_code, location, designation, department_name,
            grade, epf_account, uan, bank_account_no,
            month_days, paid_holidays, present_days, half_days, absent_days,
            leave_days, paid_days, cl_days, pl_days, sl_days, total_leaves,
            gross_salary, basic_salary, hra_salary, gross_earnings,
            pf_deduction, pt_deduction, esic_deduction, per_day_salary, lop_deduction, gross_deductions,
            net_payable, net_payable_words, received_month_label, remarks,
            status, generated_by
        ) VALUES (
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            'draft', ?
        )");
        $stmt->execute([
            $userId, $payMonth, $settings['company_name'], $settings['company_address'],
            $profile['full_name'], $profile['employee_code'], $profile['location'], $profile['designation'], $profile['department_name'],
            $profile['grade'], $profile['epf_account'], $profile['uan'], $profile['bank_account_no'],
            $attendance['month_days'], $attendance['paid_holidays'], $attendance['present_days'], $attendance['half_days'], $attendance['absent_days'],
            $attendance['leave_days'], $attendance['paid_days'], $attendance['cl_days'], $attendance['pl_days'], $attendance['sl_days'], $attendance['total_leaves'],
            $amounts['gross_salary'], $amounts['basic_salary'], $amounts['hra_salary'], $amounts['gross_earnings'],
            $amounts['pf_deduction'], $amounts['pt_deduction'], $amounts['esic_deduction'], $amounts['per_day_salary'], $amounts['lop_deduction'], $amounts['gross_deductions'],
            $amounts['net_payable'], $amounts['net_payable_words'], $receivedLabel, $remarks,
            $actorUserId
        ]);

        return ['ok' => true, 'payslip_id' => (int)$db->lastInsertId(), 'action' => 'inserted'];
    }
}
