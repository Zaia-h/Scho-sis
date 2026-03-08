<?php
session_start();
require_once "config.php";
require_once __DIR__ . '/includes/csrf_helper.php';

// CSRF validation
csrf_check();

// Check login
if (!isset($_SESSION['student_id']) || !isset($_SESSION['student_number'])) {
    die("Student not logged in.");
}

// Check if form submitted
if (!isset($_POST['submit_application'])) {
    die("Invalid request.");
}

$student_id = (int) $_SESSION['student_id'];
$student_number = $_SESSION['student_number'];

// ==================== PREVENT DUPLICATE APPLICATION ====================
$dupCheck = $conn->prepare("SELECT COUNT(*) as cnt FROM applicants_information WHERE student_id = ?");
$dupCheck->bind_param("i", $student_id);
$dupCheck->execute();
$dupResult = $dupCheck->get_result()->fetch_assoc();
$dupCheck->close();
if ((int)$dupResult['cnt'] > 0) {
    $_SESSION['form_error'] = 'You have already submitted an application. Only one application is allowed.';
    header("Location: application_form.php");
    exit();
}

// ==============================
// 0) VALIDATE COR & ROG DOCUMENTS BEFORE ACCEPTING SUBMISSION
// ==============================
$upload_dir = "uploads/";
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// Upload COR and ROG to temporary paths so the Python verifier can read them
$cor_path = null;
$rog_path = null;

