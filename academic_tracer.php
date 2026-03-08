<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/config.php';
$activePage = 'tracker';

$student_id = $_SESSION['student_id'] ?? null;
if (!$student_id) {
    header("Location: index.php");
    exit();
}

$message = '';
$messageType = '';

// ==================== CRUD OPERATIONS ====================

// DELETE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    csrf_check();
    $record_id = (int)($_POST['record_id'] ?? 0);
    if ($record_id > 0) {
        $stmt = $conn->prepare("DELETE FROM academic_records WHERE id = ? AND student_id = ?");
        $stmt->bind_param("ii", $record_id, $student_id);
        if ($stmt->execute() && $stmt->affected_rows > 0) {
            $message = 'Record deleted successfully.';
            $messageType = 'success';
        } else {
            $message = 'Failed to delete record.';
            $messageType = 'error';
        }
        $stmt->close();
    }
}

// ADD or UPDATE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['add', 'update'])) {
    csrf_check();

    $academic_year = trim($_POST['academic_year'] ?? '');
    $semester      = trim($_POST['semester'] ?? '');
    $gwa           = floatval($_POST['gwa'] ?? 0);
    $units         = intval($_POST['units'] ?? 0);
    $remarks       = trim($_POST['remarks'] ?? '');

    // Validate
    $valid_semesters = ['1st Semester', '2nd Semester', 'Summer'];
    if (empty($academic_year) || !in_array($semester, $valid_semesters) || $gwa <= 0 || $gwa > 5.0 || $units < 0) {
        $message = 'Please fill in all required fields with valid values. GWA must be between 1.00 and 5.00.';
        $messageType = 'error';
    } else {
        if ($_POST['action'] === 'add') {
            // Check for duplicate
            $chk = $conn->prepare("SELECT id FROM academic_records WHERE student_id = ? AND academic_year = ? AND semester = ?");
            $chk->bind_param("iss", $student_id, $academic_year, $semester);
            $chk->execute();
            if ($chk->get_result()->num_rows > 0) {
                $message = 'A record for this semester already exists. Please edit the existing record instead.';
                $messageType = 'error';
            } else {
                $stmt = $conn->prepare("INSERT INTO academic_records (student_id, academic_year, semester, gwa, units, remarks) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("issdis", $student_id, $academic_year, $semester, $gwa, $units, $remarks);
                if ($stmt->execute()) {
                    $message = 'Academic record added successfully.';
                    $messageType = 'success';
                } else {
                    $message = 'Failed to add record: ' . $conn->error;
                    $messageType = 'error';
                }
                $stmt->close();
            }
            $chk->close();
        } else {
            // UPDATE
            $record_id = (int)($_POST['record_id'] ?? 0);
            $stmt = $conn->prepare("UPDATE academic_records SET academic_year = ?, semester = ?, gwa = ?, units = ?, remarks = ? WHERE id = ? AND student_id = ?");
            $stmt->bind_param("ssdisii", $academic_year, $semester, $gwa, $units, $remarks, $record_id, $student_id);
            if ($stmt->execute() && $stmt->affected_rows >= 0) {
                $message = 'Record updated successfully.';
                $messageType = 'success';
            } else {
                $message = 'Failed to update record.';
                $messageType = 'error';
            }
            $stmt->close();
        }
    }
}

// ==================== FETCH DATA ====================

// Fetch all academic records for this student
$records = [];
$stmt = $conn->prepare("SELECT * FROM academic_records WHERE student_id = ? ORDER BY academic_year ASC, FIELD(semester, '1st Semester', '2nd Semester', 'Summer')");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $records[] = $row;
}
$stmt->close();

// Calculate cumulative GWA
$totalWeighted = 0;
$totalUnits = 0;
foreach ($records as $r) {
    $totalWeighted += $r['gwa'] * $r['units'];
    $totalUnits += $r['units'];
}
$cumulativeGWA = $totalUnits > 0 ? round($totalWeighted / $totalUnits, 2) : 0;

// Fetch scholarship status history
$statusHistory = [];
$stmt = $conn->prepare("SELECT ssh.*, a.course FROM scholarship_status_history ssh LEFT JOIN applications a ON ssh.application_id = a.id WHERE ssh.student_id = ? ORDER BY ssh.changed_at DESC");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $statusHistory[] = $row;
}
$stmt->close();

