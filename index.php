<?php

session_start();
require_once __DIR__ . '/includes/csrf_helper.php';

    $errors = [
        'login' => $_SESSION['login_error'] ?? '',
        'register' => $_SESSION['register_error'] ??''
    ];
    $activeForm = $_SESSION['active_form'] ?? 'login';

    // Clear error messages but keep session
    unset($_SESSION['login_error'], $_SESSION['register_error'], $_SESSION['active_form']);

    function showError ($error) {
        return !empty($error) ? "<p class='rounded-md bg-pink-100 text-[#800000] text-center text-base p-3 mb-5'>$error</p>" : '';
    }
    function isActiveForm($formName, $activeForm) {
        return $formName === $activeForm ? 'block' : 'hidden';
    }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scholarship Management System</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="flex justify-center items-center min-h-screen bg-gradient-to-r from-gray-200 to-[#eca5a5] text-gray-800 font-[Poppins,sans-serif]">
    <div class="m-0 mx-4">

        <div class="w-full max-w-[450px] p-8 bg-white rounded-xl shadow-md <?= isActiveForm('login', $activeForm);?>" id="login-form">
        <h2 class="text-[34px] text-center mb-5 font-bold">Scholarship Management System</h2>
            <form action="login_register.php" method="post">
                <?php csrf_field(); ?>
                <p class="text-sm text-center mb-2.5">Please login using your TSU email account</p>
                <?= showError($errors['login']);?>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="email" name="email" placeholder="Email" required>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="password" name="password" placeholder="Password" required>

                <button type="submit" name="login" class="w-full p-3 bg-[rgb(157,70,70)] hover:bg-[#800000] rounded-md border-none cursor-pointer text-base text-white font-medium mb-5 transition-colors duration-500">Sign In</button>
                <p class="text-sm text-center mb-2.5">Don't have an account? <a href="#" onclick="showForm('register-form')" class="text-[#800000] no-underline hover:underline">Register</a></p>

                <a href="forgot_password.php" class="block text-left text-[15px] mt-1.5 text-[#800000] no-underline hover:underline">Forgot your password?</a>
            </form>
        </div>

        <div class="w-full max-w-[450px] p-8 bg-white rounded-xl shadow-md <?= isActiveForm('register', $activeForm);?>" id="register-form">
            <form action="login_register.php" method="post">
                <?php csrf_field(); ?>
                <h2 class="text-[34px] text-center mb-5 font-bold">Scholarship Management System</h2>
                <p class="text-sm text-center mb-2.5">Please take a moment to create a new account by filling out the required information. 
                This will allow you to access all the features and benefits available to registered users.</p>

                <?= showError($errors['register']);?>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="text" name="student_number" placeholder="Student Number (e.g. 2022300331)" required>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="text" name="name" placeholder="Name" required>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="email" name="email" placeholder="Email" required>
                <input class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" type="password" name="password" placeholder="Password" required>
                <select class="w-full p-3 bg-gray-100 rounded-md border-none outline-none text-base text-black mb-5" name="role" required>
                    <option value="">--Select Role--</option>
                    <option value="user">User</option>
                    <option value="admin">Admin</option>
                </select>
                
                <div class="flex items-center gap-2 mb-5">
                    <input type="checkbox" id="privacy" name="privacy" required class="w-auto m-0 align-middle">
                    <label for="privacy" class="m-0 leading-snug text-sm">I agree to the Data Privacy Policy</label>
                </div>

                <button type="submit" name="register" class="w-full p-3 bg-[rgb(157,70,70)] hover:bg-[#800000] rounded-md border-none cursor-pointer text-base text-white font-medium mb-5 transition-colors duration-500">Sign Up</button>
                <p class="text-sm text-center mb-2.5">Already have an account? <a href="#" onclick="showForm('login-form')" class="text-[#800000] no-underline hover:underline">Login</a></p>



            </form>
        </div>

    </div>
    <script>
    function showForm(formId) {
        document.querySelectorAll('#login-form, #register-form').forEach(el => {
            el.classList.add('hidden');
            el.classList.remove('block');
        });
        document.getElementById(formId).classList.remove('hidden');
        document.getElementById(formId).classList.add('block');
    }
    </script>
</body>
</html>