if (isset($_FILES['cor']) && $_FILES['cor']['error'] === 0) {
    $ext = strtolower(pathinfo($_FILES['cor']['name'], PATHINFO_EXTENSION));
    if ($ext === 'jpg' || $ext === 'jpeg' || $ext === 'pdf') {
        $cor_filename = bin2hex(random_bytes(16)) . "." . $ext;
        $cor_path = $upload_dir . $cor_filename;
        move_uploaded_file($_FILES['cor']['tmp_name'], $cor_path);
    }
}
if (isset($_FILES['rog']) && $_FILES['rog']['error'] === 0) {
    $ext = strtolower(pathinfo($_FILES['rog']['name'], PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        $rog_filename = bin2hex(random_bytes(16)) . ".pdf";
        $rog_path = $upload_dir . $rog_filename;
        move_uploaded_file($_FILES['rog']['tmp_name'], $rog_path);
    }
}

// Both files are required for verification
if (!$cor_path || !$rog_path) {
    // Clean up any file that was moved
    if ($cor_path && file_exists($cor_path)) unlink($cor_path);
    if ($rog_path && file_exists($rog_path)) unlink($rog_path);
    $_SESSION['submit_error'] = "COR (JPG/PDF) and ROG (PDF) files are required. Please upload the correct file formats.";
    header("Location: upload_requirements.php?error=" . urlencode("COR (JPG/PDF) and ROG (PDF) files are required. Please upload the correct file formats."));
    exit();
}

// Call the Python verification script
$python_exe = "python";  // Change to full path if needed, e.g. "C:\\Python312\\python.exe"
$script_path = __DIR__ . DIRECTORY_SEPARATOR . "AQRScrape.py";
$cmd = escapeshellcmd($python_exe) . " " . escapeshellarg($script_path) . " " . escapeshellarg($cor_path) . " " . escapeshellarg($rog_path) . " " . escapeshellarg($student_number);
$cmd .= " 2>&1";

error_log("PYTHON CMD: " . $cmd);
$output = shell_exec($cmd);
error_log("PYTHON OUTPUT: " . $output);
$verification = json_decode(trim($output), true);

// If the script failed to return valid JSON
if (!$verification || !isset($verification['verification_status'])) {
    if ($cor_path && file_exists($cor_path)) unlink($cor_path);
    if ($rog_path && file_exists($rog_path)) unlink($rog_path);

    // Build a detailed error message showing what went wrong
    $detail_errors = [];
    if (empty($output)) {
        $detail_errors[] = "Python script did not produce any output. Please check that Python is installed and the AQRScrape.py script exists.";
    } else {
        $detail_errors[] = "Python script returned invalid response.";
        // Show the raw output for debugging (sanitize it)
        $safe_output = htmlspecialchars(substr($output, 0, 300));
        $detail_errors[] = "Script output: " . $safe_output;
    }
    if (!file_exists($script_path)) {
        $detail_errors[] = "Verification script (AQRScrape.py) not found at expected path.";
    }
    // Check Python availability
    $python_check = shell_exec($python_exe . " --version 2>&1");
    if (empty($python_check)) {
        $detail_errors[] = "Python executable not found. Please verify Python is installed and accessible.";
    }

    $error_msg = "Document verification failed:\n" . implode("\n", $detail_errors);
    $_SESSION['submit_error'] = $error_msg;
    header("Location: upload_requirements.php?error=" . urlencode($error_msg));
    exit();
}

// REJECT the submission if verification did not pass
if ($verification['verification_status'] !== 'approved') {
    // Delete the uploaded files — they are invalid
    if (file_exists($cor_path)) unlink($cor_path);
    if (file_exists($rog_path)) unlink($rog_path);

    $reason = $verification['remarks'] ?? 'Documents did not pass verification.';
    $_SESSION['submit_error'] = "Application rejected: " . $reason;
    header("Location: upload_requirements.php?error=" . urlencode("Application rejected: " . $reason));
    exit();
}

// === Documents are VALID — proceed with the application ===
// Store verification results for later DB insert
$v_gwa              = $verification['gwa'] ?? null;
$v_academic_year    = $verification['academic_year'] ?? '';
$v_semester         = $verification['semester'] ?? '';
$v_cor_status       = $verification['cor_status'] ?? 'valid';
$v_rog_status       = $verification['rog_status'] ?? 'valid';
$v_verification_status = $verification['verification_status'];
$v_remarks          = $verification['remarks'] ?? 'PASSED';

// ==============================
// 1) Read main application fields from SESSION (saved by preview_profile.php)
//    Read upload-specific fields (GWA, files) from POST
// ==============================
$f = $_SESSION['form_data'] ?? [];

// --- Student type checkbox mapping ---
// Form sends student_type[] = ['Indigent', 'Indigenous', 'Solo Parent', 'PWD']
$student_types          = (array)($f['student_type'] ?? []);
$is_indigent            = in_array('Indigent',    $student_types) ? 1 : 0;
$is_indigenous_group    = in_array('Indigenous',  $student_types) ? 1 : 0;
$is_solo_parent_dependent = in_array('Solo Parent', $student_types) ? 1 : 0;
$is_pwd                 = in_array('PWD',         $student_types) ? 1 : 0;

// --- Section I: Personal Information ---
$surname         = $f['surname'] ?? '';
$firstname       = $f['firstname'] ?? '';
$middlename      = $f['middlename'] ?? '';
$citizenship     = $f['citizenship'] ?? '';
$sex             = $f['sex'] ?? '';
$birthdate       = !empty($f['birthdate']) ? $f['birthdate'] : null;
$religion        = $f['religion'] ?? '';
$ms_email        = $f['ms_email'] ?? '';
$personal_email  = $f['personal_email'] ?? '';
$government_id   = $f['id_no'] ?? '';              // form: id_no → DB: government_id
$contact_no      = $f['contact_no'] ?? '';
$home_address    = $f['home_address'] ?? '';
$present_address = $f['present_address'] ?? '';
$zip_code        = $f['zip_code'] ?? '';
$college         = $f['college'] ?? '';
$course          = $f['course'] ?? '';

// GWA: use verified value extracted from ROG
$gwa = ($v_gwa !== null && $v_gwa > 0) ? (float) $v_gwa : null;

// --- Section II: Family Background ---
$father_surname         = $f['father_surname'] ?? '';
$father_firstname       = $f['father_firstname'] ?? '';
$father_middlename      = $f['father_middlename'] ?? '';
$father_age             = !empty($f['father_age']) ? (int)$f['father_age'] : null;
$father_contact         = $f['father_contact'] ?? '';
$father_occupation      = $f['father_occupation'] ?? '';
$father_monthly_income  = !empty($f['father_income']) ? (float)$f['father_income'] : null;  // form: father_income → DB: father_monthly_income

$mother_surname         = $f['mother_surname'] ?? '';
$mother_firstname       = $f['mother_firstname'] ?? '';
$mother_middlename      = $f['mother_middlename'] ?? '';
$mother_age             = !empty($f['mother_age']) ? (int)$f['mother_age'] : null;
$mother_contact         = $f['mother_contact'] ?? '';
$mother_occupation      = $f['mother_occupation'] ?? '';
$mother_monthly_income  = !empty($f['mother_income']) ? (float)$f['mother_income'] : null;  // form: mother_income → DB: mother_monthly_income

$living_with_family     = $f['living_family'] ?? 'Yes';    // form: living_family → DB: living_with_family
$guardian_name          = $f['guardian_name'] ?? '';
$guardian_contact       = $f['guardian_contact'] ?? '';
$no_of_children_family  = !empty($f['no_children']) ? (int)$f['no_children'] : null;  // form: no_children → DB: no_of_children_family

// --- Section III: Educational Background ---
$elem_school_name    = $f['elementary_name'] ?? '';       // form: elementary_name → DB: elem_school_name
$elem_school_address = $f['elementary_address'] ?? '';     // form: elementary_address → DB: elem_school_address
$jhs_school_name     = $f['junior_name'] ?? '';           // form: junior_name → DB: jhs_school_name
$jhs_school_address  = $f['junior_address'] ?? '';         // form: junior_address → DB: jhs_school_address
$shs_school_name     = $f['senior_name'] ?? '';           // form: senior_name → DB: shs_school_name
$shs_school_address  = $f['senior_address'] ?? '';         // form: senior_address → DB: shs_school_address
$shs_strand          = $f['strand'] ?? '';                 // form: strand → DB: shs_strand
$shs_average         = $f['average'] ?? '';                // form: average → DB: shs_average
$shs_year_graduated  = $f['year_graduate'] ?? '';           // form: year_graduate → DB: shs_year_graduated
$shs_achievements    = $f['awards'] ?? '';                 // form: awards → DB: shs_achievements

// --- Section IV: Health Data ---
$height_cm           = !empty($f['height']) ? (float)$f['height'] : null;   // form: height → DB: height_cm
$weight_kg           = !empty($f['weight']) ? (float)$f['weight'] : null;   // form: weight → DB: weight_kg
$blood_type          = $f['blood_type'] ?? '';
$early_diseases      = $f['diseases'] ?? '';               // form: diseases → DB: early_diseases
$serious_accident    = $f['accidents'] ?? '';               // form: accidents → DB: serious_accident
$physical_handicaps  = $f['handicaps'] ?? '';               // form: handicaps → DB: physical_handicaps
$current_illness     = $f['illness'] ?? '';                 // form: illness → DB: current_illness

// --- Section V: Married Student Information ---
$spouse_surname      = $f['spouse_surname'] ?? '';
$spouse_firstname    = $f['spouse_firstname'] ?? '';
$spouse_middlename   = $f['spouse_middlename'] ?? '';
$spouse_address      = $f['spouse_address'] ?? '';
$spouse_occupation   = $f['spouse_occupation'] ?? '';
$children_boys       = !empty($f['no_boys']) ? (int)$f['no_boys'] : null;     // form: no_boys → DB: children_boys
$children_girls      = !empty($f['no_girls']) ? (int)$f['no_girls'] : null;   // form: no_girls → DB: children_girls
$eldest_child_age    = !empty($f['eldest']) ? (int)$f['eldest'] : null;       // form: eldest → DB: eldest_child_age
$means_of_support    = $f['means_support'] ?? '';           // form: means_support → DB: means_of_support
$years_married       = !empty($f['years_married']) ? (int)$f['years_married'] : null;

// ==============================
// 2) Insert ALL columns into applications
// ==============================
$sql = "
INSERT INTO applications (
    student_id, student_number,
    is_indigent, is_indigenous_group, is_solo_parent_dependent, is_pwd,
    surname, firstname, middlename,
    citizenship, sex, birthdate, religion,
    ms_email, personal_email,
    government_id, contact_no,
    home_address, present_address, zip_code,
    college, course, gwa,
    father_surname, father_firstname, father_middlename,
    father_age, father_contact, father_occupation, father_monthly_income,
    mother_surname, mother_firstname, mother_middlename,
    mother_age, mother_contact, mother_occupation, mother_monthly_income,
    living_with_family, guardian_name, guardian_contact, no_of_children_family,
    elem_school_name, elem_school_address,
    jhs_school_name, jhs_school_address,
    shs_school_name, shs_school_address,
    shs_strand, shs_average, shs_year_graduated, shs_achievements,
    height_cm, weight_kg, blood_type,
    early_diseases, serious_accident, physical_handicaps, current_illness,
    spouse_surname, spouse_firstname, spouse_middlename,
    spouse_address, spouse_occupation,
    children_boys, children_girls, eldest_child_age,
    means_of_support, years_married,
    status
) VALUES (
    ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?,
    ?, ?,
    ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?,
    ?, ?,
    ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?,
    ?, ?, ?,
    ?, ?,
    'Pending'
)
";

$stmt = $conn->prepare($sql);


//if (!$stmt) {
//    die("Prepare failed: " . $conn->error);
//}

// Type string for 68 bind parameters:
// i  = integer, s = string, d = double
// student_id(i), student_number(s),
// is_indigent(i), is_indigenous_group(i), is_solo_parent_dependent(i), is_pwd(i),
// surname(s)..zip_code(s) = 14x s,
// college(s), course(s), gwa(d),
// father name x3 (s), father_age(i), father_contact(s), father_occupation(s), father_monthly_income(d),
// mother name x3 (s), mother_age(i), mother_contact(s), mother_occupation(s), mother_monthly_income(d),
// living_with_family(s), guardian_name(s), guardian_contact(s), no_of_children_family(i),
// education x10 (s),
// height(d), weight(d), blood_type(s),
// health x4 (s),
// spouse x5 (s),
// children_boys(i), children_girls(i), eldest_child_age(i),
// means_of_support(s), years_married(i)

$stmt->bind_param(
    "isiiii" .
    "ssssssssssssssss" .
    "d" .
    "sssissd" .
    "sssissd" .
    "sssi" .
    "ssssssssss" .
    "dd" .
    "ssssssssss" .
    "iii" .
    "si",
    $student_id, $student_number,
    $is_indigent, $is_indigenous_group, $is_solo_parent_dependent, $is_pwd,
    $surname, $firstname, $middlename,
    $citizenship, $sex, $birthdate, $religion,
    $ms_email, $personal_email,
    $government_id, $contact_no,
    $home_address, $present_address, $zip_code,
    $college, $course, $gwa,
    $father_surname, $father_firstname, $father_middlename,
    $father_age, $father_contact, $father_occupation, $father_monthly_income,
    $mother_surname, $mother_firstname, $mother_middlename,
    $mother_age, $mother_contact, $mother_occupation, $mother_monthly_income,
    $living_with_family, $guardian_name, $guardian_contact, $no_of_children_family,
    $elem_school_name, $elem_school_address,
    $jhs_school_name, $jhs_school_address,
    $shs_school_name, $shs_school_address,
    $shs_strand, $shs_average, $shs_year_graduated, $shs_achievements,
    $height_cm, $weight_kg, $blood_type,
    $early_diseases, $serious_accident, $physical_handicaps, $current_illness,
    $spouse_surname, $spouse_firstname, $spouse_middlename,
    $spouse_address, $spouse_occupation,
    $children_boys, $children_girls, $eldest_child_age,
    $means_of_support, $years_married
);

if (!$stmt->execute()) {
    die("Error saving application: " . $stmt->error);
}




// Get application id
$application_id = $conn->insert_id;

// ==============================
// 2a) Also save to applicants_information table
// ==============================
// Get photo_path from student_profiles
$photo_path_ai = null;
$photoStmt = $conn->prepare("SELECT photo_path FROM student_profiles WHERE user_id = ?");
if ($photoStmt) {
    $photoStmt->bind_param("i", $student_id);
    $photoStmt->execute();
    $photoRow = $photoStmt->get_result()->fetch_assoc();
    if ($photoRow) {
        $photo_path_ai = $photoRow['photo_path'];
    }
    $photoStmt->close();
}

$aiSql = "
INSERT INTO applicants_information (
    student_id, student_number, application_id,
    is_indigent, is_indigenous_group, is_solo_parent_dependent, is_pwd,
    surname, firstname, middlename,
    citizenship, sex, date_of_birth, religion,
    microsoft_email, personal_email,
    government_id, contact_number,
    home_address, present_address, zip_code,
    college, course, gwa, photo_path,
    cor_file, rog_file,
    academic_year, semester,
    cor_status, rog_status, verification_status, remarks, verified_at,
    father_surname, father_firstname, father_middlename,
    father_age, father_contact, father_occupation, father_monthly_income,
    mother_surname, mother_firstname, mother_middlename,
    mother_age, mother_contact, mother_occupation, mother_monthly_income,
    living_with_family, guardian_name, guardian_contact, no_of_children_family,
    elem_school_name, elem_school_address,
    jhs_school_name, jhs_school_address,
    shs_school_name, shs_school_address,
    shs_strand, shs_average, shs_year_graduated, shs_achievements,
    height_cm, weight_kg, blood_type,
    early_diseases, serious_accident, physical_handicaps, current_illness,
    spouse_surname, spouse_firstname, spouse_middlename,
    spouse_address, spouse_occupation,
    children_boys, children_girls, eldest_child_age,
    means_of_support, years_married,
    status
) VALUES (
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?,
    ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?,
    ?, ?,
    ?, ?, ?, ?, NOW(),
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?,
    ?, ?,
    ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?, ?, ?,
    ?, ?, ?,
    ?, ?,
    ?, ?, ?,
    ?, ?,
    'Pending'
)
";

$aiStmt = $conn->prepare($aiSql);
if ($aiStmt) {
    $aiStmt->bind_param(
        "isiiiii" .
        "sss" .
        "ssss" .
        "ss" .
        "ss" .
        "sss" .
        "ssds" .
        "ss" .
        "ss" .
        "ssss" .
        "sss" .
        "issd" .
        "sss" .
        "issd" .
        "sssi" .
        "ss" .
        "ss" .
        "ss" .
        "ssss" .
        "dds" .
        "ssss" .
        "sss" .
        "ss" .
        "iii" .
        "si",
        $student_id, $student_number, $application_id,
        $is_indigent, $is_indigenous_group, $is_solo_parent_dependent, $is_pwd,
        $surname, $firstname, $middlename,
        $citizenship, $sex, $birthdate, $religion,
        $microsoft_email, $personal_email,
        $government_id, $contact_number,
        $home_address, $present_address, $zip_code,
        $college, $course, $gwa, $photo_path_ai,
        $cor_path, $rog_path,
        $v_academic_year, $v_semester,
        $v_cor_status, $v_rog_status, $v_verification_status, $v_remarks,
        $father_surname, $father_firstname, $father_middlename,
        $father_age, $father_contact, $father_occupation, $father_monthly_income,
        $mother_surname, $mother_firstname, $mother_middlename,
        $mother_age, $mother_contact, $mother_occupation, $mother_monthly_income,
        $living_with_family, $guardian_name, $guardian_contact, $no_of_children_family,
        $elem_school_name, $elem_school_address,
        $jhs_school_name, $jhs_school_address,
        $shs_school_name, $shs_school_address,
        $shs_strand, $shs_average, $shs_year_graduated, $shs_achievements,
        $height_cm, $weight_kg, $blood_type,
        $early_diseases, $serious_accident, $physical_handicaps, $current_illness,
        $spouse_surname, $spouse_firstname, $spouse_middlename,
        $spouse_address, $spouse_occupation,
        $children_boys, $children_girls, $eldest_child_age,
        $means_of_support, $years_married
    );
    $aiStmt->execute();
    $aiStmt->close();

    // Update gwa_in_rog with the Python-extracted GWA when both COR and ROG are valid
    if ($v_cor_status === 'valid' && $v_rog_status === 'valid' && $v_gwa !== null && $v_gwa > 0) {
        $gwaRogStmt = $conn->prepare("UPDATE applicants_information SET gwa_in_rog = ? WHERE student_id = ? AND application_id = ?");
        $gwaRogStr = (string)$v_gwa;
        $gwaRogStmt->bind_param("sii", $gwaRogStr, $student_id, $application_id);
        $gwaRogStmt->execute();
        $gwaRogStmt->close();
    }
}



// ==============================
// 2b) Insert siblings into application_siblings
// ==============================
$siblings = $f['siblings'] ?? [];
if (is_array($siblings)) {
    $sibStmt = $conn->prepare("
        INSERT INTO application_siblings (application_id, sibling_name, sibling_age, sibling_occupation)
        VALUES (?, ?, ?, ?)
    ");
    if ($sibStmt) {
        foreach ($siblings as $sib) {
            $sibName = trim($sib['name'] ?? '');
            if ($sibName === '') continue;  // skip empty rows
            $sibAge  = !empty($sib['age']) ? (int)$sib['age'] : null;
            $sibOcc  = $sib['occupation'] ?? '';
            $sibStmt->bind_param("isis", $application_id, $sibName, $sibAge, $sibOcc);
            $sibStmt->execute();
        }
        $sibStmt->close();
    }
}

// ==============================
// 3) Upload documents & save to DB
// ==============================
$upload_dir = "uploads/";

// Allowed file types for security
$allowed_extensions = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'doc', 'docx'];
$allowed_mimes = [
    'application/pdf',
    'image/jpeg', 'image/png', 'image/gif',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
];
$max_file_size = 5 * 1024 * 1024; // 5MB

// create folder if missing
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// Helper function with file validation
function uploadDocument($conn, $application_id, $document_type, $fileKey, $title = null, $description = null) {
    global $upload_dir, $allowed_extensions, $allowed_mimes, $max_file_size;

    if (!isset($_FILES[$fileKey]) || $_FILES[$fileKey]['error'] != 0) {
        return;
    }

    $originalName = basename($_FILES[$fileKey]['name']);
    $tmpName = $_FILES[$fileKey]['tmp_name'];
    $fileSize = $_FILES[$fileKey]['size'];

    // Validate file size
    if ($fileSize > $max_file_size) {
        return;
    }

    // Validate extension
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_extensions)) {
        return;
    }

    // Validate MIME type
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($tmpName);
    if (!in_array($mimeType, $allowed_mimes)) {
        return;
    }

    // Generate safe filename
    $newFileName = bin2hex(random_bytes(16)) . "." . $ext;
    $targetPath = $upload_dir . $newFileName;

    if (move_uploaded_file($tmpName, $targetPath)) {
        $stmt = $conn->prepare("
            INSERT INTO application_documents
            (application_id, document_type, title, description, file_name, file_path)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        if ($stmt) {
            $stmt->bind_param("isssss", $application_id, $document_type, $title, $description, $originalName, $targetPath);
            $stmt->execute();
        }
    }
}

