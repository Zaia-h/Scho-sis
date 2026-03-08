<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
require_once __DIR__ . '/config.php';
$activePage = 'application';

$student_id = $_SESSION['student_id'] ?? null;
$student_number = $_SESSION['student_number'] ?? '';
$formData = $_SESSION['form_data'] ?? [];

// ==================== CHECK IF ALREADY SUBMITTED ====================
$hasExistingApplication = false;
if ($student_id) {
    $appCheckStmt = $conn->prepare("SELECT COUNT(*) as cnt FROM applicants_information WHERE student_id = ?");
    $appCheckStmt->bind_param("i", $student_id);
    $appCheckStmt->execute();
    $appCheckRes = $appCheckStmt->get_result()->fetch_assoc();
    $hasExistingApplication = (int)$appCheckRes['cnt'] > 0;
    $appCheckStmt->close();
}

// ==================== PREFILL FROM STUDENT PROFILE ====================
// Load saved profile data and map it to application form field names
if ($student_id) {
    $profStmt = $conn->prepare("SELECT * FROM student_profiles WHERE user_id = ?");
    $profStmt->bind_param("i", $student_id);
    $profStmt->execute();
    $profileData = $profStmt->get_result()->fetch_assoc();
    $profStmt->close();

    if ($profileData) {
        // Map profile column names → application form field names
        $profileMap = [
            'student_number'  => 'student_no',
            'surname'         => 'surname',
            'firstname'       => 'firstname',
            'middlename'      => 'middlename',
            'citizenship'     => 'citizenship',
            'sex'             => 'sex',
            'date_of_birth'   => 'birthdate',
            'religion'        => 'religion',
            'microsoft_email' => 'ms_email',
            'personal_email'  => 'personal_email',
            'contact_number'  => 'contact_no',
            'home_address'    => 'home_address',
            'present_address' => 'present_address',
            'zip_code'        => 'zip_code',
            'college'         => 'college',
            'course'          => 'course',

        ];

        foreach ($profileMap as $profileKey => $formKey) {
            // Only prefill if the form field is empty and the profile has a value
            if (empty($formData[$formKey]) && !empty($profileData[$profileKey])) {
                $formData[$formKey] = $profileData[$profileKey];
            }
        }

        // Also prefill photo if available
        if (empty($formData['photo_path']) && !empty($profileData['photo_path'])) {
            $formData['photo_path'] = $profileData['photo_path'];
        }
    }
}

function old($key){
    global $formData;
    return htmlspecialchars($formData[$key] ?? '');
}

function checked($key, $value){
    global $formData;
    return isset($formData[$key]) && in_array($value, (array)$formData[$key]) ? 'checked' : '';
}

function selected($key, $value){
    global $formData;
    return ($formData[$key] ?? '') === $value ? 'checked' : '';
}

$siblings = $formData['siblings'] ?? [];