// Also include current application statuses as history if no entries exist
if (empty($statusHistory)) {
    $stmt = $conn->prepare("SELECT id, status, ahp_recommended_scholarship, submitted_at, course FROM applications WHERE student_id = ? ORDER BY submitted_at DESC");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $statusHistory[] = [
            'scholarship_name' => $row['ahp_recommended_scholarship'] ?? 'Scholarship Application',
            'status' => $row['status'],
            'remarks' => 'Application #' . $row['id'] . ($row['course'] ? ' - ' . $row['course'] : ''),
            'changed_at' => $row['submitted_at']
        ];
    }
    $stmt->close();
}

// Prepare chart data
$chartLabels = [];
$chartData = [];
foreach ($records as $r) {
    $chartLabels[] = $r['semester'] . ' ' . $r['academic_year'];
    $chartData[] = floatval($r['gwa']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
</head>
<body class="bg-gray-50 text-gray-900">

<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<main class="ml-[260px] p-8 box-border">

<h2 class="m-0 mb-6 text-[22px] font-semibold">Academic Tracker</h2>

<!-- Flash Message -->
<?php if ($message): ?>
<div class="mb-6 rounded-lg px-4 py-3 text-sm font-medium <?= $messageType === 'success' ? 'bg-green-100 text-green-700 border border-green-300' : 'bg-red-100 text-red-700 border border-red-300' ?>">
    <?= htmlspecialchars($message) ?>
</div>
<?php endif; ?>

<!-- ==================== SUMMARY CARDS ==================== -->
<div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
    <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4 border-[#800000]">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-2">Cumulative GWA</h3>
        <p class="text-3xl font-bold text-[#800000]"><?= $cumulativeGWA > 0 ? number_format($cumulativeGWA, 2) : '—' ?></p>
        <p class="text-xs text-gray-400 mt-1"><?= $totalUnits ?> total units</p>
    </div>
    <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4 border-blue-500">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-2">Semesters Recorded</h3>
        <p class="text-3xl font-bold text-blue-600"><?= count($records) ?></p>
        <p class="text-xs text-gray-400 mt-1">Academic records</p>
    </div>
    <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4 border-green-500">
        <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide mb-2">Latest GWA</h3>
        <?php $latest = end($records); ?>
        <p class="text-3xl font-bold text-green-600"><?= $latest ? number_format($latest['gwa'], 2) : '—' ?></p>
        <p class="text-xs text-gray-400 mt-1"><?= $latest ? htmlspecialchars($latest['semester'] . ' ' . $latest['academic_year']) : 'No records' ?></p>
    </div>
</div>

<!-- ==================== GWA TREND CHART ==================== -->
<div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] mb-8">
    <h3 class="text-base font-semibold text-gray-700 mb-4 border-b pb-2">GWA Trend</h3>
    <?php if (count($records) > 0): ?>
    <div style="max-height: 350px;">
        <canvas id="gwaChart"></canvas>
    </div>
    <?php else: ?>
    <p class="text-center text-gray-400 py-8">No academic records yet. Add your first semester record below.</p>
    <?php endif; ?>
</div>

<!-- ==================== ADD / EDIT RECORD FORM ==================== -->
<div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] mb-8" id="record-form">
    <h3 class="text-base font-semibold text-gray-700 mb-4 border-b pb-2" id="form-title">Add Academic Record</h3>
    <form method="POST" id="academicForm">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" id="form-action" value="add">
        <input type="hidden" name="record_id" id="form-record-id" value="">

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Academic Year <span class="text-red-500">*</span></label>
                <select name="academic_year" id="academic_year" class="w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-[#800000] focus:outline-none" required>
                    <option value="">Select Year</option>
                    <?php
                    $currentYear = (int)date('Y');
                    for ($y = $currentYear; $y >= $currentYear - 6; $y--) {
                        $ay = $y . '-' . ($y + 1);
                        echo "<option value=\"$ay\">$ay</option>";
                    }
                    ?>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Semester <span class="text-red-500">*</span></label>
                <select name="semester" id="semester" class="w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-[#800000] focus:outline-none" required>
                    <option value="">Select Semester</option>
                    <option value="1st Semester">1st Semester</option>
                    <option value="2nd Semester">2nd Semester</option>
                    <option value="Summer">Summer</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">GWA <span class="text-red-500">*</span></label>
                <input type="number" name="gwa" id="gwa" step="0.01" min="1.00" max="5.00" class="w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-[#800000] focus:outline-none" placeholder="e.g. 1.75" required>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Units <span class="text-red-500">*</span></label>
                <input type="number" name="units" id="units" min="0" max="50" class="w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-[#800000] focus:outline-none" placeholder="e.g. 21" required>
            </div>
        </div>
        <div class="mb-4">
            <label class="block text-sm font-medium text-gray-700 mb-1">Remarks</label>
            <textarea name="remarks" id="remarks" rows="2" class="w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-[#800000] focus:outline-none" placeholder="Dean's List, Honors, etc."></textarea>
        </div>
        <div class="flex gap-3">
            <button type="submit" class="rounded-lg bg-[#800000] px-6 py-2.5 font-semibold text-white transition hover:bg-[#670000]" id="form-submit-btn">Add Record</button>
            <button type="button" onclick="cancelEdit()" class="hidden rounded-lg border border-gray-300 px-6 py-2.5 font-semibold text-gray-700 transition hover:bg-gray-100" id="cancel-btn">Cancel</button>
        </div>
    </form>
</div>

<!-- ==================== RECORDS TABLE ==================== -->
<div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] mb-8">
    <h3 class="text-base font-semibold text-gray-700 mb-4 border-b pb-2">Academic Records</h3>
    <?php if (count($records) > 0): ?>
    <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead class="bg-gray-50 text-gray-600 uppercase text-xs">
                <tr>
                    <th class="px-4 py-3">Academic Year</th>
                    <th class="px-4 py-3">Semester</th>
                    <th class="px-4 py-3">GWA</th>
                    <th class="px-4 py-3">Units</th>
                    <th class="px-4 py-3">Remarks</th>
                    <th class="px-4 py-3 text-center">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                <?php foreach ($records as $rec): ?>
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3 font-medium"><?= htmlspecialchars($rec['academic_year']) ?></td>
                    <td class="px-4 py-3"><?= htmlspecialchars($rec['semester']) ?></td>
                    <td class="px-4 py-3">
                        <span class="inline-block rounded-full px-2 py-0.5 text-xs font-semibold
                            <?php
                            if ($rec['gwa'] <= 1.50) echo 'bg-green-100 text-green-700';
                            elseif ($rec['gwa'] <= 2.00) echo 'bg-blue-100 text-blue-700';
                            elseif ($rec['gwa'] <= 2.50) echo 'bg-yellow-100 text-yellow-700';
                            else echo 'bg-red-100 text-red-700';
                            ?>">
                            <?= number_format($rec['gwa'], 2) ?>
                        </span>
                    </td>
                    <td class="px-4 py-3"><?= $rec['units'] ?></td>
                    <td class="px-4 py-3 text-gray-500"><?= htmlspecialchars($rec['remarks'] ?? '') ?></td>
                    <td class="px-4 py-3 text-center">
                        <button onclick="editRecord(<?= htmlspecialchars(json_encode($rec)) ?>)" class="text-blue-600 hover:text-blue-800 font-medium text-xs mr-2">Edit</button>
                        <form method="POST" class="inline" onsubmit="return confirm('Delete this record?');">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="record_id" value="<?= $rec['id'] ?>">
                            <button type="submit" class="text-red-600 hover:text-red-800 font-medium text-xs">Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <p class="text-center text-gray-400 py-6">No academic records yet. Use the form above to add your first record.</p>
    <?php endif; ?>
