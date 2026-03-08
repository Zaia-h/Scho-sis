<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once 'config.php';
$activePage = 'matcher'; // for sidebar highlight

// ----------------------------
// Check if student is logged in
// ----------------------------
if (!isset($_SESSION['student_number'])) {
    die("Student not logged in. Please log in first.");
}

// ----------------------------
// Check database connection
// ----------------------------
if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

$student_number = $_SESSION['student_number'];
$applications = [];

// ----------------------------
// Fetch applications with AHP scores for this student
// ----------------------------
$stmt = $conn->prepare("SELECT id, status, submitted_at, gwa, ahp_score, ahp_recommended_scholarship, ahp_score_breakdown, ahp_evaluated_at FROM applications WHERE student_number = ?");
if ($stmt) {
    $stmt->bind_param("s", $student_number);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        // Decode the JSON breakdown
        if (!empty($row['ahp_score_breakdown'])) {
            $row['breakdown'] = json_decode($row['ahp_score_breakdown'], true);
        } else {
            $row['breakdown'] = [];
        }
        $applications[] = $row;
    }

    $stmt->close();
} else {
    die("Query preparation failed.");
}

// Get the latest application (most recent submission)
$latest = !empty($applications) ? $applications[count($applications) - 1] : null;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scholarship Matcher</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        .score-bar { background: #e5e7eb; border-radius: 9999px; height: 20px; overflow: hidden; }
        .score-fill { height: 100%; border-radius: 9999px; display: flex; align-items: center; justify-content: center; font-size: 0.7rem; font-weight: 700; color: #fff; transition: width 0.5s ease; }
        .score-fill.high { background: linear-gradient(90deg, #27ae60, #2ecc71); }
        .score-fill.medium { background: linear-gradient(90deg, #f39c12, #f1c40f); }
        .score-fill.low { background: linear-gradient(90deg, #e74c3c, #c0392b); }
        .recommended-card { border: 2px solid #27ae60; background: #f0fdf4; }
        .alt-card { border: 1px solid #e5e7eb; }
    </style>
</head>
<body class="bg-white text-gray-900">

<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<main class="ml-[260px] p-5 box-border">
    <h2 class="m-0 mb-1 text-[22px] font-semibold">Scholarship Matcher</h2>
    <p class="text-gray-500 text-sm mb-6">Your personalized scholarship recommendations</p>

    <?php if ($latest && !empty($latest['ahp_score'])) : ?>
    <!-- ===== RECOMMENDED SCHOLARSHIP ===== -->
    <div class="recommended-card rounded-xl p-5 mb-6">
        <div class="flex items-center gap-2 mb-3">
            <span class="text-2xl">🏆</span>
            <h3 class="text-lg font-bold text-green-700">Best Match: <?= htmlspecialchars($latest['ahp_recommended_scholarship'] ?? 'N/A'); ?></h3>
        </div>
        <div class="flex items-center gap-4 mb-2">
            <span class="text-sm text-gray-600">Suitability Score:</span>
            <div class="score-bar flex-1 max-w-xs">
                <?php $pct = round($latest['ahp_score'] * 100); ?>
                <div class="score-fill <?= $pct >= 70 ? 'high' : ($pct >= 40 ? 'medium' : 'low') ?>" style="width: <?= $pct ?>%;">
                    <?= $pct ?>%
                </div>
            </div>
            <span class="font-bold text-lg text-green-600"><?= $pct ?>%</span>
        </div>
        <p class="text-xs text-gray-500">Based on your GWA (<?= htmlspecialchars($latest['gwa'] ?? '-') ?>), income, achievements, and other criteria. 
            <?php if ($latest['ahp_evaluated_at']): ?>
                Evaluated on <?= htmlspecialchars($latest['ahp_evaluated_at']) ?>.
            <?php endif; ?>
        </p>
    </div>

    <!-- ===== ALTERNATIVE SCHOLARSHIPS (from breakdown) ===== -->
    <?php if (!empty($latest['breakdown']) && count($latest['breakdown']) > 1) : ?>
    <h3 class="text-base font-semibold mb-3 text-gray-700">Alternative Scholarships (Ranked)</h3>
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
        <?php 
        // Sort breakdown by percentage descending
        $breakdown = $latest['breakdown'];
        usort($breakdown, function($a, $b) { return ($b['percentage'] ?? 0) - ($a['percentage'] ?? 0); });
        $rank = 1;
        foreach ($breakdown as $schol) :
            $spct = $schol['percentage'] ?? 0;
            $isTop = ($rank === 1);
        ?>
        <div class="<?= $isTop ? 'recommended-card' : 'alt-card' ?> rounded-lg p-4">
            <div class="flex justify-between items-start mb-2">
                <div>
                    <span class="text-xs font-bold text-gray-400">#<?= $rank ?></span>
                    <h4 class="font-semibold text-sm"><?= htmlspecialchars($schol['scholarship_name'] ?? 'Unknown'); ?></h4>
                </div>
                <?php if ($isTop): ?>
                    <span class="bg-green-100 text-green-700 text-xs px-2 py-0.5 rounded-full font-bold">Best Match</span>
                <?php endif; ?>
            </div>
            <div class="score-bar mb-2">
                <div class="score-fill <?= $spct >= 70 ? 'high' : ($spct >= 40 ? 'medium' : 'low') ?>" style="width: <?= $spct ?>%;">
                    <?= $spct ?>%
                </div>
            </div>
        </div>
        <?php $rank++; endforeach; ?>
    </div>
    <?php endif; ?>

    <?php else : ?>
        <?php if ($latest) : ?>
            <!-- Application submitted but not evaluated yet -->
            <div class="mx-auto mt-10 max-w-[550px] rounded-xl bg-white px-8 py-8 shadow-[0_6px_18px_rgba(0,0,0,0.08)] text-center">
                <div class="text-4xl mb-3">⏳</div>
                <h3 class="mb-3 text-lg font-semibold text-gray-800">Awaiting Evaluation</h3>
                <p class="text-gray-600 text-sm mb-4">
                    Your application has been submitted but hasn't been evaluated yet by the admin. 
                    Your scholarship matches will appear here once the evaluation is complete.
                </p>
                <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-3">
                    <p class="text-yellow-700 text-sm">📋 Application Status: <strong><?= htmlspecialchars(ucfirst($latest['status'] ?? 'Pending')) ?></strong></p>
                </div>
            </div>
        <?php else : ?>
            <!-- No application at all -->
            <div class="mx-auto mt-10 max-w-[550px] rounded-xl bg-white px-8 py-8 shadow-[0_6px_18px_rgba(0,0,0,0.08)] text-center">
                <div class="text-4xl mb-3">📝</div>
                <h3 class="mb-3 text-lg font-semibold text-gray-800">No Application Submitted</h3>
                <p class="text-gray-600 text-sm mb-5">
                    You haven't submitted a scholarship application yet. Please complete your profile and submit an application first. 
                    Scholarship matching will become available after your application is evaluated by the admin.
                </p>
                <a href="application_form.php" class="inline-block rounded-md bg-[#800000] px-6 py-2.5 font-semibold text-white no-underline hover:bg-[#670000] transition">Apply Now</a>
            </div>
        <?php endif; ?>
    <?php endif; ?>


</main>

</body>
</html>
