<?php
require_once __DIR__ . '/includes/student_guard.php';
require_once __DIR__ . '/includes/csrf_helper.php';
$activePage = 'application';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Upload Scholarship Requirements</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="m-0 font-[Poppins,sans-serif] bg-gray-100 text-gray-900">

<?php include __DIR__ . '/includes/student_sidebar.php'; ?>

<div class="ml-[260px] p-10">
    <div class="bg-white p-8 rounded-lg shadow-sm">
        <h2 class="text-center text-xl font-bold mb-8">UPLOAD SCHOLARSHIP REQUIREMENTS</h2>

        <form method="POST" action="submit_application.php" enctype="multipart/form-data">
            <?php csrf_field(); ?>

            <div class="flex gap-8">

                <!-- LEFT COLUMN -->
                <div class="flex-1">
                    <h3 class="text-center mb-4 border-b-2 border-[#800000] pb-1 font-bold">REQUIRED DOCUMENTS</h3>

                    <label class="block mt-4 font-semibold text-sm">Certificate of Registration (COR)</label>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="course" placeholder="Course" required>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="year_level" placeholder="Year Level" required>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="semester" placeholder="Semester" required>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="cor" accept=".jpg,.jpeg,.pdf" required>

                    <label class="block mt-4 font-semibold text-sm">Report of Grade (ROG)</label>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="rog" accept=".pdf" required>

                    <label class="block mt-4 font-semibold text-sm">Certificate of Indigency</label>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="indigency" required>

                    <h4 class="mt-6 font-bold text-sm">PWD (If Applicable)</h4>
                    <label class="block mt-2 text-sm">
                        <input type="checkbox" id="pwdCheck" class="mr-1"> I am a PWD applicant
                    </label>

                    <div id="pwdFields" style="display:none">
                        <label class="block mt-4 font-semibold text-sm">Medical Certificate</label>
                        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="pwd_medical">

                        <label class="block mt-4 font-semibold text-sm">PWD ID</label>
                        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="pwd_id">
                    </div>
                </div>

                <!-- RIGHT COLUMN -->
                <div class="flex-1">
                    <h3 class="text-center mb-4 border-b-2 border-[#800000] pb-1 font-bold">ADDITIONAL DOCUMENTS (OPTIONAL)</h3>

                    <label class="block mt-4 font-semibold text-sm">Extracurricular Certificates</label>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="extra_desc" placeholder="Description">
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="extra_file">

                    <label class="block mt-4 font-semibold text-sm">Member of Indigenous People Group</label>
                    <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="ip_file">

                    <label class="block mt-4 font-semibold text-sm">Additional Supporting Documents</label>
                    <div id="additionalDocs">
                        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="doc_title[]" placeholder="Document Title">
                        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="doc_desc[]" placeholder="Description">
                        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="doc_file[]">
                    </div>

                    <button type="button" onclick="addDocument()" class="mt-4 px-4 py-2 bg-gray-200 rounded-md cursor-pointer text-sm hover:bg-gray-300 transition-colors">Add More Document</button>
                </div>

            </div>

            <button type="submit" name="submit_application" class="mt-8 w-full py-3 bg-[#800000] text-white text-base border-none rounded-md cursor-pointer hover:bg-[#9a0000] transition-colors">
                Submit
            </button>

        </form>
    </div>
</div>

<script>
// ===== ERROR POPUP MODAL =====
function showErrorPopup(message) {
    // Remove existing popup if any
    const existing = document.getElementById('errorPopupOverlay');
    if (existing) existing.remove();

    const overlay = document.createElement('div');
    overlay.id = 'errorPopupOverlay';
    overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);display:flex;align-items:center;justify-content:center;z-index:9999;';

    overlay.innerHTML = `
        <div style="background:#fff;border-radius:12px;padding:32px 36px;max-width:440px;width:90%;box-shadow:0 8px 32px rgba(0,0,0,0.25);text-align:center;animation:popIn 0.25s ease-out;">
            <div style="width:56px;height:56px;border-radius:50%;background:#fee2e2;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/>
                    <line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
            </div>
            <h3 style="margin:0 0 8px;font-size:18px;font-weight:700;color:#991b1b;">Upload Error</h3>
            <p style="margin:0 0 24px;font-size:14px;color:#555;line-height:1.6;white-space:pre-line;text-align:left;">${message.replace(/\\n/g, '<br>')}</p>
            <button onclick="document.getElementById('errorPopupOverlay').remove()" 
                    style="padding:10px 32px;background:#800000;color:#fff;border:none;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer;transition:background 0.2s;"
                    onmouseover="this.style.background='#9a0000'" 
                    onmouseout="this.style.background='#800000'">OK</button>
        </div>
    `;

    document.body.appendChild(overlay);
    overlay.addEventListener('click', function(e) {
        if (e.target === overlay) overlay.remove();
    });
}

