<?php
session_start();

// Allowed file extensions and MIME types
$allowed_extensions = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'doc', 'docx'];
$allowed_mimes = [
    'application/pdf',
    'image/jpeg', 'image/png', 'image/gif',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
];
$max_file_size = 5 * 1024 * 1024; // 5MB

$uploadDir = "uploads/";

if (!file_exists($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

/**
 * Securely upload a file with validation
 */
function uploadFile($file) {
    global $uploadDir, $allowed_extensions, $allowed_mimes, $max_file_size;

    if (!isset($file) || $file['error'] !== 0) {
        return null;
    }

    // Validate file size
    if ($file['size'] > $max_file_size) {
        return null;
    }

    // Get and validate extension
    $originalName = basename($file['name']);
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_extensions)) {
        return null;
    }

    // Validate MIME type
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);
    if (!in_array($mimeType, $allowed_mimes)) {
        return null;
    }

    // Sanitize filename: generate a unique safe name
    $safeFilename = bin2hex(random_bytes(16)) . "." . $ext;
    $targetPath = $uploadDir . $safeFilename;

    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
        return $safeFilename;
    }
    return null;
}

// Process uploads only if files were submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uploadedFiles = [];

    $fileKeys = ['cor', 'rog', 'indigency', 'pwd_medical', 'pwd_id', 'extra_file', 'ip_file'];
    foreach ($fileKeys as $key) {
        if (isset($_FILES[$key])) {
            $result = uploadFile($_FILES[$key]);
            if ($result) $uploadedFiles[$key] = $result;
        }
    }

    // Handle array uploads
    if (!empty($_FILES['doc_file']['name'][0])) {
        foreach ($_FILES['doc_file']['name'] as $index => $name) {
            $singleFile = [
                'name' => $_FILES['doc_file']['name'][$index],
                'type' => $_FILES['doc_file']['type'][$index],
                'tmp_name' => $_FILES['doc_file']['tmp_name'][$index],
                'error' => $_FILES['doc_file']['error'][$index],
                'size' => $_FILES['doc_file']['size'][$index],
            ];
            $result = uploadFile($singleFile);
            if ($result) $uploadedFiles["doc_file_{$index}"] = $result;
        }
    }

    echo "Files uploaded successfully. Proceed to the next step.";
} else {
    echo "Invalid request method.";
}
?>
