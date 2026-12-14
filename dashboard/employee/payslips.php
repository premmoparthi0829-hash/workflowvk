<?php
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/payslip_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'employee') {
    header("Location: ../../auth/login.php");
    exit;
}

$db = getDB();
ensurePayrollSchema($db);

$currentUserId = (int)$_SESSION['user_id'];
$user_name = $_SESSION['full_name'] ?? 'Employee';
$selectedYear = $_GET['year'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Payslips - <?php echo APP_NAME; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link href="../../assets/css/style.css" rel="stylesheet">
</head>
<body style="background-color: #f8f9fa;">
    <nav class="navbar navbar-dark bg-primary sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand" href="index.php">
                <i class="fas fa-tasks"></i> <?php echo APP_NAME; ?>
            </a>
            <div class="d-flex align-items-center text-white">
                <i class="fas fa-user me-2"></i>
                <?php echo htmlspecialchars($user_name); ?> (Employee)
                <a href="../../auth/logout.php" class="btn btn-outline-light btn-sm ms-3">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <div class="container-fluid mt-4">
        <div class="row">
            <div class="col-md-3 col-lg-2 px-0">
                <div class="card">
                    <div class="card-header bg-red-vk text-white">
                        <h5 class="mb-0"><i class="fas fa-user"></i> Employee Panel</h5>
                    </div>
                    <div class="list-group list-group-flush">
                        <a href="index.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-tasks"></i> My Tasks
                        </a>
                        <a href="task-history.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-history"></i> Task History
                        </a>
                        <a href="attendance.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-clock"></i> Attendance
                        </a>
                        <a href="view_attendance.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-history"></i> Attendance History
                        </a>
                        <a href="apply_leave.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-umbrella-beach"></i> Apply Leave
                        </a>
                        <a href="payslips.php" class="list-group-item list-group-item-action active">
                            <i class="fas fa-file-invoice-dollar"></i> My Payslips
                        </a>
                    </div>
                </div>
            </div>

            <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4">
                <?php include __DIR__ . '/../../includes/my_payslips_view.php'; ?>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
