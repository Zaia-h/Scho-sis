<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
$activePage = 'application';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: application_form.php");
    exit;
}

// Validate CSRF token
csrf_check();

$_SESSION['form_data'] = $_POST;

function field($name) {
    return htmlspecialchars($_POST[$name] ?? '');
}

function fieldArray($name) {
    return isset($_POST[$name]) ? htmlspecialchars(implode(", ", $_POST[$name])) : '';
}
?>

<!DOCTYPE html>
<html>
<head>
<title>Preview Information</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="m-0 bg-gray-100 font-[Poppins,sans-serif] text-gray-900">

<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<div class="ml-[260px] max-w-[800px] mx-auto p-10">

<h2 class="text-center text-xl font-semibold mb-1">Preview Your Information</h2>
<p class="text-center text-sm text-gray-500 mb-6">Please review everything before continuing.</p>

<div class="border border-gray-400 p-5 mb-6 bg-gray-50 rounded">

<h4 class="mt-0 border-b-2 border-black pb-1 font-bold text-base mb-3">I. Personal Information</h4>

<p class="my-1 text-sm"><span class="font-bold">Student No:</span> <?= field('student_no') ?></p>

<p class="my-1 text-sm"><span class="font-bold">Student Type:</span> <?= fieldArray('student_type') ?></p>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
  <div><span class="font-bold">Surname:</span> <?= field('surname') ?></div>
  <div><span class="font-bold">First Name:</span> <?= field('firstname') ?></div>
  <div><span class="font-bold">Middle Name:</span> <?= field('middlename') ?></div>
</div>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
  <div><span class="font-bold">Citizenship:</span> <?= field('citizenship') ?></div>
  <div><span class="font-bold">Sex:</span> <?= field('sex') ?></div>
  <div><span class="font-bold">Birthdate:</span> <?= field('birthdate') ?></div>
</div>

<p class="my-1 text-sm"><span class="font-bold">Religion:</span> <?= field('religion') ?></p>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
<p><span class="font-bold">Microsoft Email:</span> <?= field('ms_email') ?></p>
<p><span class="font-bold">Personal Email:</span> <?= field('personal_email') ?></p>
</div>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
<p><span class="font-bold">Government Issued ID / PhilSys No. :</span> <?= field('id_no') ?></p>
<p><span class="font-bold">Contact No:</span> <?= field('contact_no') ?></p>
</div>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
<p><span class="font-bold">Home Address:</span> <?= field('home_address') ?></p>
<p><span class="font-bold">Present Address:</span> <?= field('present_address') ?></p>
</div>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
<p><span class="font-bold">College:</span> <?= field('college') ?></p>
<p><span class="font-bold">Course:</span> <?= field('course') ?></p>
</div>
</div>

<div class="border border-gray-400 p-5 mb-6 bg-gray-50 rounded"> 
<h4 class="mt-0 border-b-2 border-black pb-1 font-bold text-base mb-3">II. Family Background</h4>

<p class="font-bold text-sm my-1">Father's Information</p>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
    <div><span class="font-bold">Surname:</span> <?= field('father_surname') ?></div>
    <div><span class="font-bold">First Name:</span> <?= field('father_firstname') ?></div>
    <div><span class="font-bold">Middle Name:</span> <?= field('father_middlename') ?></div>
</div>

<div class="grid grid-cols-4 gap-5 mb-2 text-sm">
    <div><span class="font-bold">Age:</span> <?= field('father_age') ?></div>
    <div><span class="font-bold">Contact No:</span> <?= field('father_contact') ?></div>
    <div><span class="font-bold">Occupation:</span> <?= field('father_occupation') ?></div>
    <div><span class="font-bold">Monthly Income:</span> <?= field('father_income') ?></div>
</div>

<p class="font-bold text-sm my-1">Mother's Information (Maiden)</p>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
    <div><span class="font-bold">Surname:</span> <?= field('mother_surname') ?></div>
    <div><span class="font-bold">First Name:</span> <?= field('mother_firstname') ?></div>
    <div><span class="font-bold">Middle Name:</span> <?= field('mother_middlename') ?></div>
</div>

<div class="grid grid-cols-4 gap-5 mb-2 text-sm">
    <div><span class="font-bold">Age:</span> <?= field('mother_age') ?></div>
    <div><span class="font-bold">Contact No:</span> <?= field('mother_contact') ?></div>
    <div><span class="font-bold">Occupation:</span> <?= field('mother_occupation') ?></div>
    <div><span class="font-bold">Monthly Income:</span> <?= field('mother_income') ?></div>
</div>

<p class="text-sm my-1">
    <span class="font-bold">Living with family:</span>
    <?= htmlspecialchars($_POST['living_family'] ?? 'Not specified') ?>
</p>

<div class="grid grid-cols-3 gap-5 mb-2 text-sm">
    <div><span class="font-bold">If not Guardian's Name:</span> <?= field('guardian_name') ?></div>
    <div><span class="font-bold">Guardian Contact No:</span> <?= field('guardian_contact') ?></div>
</div>
    <div class="text-sm my-1"><span class="font-bold">No. of Children in the Family:</span> <?= field('no_children') ?></div>



<h4 class="mt-4 border-b-2 border-black pb-1 font-bold text-base mb-3">Brothers / Sisters</h4>

<table class="w-full border-collapse mt-2.5">
<tr>
    <th class="bg-gray-300 text-left p-2 border border-gray-800 text-sm">Name</th>
    <th class="bg-gray-300 text-left p-2 border border-gray-800 text-sm">Age</th>
    <th class="bg-gray-300 text-left p-2 border border-gray-800 text-sm">Occupation</th>
