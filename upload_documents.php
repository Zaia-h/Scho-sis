<?php
/**
 * Upload Documents Handler for Scholarship Renewal
 * Handles COR and ROG file uploads, creates renewal record,
 * and triggers Fuzzy AHP re-evaluation.
 */
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/config.php';

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: scholarship_renewal.php");
    exit();
}

csrf_check();

$student_id = $_SESSION['student_id'] ?? null;
$student_number = $_SESSION['student_number'] ?? null;
if (!$student_id) {
    header("Location: index.php");
    exit();
}

// Get the application_id and renewal details from POST
$application_id = (int)($_POST['application_id'] ?? 0);
$semester       = trim($_POST['semester'] ?? '');
$academic_year  = trim($_POST['academic_year'] ?? '');
$gwa            = floatval($_POST['gwa'] ?? 0);

// Validate application belongs to this student
if ($application_id <= 0) {
    $_SESSION['renewal_error'] = 'No valid scholarship application found for renewal.';
    header("Location: scholarship_renewal.php");
    exit();
}

$stmt = $conn->prepare("SELECT id, ahp_recommended_scholarship FROM applications WHERE id = ? AND student_id = ?");
$stmt->bind_param("ii", $application_id, $student_id);
$stmt->execute();
$app = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$app) {
    $_SESSION['renewal_error'] = 'Invalid application selected.';
    header("Location: scholarship_renewal.php");
    exit();
}

// Validate required fields
if (empty($semester) || empty($academic_year)) {
    $_SESSION['renewal_error'] = 'Please select semester and academic year.';
    header("Location: scholarship_renewal.php");
    exit();
}

// ==============================
// RENEWAL REGULATION: duplicate / attempt / cooldown checks
// ==============================
$existingRenewal = null;
$regStmt = $conn->prepare(
    "SELECT id, status, attempt_count, submitted_at
     FROM scholarship_renewals
     WHERE student_id = ? AND academic_year = ? AND semester = ?
     ORDER BY submitted_at DESC
     LIMIT 1"
);
$regStmt->bind_param("iss", $student_id, $academic_year, $semester);
$regStmt->execute();
$existingRenewal = $regStmt->get_result()->fetch_assoc();
$regStmt->close();

if ($existingRenewal) {
    $existingStatus = strtolower($existingRenewal['status']);

    // Rule 1 & 2: Block if existing record is pending or approved
    if ($existingStatus === 'pending' || $existingStatus === 'under review') {
        $_SESSION['renewal_error'] = "You already have a pending renewal for $semester $academic_year. Please wait for it to be reviewed.";
        header("Location: scholarship_renewal.php");
        exit();
    }

    if ($existingStatus === 'approved') {
        $_SESSION['renewal_error'] = "Your renewal for $semester $academic_year has already been approved.";
        header("Location: scholarship_renewal.php");
        exit();
    }

    // Rule 3: Max 3 attempts for rejected submissions
    if ($existingStatus === 'rejected') {
        $attemptCount = (int)$existingRenewal['attempt_count'];

        if ($attemptCount >= 3) {
            $_SESSION['renewal_error'] = "You have reached the maximum of 3 resubmission attempts for $semester $academic_year. Please contact the scholarship office for assistance.";
            header("Location: scholarship_renewal.php");
            exit();
        }

        // Rule 4: 24-hour cooldown after rejection
        $lastSubmitted = strtotime($existingRenewal['submitted_at']);
        $cooldownEnd   = $lastSubmitted + (24 * 60 * 60); // 24 hours

        if (time() < $cooldownEnd) {
            $remaining = $cooldownEnd - time();
            $hours   = floor($remaining / 3600);
            $minutes = floor(($remaining % 3600) / 60);
            $_SESSION['renewal_error'] = "Please wait before resubmitting. You can try again in {$hours}h {$minutes}m (24-hour cooldown after rejection).";
            header("Location: scholarship_renewal.php");
            exit();
        }
    }
}

// Validate file uploads — COR must be JPG, ROG must be PDF
$uploadDir = "uploads/renewals/";
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$max_file_size = 5 * 1024 * 1024; // 5MB