</div>

<!-- ==================== SCHOLARSHIP STATUS HISTORY ==================== -->
<div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] mb-8">
    <h3 class="text-base font-semibold text-gray-700 mb-4 border-b pb-2">Scholarship Status History</h3>
    <?php if (count($statusHistory) > 0): ?>
    <div class="space-y-4">
        <?php foreach ($statusHistory as $sh): ?>
        <div class="flex items-start gap-4 border-l-4 pl-4 py-2
            <?php
            $s = strtolower($sh['status'] ?? '');
            if ($s === 'approved' || $s === 'renewed') echo 'border-green-500';
            elseif ($s === 'rejected' || $s === 'revoked') echo 'border-red-500';
            elseif ($s === 'pending' || $s === 'in progress') echo 'border-yellow-500';
            else echo 'border-blue-500';
            ?>">
            <div class="flex-1">
                <div class="flex items-center gap-2 mb-1">
                    <span class="font-semibold text-gray-800"><?= htmlspecialchars($sh['scholarship_name'] ?? 'Scholarship') ?></span>
                    <span class="inline-block rounded-full px-2 py-0.5 text-xs font-semibold
                        <?php
                        if ($s === 'approved' || $s === 'renewed') echo 'bg-green-100 text-green-700';
                        elseif ($s === 'rejected' || $s === 'revoked') echo 'bg-red-100 text-red-700';
                        elseif ($s === 'pending' || $s === 'in progress') echo 'bg-yellow-100 text-yellow-700';
                        else echo 'bg-blue-100 text-blue-700';
                        ?>">
                        <?= htmlspecialchars(ucfirst($sh['status'])) ?>
                    </span>
                </div>
                <p class="text-sm text-gray-500"><?= htmlspecialchars($sh['remarks'] ?? '') ?></p>
                <p class="text-xs text-gray-400 mt-1"><?= date('M d, Y h:i A', strtotime($sh['changed_at'])) ?></p>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="text-center text-gray-400 py-6">No scholarship history available. Apply for a scholarship to get started.</p>
    <?php endif; ?>