</tr>

<?php if(!empty($_POST['siblings'])): ?>

<?php foreach($_POST['siblings'] as $sib): ?>

<?php if(!empty($sib['name'])): ?>
<tr>
    <td class="p-2 border border-gray-800 text-sm"><?= htmlspecialchars($sib['name']) ?></td>
    <td class="p-2 border border-gray-800 text-sm"><?= htmlspecialchars($sib['age']) ?></td>
    <td class="p-2 border border-gray-800 text-sm"><?= htmlspecialchars($sib['occupation']) ?></td>
</tr>
<?php endif; ?>

<?php endforeach; ?>

<?php else: ?>

<tr>
    <td colspan="3" class="p-2 border border-gray-800 text-sm">No siblings listed</td>
</tr>

<?php endif; ?>

</table>

</div>
<div class="border border-gray-400 p-5 mb-6 bg-gray-50 rounded">
    <h4 class="mt-0 border-b-2 border-black pb-1 font-bold text-base mb-3">III. Educational Background</h4>

    <p class="font-bold text-sm my-1">Elementary School</p>
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">School Name:</span> <?= field('elementary_name') ?></div>
        <div><span class="font-bold">School Adress:</span> <?= field('elementary_address') ?></div>
    </div>

    <p class="font-bold text-sm my-1">Junior High School</p>
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">School Name:</span> <?= field('junior_name') ?></div>
        <div><span class="font-bold">School Adress:</span> <?= field('junior_address') ?></div>
    </div>

    <p class="font-bold text-sm my-1">Senior High School</p>
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">School Name:</span> <?= field('senior_name') ?></div>
        <div><span class="font-bold">School Adress:</span> <?= field('senior_address') ?></div>
    </div>
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">Strand:</span> <?= field('strand') ?></div>
        <div><span class="font-bold">Average:</span> <?= field('average') ?></div>
        <div><span class="font-bold">Year Graduated:</span> <?= field('year_graduate') ?></div>
    </div>
    <div class="text-sm my-1"><span class="font-bold">Achievements / Honors Received:</span> <?= field('awards') ?></div>
</div>

<div class="border border-gray-400 p-5 mb-6 bg-gray-50 rounded">
    <h4 class="mt-0 border-b-2 border-black pb-1 font-bold text-base mb-3">IV. Health Data</h4>
 
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">Height:</span> <?= field('height') ?></div>
        <div><span class="font-bold">Weight:</span> <?= field('weight') ?></div>
        <div><span class="font-bold">Blood Type:</span> <?= field('blood_type') ?></div>
    </div>

        <div class="text-sm my-1"><span class="font-bold">Early Diseases:</span> <?= field('diseases') ?></div>
        <div class="text-sm my-1"><span class="font-bold">Serious Accident:</span> <?= field('accidents') ?></div>
        <div class="text-sm my-1"><span class="font-bold">Physical Handicaps:</span> <?= field('handicaps') ?></div>
        <div class="text-sm my-1"><span class="font-bold">Illness(es) currently bothering you:</span> <?= field('illness') ?></div>
</div>

<div class="border border-gray-400 p-5 mb-6 bg-gray-50 rounded">
    <h4 class="mt-0 border-b-2 border-black pb-1 font-bold text-base mb-3">V. MARRIED STUDENT INFORMATION (If applicable)</h4>
    
    <p class="font-bold text-sm my-1">Name of Spouse</p>
    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
         <div><span class="font-bold">Surname:</span> <?= field('spouse_surname') ?></div>
        <div><span class="font-bold">First Name:</span> <?= field('spouse_firstname') ?></div>
        <div><span class="font-bold">Middle Name:</span> <?= field('spouse_middlename') ?></div>
    </div>

    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">Address:</span> <?= field('spouse_address') ?></div>
        <div><span class="font-bold">Occupation:</span> <?= field('spouse_occupation') ?></div>
    </div>  

    <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">Number of Children (Boys):</span> <?= field('no_boys') ?></div>
        <div><span class="font-bold">Number of Children (Girls):</span> <?= field('no_girls') ?></div>
        <div><span class="font-bold">Age of Eldest Child:</span> <?= field('eldest') ?></div>
    </div> 
    
     <div class="grid grid-cols-3 gap-5 mb-2 text-sm">
        <div><span class="font-bold">Means of Support:</span> <?= field('means_support') ?></div>
        <div><span class="font-bold">Number of Years of Married:</span> <?= field('years_married') ?></div>
    </div>  
</div>

<!-- ACTION BUTTONS -->
<div class="flex justify-center gap-4 mt-6">

<a href="upload_requirements.php" class="inline-block px-6 py-3 text-[15px] border-none rounded-md cursor-pointer bg-[#800000] text-white transition-colors hover:bg-red-600 no-underline">Confirm & Proceed</a>

<form action="application_form.php" method="GET">
    <button type="submit" class="px-6 py-3 text-[15px] border-none rounded-md cursor-pointer bg-[#800000] text-white transition-colors hover:bg-red-600">Edit Information</button>
</form>

</div>

</div>

<!-- PRINT STYLE -->
<style>
@media print {
    body { background: white; }
    .ml-\[260px\] { margin-left: 0; box-shadow: none; padding: 0; }
    aside { display: none; }
    .flex.justify-center.gap-4 { display: none; }
    .border { page-break-inside: avoid; border: 1px solid black; }
}
</style>

</body>
</html>
