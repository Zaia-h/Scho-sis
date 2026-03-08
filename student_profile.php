<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/config.php';
$activePage = 'profile';

$student_id = $_SESSION['student_id'] ?? null;
if (!$student_id) {
    header("Location: index.php");
    exit();
}

$message = '';
$messageType = '';

// ==================== SAVE PROFILE (POST) ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // Collect form data
    $surname         = trim($_POST['surname'] ?? '');
    $firstname       = trim($_POST['firstname'] ?? '');
    $middlename      = trim($_POST['middlename'] ?? '');
    $citizenship     = trim($_POST['citizenship'] ?? '');
    $sex             = trim($_POST['sex'] ?? '');
    $date_of_birth   = trim($_POST['date_of_birth'] ?? '');
    $religion        = trim($_POST['religion'] ?? '');
    $microsoft_email = trim($_POST['microsoft_email'] ?? '');
    $personal_email  = trim($_POST['personal_email'] ?? '');
    $contact_number  = trim($_POST['contact_number'] ?? '');
    $home_address    = trim($_POST['home_address'] ?? '');
    $present_address = trim($_POST['present_address'] ?? '');
    $zip_code        = trim($_POST['zip_code'] ?? '');
    $student_number  = trim($_POST['student_number'] ?? '');
    $college         = trim($_POST['college'] ?? '');
    $course          = trim($_POST['course'] ?? '');
    $gwa_val         = floatval($_POST['gwa'] ?? 0);
    $gwa             = $gwa_val > 0 ? $gwa_val : null;

    // Handle photo upload
    $photo_path = null;
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK && $_FILES['photo']['tmp_name']) {
        $photoDir = "uploads/photos/";
        if (!is_dir($photoDir)) {
            mkdir($photoDir, 0755, true);
        }

        $originalName = basename($_FILES['photo']['name']);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed_ext = ['jpg', 'jpeg', 'png', 'gif'];
        $allowed_mimes = ['image/jpeg', 'image/png', 'image/gif'];

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($_FILES['photo']['tmp_name']);

        if (in_array($ext, $allowed_ext) && in_array($mimeType, $allowed_mimes)) {
            if ($_FILES['photo']['size'] <= 2 * 1024 * 1024) { // 2MB max for photos
                $safePhotoName = bin2hex(random_bytes(16)) . "." . $ext;
                $photo_path = $photoDir . $safePhotoName;
                move_uploaded_file($_FILES['photo']['tmp_name'], $photo_path);
            } else {
                $message = 'Photo file too large (max 2MB).';
                $messageType = 'error';
            }
        } else {
            $message = 'Invalid photo format. Use JPG, PNG, or GIF.';
            $messageType = 'error';
        }
    }

    // Convert date
    $dob = !empty($date_of_birth) ? $date_of_birth : null;

    if ($messageType !== 'error') {
        // Check if profile exists
        $chk = $conn->prepare("SELECT id, photo_path FROM student_profiles WHERE user_id = ?");
        $chk->bind_param("i", $student_id);
        $chk->execute();
        $existing = $chk->get_result()->fetch_assoc();
        $chk->close();

        if ($existing) {
            // UPDATE existing profile
            // If no new photo uploaded, keep the old one
            if (!$photo_path) {
                $photo_path = $existing['photo_path'];
            } else {
                // Delete old photo file if it exists
                if ($existing['photo_path'] && file_exists($existing['photo_path'])) {
                    unlink($existing['photo_path']);
                }
            }

            $stmt = $conn->prepare("UPDATE student_profiles SET student_number=?, surname=?, firstname=?, middlename=?, citizenship=?, sex=?, date_of_birth=?, religion=?, microsoft_email=?, personal_email=?, contact_number=?, home_address=?, present_address=?, zip_code=?, college=?, course=?, gwa=?, photo_path=? WHERE user_id=?");
            $stmt->bind_param("ssssssssssssssssdsi",
                $student_number, $surname, $firstname, $middlename, $citizenship,
                $sex, $dob, $religion, $microsoft_email, $personal_email,
                $contact_number, $home_address, $present_address, $zip_code,
                $college, $course, $gwa, $photo_path, $student_id
            );
        } else {
            // INSERT new profile
            $stmt = $conn->prepare("INSERT INTO student_profiles (user_id, student_number, surname, firstname, middlename, citizenship, sex, date_of_birth, religion, microsoft_email, personal_email, contact_number, home_address, present_address, zip_code, college, course, gwa, photo_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("issssssssssssssssds",
                $student_id, $student_number, $surname, $firstname, $middlename,
                $citizenship, $sex, $dob, $religion, $microsoft_email,
                $personal_email, $contact_number, $home_address, $present_address,
                $zip_code, $college, $course, $gwa, $photo_path
            );
        }

        if ($stmt->execute()) {
            $message = 'Profile saved successfully!';
            $messageType = 'success';

            // Also update session for immediate display
            $_SESSION['profile'] = $_POST;
        } else {
            $message = 'Failed to save profile: ' . $conn->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}

// ==================== LOAD PROFILE FROM DATABASE ====================
$profile = [];
$photo_url = null;

$stmt = $conn->prepare("SELECT * FROM student_profiles WHERE user_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$dbProfile = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($dbProfile) {
    $profile = $dbProfile;
    if ($dbProfile['photo_path'] && file_exists($dbProfile['photo_path'])) {
        $photo_url = $dbProfile['photo_path'];
    }
} else {
    // Fallback to session data if no DB record yet
    $profile = $_SESSION['profile'] ?? [];
}

// Edit mode
$editMode = isset($_GET['edit']) || empty($dbProfile);
$readonly = $editMode ? '' : 'readonly';
$disabled = $editMode ? '' : 'disabled';

// Helper function for field values
function pval($profile, $key, $default = '') {
    return htmlspecialchars($profile[$key] ?? $default);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Student Profile</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-gray-900">

<!-- SIDEBAR -->
<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<main class="ml-[260px] p-8 box-border">
<h2 class="m-0 mb-2 text-[22px] font-semibold">My Profile</h2>
<p class="mb-6 text-sm text-gray-500">
    <?php if ($editMode): ?>
        Fill in your details and click Save Profile.
    <?php else: ?>
        <a href="?edit=1" class="text-[#800000] font-semibold hover:underline">Click here to edit</a>
    <?php endif; ?>
</p>

<!-- Flash Message -->
<?php if ($message): ?>
<div class="mb-6 rounded-lg px-4 py-3 text-sm font-medium <?= $messageType === 'success' ? 'bg-green-100 text-green-700 border border-green-300' : 'bg-red-100 text-red-700 border border-red-300' ?>">
    <?= htmlspecialchars($message) ?>
</div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">
<?php csrf_field(); ?>
<div class="flex flex-wrap gap-8">

<div class="w-full max-w-[700px] rounded-lg border border-gray-300 bg-white p-6">
    <h3 class="mb-5 text-center text-lg font-semibold">Personal Information</h3>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Surname:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="surname" value="<?= pval($profile, 'surname') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Firstname:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="firstname" value="<?= pval($profile, 'firstname') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Middlename:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="middlename" value="<?= pval($profile, 'middlename') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Citizenship:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="citizenship" value="<?= pval($profile, 'citizenship') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Sex:</label>
        <select class="flex-1 rounded border border-gray-400 px-2 py-2" name="sex" <?= $disabled ?>>
            <option value="">Select</option>
            <option value="Male" <?= (($profile['sex'] ?? '') === 'Male') ? 'selected' : '' ?>>Male</option>
            <option value="Female" <?= (($profile['sex'] ?? '') === 'Female') ? 'selected' : '' ?>>Female</option>
        </select>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Date of Birth:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="date" name="date_of_birth" value="<?= pval($profile, 'date_of_birth') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Religion:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="religion" value="<?= pval($profile, 'religion') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Microsoft Email:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="email" name="microsoft_email" value="<?= pval($profile, 'microsoft_email') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Personal Email:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="email" name="personal_email" value="<?= pval($profile, 'personal_email') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Contact Number:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="contact_number" value="<?= pval($profile, 'contact_number') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Home Address:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="home_address" value="<?= pval($profile, 'home_address') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Present Address:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="present_address" value="<?= pval($profile, 'present_address') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3 flex items-center gap-3">
        <label class="w-36 font-bold">Zip Code:</label>
        <input class="flex-1 rounded border border-gray-400 px-2 py-2" type="text" name="zip_code" value="<?= pval($profile, 'zip_code') ?>" <?= $readonly ?>>
    </div>

</div>

<div class="w-full max-w-[325px] rounded-lg border border-gray-300 bg-white p-6">

    <h3 class="mb-5 text-center text-lg font-semibold">Student Details</h3>

    <!-- 2x2 PHOTO BOX -->
    <div class="relative mx-auto mb-4 flex h-[2in] w-[2in] cursor-pointer items-center justify-center overflow-hidden border-2 border-black bg-gray-200 font-bold text-[#800000]" onclick="<?= $editMode ? "document.getElementById('photoInput').click()" : '' ?>">
        <?php if ($photo_url): ?>
            <span id="placeholder" class="hidden">2x2</span>
            <img id="preview" src="<?= htmlspecialchars($photo_url) ?>" class="h-full w-full object-cover">
        <?php else: ?>
            <span id="placeholder">2x2</span>
            <img id="preview" class="hidden h-full w-full object-cover">
        <?php endif; ?>
    </div>

    <?php if ($editMode): ?>
    <input type="file" id="photoInput" name="photo" accept="image/*" hidden>
    <p class="text-center text-xs text-gray-400 mb-3">Click the box to upload photo (max 2MB)</p>
    <?php endif; ?>

    <!-- STUDENT INFO -->
    <div class="mb-3">
        <label class="mb-1 block font-bold">Student Number:</label>
        <input class="w-full rounded border border-gray-400 px-2 py-2" type="text" name="student_number" value="<?= pval($profile, 'student_number') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3">
        <label class="mb-1 block font-bold">College:</label>
        <input class="w-full rounded border border-gray-400 px-2 py-2" type="text" name="college" value="<?= pval($profile, 'college') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3">
        <label class="mb-1 block font-bold">Course:</label>
        <input class="w-full rounded border border-gray-400 px-2 py-2" type="text" name="course" value="<?= pval($profile, 'course') ?>" <?= $readonly ?>>
    </div>

    <div class="mb-3">
        <label class="mb-1 block font-bold">GWA:</label>
        <input class="w-full rounded border border-gray-400 px-2 py-2" type="text" name="gwa" value="<?= pval($profile, 'gwa') ?>" <?= $readonly ?>>
    </div>

    <!-- BUTTON -->
    <?php if ($editMode): ?>
    <button type="submit" class="w-full rounded bg-[#800000] px-3 py-2.5 text-white transition hover:bg-[#670000]">Save Profile</button>
    <?php else: ?>
    <a href="?edit=1" class="block w-full rounded bg-[#800000] px-3 py-2.5 text-center text-white transition hover:bg-[#670000]">Edit Profile</a>
    <?php endif; ?>

</div>

</div>
</form>

<script>
const photoInput = document.getElementById('photoInput');
const preview = document.getElementById('preview');
const placeholder = document.getElementById('placeholder');

if (photoInput) {
    photoInput.addEventListener('change', function() {
        const file = this.files[0];
        if (file) {
            if (file.size > 2 * 1024 * 1024) {
                alert('Photo must be less than 2MB.');
                this.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = function(e) {
                preview.src = e.target.result;
                preview.style.display = "block";
                preview.classList.remove('hidden');
                if (placeholder) placeholder.style.display = "none";
            }
            reader.readAsDataURL(file);
        }
    });
}
</script>

</main>

</body>
</html>
