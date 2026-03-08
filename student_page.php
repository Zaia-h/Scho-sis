<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/config.php';
$activePage = 'home';

// Check if student has a profile set up
$hasProfile = false;
if (isset($_SESSION['student_id'])) {
    $profStmt = $conn->prepare("SELECT id FROM student_profiles WHERE user_id = ? AND surname IS NOT NULL AND surname != '' LIMIT 1");
    $profStmt->bind_param("i", $_SESSION['student_id']);
    $profStmt->execute();
    $hasProfile = $profStmt->get_result()->num_rows > 0;
    $profStmt->close();
}

// Fetch the latest application for this student
$latest = null;
$isEvaluated = false;
if (isset($_SESSION['student_id'])) {
    $stmt = $conn->prepare("
        SELECT status, ahp_score, ahp_recommended_scholarship, submitted_at,
               course, gwa, surname, firstname
        FROM applications
        WHERE student_id = ?
        ORDER BY submitted_at DESC
        LIMIT 1
    ");
    $stmt->bind_param("i", $_SESSION['student_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $latest = $result->fetch_assoc();
    $stmt->close();

    if ($latest && $latest['ahp_score']) {
        $isEvaluated = true;
    }
}

// Count total applications
$totalApps = 0;
if (isset($_SESSION['student_id'])) {
    $stmt2 = $conn->prepare("SELECT COUNT(*) as cnt FROM applications WHERE student_id = ?");
    $stmt2->bind_param("i", $_SESSION['student_id']);
    $stmt2->execute();
    $res2 = $stmt2->get_result();
    $row2 = $res2->fetch_assoc();
    $totalApps = (int)$row2['cnt'];
    $stmt2->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Page</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 text-gray-900">

    <?php include __DIR__ . '/includes/student_sidebar.php'; ?>

    <!-- MAIN CONTENT -->
   <main class="ml-[260px] p-8 box-border">

   <header class="mb-8">
    <div class="text-sm text-black font-bold flex items-center gap-2" id="header-breadcrumb">
        <h2 class="m-0 text-[22px] font-semibold">Welcome, <span><?= htmlspecialchars($_SESSION['name']); ?></span></h2>
    </div>
</header>

<?php if (!$hasProfile && !$latest): ?>

    <!-- ===== NEW USER: No profile, no application ===== -->
    <div class="mx-auto mt-12 max-w-[600px]">
        <!-- Welcome Notice -->
        <div class="rounded-xl bg-white px-8 py-8 shadow-[0_6px_18px_rgba(0,0,0,0.08)] text-center border-t-4 border-[#800000]">
            <div class="text-5xl mb-4">👋</div>
            <h3 class="mb-3 text-xl font-bold text-gray-800">Welcome to the Scholarship Management System!</h3>
            <p class="mb-2 text-gray-600 text-sm">
                Your account has been created successfully. To get started with your scholarship application, please complete the following steps:
            </p>

            <div class="text-left mt-6 mb-6 space-y-3">
                <div class="flex items-start gap-3 p-3 rounded-lg bg-yellow-50 border border-yellow-200">
                    <span class="text-xl mt-0.5">1️⃣</span>
                    <div>
                        <p class="font-semibold text-gray-800 text-sm">Update Your Profile</p>
                        <p class="text-xs text-gray-500">Complete your personal information, upload your 2x2 photo, and fill in all required details.</p>
                    </div>
                </div>
                <div class="flex items-start gap-3 p-3 rounded-lg bg-yellow-50 border border-yellow-200">
                    <span class="text-xl mt-0.5">2️⃣</span>
                    <div>
                        <p class="font-semibold text-gray-800 text-sm">Submit Your Scholarship Application</p>
                        <p class="text-xs text-gray-500">Fill out the application form and upload the required documents (COR, ROG, etc.).</p>
                    </div>
                </div>
                <div class="flex items-start gap-3 p-3 rounded-lg bg-gray-50 border border-gray-200">
                    <span class="text-xl mt-0.5">3️⃣</span>
                    <div>
                        <p class="font-semibold text-gray-400 text-sm">Wait for Admin Evaluation</p>
                        <p class="text-xs text-gray-400">Your application will be evaluated using Fuzzy AHP. Scholarship matching and renewal will become available after evaluation.</p>
                    </div>
                </div>
            </div>

            <div class="flex gap-3 justify-center flex-wrap">
                <a href="student_profile.php" class="inline-flex items-center gap-2 rounded-md bg-[#800000] px-6 py-2.5 font-semibold text-white no-underline hover:bg-[#670000] transition">
                    📝 Update Profile
                </a>
            </div>
        </div>
    </div>

<?php elseif (!$latest): ?>

    <!-- ===== PROFILE EXISTS BUT NO APPLICATION ===== -->
    <div class="mx-auto mt-12 max-w-[600px]">
        <div class="rounded-xl bg-white px-8 py-8 shadow-[0_6px_18px_rgba(0,0,0,0.08)] text-center border-t-4 border-[#800000]">
            <div class="text-5xl mb-4">📋</div>
            <h3 class="mb-3 text-lg font-bold text-gray-800">Profile Complete — Ready to Apply!</h3>
            <p class="mb-6 text-gray-600 text-sm">
                Your profile is set up. Submit your scholarship application form to get matched with the best scholarships.
            </p>
            <div class="flex gap-3 justify-center flex-wrap">
                <a href="application_form.php" class="inline-flex items-center gap-2 rounded-md bg-[#800000] px-6 py-2.5 font-semibold text-white no-underline hover:bg-[#670000] transition">
                    📝 Apply Now
                </a>
                <a href="student_profile.php" class="inline-flex items-center gap-2 rounded-md border border-[#800000] text-[#800000] px-5 py-2.5 font-semibold no-underline hover:bg-red-50 transition">
                    Update Profile
                </a>
            </div>
        </div>
    </div>

<?php elseif ($latest && !$isEvaluated): ?>

    <!-- ===== APPLICATION SUBMITTED BUT NOT YET EVALUATED ===== -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">

        <!-- Application Status Card -->
        <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4
            <?php
                $statusColor = 'border-yellow-500';
                $statusBg = 'bg-yellow-50 text-yellow-700';
                $s = strtolower($latest['status'] ?? 'pending');
                if ($s === 'approved' || $s === 'accepted') { $statusColor = 'border-green-500'; $statusBg = 'bg-green-50 text-green-700'; }
                elseif ($s === 'rejected') { $statusColor = 'border-red-500'; $statusBg = 'bg-red-50 text-red-700'; }
                echo $statusColor;
            ?>">
            <div class="flex items-center gap-3 mb-3">
                <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center text-lg">📋</div>
                <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide">Application Status</h3>
            </div>
            <p class="text-2xl font-bold mb-1">
                <span class="inline-block px-3 py-1 rounded-full text-sm font-semibold <?= $statusBg ?>">
                    <?= htmlspecialchars(ucfirst($latest['status'] ?? 'Pending')) ?>
                </span>
            </p>
            <p class="text-xs text-gray-400 mt-2">
                Submitted: <?= $latest['submitted_at'] ? date('M d, Y', strtotime($latest['submitted_at'])) : 'N/A' ?>
            </p>
        </div>

        <!-- Awaiting Evaluation Card -->
        <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4 border-gray-300">
            <div class="flex items-center gap-3 mb-3">
                <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center text-lg">⏳</div>
                <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide">Recommended Scholarship</h3>
            </div>
            <p class="text-lg font-bold text-gray-400 mb-1">—</p>
            <p class="text-xs text-gray-400">Your application is awaiting admin evaluation. Scholarship matching will be available once evaluated.</p>
        </div>
    </div>

    <!-- Info Banner -->
    <div class="rounded-lg bg-blue-50 border border-blue-200 p-4 mb-6">
        <p class="text-blue-700 text-sm">
            ℹ️ <strong>What's next?</strong> Your application is being reviewed. Once the admin evaluates it, you'll see your recommended scholarship here, and the <strong>Scholarship Matcher</strong> and <strong>Scholarship Renewal</strong> features will become available.
        </p>
    </div>

    <!-- Quick Actions -->
    <div class="flex gap-3">
        <a href="student_profile.php" class="inline-block rounded-md border border-[#800000] text-[#800000] px-5 py-2.5 font-semibold no-underline hover:bg-red-50 transition">Update Profile</a>
    </div>

<?php else: ?>

    <!-- ===== EVALUATED: Full dashboard ===== -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">

        <!-- Application Status Card -->
        <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4
            <?php
                $statusColor = 'border-yellow-500';
                $statusBg = 'bg-yellow-50 text-yellow-700';
                $s = strtolower($latest['status'] ?? 'pending');
                if ($s === 'approved' || $s === 'accepted') { $statusColor = 'border-green-500'; $statusBg = 'bg-green-50 text-green-700'; }
                elseif ($s === 'rejected') { $statusColor = 'border-red-500'; $statusBg = 'bg-red-50 text-red-700'; }
                elseif ($latest['ahp_score']) { $statusColor = 'border-blue-500'; $statusBg = 'bg-blue-50 text-blue-700'; }
                echo $statusColor;
            ?>">
            <div class="flex items-center gap-3 mb-3">
                <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center text-lg">📋</div>
                <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide">Application Status</h3>
            </div>
            <p class="text-2xl font-bold mb-1">
                <span class="inline-block px-3 py-1 rounded-full text-sm font-semibold <?= $statusBg ?>">
                    <?= htmlspecialchars(ucfirst($latest['status'] ?? 'Pending')) ?>
                </span>
            </p>
            <p class="text-xs text-gray-400 mt-2">
                Submitted: <?= $latest['submitted_at'] ? date('M d, Y', strtotime($latest['submitted_at'])) : 'N/A' ?>
            </p>
        </div>

        <!-- Recommended Scholarship Card -->
        <div class="rounded-xl bg-white p-6 shadow-[0_4px_12px_rgba(0,0,0,0.06)] border-l-4 border-[#800000]">
            <div class="flex items-center gap-3 mb-3">
                <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center text-lg">🎓</div>
                <h3 class="text-sm font-semibold text-gray-500 uppercase tracking-wide">Recommended Scholarship</h3>
            </div>
            <?php if ($latest['ahp_recommended_scholarship']): ?>
                <p class="text-lg font-bold text-[#800000] mb-2"><?= htmlspecialchars($latest['ahp_recommended_scholarship']) ?></p>
                <?php if ($latest['ahp_score']): ?>
                    <?php $recPct = round($latest['ahp_score'] * 100); ?>
                    <div class="flex items-center gap-2 mb-1">
                        <div class="flex-1 bg-gray-200 rounded-full h-2">
                            <div class="h-2 rounded-full <?= $recPct >= 75 ? 'bg-green-500' : ($recPct >= 50 ? 'bg-yellow-500' : 'bg-red-500') ?>" style="width: <?= $recPct ?>%"></div>
                        </div>
                        <span class="text-sm font-bold <?= $recPct >= 75 ? 'text-green-600' : ($recPct >= 50 ? 'text-yellow-600' : 'text-red-600') ?>"><?= $recPct ?>%</span>
                    </div>
                    <p class="text-xs text-gray-400">Suitability Score · Fuzzy AHP</p>
                <?php else: ?>
                    <p class="text-xs text-gray-400">Based on Fuzzy AHP evaluation</p>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-lg font-bold text-gray-400 mb-1">—</p>
                <p class="text-xs text-gray-400">Pending evaluation</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Quick Actions -->
    <div class="flex gap-3">
        <a href="student_profile.php" class="inline-block rounded-md border border-[#800000] text-[#800000] px-5 py-2.5 font-semibold no-underline hover:bg-red-50 transition">Update Profile</a>
    </div>

<?php endif; ?>

</main>

</body>
</html>