// ==============================
// STEP 1: Validate & upload COR (JPG only) and ROG (PDF only)
// ==============================
$cor_path = null;
$rog_path = null;
$errors = [];

// COR validation — JPG only
if (!isset($_FILES['cor_file']) || $_FILES['cor_file']['error'] !== UPLOAD_ERR_OK) {
    $errors[] = "Certificate of Registration (COR) is required.";
} else {
    $cor_file = $_FILES['cor_file'];
    $cor_ext = strtolower(pathinfo(basename($cor_file['name']), PATHINFO_EXTENSION));
    if (!in_array($cor_ext, ['jpg', 'jpeg', 'pdf'])) {
        $errors[] = "COR must be a JPG/JPEG or PDF file. You uploaded: " . htmlspecialchars(basename($cor_file['name']));
    } elseif ($cor_file['size'] > $max_file_size) {
        $errors[] = "COR file too large (max 5MB).";
    } else {
        $cor_filename = bin2hex(random_bytes(16)) . "." . $cor_ext;
        $cor_path = $uploadDir . $cor_filename;
        move_uploaded_file($cor_file['tmp_name'], $cor_path);
    }
}

// ROG validation — PDF only
if (!isset($_FILES['rog_file']) || $_FILES['rog_file']['error'] !== UPLOAD_ERR_OK) {
    $errors[] = "Report of Grades (ROG) is required.";
} else {
    $rog_file = $_FILES['rog_file'];
    $rog_ext = strtolower(pathinfo(basename($rog_file['name']), PATHINFO_EXTENSION));
    if ($rog_ext !== 'pdf') {
        $errors[] = "ROG must be a PDF file. You uploaded: " . htmlspecialchars(basename($rog_file['name']));
    } elseif ($rog_file['size'] > $max_file_size) {
        $errors[] = "ROG file too large (max 5MB).";
    } else {
        $rog_filename = bin2hex(random_bytes(16)) . ".pdf";
        $rog_path = $uploadDir . $rog_filename;
        move_uploaded_file($rog_file['tmp_name'], $rog_path);
    }
}

if (!empty($errors)) {
    if ($cor_path && file_exists($cor_path)) unlink($cor_path);
    if ($rog_path && file_exists($rog_path)) unlink($rog_path);
    $_SESSION['renewal_error'] = implode('<br>', $errors);
    header("Location: scholarship_renewal.php");
    exit();
}

// ==============================
// STEP 2: Run Python verification (AQRScrape.py)
// ==============================
$python_exe = "python";
$script_path = __DIR__ . DIRECTORY_SEPARATOR . "AQRScrape.py";
$verify_id = $student_number ?? (string)$student_id;
$cmd = escapeshellcmd($python_exe) . " " . escapeshellarg($script_path) . " " . escapeshellarg($cor_path) . " " . escapeshellarg($rog_path) . " " . escapeshellarg($verify_id);
$cmd .= " 2>&1";

error_log("RENEWAL PYTHON CMD: " . $cmd);
$output = shell_exec($cmd);
error_log("RENEWAL PYTHON OUTPUT: " . $output);
$verification = json_decode(trim($output), true);

// Store verification results
$v_cor_status = 'unknown';
$v_rog_status = 'unknown';
$v_verification_status = 'error';
$v_remarks = '';
$v_gwa = null;
$v_academic_year_verified = '';
$v_semester_verified = '';

