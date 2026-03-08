<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/config.php';
$activePage = 'renewal';

$student_id = $_SESSION['student_id'] ?? null;
if (!$student_id) {
    header("Location: index.php");
    exit();
}

// Fetch scholarship applications for this student
$applications = [];
$stmt = $conn->prepare("SELECT id, ahp_recommended_scholarship, course, gwa, status, submitted_at, ahp_score FROM applications WHERE student_id = ? ORDER BY submitted_at DESC");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $applications[] = $row;
}
$stmt->close();

// Fetch renewal history
$renewals = [];
$stmt = $conn->prepare("SELECT sr.*, a.ahp_recommended_scholarship, a.course FROM scholarship_renewals sr LEFT JOIN applications a ON sr.application_id = a.id WHERE sr.student_id = ? ORDER BY sr.submitted_at DESC");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $renewals[] = $row;
}
$stmt->close();

// Flash messages
$successMsg = $_SESSION['renewal_success'] ?? '';
$errorMsg = $_SESSION['renewal_error'] ?? '';
unset($_SESSION['renewal_success'], $_SESSION['renewal_error']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scholarship Renewal</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 text-gray-900">

<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<main class="ml-[260px] p-8 box-border">

<h2 class="m-0 mb-6 text-[22px] font-semibold">Scholarship Renewal</h2>

<!-- Flash Messages -->
<?php if ($successMsg): ?>
<div class="mb-6 rounded-lg bg-green-100 border border-green-300 px-4 py-3 text-sm font-medium text-green-700">
    <?= htmlspecialchars($successMsg) ?>
</div>
<?php endif; ?>

<!-- ==================== RENEWAL FORM ==================== -->
<div class="mx-auto max-w-[650px] rounded-2xl bg-white p-8 shadow-[0_10px_25px_rgba(0,0,0,0.08)] mb-8">
    <h3 class="mb-2 text-center text-xl font-semibold text-[#800000]">
        <?= htmlspecialchars($applications[0]['ahp_recommended_scholarship'] ?? 'Scholarship Renewal') ?>
    </h3>
    <p class="mb-6 text-center text-sm text-gray-500">Upload required documents to maintain your scholarship.</p>

    <form action="upload_documents.php" method="POST" enctype="multipart/form-data">
        <?php csrf_field(); ?>

        <div id="renewalCards" class="mb-5">
            <div class="renewal-card mb-5 rounded-xl border border-gray-200 p-4" data-card-index="0">
                <div class="card-header mb-5 flex items-center justify-between gap-3">
                    <p class="text-sm font-semibold text-gray-700">Renewal Entry #1</p>
                </div>

                <div class="mb-5 flex flex-col">
                    <label class="mb-2 text-sm font-semibold text-gray-700">Scholarship Application</label>
                    <select name="application_id[]" class="rounded-lg border border-gray-300 px-3 py-2.5 focus:border-[#800000] focus:outline-none" required>
                        <option value="">Select</option>
                        <?php foreach ($applications as $app): ?>
                        <option value="<?= $app['id'] ?>">
                            <?= htmlspecialchars(($app['ahp_recommended_scholarship'] ?? 'Application') . ' - ' . ($app['course'] ?? '') . ' (ID: ' . $app['id'] . ')') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-5 grid grid-cols-2 gap-4">
                    <div class="flex flex-col">
                        <label class="mb-2 text-sm font-semibold text-gray-700">Semester <span class="text-red-500">*</span></label>
                        <select name="semester[]" class="rounded-lg border border-gray-300 px-3 py-2.5 focus:border-[#800000] focus:outline-none" required>
                            <option value="">Select</option>
                            <option value="1st Semester">1st Semester</option>
                            <option value="2nd Semester">2nd Semester</option>
                            <option value="Summer">Summer</option>
                        </select>
                    </div>
                    <div class="flex flex-col">
                        <label class="mb-2 text-sm font-semibold text-gray-700">Academic Year <span class="text-red-500">*</span></label>
                        <select name="academic_year[]" class="rounded-lg border border-gray-300 px-3 py-2.5 focus:border-[#800000] focus:outline-none" required>
                            <option value="">Select</option>
                            <?php
                            $currentYear = (int)date('Y');
                            for ($y = $currentYear; $y >= $currentYear - 3; $y--) {
                                $ay = $y . '-' . ($y + 1);
                                echo "<option value=\"$ay\">$ay</option>";
                            }
                            ?>
                        </select>
                    </div>
                </div>

                <div class="mb-5 flex flex-col">
                    <label class="mb-2 text-sm font-semibold text-gray-700">Certificate of Registration (COR) <span class="text-red-500">*</span></label>
                    <input class="cursor-pointer rounded-lg border border-gray-300 p-2 hover:border-[#800000] file:mr-4 file:rounded-md file:border-0 file:bg-[#800000] file:px-4 file:py-1 file:text-sm file:font-semibold file:text-white" type="file" name="cor_file[]" accept=".jpg,.jpeg" required>
                    <span class="mt-1 text-xs text-gray-400">JPG/JPEG only (max 5MB)</span>
                </div>

                <div class="mb-2 flex flex-col">
                    <label class="mb-2 text-sm font-semibold text-gray-700">Report of Grades (ROG) <span class="text-red-500">*</span></label>
                    <input class="cursor-pointer rounded-lg border border-gray-300 p-2 hover:border-[#800000] file:mr-4 file:rounded-md file:border-0 file:bg-[#800000] file:px-4 file:py-1 file:text-sm file:font-semibold file:text-white" type="file" name="rog_file[]" accept=".pdf" required>
                    <span class="mt-1 text-xs text-gray-400">PDF only (max 5MB)</span>
                </div>
            </div>
        </div>

        <div class="mb-5">
            <button type="button" id="addSemesterBtn" class="rounded-lg border border-[#800000] px-4 py-2 text-sm font-semibold text-[#800000] transition hover:bg-[#800000] hover:text-white">
                + Add New Semester
            </button>
        </div>

        <button class="w-full rounded-lg bg-[#800000] px-4 py-3 font-semibold text-white transition hover:bg-[#670000]" type="submit">Submit Renewal Documents</button>
    </form>
</div>

<!-- ==================== RENEWAL HISTORY ==================== -->
<?php if (count($renewals) > 0): ?>
<div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] mb-8">
    <h3 class="text-base font-semibold text-gray-700 mb-4 border-b pb-2">Renewal History</h3>
    <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead class="bg-gray-50 text-gray-600 uppercase text-xs">
                <tr>
                    <th class="px-4 py-3">Scholarship</th>
                    <th class="px-4 py-3">Semester</th>
                    <th class="px-4 py-3">Academic Year</th>
                    <th class="px-4 py-3">GWA</th>
                    <th class="px-4 py-3">AHP Score</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Attempts</th>
                    <th class="px-4 py-3">Submitted</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                <?php foreach ($renewals as $r): ?>
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3 font-medium"><?= htmlspecialchars($r['ahp_recommended_scholarship'] ?? 'N/A') ?></td>
                    <td class="px-4 py-3"><?= htmlspecialchars($r['semester']) ?></td>
                    <td class="px-4 py-3"><?= htmlspecialchars($r['academic_year']) ?></td>
                    <td class="px-4 py-3"><?= $r['gwa'] ? number_format($r['gwa'], 2) : '-' ?></td>
                    <td class="px-4 py-3">
                        <?php if ($r['ahp_score']): ?>
                            <span class="font-semibold text-blue-600"><?= round($r['ahp_score'] * 100) ?>%</span>
                        <?php else: ?>
                            <span class="text-gray-400">-</span>
                        <?php endif; ?>
                    </td>
                    <td class="px-4 py-3">
                        <span class="inline-block rounded-full px-2 py-0.5 text-xs font-semibold
                            <?php
                            $s = strtolower($r['status']);
                            if ($s === 'approved') echo 'bg-green-100 text-green-700';
                            elseif ($s === 'rejected') echo 'bg-red-100 text-red-700';
                            elseif ($s === 'under review') echo 'bg-blue-100 text-blue-700';
                            else echo 'bg-yellow-100 text-yellow-700';
                            ?>">
                            <?= htmlspecialchars(ucfirst($r['status'])) ?>
                        </span>
                    </td>
                    <td class="px-4 py-3 text-center">
                        <span class="inline-block rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
                            <?= (int)($r['attempt_count'] ?? 1) ?>/3
                        </span>
                    </td>
                    <td class="px-4 py-3 text-gray-500"><?= date('M d, Y', strtotime($r['submitted_at'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

</main>

<script>
function showErrorPopup(message) {
    const existing = document.getElementById('errorPopupOverlay');
    if (existing) existing.remove();

    const overlay = document.createElement('div');
    overlay.id = 'errorPopupOverlay';
    overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;z-index:9999;';

    overlay.innerHTML = `
        <div style="background:#fff;border-radius:12px;padding:32px 36px;max-width:440px;width:90%;box-shadow:0 8px 32px rgba(0,0,0,0.25);text-align:center;animation:popIn 0.25s ease-out;">
            <div style="width:56px;height:56px;border-radius:50%;background:#fee2e2;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/>
                    <line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
            </div>
            <h3 style="margin:0 0 8px;font-size:18px;font-weight:700;color:#991b1b;">Upload Error</h3>
            <p style="margin:0 0 24px;font-size:14px;color:#555;line-height:1.6;white-space:pre-line;text-align:left;">${message.replace(/\\n/g, '<br>')}</p>
            <button onclick="document.getElementById('errorPopupOverlay').remove()"
                    style="padding:10px 32px;background:#800000;color:#fff;border:none;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer;transition:background 0.2s;"
                    onmouseover="this.style.background='#9a0000'"
                    onmouseout="this.style.background='#800000'">OK</button>
        </div>
    `;

    document.body.appendChild(overlay);
    overlay.addEventListener('click', function(e) {
        if (e.target === overlay) overlay.remove();
    });
}

const popStyle = document.createElement('style');
popStyle.textContent = '@keyframes popIn { from { opacity:0; transform:scale(0.85); } to { opacity:1; transform:scale(1); } }';
document.head.appendChild(popStyle);

<?php if ($errorMsg): ?>
(function() {
    showErrorPopup(<?php echo json_encode($errorMsg); ?>);
})();
<?php endif; ?>

const renewalForm = document.querySelector('form[action="upload_documents.php"]');
const renewalCards = document.getElementById('renewalCards');
const addSemesterBtn = document.getElementById('addSemesterBtn');

function validateCorInput(inputEl) {
    if (!inputEl || inputEl.files.length === 0) {
        return true;
    }

    const fileName = inputEl.files[0].name.toLowerCase();
    if (!fileName.endsWith('.jpg') && !fileName.endsWith('.jpeg')) {
        showErrorPopup('Certificate of Registration (COR) must be a <strong>JPG/JPEG</strong> file.<br>You uploaded: <strong>' + inputEl.files[0].name + '</strong>');
        inputEl.value = '';
        return false;
    }

    return true;
}

function validateRogInput(inputEl) {
    if (!inputEl || inputEl.files.length === 0) {
        return true;
    }

    const fileName = inputEl.files[0].name.toLowerCase();
    if (!fileName.endsWith('.pdf')) {
        showErrorPopup('Report of Grades (ROG) must be a <strong>PDF</strong> file.<br>You uploaded: <strong>' + inputEl.files[0].name + '</strong>');
        inputEl.value = '';
        return false;
    }

    return true;
}

function refreshCardHeaders() {
    if (!renewalCards) {
        return;
    }

    const cards = renewalCards.querySelectorAll('.renewal-card');
    cards.forEach(function(cardEl, index) {
        const header = cardEl.querySelector('.card-header');
        if (!header) {
            return;
        }

        if (index === 0) {
            header.innerHTML = '<p class="text-sm font-semibold text-gray-700">Renewal Entry #1</p>';
        } else {
            header.innerHTML = '<p class="text-sm font-semibold text-gray-700">Renewal Entry #' + (index + 1) + '</p><button type="button" class="remove-renewal-card rounded-md border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-600 transition hover:bg-red-50">Remove</button>';
        }
    });
}

if (addSemesterBtn && renewalCards) {
    addSemesterBtn.addEventListener('click', function() {
        const template = renewalCards.querySelector('.renewal-card');
        if (!template) {
            return;
        }

        const newCard = template.cloneNode(true);
        const selects = newCard.querySelectorAll('select');
        selects.forEach(function(selectEl) {
            selectEl.selectedIndex = 0;
        });

        const fileInputs = newCard.querySelectorAll('input[type="file"]');
        fileInputs.forEach(function(inputEl) {
            inputEl.value = '';
        });

        renewalCards.appendChild(newCard);
        refreshCardHeaders();
    });

    renewalCards.addEventListener('click', function(e) {
        const removeBtn = e.target.closest('.remove-renewal-card');
        if (!removeBtn) {
            return;
        }

        const cardEl = removeBtn.closest('.renewal-card');
        if (cardEl) {
            cardEl.remove();
            refreshCardHeaders();
        }
    });

    renewalCards.addEventListener('change', function(e) {
        const target = e.target;
        if (!(target instanceof HTMLInputElement) || target.type !== 'file') {
            return;
        }

        if (target.name === 'cor_file[]') {
            validateCorInput(target);
        } else if (target.name === 'rog_file[]') {
            validateRogInput(target);
        }
    });
}

if (renewalForm && renewalCards) {
    renewalForm.addEventListener('submit', function(e) {
        const errors = [];
        const corInputs = renewalCards.querySelectorAll('input[name="cor_file[]"]');
        const rogInputs = renewalCards.querySelectorAll('input[name="rog_file[]"]');

        corInputs.forEach(function(inputEl) {
            if (inputEl.files.length > 0) {
                const corName = inputEl.files[0].name.toLowerCase();
                if (!corName.endsWith('.jpg') && !corName.endsWith('.jpeg')) {
                    errors.push('COR must be a JPG/JPEG file.');
                }
            }
        });

        rogInputs.forEach(function(inputEl) {
            if (inputEl.files.length > 0) {
                const rogName = inputEl.files[0].name.toLowerCase();
                if (!rogName.endsWith('.pdf')) {
                    errors.push('ROG must be a PDF file.');
                }
            }
        });

        if (errors.length > 0) {
            e.preventDefault();
            showErrorPopup(Array.from(new Set(errors)).join('<br>'));
        }
    });
}
</script>

</body>
</html>
