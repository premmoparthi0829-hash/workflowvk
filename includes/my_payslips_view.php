<?php
/**
 * Shared "My Payslips" content block for Employee and HOD dashboards.
 * Expects $db (PDO), $currentUserId (int), and $selectedYear (string).
 */

$yearFilter = preg_match('/^\d{4}$/', $selectedYear ?? '') ? $selectedYear : '';

$sql = "SELECT * FROM payslips WHERE user_id = ? AND status = 'published'";
$params = [$currentUserId];
if ($yearFilter !== '') {
    $sql .= " AND pay_month LIKE ?";
    $params[] = $yearFilter . '-%';
}
$sql .= " ORDER BY pay_month DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$myPayslips = $stmt->fetchAll(PDO::FETCH_ASSOC);

$yearsStmt = $db->prepare("SELECT DISTINCT LEFT(pay_month, 4) AS yr FROM payslips WHERE user_id = ? AND status = 'published' ORDER BY yr DESC");
$yearsStmt->execute([$currentUserId]);
$availableYears = array_column($yearsStmt->fetchAll(PDO::FETCH_ASSOC), 'yr');

$ytdGross = 0.0;
$ytdNet = 0.0;
foreach ($myPayslips as $mp) {
    $ytdGross += (float)$mp['gross_earnings'];
    $ytdNet += (float)$mp['net_payable'];
}
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h2 class="h3 fw-bold mb-1"><i class="fas fa-file-invoice-dollar text-primary me-2"></i>My Payslips</h2>
        <p class="text-muted small mb-0">View, print, or download PDF copies of your published monthly salary slips.</p>
    </div>
    <form method="GET" class="d-flex align-items-center gap-2">
        <label class="small fw-bold text-muted mb-0">Year:</label>
        <select name="year" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
            <option value="">All Years</option>
            <?php foreach ($availableYears as $yr): ?>
                <option value="<?php echo htmlspecialchars($yr); ?>" <?php echo $yearFilter === $yr ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($yr); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-primary border-4">
            <div class="card-body">
                <div class="text-muted small">Available Payslips</div>
                <div class="fs-3 fw-bold"><?php echo count($myPayslips); ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-info border-4">
            <div class="card-body">
                <div class="text-muted small">Total Gross Earnings</div>
                <div class="fs-3 fw-bold text-info">&#8377;<?php echo number_format($ytdGross, 2); ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card shadow-sm border-0 border-start border-success border-4">
            <div class="card-body">
                <div class="text-muted small">Total Net Paid</div>
                <div class="fs-3 fw-bold text-success">&#8377;<?php echo number_format($ytdNet, 2); ?></div>
            </div>
        </div>
    </div>
</div>

<style>
    .table-user-payslips th {
        font-size: 0.78rem;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        white-space: nowrap;
    }
    .table-user-payslips td {
        vertical-align: middle;
        font-size: 0.88rem;
    }
</style>

<div class="card shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-bordered table-user-payslips mb-0 align-middle">
                <thead class="table-dark">
                    <tr>
                        <th>Month</th>
                        <th>Company</th>
                        <th style="min-width: 270px;">Attendance &amp; Paid Days</th>
                        <th class="text-end">Gross (&#8377;)</th>
                        <th class="text-end">Deductions (&#8377;)</th>
                        <th class="text-end">Net Pay (&#8377;)</th>
                        <th class="text-center">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myPayslips)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="fas fa-folder-open fa-2x mb-2 d-block"></i>
                                No published payslips found yet. HR will publish your payslip once monthly payroll is finalized.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                            $fmtNum = function ($n) {
                                $f = (float)$n;
                                return fmod($f, 1.0) === 0.0 ? (string)(int)$f : rtrim(rtrim(number_format($f, 2), '0'), '.');
                            };
                        ?>
                        <?php foreach ($myPayslips as $p):
                            $unpaidVal = (float)($p['leave_days'] ?? 0);
                        ?>
                            <tr>
                                <td>
                                    <strong><?php echo date('F Y', strtotime($p['pay_month'] . '-01')); ?></strong>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($p['company_name']); ?>
                                </td>
                                <td style="min-width: 270px; white-space: nowrap;">
                                    <div class="mb-1">
                                        <strong class="text-primary">Paid: <?php echo $fmtNum($p['paid_days']); ?></strong>
                                        <span class="text-muted">/ <?php echo $fmtNum($p['month_days']); ?> days</span>
                                        &nbsp;&middot;&nbsp;
                                        <span class="<?php echo $unpaidVal > 0 ? 'text-danger fw-bold' : 'text-muted'; ?>">
                                            Unpaid: <?php echo $fmtNum($unpaidVal); ?>
                                        </span>
                                    </div>
                                    <small class="text-muted">
                                        <span class="text-success fw-semibold">Present: <?php echo $fmtNum($p['present_days'] ?? 0); ?></span>
                                        &nbsp;&middot;&nbsp;
                                        <span class="text-danger fw-semibold">Absent: <?php echo $fmtNum($p['absent_days'] ?? 0); ?></span>
                                        &nbsp;&middot;&nbsp;
                                        Hol: <?php echo $fmtNum($p['paid_holidays'] ?? 0); ?>
                                    </small>
                                </td>
                                <td class="text-end">&#8377;<?php echo number_format((float)$p['gross_earnings'], 2); ?></td>
                                <td class="text-end">&#8377;<?php echo number_format((float)$p['gross_deductions'], 2); ?></td>
                                <td class="text-end fw-bold text-success">&#8377;<?php echo number_format((float)$p['net_payable'], 2); ?></td>
                                <td class="text-center text-nowrap">
                                    <a href="../management/payslip_pdf.php?id=<?php echo $p['id']; ?>" target="_blank"
                                       class="btn btn-sm btn-outline-primary" title="View Payslip">
                                        <i class="fas fa-eye me-1"></i> View
                                    </a>
                                    <a href="../management/payslip_pdf.php?id=<?php echo $p['id']; ?>&auto_print=1" target="_blank"
                                       class="btn btn-sm btn-outline-dark" title="Print Payslip">
                                        <i class="fas fa-print me-1"></i> Print
                                    </a>
                                    <a href="../management/payslip_pdf.php?id=<?php echo $p['id']; ?>&download=1" target="_blank"
                                       class="btn btn-sm btn-danger" title="Download PDF">
                                        <i class="fas fa-file-pdf me-1"></i> PDF
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