if ($verification && isset($verification['verification_status'])) {
    $v_cor_status = $verification['cor_status'] ?? 'unknown';
    $v_rog_status = $verification['rog_status'] ?? 'unknown';
    $v_verification_status = $verification['verification_status'];
    $v_remarks = $verification['remarks'] ?? '';
    $v_gwa = $verification['gwa'] ?? null;
    $v_academic_year_verified = $verification['academic_year'] ?? '';
    $v_semester_verified = $verification['semester'] ?? '';

    // REJECT if verification failed
    if ($v_verification_status !== 'approved') {
        if (file_exists($cor_path)) unlink($cor_path);
        if (file_exists($rog_path)) unlink($rog_path);
        $_SESSION['renewal_error'] = "Renewal rejected: " . $v_remarks;
        header("Location: scholarship_renewal.php");
        exit();
    }

    // Use verified GWA if available
    if ($v_gwa !== null && $v_gwa > 0) {
        $gwa = (float)$v_gwa;
    }
} else {
    // Verification script failed — build detailed error
    $detail_errors = [];
    if (empty($output)) {
        $detail_errors[] = "Python verification script did not produce any output.";
    } else {
        $detail_errors[] = "Python script returned invalid response.";
        $safe_output = htmlspecialchars(substr($output, 0, 300));
        $detail_errors[] = "Script output: " . $safe_output;
    }
    if (!file_exists($script_path)) {
        $detail_errors[] = "Verification script (AQRScrape.py) not found.";
    }

    if (file_exists($cor_path)) unlink($cor_path);
    if (file_exists($rog_path)) unlink($rog_path);

    $_SESSION['renewal_error'] = "Document verification failed:<br>" . implode("<br>", $detail_errors);
    header("Location: scholarship_renewal.php");
    exit();
}

// Files verified — prepare upload data for DB
$uploadedFiles = [
    'cor_file' => [
        'file_name' => isset($_FILES['cor_file']) ? basename($_FILES['cor_file']['name']) : 'cor.jpg',
        'file_path' => $cor_path,
        'document_type' => 'COR'
    ],
    'rog_file' => [
        'file_name' => isset($_FILES['rog_file']) ? basename($_FILES['rog_file']['name']) : 'rog.pdf',
        'file_path' => $rog_path,
        'document_type' => 'ROG'
    ]
];

// ==================== CREATE / UPDATE RENEWAL RECORD ====================

$conn->begin_transaction();