// Add animation keyframes
const style = document.createElement('style');
style.textContent = '@keyframes popIn { from { opacity:0; transform:scale(0.85); } to { opacity:1; transform:scale(1); } }';
document.head.appendChild(style);

// ===== CHECK FOR SERVER-SIDE ERRORS =====
(function() {
    const urlParams = new URLSearchParams(window.location.search);
    const errorMsg = urlParams.get('error');
    if (errorMsg) {
        showErrorPopup(errorMsg);
        // Clean URL
        window.history.replaceState({}, document.title, window.location.pathname);
    }
    <?php if (!empty($_SESSION['submit_error'])): ?>
        showErrorPopup(<?php echo json_encode($_SESSION['submit_error']); ?>);
        <?php unset($_SESSION['submit_error']); ?>
    <?php endif; ?>
})();

// ===== FILE TYPE VALIDATION ON INPUT CHANGE =====
const corInput = document.querySelector('input[name="cor"]');
const rogInput = document.querySelector('input[name="rog"]');

if (corInput) {
    corInput.addEventListener('change', function() {
        if (this.files.length > 0) {
            const fileName = this.files[0].name.toLowerCase();
            if (!fileName.endsWith('.jpg') && !fileName.endsWith('.jpeg') && !fileName.endsWith('.pdf')) {
                showErrorPopup('Certificate of Registration (COR) must be a <strong>JPG/JPEG or PDF</strong> file. You uploaded: <strong>' + this.files[0].name + '</strong>');
                this.value = '';
            }
        }
    });
}

if (rogInput) {
    rogInput.addEventListener('change', function() {
        if (this.files.length > 0) {
            const fileName = this.files[0].name.toLowerCase();
            if (!fileName.endsWith('.pdf')) {
                showErrorPopup('Report of Grade (ROG) must be a <strong>PDF</strong> file. You uploaded: <strong>' + this.files[0].name + '</strong>');
                this.value = '';
            }
        }
    });
}

// ===== FORM SUBMIT VALIDATION =====
document.querySelector('form').addEventListener('submit', function(e) {
    const errors = [];

    // Validate COR
    const corFile = corInput ? corInput.files[0] : null;
    if (corFile) {
        const corName = corFile.name.toLowerCase();
        if (!corName.endsWith('.jpg') && !corName.endsWith('.jpeg') && !corName.endsWith('.pdf')) {
            errors.push('COR must be a JPG/JPEG or PDF file.');
        }
    }

    // Validate ROG
    const rogFile = rogInput ? rogInput.files[0] : null;
    if (rogFile) {
        const rogName = rogFile.name.toLowerCase();
        if (!rogName.endsWith('.pdf')) {
            errors.push('ROG must be a PDF file.');
        }
    }

    if (errors.length > 0) {
        e.preventDefault();
        showErrorPopup(errors.join('<br>'));
    }
});

document.getElementById("pwdCheck").addEventListener("change", function(){
    document.getElementById("pwdFields").style.display =
        this.checked ? "block" : "none";
});

function addDocument() {
    const container = document.getElementById('additionalDocs');
    const html = `
        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="doc_title[]" placeholder="Document Title">
        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="text" name="doc_desc[]" placeholder="Description">
        <input class="w-full p-2 mt-1 rounded border border-gray-300 text-sm" type="file" name="doc_file[]">
    `;
    container.insertAdjacentHTML('beforeend', html);
}
</script>
</body>
</html>
