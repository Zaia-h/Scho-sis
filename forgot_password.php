<?php
session_start();
require_once "config.php";
$error = "";

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* HANDLE FORM SUBMISSION FIRST */
if (isset($_POST['reset'])) {
    // CSRF validation
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "Invalid form submission. Please try again.";
    } else {
        $email = trim($_POST['email']);

        // Prepared statement to prevent SQL injection
        $stmt = $conn->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $_SESSION['reset_email'] = $email;
            $stmt->close();
            header("Location: reset_password.php");
            exit();
        } else {
            $error = "Email not found.";
        }
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Forgot Password</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-gradient-to-r from-gray-200 to-[#eca5a5] flex justify-center items-center font-[Poppins,sans-serif]">

    <div class="w-[380px] bg-white p-8 rounded-xl shadow-lg text-center">

        <h2 class="mb-4 text-[#800000] text-2xl font-bold">Forgot Password</h2>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input class="w-full p-3 my-2.5 rounded-md border border-gray-300 outline-none text-base" type="email" name="email" placeholder="Enter your email" required>
        <button type="submit" name="reset" class="w-full p-3 border-none bg-[#800000] text-white text-[15px] rounded-md cursor-pointer mt-2.5 hover:bg-[#7b0f0f] transition-colors">Check Account</button>
    </form>

    <?php if (!empty($error)) : ?>
        <p class="text-red-600 text-sm mt-2.5"><?php echo $error; ?></p>
    <?php endif; ?>

    <a href="index.php" class="block mt-4 text-[13px] text-[#800000] no-underline hover:underline">Back to Login</a>

    </div>

</body>
</html>