// REQUIRED DOCUMENTS (file input names from upload_requirements.php)
// COR and ROG were already uploaded and verified in Step 0 — insert their DB records directly
$cor_original_name = isset($_FILES['cor']) ? basename($_FILES['cor']['name']) : 'cor.pdf';
$rog_original_name = isset($_FILES['rog']) ? basename($_FILES['rog']['name']) : 'rog.pdf';

$corDocStmt = $conn->prepare("
    INSERT INTO application_documents
    (application_id, document_type, title, description, file_name, file_path)
    VALUES (?, 'COR', NULL, NULL, ?, ?)
");
if ($corDocStmt) {
    $corDocStmt->bind_param("iss", $application_id, $cor_original_name, $cor_path);
    $corDocStmt->execute();
    $corDocStmt->close();
}

$rogDocStmt = $conn->prepare("
    INSERT INTO application_documents
    (application_id, document_type, title, description, file_name, file_path)
    VALUES (?, 'ROG', NULL, NULL, ?, ?)
");
if ($rogDocStmt) {
    $rogDocStmt->bind_param("iss", $application_id, $rog_original_name, $rog_path);
    $rogDocStmt->execute();
    $rogDocStmt->close();
}

uploadDocument($conn, $application_id, "Certificate of Indigency", "indigency");

// PWD DOCUMENTS
uploadDocument($conn, $application_id, "PWD Medical Certificate", "pwd_medical");
uploadDocument($conn, $application_id, "PWD ID", "pwd_id");

// OPTIONAL DOCUMENTS
uploadDocument($conn, $application_id, "Extracurricular Certificates", "extra_file", null, $_POST['extra_desc'] ?? null);
uploadDocument($conn, $application_id, "Indigenous Group Proof", "ip_file");

// ADDITIONAL DOCUMENTS (array uploads)
if (isset($_FILES['doc_file'])) {
    $titles = $_POST['doc_title'] ?? [];
    $descs  = $_POST['doc_desc'] ?? [];
    $count  = count($_FILES['doc_file']['name']);
    for ($i = 0; $i < $count; $i++) {
        if ($_FILES['doc_file']['error'][$i] != 0) continue;

        $originalName = basename($_FILES['doc_file']['name'][$i]);
        $tmpName      = $_FILES['doc_file']['tmp_name'][$i];
        $fileSize     = $_FILES['doc_file']['size'][$i];

        // Validate file size
        if ($fileSize > $max_file_size) continue;

        // Validate extension
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_extensions)) continue;

        // Validate MIME type
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpName);
        if (!in_array($mimeType, $allowed_mimes)) continue;

        // Generate safe filename
        $newFileName = bin2hex(random_bytes(16)) . "." . $ext;
        $targetPath  = $upload_dir . $newFileName;

        if (move_uploaded_file($tmpName, $targetPath)) {
            $docTitle = $titles[$i] ?? null;
            $docDesc  = $descs[$i] ?? null;
            $docType  = "Additional Supporting Document";
            $stmtDoc  = $conn->prepare("
                INSERT INTO application_documents
                (application_id, document_type, title, description, file_name, file_path)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            if ($stmtDoc) {
                $stmtDoc->bind_param("isssss", $application_id, $docType, $docTitle, $docDesc, $originalName, $targetPath);
                $stmtDoc->execute();
            }
        }
    }
}

// ==============================
// 4) AHP evaluation is deferred:
//    It runs only after admin submits Criteria Evaluation.
// ==============================

// ==============================
// 5) Queue "Under Review" email notification (async)
// ==============================
try {
    require_once __DIR__ . '/includes/email_queue.php';
    queueApplicationUnderReview($conn, $application_id);
} catch (Exception $emailEx) {
    error_log("Email queue (Under Review) failed for app #$application_id: " . $emailEx->getMessage());
}

// ==============================
// 6) Clean up session form data and redirect
// ==============================
unset($_SESSION['form_data']);
header("Location: scholarship_matcher.php");
exit();
?>