try {
    if ($existingRenewal && strtolower($existingRenewal['status']) === 'rejected') {
        // Resubmission: UPDATE the existing rejected record, increment attempt_count
        $newAttempt = (int)$existingRenewal['attempt_count'] + 1;
        $stmt = $conn->prepare(
            "UPDATE scholarship_renewals
             SET application_id = ?, gwa = ?, cor_status = ?, rog_status = ?,
                 verification_status = ?, verification_remarks = ?, verified_gwa = ?,
                 attempt_count = ?, status = 'Pending', submitted_at = NOW(),
                 ahp_score = NULL, ahp_recommended_scholarship = NULL,
                 ahp_evaluated_at = NULL, reviewer_remarks = NULL, reviewed_at = NULL
             WHERE id = ?"
        );
        $stmt->bind_param("idssssdii", $application_id, $gwa, $v_cor_status, $v_rog_status, $v_verification_status, $v_remarks, $v_gwa, $newAttempt, $existingRenewal['id']);
        $stmt->execute();
        $renewal_id = $existingRenewal['id'];
        $stmt->close();

        // Delete old documents for this renewal
        $delDocs = $conn->prepare("SELECT file_path FROM renewal_documents WHERE renewal_id = ?");
        $delDocs->bind_param("i", $renewal_id);
        $delDocs->execute();
        $oldDocs = $delDocs->get_result();
        while ($oldDoc = $oldDocs->fetch_assoc()) {
            if (!empty($oldDoc['file_path']) && file_exists($oldDoc['file_path'])) {
                unlink($oldDoc['file_path']);
            }
        }
        $delDocs->close();
        $delStmt = $conn->prepare("DELETE FROM renewal_documents WHERE renewal_id = ?");
        $delStmt->bind_param("i", $renewal_id);
        $delStmt->execute();
        $delStmt->close();
    } else {
        // First submission: INSERT new record
        $stmt = $conn->prepare("INSERT INTO scholarship_renewals (student_id, application_id, semester, academic_year, gwa, cor_status, rog_status, verification_status, verification_remarks, verified_gwa, attempt_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'Pending')");
        $stmt->bind_param("iissdssssd", $student_id, $application_id, $semester, $academic_year, $gwa, $v_cor_status, $v_rog_status, $v_verification_status, $v_remarks, $v_gwa);
        $stmt->execute();
        $renewal_id = $conn->insert_id;
        $stmt->close();
    }

    // Insert uploaded documents
    foreach ($uploadedFiles as $fileData) {
        $stmt = $conn->prepare("INSERT INTO renewal_documents (renewal_id, document_type, file_name, file_path) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("isss", $renewal_id, $fileData['document_type'], $fileData['file_name'], $fileData['file_path']);
        $stmt->execute();
        $stmt->close();
    }

    // Add GWA to academic records if provided
    if ($gwa > 0 && $gwa <= 5.0) {
        // Check if record already exists
        $chk = $conn->prepare("SELECT id FROM academic_records WHERE student_id = ? AND academic_year = ? AND semester = ?");
        $chk->bind_param("iss", $student_id, $academic_year, $semester);
        $chk->execute();
        if ($chk->get_result()->num_rows === 0) {
            $ar = $conn->prepare("INSERT INTO academic_records (student_id, academic_year, semester, gwa, units, remarks) VALUES (?, ?, ?, ?, 0, 'Added via renewal submission')");
            $ar->bind_param("issd", $student_id, $academic_year, $semester, $gwa);
            $ar->execute();
            $ar->close();
        }
        $chk->close();
    }

    // Add scholarship status history entry
    $scholarshipName = $app['ahp_recommended_scholarship'] ?? 'Scholarship';
    $stmt = $conn->prepare("INSERT INTO scholarship_status_history (student_id, application_id, scholarship_name, status, remarks) VALUES (?, ?, ?, 'Pending', ?)");
    $historyRemarks = "Renewal submitted for $semester $academic_year";
    $stmt->bind_param("iiss", $student_id, $application_id, $scholarshipName, $historyRemarks);
    $stmt->execute();
    $stmt->close();

    $conn->commit();

    // ==================== TRIGGER FUZZY AHP RE-EVALUATION ====================
    // Fire-and-forget HTTP call to Flask API
    try {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode([
                    'renewal_id' => $renewal_id,
                    'application_id' => $application_id,
                    'student_id' => $student_id,
                    'gwa' => $gwa,
                    'type' => 'renewal'
                ]),
                'timeout' => 5
            ]
        ]);

        // Try to call the Flask API for re-evaluation
        $apiUrl = "http://127.0.0.1:5000/api/evaluate/$application_id";
        @file_get_contents($apiUrl, false, $ctx);

        // Update renewal with AHP results if available
        $stmt = $conn->prepare("SELECT ahp_score, ahp_recommended_scholarship FROM applications WHERE id = ?");
        $stmt->bind_param("i", $application_id);
        $stmt->execute();
        $ahpResult = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($ahpResult && $ahpResult['ahp_score']) {
            $stmt = $conn->prepare("UPDATE scholarship_renewals SET ahp_score = ?, ahp_recommended_scholarship = ?, ahp_evaluated_at = NOW(), status = 'Under Review' WHERE id = ?");
            $stmt->bind_param("dsi", $ahpResult['ahp_score'], $ahpResult['ahp_recommended_scholarship'], $renewal_id);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Exception $e) {
        // AHP evaluation is non-blocking; log silently
        error_log("Fuzzy AHP re-evaluation failed for renewal #$renewal_id: " . $e->getMessage());
    }

    $_SESSION['renewal_success'] = 'Renewal documents submitted successfully! Your application is now under review.';

    // Queue renewal status email notification (async)
    try {
        require_once __DIR__ . '/includes/email_queue.php';
        queueRenewalStatus(
            $conn,
            $renewal_id,
            $student_id,
            'Pending',
            "Renewal submitted for $semester $academic_year. Documents are being reviewed."
        );
    } catch (Exception $emailEx) {
        error_log("Email queue (Renewal) failed for renewal #$renewal_id: " . $emailEx->getMessage());
    }

} catch (Exception $e) {
    $conn->rollback();
    // Clean up uploaded files on failure
    foreach ($uploadedFiles as $fileData) {
        if (file_exists($fileData['file_path'])) {
            unlink($fileData['file_path']);
        }
    }
    $_SESSION['renewal_error'] = 'Failed to submit renewal: ' . $e->getMessage();
}

header("Location: scholarship_renewal.php");
exit();
