<?php
session_start();
require_once __DIR__ . '/includes/csrf_helper.php';

if (!isset($_SESSION['form_data'])) {
    header("Location: application_form.php");
    exit;
}

$uploadDir = "uploads/";

if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// Allowed file types
$allowed_extensions = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'doc', 'docx'];
$allowed_mimes = [
    'application/pdf', 'image/jpeg', 'image/png', 'image/gif',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
];
$max_file_size = 5 * 1024 * 1024; // 5MB

foreach ($_FILES as $key => $file) {

    if ($file['error'] === 0) {
        // Validate file
        $originalName = basename($file['name']);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowed_extensions)) continue;
        if ($file['size'] > $max_file_size) continue;

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if (!in_array($mimeType, $allowed_mimes)) continue;

        $filename = bin2hex(random_bytes(16)) . "." . $ext;
        move_uploaded_file($file['tmp_name'], $uploadDir . $filename);
    }
}

// Clear form data from session but keep user logged in
unset($_SESSION['form_data']);

// Redirect to student dashboard with success message
header('Location: student_page.php?submitted=1');
exit();
