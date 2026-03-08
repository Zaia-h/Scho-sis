<?php
session_start();

if(!isset($_SESSION['form_data'])){
    header("Location: application_form.php");
    exit;
}

$data = $_SESSION['form_data'];
?>

<!DOCTYPE html>
<html>
<head>
    <title>Upload Requirements</title>
</head>
<body>

<h2>Upload Scholarship Requirements</h2>

<p>Student: <?= htmlspecialchars($data['firstname'] ?? '') ?>
<?= htmlspecialchars($data['surname'] ?? '') ?></p>

<form action="final_submit.php" method="POST" enctype="multipart/form-data">

<label>Birth Certificate:</label>
<input type="file" name="birth_cert" required><br><br>

<label>Grades:</label>
<input type="file" name="grades" required><br><br>

<label>Certificate of Indigency:</label>
<input type="file" name="indigency"><br><br>

<button type="submit">Final Submit</button>

</form>

</body>
</html>
