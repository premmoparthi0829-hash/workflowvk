<?php
$sidebarCurrentFile = basename($_SERVER['PHP_SELF'] ?? '');
$sidebarUserName = trim((string)($user_name ?? ($_SESSION['full_name'] ?? 'Management')));
if ($sidebarUserName === '') {
    $sidebarUserName = 'Management';
}
$sidebarRole = (string)($_SESSION['role'] ?? 'management');
$sidebarTitle = $sidebarRole === 'hod' ? 'HOD Portal' : 'Management';

$sidebarMenuItems = [
    [
        'href' => 'index.php',
        'icon' => 'fas fa-tachometer-alt',
        'label' => 'Dashboard',
        'match' => ['index.php'],
    ],
    [
        'href' => 'tasks.php',
        'icon' => 'fas fa-tasks',
        'label' => 'Tasks',
        'match' => ['tasks.php'],
    ],
    [
        'href' => 'departments.php',
        'icon' => 'fas fa-sitemap',
        'label' => 'Departments',
        'match' => ['departments.php'],
    ],
    [
        'href' => 'joining_applications.php',
        'icon' => 'fas fa-file-signature',
        'label' => 'Joining Form',
        'match' => ['joining_applications.php', 'joining_review.php'],
    ],
    [
        'href' => 'users.php',
        'icon' => 'fas fa-users',
        'label' => 'Users',
        'match' => ['users.php'],
    ],
    [
        'href' => 'performance.php',
        'icon' => 'fas fa-chart-line',
        'label' => 'Performance',
        'match' => ['performance.php'],
    ],
    [
        'href' => 'admin_attendance_report.php',
        'icon' => 'fas fa-chart-bar',
        'label' => 'Attendance Report',
        'match' => ['admin_attendance_report.php'],
    ],
    [
        'href' => 'manage_holidays.php',
        'icon' => 'fas fa-calendar-day',
        'label' => 'Manage Holidays',
        'match' => ['manage_holidays.php'],
    ],
    [
        'href' => 'manage_leaves.php',
        'icon' => 'fas fa-envelope-open-text',
        'label' => 'Manage Leaves',
        'match' => ['manage_leaves.php'],
    ],
    [
        'href' => 'payslips.php',
        'icon' => 'fas fa-file-invoice-dollar',
        'label' => 'Payslips',
        'match' => ['payslips.php', 'payslip_create.php'],
    ],
];
?>
<aside class="col-md-3 col-lg-2 px-0 sidebar-custom mgmt-sidebar-panel">
    <!-- Mobile Sidebar Toggle Header -->
    <div class="d-flex d-md-none align-items-center justify-content-between px-3 py-2 border-bottom border-secondary">
        <div class="d-flex align-items-center gap-2 text-white">
            <i class="fas fa-user-shield"></i>
            <span class="fw-semibold"><?php echo htmlspecialchars($sidebarTitle); ?></span>
        </div>
        <button class="btn btn-sm btn-outline-light" type="button"
                data-bs-toggle="collapse" data-bs-target="#mgmtSidebarCollapse"
                aria-expanded="false" aria-controls="mgmtSidebarCollapse">
            <i class="fas fa-bars me-1"></i> Menu
        </button>
    </div>

    <!-- Desktop Sidebar Header -->
    <div class="text-center mb-3 d-none d-md-block px-3 pt-4">
        <h5 class="mb-1 text-white"><i class="fas fa-user-shield me-1"></i> <?php echo htmlspecialchars($sidebarTitle); ?></h5>
        <small class="text-white-50 d-block text-truncate"><?php echo htmlspecialchars($sidebarUserName); ?></small>
    </div>

    <!-- Navigation Links -->
    <div class="collapse d-md-block" id="mgmtSidebarCollapse">
        <ul class="nav flex-column px-2 py-2 pb-4 gap-1">
            <?php foreach ($sidebarMenuItems as $item): ?>
                <?php $isActive = in_array($sidebarCurrentFile, $item['match'], true); ?>
                <li class="nav-item">
                    <a class="nav-link text-white <?php echo $isActive ? 'active' : ''; ?>"
                       href="<?php echo htmlspecialchars($item['href']); ?>">
                        <i class="<?php echo htmlspecialchars($item['icon']); ?> fa-fw"></i>
                        <span><?php echo htmlspecialchars($item['label']); ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</aside>
