<?php
session_start();
require_once "config.php";

if (!isset($_SESSION['reset_email'])) {
    header("Location: forgot_password.php");
    exit();
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Reset Password</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-gradient-to-r from-gray-200 to-[#eca5a5] flex justify-center items-center font-[Arial,Helvetica,sans-serif]">

<form method="post" class="bg-white p-8 w-full max-w-[350px] rounded-xl shadow-lg">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']); ?>">
    <h2 class="mb-4 text-[#800000] text-center text-xl font-bold">Create a new password</h2>
    <input class="w-full p-3 mb-4 border border-gray-300 rounded-md text-sm outline-none" type="password" name="new_password" placeholder="New password" required>
    <button type="submit" name="change" class="w-full p-3 bg-[#800000] text-white border-none rounded-md text-[15px] cursor-pointer transition-colors hover:bg-[#7b0f0f]">Change Password</button>
</form>

<?php
if (isset($_POST['change'])) {
    // CSRF validation
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die("Invalid form submission.");
    }

    $new = $_POST['new_password'];
    $email = $_SESSION['reset_email'];

    // Hash the new password
    $hashed_password = password_hash($new, PASSWORD_DEFAULT);

    // Prepared statement to prevent SQL injection
    $stmt = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
    $stmt->bind_param("ss", $hashed_password, $email);
    $stmt->execute();
    $stmt->close();

    unset($_SESSION['reset_email']);
    header("Location: index.php");
    exit();
}
?>

</body>
</html>