if (isset($_FILES['photo']) && $_FILES['photo']['error'] === 0) {

    $photoName = basename($_FILES['photo']['name']);
    $tmpName = $_FILES['photo']['tmp_name'];
    $ext = strtolower(pathinfo($photoName, PATHINFO_EXTENSION));
    $allowed_photo_ext = ['jpg', 'jpeg', 'png', 'gif'];
    $allowed_photo_mimes = ['image/jpeg', 'image/png', 'image/gif'];

    // Validate extension and MIME type
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($tmpName);

    if (in_array($ext, $allowed_photo_ext) && in_array($mimeType, $allowed_photo_mimes)) {
        $photoDir = "uploads/photos/";
        if (!is_dir($photoDir)) {
            mkdir($photoDir, 0755, true);
        }

        $safePhotoName = bin2hex(random_bytes(16)) . "." . $ext;
        $uploadPath = $photoDir . $safePhotoName;

        if (move_uploaded_file($tmpName, $uploadPath)) {
            // Store photo path in session for later use
            $_SESSION['form_data']['photo_path'] = $uploadPath;

            // Persist photo path to student_profiles table
            if ($student_id) {
                $chk = $conn->prepare("SELECT id, photo_path FROM student_profiles WHERE user_id = ?");
                $chk->bind_param("i", $student_id);
                $chk->execute();
                $existing = $chk->get_result()->fetch_assoc();
                $chk->close();

                if ($existing) {
                    // Delete old photo file if it exists
                    if ($existing['photo_path'] && file_exists($existing['photo_path'])) {
                        unlink($existing['photo_path']);
                    }
                    $upd = $conn->prepare("UPDATE student_profiles SET photo_path = ? WHERE user_id = ?");
                    $upd->bind_param("si", $uploadPath, $student_id);
                    $upd->execute();
                    $upd->close();
                } else {
                    $ins = $conn->prepare("INSERT INTO student_profiles (user_id, photo_path) VALUES (?, ?)");
                    $ins->bind_param("is", $student_id, $uploadPath);
                    $ins->execute();
                    $ins->close();
                }
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>TSU Personal Information Sheet</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body>
<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<?php if ($hasExistingApplication): ?>
<!-- Already submitted - show read-only banner -->
<div style="position:sticky;top:0;z-index:100;background:#fff3cd;border-bottom:2px solid #ffc107;padding:10px 20px;margin-left:260px;display:flex;align-items:center;justify-content:center;gap:10px;">
    <span style="font-size:18px;">📋</span>
    <span style="font-size:14px;color:#856404;font-weight:600;">Read-Only View — Your application has already been submitted. You cannot make changes.</span>
</div>
<?php endif; ?>

<div class="form-container">

<form action="preview_profile.php" method="POST" enctype="multipart/form-data">
<?php csrf_field(); ?>

<header class="header">

    <div class="logo">
        <img src="images/tsu.png" alt="TSU Logo" width="100">
    </div>

    <div class="title">
        <h2>TARLAC STATE UNIVERSITY</h2>
        <h3>Scholarship and Financial Assistance</h3>
        <h4>PERSONAL INFORMATION SHEET</h4>
    </div>

    <div class="photo-container">
    <label for="photoUpload" class="photo-box">
        <span class="upload-text" <?= !empty($formData['photo_path']) ? 'style="display:none"' : '' ?>>2x2<br>Click to Upload</span>
        <img id="previewImage" <?= !empty($formData['photo_path']) ? 'src="' . htmlspecialchars($formData['photo_path']) . '" style="display:block;width:100%;height:100%;object-fit:cover;"' : '' ?>>
    </label>
    <input type="file" id="photoUpload" name="photo" accept="image/*" hidden>
</div>

</header>

    <div class="student-no" >
        Student Number: <!--<input type="text">--> <input type="text" class="line-input" name="student_no" value="<?= old('student_no') ?>" >
    </div>

    <!-- I. PERSONAL INFORMATION -->
    <section>
        <h5>I. PERSONAL INFORMATION</h5>
       <div class="student-type" name="student_type">
    <div class="type-title" >Type of Student:</div>

    <div class="type-options">
        <label> <input type="checkbox" name="student_type[]" value="Indigent" <?= checked('student_type','Indigent') ?>> Indigent</label>
        <label> <input type="checkbox" name="student_type[]" value="Indigenous" <?= checked('student_type','Indigenous') ?>> Indigenous Group</label>
        <label> <input type="checkbox" name="student_type[]" value="Solo Parent" <?= checked('student_type','Solo Parent') ?>> Solo Parent Dependent</label>
        <label> <input type="checkbox" name="student_type[]" value="PWD" <?= checked('student_type','PWD') ?>> PWD</label>
    </div>
</div>

        <div class="grid-3">
            <div>
                <label>Surname</label>
                <input type="text" name="surname" value="<?= old('surname') ?>">
            </div>
            <div>
                <label>First Name</label>
                <input type="text"name="firstname" value="<?= old('firstname') ?>">
            </div>
            <div>
                <label>Middle Name</label>
                <input type="text" name="middlename" value="<?= old('middlename') ?>">
            </div>
        </div>

        <div class="grid-4">
            <div>
                <label>Citizenship</label>
                <input type="text" name="citizenship" value="<?= old('citizenship') ?>">
            </div>
            <div>
                <label>Sex</label>
                <input type="text" name="sex" value="<?= old('sex') ?>">
            </div>
            <div>
                <label>Date of Birth</label>
                <input type="date" name="birthdate" value="<?= old('birthdate') ?>">
            </div>
            <div>
                <label>Religion</label>
                <input type="text" name="religion" value="<?= old('religion') ?>">
            </div>
        </div>

        <div class="grid-2">
            <div>
                <label>Microsoft Email Address</label>
                <input type="email" name="ms_email" value="<?= old('ms_email') ?>">
            </div>
            <div>
                <label>Personal Email Address</label>
                <input type="email"name="personal_email" value="<?= old('personal_email') ?>">
            </div>
        </div>

        <div class="grid-2">
            <div>
                <label>Government Issued ID / PhilSys No.</label>
                <input type="text"name="id_no" value="<?= old('id_no') ?>">
            </div>
            <div>
                <label>Contact No.</label>
                <input type="text"name="contact_no" value="<?= old('contact_no') ?>">
            </div>
        </div>

        <label>Home Address</label>
        <input type="text" name="home_address" value="<?= old('home_address') ?>">

        <div class="grid-2">
            <div>
                <label>Present Address</label>
                <input type="text" name="present_address" value="<?= old('present_address') ?>">
            </div>
            <div>
                <label>Zip Code</label>
                <input type="text" name="zip_code" value="<?= old('zip_code') ?>">
            </div>
        </div>

        <div class="grid-2">
            <div>
                <label>College</label>
                <input type="text"name="college" value="<?= old('college') ?>">
            </div>
            <div>
                <label>Degree Program / Course</label>
                <input type="text" name="course" value="<?= old('course') ?>"> 
            </div>
        </div>
    </section>

    <!-- II. FAMILY BACKGROUND -->
    <section>
        <h5>II. FAMILY BACKGROUND</h5>

        <h4>Father's Information</h4>
        <div class="grid-3">

            <div>
                <label>Surname</label>
                <input type="text" name="father_surname" value="<?= old('father_surname') ?>">
            </div>

            <div>
                <label>First Name</label>
                <input type="text" name="father_firstname" value="<?= old('father_firstname') ?>">
            </div>

            <div>
                <label>Middle Name</label>
                <input type="text"name="father_middlename" value="<?= old('father_middlename') ?>">
            </div>
        </div>

        <div class="grid-4">
            
            <div>
                <label>Age</label>
                <input type="number" name="father_age" value="<?= old('father_age') ?>">
            </div>

            <div>
                <label>Contact Number</label>
                <input type="number" name="father_contact" value="<?= old('father_contact') ?>">
            </div>

            <div>
                <label>Occupation</label>
                <input type="text" name="father_occupation" value="<?= old('father_occupation') ?>">
            </div>

            <div>
                <label>Montly Income</label>
                <input type="number" name="father_income" value="<?= old('father_income') ?>">
            </div>
        </div>

        <h4>Mother's Information (Maiden Name)</h4>
         <div class="grid-3">

            <div>
                <label>Surname</label>
                <input type="text"name="mother_surname" value="<?= old('mother_surname') ?>">
            </div>

            <div>
                <label>First Name</label>
                <input type="text" name="mother_firstname" value="<?= old('mother_firstname') ?>">
            </div>

            <div>
                <label>Middle Name</label>
                <input type="text" name="mother_middlename" value="<?= old('mother_middlename') ?>">
            </div>
        </div>

        <div class="grid-4">
            
            <div>
                <label>Age</label>
                <input type="number"name="mother_age" value="<?= old('mother_age') ?>">
            </div>

            <div>
                <label>Contact Number</label>
                <input type="number" name="mother_contact" value="<?= old('mother_contact') ?>">
            </div>

            <div>
                <label>Occupation</label>
                <input type="text"name="mother_occupation" value="<?= old('mother_occupation') ?>">
            </div>

            <div>
                <label>Montly Income</label>
                <input type="number"name="mother_income" value="<?= old('mother_income') ?>">
            </div>
        </div>

        <div class="family-living" >
            <div class="radio-title">Are you living with your family?</div>
                <div class="radio-options">
                <label><input type="radio" name="living_family" value="Yes" <?= selected('living_family','Yes') ?>> Yes</label>
                <label><input type="radio" name="living_family" value="No" <?= selected('living_family','No') ?>> No</label>
            </div>
        </div>

         <div class="grid-2">
            <div><label>If not, Guardian's Name</label>
            <input type="text" name="guardian_name" value="<?= old('guardian_name') ?>">
            </div>

            <div>
                <label>Guardian's Contact Number</label>
                <input type="number"name="guardian_contact" value="<?= old('guardian_contact') ?>"> 
            </div>
            </div>

        <label>No. of Children in the Family</label>
        <input type="number" name="no_children" value="<?= old('no_children') ?>">
    </section>
    <br></br>
    
    <table class="siblings-table">

<tr>
    <th>Brother/s and Sister/s Name</th>
    <th>Age</th>
    <th>Occupation</th>
</tr>

<?php for($i=1;$i<=5;$i++): ?>
<tr>
    <td>
        <input type="text" name="siblings[<?= $i ?>][name]">
    </td>
    <td>
        <input type="number" name="siblings[<?= $i ?>][age]">
    </td>
    <td>
        <input type="text" name="siblings[<?= $i ?>][occupation]">
    </td>
</tr>
<?php endfor; ?>

</table>


    <!-- III. EDUCATIONAL BACKGROUND -->
<section>
    <h5>III. EDUCATIONAL BACKGROUND</h5>
    <!-- Elementary -->
     <h4> Elemetary School: </h4>
    <div class="grid-2">
            <div>
                <label>School Name</label>
                <input type="Text" name="elementary_name" value="<?= old('elementary_name') ?>">
            </div>

            <div>
                <label>School Address</label>
                <input type="text"name="elementary_address" value="<?= old('elementary_address') ?>">
            </div>
    </div>

    <!-- Junior High School -->
    <h4> Junior High School: </h4>
    <div class="grid-2">
            <div>
                <label>School Name</label>
                <input type="Text"name="junior_name" value="<?= old('junior_name') ?>">
            </div>

            <div>
                <label>School Address</label>
                <input type="text" name=junior_address value="<?= old('junior_address') ?>">
            </div>
    </div>

    <!-- Senior High School -->
    <h4> Senior High School: </h4>

    <div class="grid-2">
            <div>
                <label>School Name</label>
                <input type="Text" name=senior_name value="<?= old('senior_name') ?>">
            </div>

            <div>
                <label>School Address</label>
                <input type="text" name=senior_address value="<?= old('senior_address') ?>">
            </div>
    </div>

    <div class="grid-3">
            <div>
                <label>Strand</label>
                <input type="Text" name=strand value="<?= old('strand') ?>">
            </div>

            <div>
                <label>Average</label>
                <input type="text" name=average value="<?= old('average') ?>">
            </div>

             <div>
                <label>Year Graduated</label>
                <input type="text" name=year_graduate value="<?= old('year_graduate') ?>">
            </div>
    </div>

    <div>
        <label>Achievements / Honors Received</label>
        <input type="text" name=awards value="<?= old('awards') ?>">
    </div>

</section>

<!-- IV. HEALTH DATA -->
<section>
    <h5>IV. HEALTH DATA</h5>

    <div class="health-data">

        <!-- Row for Height, Weight, Blood Type -->
        <div class="health-row">
            <div class="health-item">
                <label>Height:</label>
                <input type="text" class="line-input short" placeholder="cm" name=height value="<?= old('height') ?>">
            </div>

            <div class="health-item">
                <label>Weight:</label>
                <input type="text" class="line-input short" placeholder="kg" name=weight value="<?= old('weight') ?>">
            </div>

            <div class="health-item">
                <label>Blood Type:</label>
                <input type="text" class="line-input short" placeholder="" name=blood_type value="<?= old('blood_type') ?>">
            </div>
        </div>

       <label>Early Diseases:</label>
        <input type="text" class="line-input" placeholder="" name=diseases value="<?= old('diseases') ?>">

        <label>Serious Accident:</label>
        <input type="text" class="line-input" placeholder="" name=accidents value="<?= old('accidents') ?>">

        <label>Physical Handicaps:</label>
        <input type="text" class="line-input" placeholder="" name=handicaps value="<?= old('handicaps') ?>">

        <label>Illness(es) currently bothering you:</label>
        <input type="text" class="line-input" placeholder="" name=illness value="<?= old('illness') ?>">
    </div>
</section>


<!-- V. MARRIED STUDENT INFORMATION -->
<section>
    <h5>V. MARRIED STUDENT INFORMATION (If applicable)</h5>
    <h4>Name of Spouse</h4>
    <div class="grid-3">
            <div>
                <label>Surname</label>
                <input type="Text" name=spouse_surname value="<?= old('spouse_surname') ?>">
            </div>

            <div>
                <label>Fisrt Name</label>
                <input type="text" name=spouse_firstname value="<?= old('spouse_firstname') ?>">
            </div>

             <div>
                <label>Middle Name</label>
                <input type="text" name=spouse_middlename value="<?= old('spouse_middlename') ?>">
            </div>
    </div>

    <div class="grid-2">
            <div>
                <label>Address</label>
                <input type="Text" name=spouse_address value="<?= old('spouse_address') ?>">
            </div>

            <div>
                <label>Occupation</label>
                <input type="text"name=spouse_occupation value="<?= old('spouse_occupation') ?>">
            </div>
    </div>

    <div class="grid-3">
            <div>
                <label>Number of Children (Boys):</label>
                <input type="number"name=no_boys value="<?= old('no_boys') ?>">
            </div>

            <div>
                <label>Number of Children (Girls):</label>
                <input type="number" name=no_girls value="<?= old('no_girls') ?>">
            </div>

            <div>
                <label>Age of Eldest Child:</label>
                <input type="number" name=eldest value="<?= old('eldest') ?>">
            </div>
    </div>

    <div class="grid-2">
            <div>
                <label>Means of Support</label>
                <input type="Text" name=means_support value="<?= old('means_support') ?>">
            </div>

            <div>
                <label>Number of Years of Married</label>
                <input type="number"name=years_married value="<?= old('years_married') ?>">
            </div>
    </div>
    
</section>


<!-- SIGNATURE AND DATE -->
<section class="form-footer">
    <div class="signature-block">
       
        <div class="signature-item">
            <input type="text" class="line-input" >
            <label>Student’s Signature over Printed Name</label>
        </div>

       
        <div class="signature-item">
            <input type="text" class="line-input short">
            <label>Date Accomplished</label>
        </div>
    </div>
</section>



    <!-- ACTION 
    <button class="submit-btn">Save Information</button>-->

     <div class="save-container">
         <button type="submit" class="save-btn">Save Profile</button>
</div>



</form>
</div>

<script>
document.getElementById("photoUpload").addEventListener("change", function(event) {

    const file = event.target.files[0];
    if (!file) return;

    const reader = new FileReader();
    reader.onload = function(e) {
        const img = document.getElementById("previewImage");
        img.src = e.target.result;
        img.style.display = "block";
        document.querySelector(".upload-text").style.display = "none";
    }

    reader.readAsDataURL(file);
});
</script>

<script>
document.body.classList.add('bg-[#e5e5e5]', 'text-gray-900', 'font-[Times_New_Roman]');

const addClasses = (selector, classes) => {
    document.querySelectorAll(selector).forEach((element) => {
        element.classList.add(...classes.split(' '));
    });
};

addClasses('.form-container', 'ml-[320px] my-5 w-[210mm] min-h-[297mm] bg-white p-[20mm] shadow');
addClasses('.header', 'mb-5 flex items-center justify-between');
addClasses('.logo img', 'w-[100px]');
addClasses('.title', 'text-center');
addClasses('.photo-container', 'inline-block');
addClasses('.photo-box', 'relative flex h-[2in] w-[2in] cursor-pointer items-center justify-center overflow-hidden border-2 border-black bg-gray-50');
addClasses('.upload-text', 'text-center text-sm text-gray-600');
addClasses('#previewImage', 'absolute h-full w-full object-cover hidden');
addClasses('.student-no', 'my-4 text-sm');
addClasses('section', 'mt-6');
addClasses('h5', 'mb-2 bg-gray-300 text-center text-black');
addClasses('.student-type', 'my-4 text-sm');
addClasses('.type-title', 'mb-1.5 font-bold');
addClasses('.type-options', 'grid grid-cols-4 gap-x-6');
addClasses('.type-options label', 'flex items-center whitespace-nowrap');
addClasses('.grid-2', 'grid grid-cols-2 gap-4');
addClasses('.grid-3', 'grid grid-cols-3 gap-4');
addClasses('.grid-4', 'grid grid-cols-4 gap-4');
addClasses('input', 'w-full border border-black px-1.5 py-1');
addClasses('.line-input', 'border-0 border-b border-black bg-transparent px-1 py-0.5 outline-none');
addClasses('table', 'w-full border-collapse');
addClasses('td, th', 'border border-black p-1');
addClasses('.health-data', 'mb-5 flex flex-wrap gap-x-5 gap-y-2 text-sm');
addClasses('.health-row', 'flex gap-10');
addClasses('.signature-block', 'flex items-center gap-12');
addClasses('.signature-item', 'flex flex-1 flex-col');
addClasses('.save-container', 'mt-8 text-right');
addClasses('.save-btn', 'inline-block rounded-lg bg-[#7b112d] px-6 py-3 text-white');
</script>

<?php if ($hasExistingApplication): ?>
<!-- Disable all form inputs for read-only view -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const container = document.querySelector('.form-container');
    if (!container) return;
    // Disable all inputs, selects, textareas, and buttons
    container.querySelectorAll('input, select, textarea').forEach(el => {
        el.setAttribute('disabled', 'disabled');
        el.style.opacity = '0.7';
        el.style.cursor = 'not-allowed';
    });
    // Hide submit/save buttons
    container.querySelectorAll('button[type="submit"], .save-btn, .save-container').forEach(el => {
        el.style.display = 'none';
    });
    // Prevent form submission
    container.querySelectorAll('form').forEach(f => {
        f.addEventListener('submit', function(e) { e.preventDefault(); });
    });
});
</script>
<?php endif; ?>

</body>
</html>