</div>

</main>

<!-- ==================== SCRIPTS ==================== -->
<script>
// Chart.js GWA Trend
<?php if (count($records) > 0): ?>
const ctx = document.getElementById('gwaChart').getContext('2d');
new Chart(ctx, {
    type: 'line',
    data: {
        labels: <?= json_encode($chartLabels) ?>,
        datasets: [{
            label: 'GWA',
            data: <?= json_encode($chartData) ?>,
            borderColor: '#800000',
            backgroundColor: 'rgba(128, 0, 0, 0.1)',
            borderWidth: 3,
            fill: true,
            tension: 0.3,
            pointBackgroundColor: '#800000',
            pointBorderColor: '#fff',
            pointBorderWidth: 2,
            pointRadius: 6,
            pointHoverRadius: 8
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: true,
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: '#800000',
                titleFont: { size: 13 },
                bodyFont: { size: 12 },
                padding: 10,
                cornerRadius: 8,
                callbacks: {
                    label: function(ctx) {
                        return 'GWA: ' + ctx.parsed.y.toFixed(2);
                    }
                }
            }
        },
        scales: {
            y: {
                reverse: true,
                min: 1.0,
                max: 5.0,
                title: { display: true, text: 'GWA (lower is better)', font: { size: 12 } },
                ticks: { stepSize: 0.5 },
                grid: { color: 'rgba(0,0,0,0.05)' }
            },
            x: {
                title: { display: true, text: 'Semester', font: { size: 12 } },
                grid: { display: false }
            }
        }
    }
});
<?php endif; ?>

// Edit record
function editRecord(record) {
    document.getElementById('form-title').textContent = 'Edit Academic Record';
    document.getElementById('form-action').value = 'update';
    document.getElementById('form-record-id').value = record.id;
    document.getElementById('academic_year').value = record.academic_year;
    document.getElementById('semester').value = record.semester;
    document.getElementById('gwa').value = record.gwa;
    document.getElementById('units').value = record.units;
    document.getElementById('remarks').value = record.remarks || '';
    document.getElementById('form-submit-btn').textContent = 'Update Record';
    document.getElementById('cancel-btn').classList.remove('hidden');
    document.getElementById('record-form').scrollIntoView({ behavior: 'smooth' });
}

function cancelEdit() {
    document.getElementById('form-title').textContent = 'Add Academic Record';
    document.getElementById('form-action').value = 'add';
    document.getElementById('form-record-id').value = '';
    document.getElementById('academicForm').reset();
    document.getElementById('form-submit-btn').textContent = 'Add Record';
    document.getElementById('cancel-btn').classList.add('hidden');
}
</script>

</body>
</html>