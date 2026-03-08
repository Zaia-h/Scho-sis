import os
import sys
import fitz 
import cv2
import numpy as np
import requests
import io
import re
import json
import imagehash
from PIL import Image
from pyzbar.pyzbar import decode

# --- 1. MAC/ANACONDA ENVIRONMENT FIX ---
# Ensures the 'zbar' library is found on macOS
if os.path.exists('/opt/homebrew/lib'):
    os.environ['DYLD_LIBRARY_PATH'] = '/opt/homebrew/lib'
elif os.path.exists('/usr/local/lib'):
    os.environ['DYLD_LIBRARY_PATH'] = '/usr/local/lib'


def output_result(result):
    """Print a JSON result to stdout so PHP can parse it."""
    print(json.dumps(result))
    sys.exit(0)


class ScholarshipVerifier:
    def __init__(self, master_cor_path=None):
        self.master_hash = None
        if master_cor_path:
            self.master_hash = self.extract_signature_hash(master_cor_path)

    # ==========================================
    # CORE TOOL: SIGNATURE EXTRACTION (v2)
    # ==========================================
    def _load_image(self, file_path, dpi_scale=2):
        """Load a COR from PDF or image and return a BGR numpy array."""
        ext = os.path.splitext(file_path)[1].lower()

        if ext == '.pdf':
            doc = fitz.open(file_path)
            page = doc[0]
            pix = page.get_pixmap(matrix=fitz.Matrix(dpi_scale, dpi_scale))
            img = np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.h, pix.w, pix.n)
            # Handle RGBA pages (4-channel) gracefully
            if pix.n == 4:
                img_bgr = cv2.cvtColor(img, cv2.COLOR_RGBA2BGR)
            else:
                img_bgr = cv2.cvtColor(img, cv2.COLOR_RGB2BGR)
        elif ext in ('.jpg', '.jpeg', '.png'):
            img_bgr = cv2.imread(file_path)
            if img_bgr is None:
                raise RuntimeError(f"Could not read image file: {file_path}")
        else:
            raise RuntimeError(f"Unsupported file format: {ext}")
        return img_bgr

    def _find_anchor_roi(self, img_bgr):
        """Dynamically find the 'APPROVED BY' / 'Registrar' box region.

        Strategy:
          1. Convert to grayscale and apply adaptive threshold.
          2. Search the bottom 50% of the image for strong horizontal
             lines (the signature box borders).
          3. Among the detected rectangles, pick the one closest to the
             right-bottom quadrant whose aspect ratio matches a
             signature box (~1.3-2.5 width/height).
          4. Fallback: return a proportional crop in the expected zone.
        """
        h, w = img_bgr.shape[:2]

        # Only search the bottom-right 50% where the registrar box lives
        search_top = int(h * 0.50)
        search_left = int(w * 0.40)
        crop = img_bgr[search_top:, search_left:]

        gray = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY)
        # Adaptive threshold handles shadows from phone photos
        thresh = cv2.adaptiveThreshold(
            gray, 255, cv2.ADAPTIVE_THRESH_GAUSSIAN_C,
            cv2.THRESH_BINARY_INV, 25, 10
        )

        # Find contours — look for rectangular signature box borders
        contours, _ = cv2.findContours(thresh, cv2.RETR_TREE, cv2.CHAIN_APPROX_SIMPLE)

        best_box = None
        best_area = 0
        crop_h, crop_w = crop.shape[:2]
        min_box_area = crop_h * crop_w * 0.01   # at least 1% of search area
        max_box_area = crop_h * crop_w * 0.30   # at most 30%

        for cnt in contours:
            peri = cv2.arcLength(cnt, True)
            approx = cv2.approxPolyDP(cnt, 0.03 * peri, True)
            if len(approx) < 4:
                continue
            x, y, bw, bh = cv2.boundingRect(approx)
            area = bw * bh
            if area < min_box_area or area > max_box_area:
                continue
            aspect = bw / max(bh, 1)
            # Signature box is wider than tall (~1.2 to 3.0)
            if 1.0 < aspect < 3.5 and area > best_area:
                best_area = area
                best_box = (search_left + x, search_top + y, bw, bh)

        if best_box:
            bx, by, bw, bh = best_box
            # Add small padding inward to exclude the border lines
            pad = int(min(bw, bh) * 0.08)
            roi = img_bgr[by + pad: by + bh - pad, bx + pad: bx + bw - pad]
            if roi.size > 0:
                return roi

        # --- Fallback: proportional crop (adjusts to any resolution) ---
        # Bottom-right quadrant where TSU registrar box typically appears
        ry1, ry2 = int(h * 0.56), int(h * 0.79)
        rx1, rx2 = int(w * 0.58), int(w * 0.98)
        return img_bgr[ry1:ry2, rx1:rx2]

    def _adaptive_blue_mask(self, roi_bgr):
        """Create a binary mask isolating blue ink with adaptive detection.

        1. Convert to HSV.
        2. Create a broad blue mask.
        3. Find the dominant hue peak within the blue range.
        4. Re-mask with a tighter window centered on the peak.
        This handles different pen inks and camera white-balance."""
        hsv = cv2.cvtColor(roi_bgr, cv2.COLOR_BGR2HSV)
        h_chan = hsv[:, :, 0]
        s_chan = hsv[:, :, 1]
        v_chan = hsv[:, :, 2]

        # Broad blue range to capture any blue ink
        broad_mask = (
            (h_chan >= 85) & (h_chan <= 145) &
            (s_chan >= 30) & (v_chan >= 30)
        )

        blue_hues = h_chan[broad_mask]
        if blue_hues.size > 50:
            # Build histogram of hues found, find the dominant peak
            hist, bin_edges = np.histogram(blue_hues, bins=60, range=(85, 145))
            peak_bin = np.argmax(hist)
            peak_hue = int(bin_edges[peak_bin])

            # Tight window: ±12 around peak for precision
            tight_lower = np.array([max(peak_hue - 12, 0), 25, 25])
            tight_upper = np.array([min(peak_hue + 12, 179), 255, 255])
            mask = cv2.inRange(hsv, tight_lower, tight_upper)
        else:
            # Too few blue pixels — use the broad range as-is
            mask = cv2.inRange(
                hsv,
                np.array([90, 30, 30]),
                np.array([140, 255, 255])
            )
        return mask

    def _clean_mask(self, mask):
        """Morphological cleaning to remove noise from phone photos.
        Opening (erode→dilate) removes salt-and-pepper noise.
        A small close follows to reconnect broken pen strokes."""
        # Kernel size adapts to mask resolution
        k = max(2, int(min(mask.shape[:2]) * 0.008))
        kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (k, k))

        # Opening: remove tiny speckles
        cleaned = cv2.morphologyEx(mask, cv2.MORPH_OPEN, kernel, iterations=1)
        # Closing: reconnect broken ink strokes
        k_close = max(2, k + 1)
        kernel_close = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (k_close, k_close))
        cleaned = cv2.morphologyEx(cleaned, cv2.MORPH_CLOSE, kernel_close, iterations=1)

        return cleaned

    def extract_signature_hash(self, file_path):
        """Isolates the Registrar's blue ink signature and generates a
        64-bit perceptual hash.  Supports PDF and JPG/JPEG/PNG.

        Pipeline:
          1. Load image (PDF rendered at 2x DPI, or raw photo).
          2. Anchor-based dynamic ROI detection for the signature box.
          3. Adaptive HSV masking to isolate blue ink.
          4. Morphological cleaning to remove noise.
          5. Normalize to 128×128 before hashing for resolution independence.
        """
        img_bgr = self._load_image(file_path, dpi_scale=2)

        # Step 2: Dynamic ROI — find the registrar signature box
        roi = self._find_anchor_roi(img_bgr)

        # Step 3: Adaptive blue ink isolation
        mask = self._adaptive_blue_mask(roi)

        # Step 4: Morphological cleaning
        mask = self._clean_mask(mask)

        # Step 5: Normalize to fixed size for resolution-independent hashing
        mask_norm = cv2.resize(mask, (128, 128), interpolation=cv2.INTER_AREA)

        return imagehash.phash(Image.fromarray(mask_norm))

    # ==========================================
    # CORE TOOL: COR VALIDATION (v2)
    # ==========================================
    def validate_cor(self, cor_path):
        """Compare a student COR registrar signature against the master.

        Uses a resolution-normalized Hamming distance:
          - The 64-bit pHash has a max distance of 64.
          - Base threshold is 14 bits (~22% of 64).
          - A small tolerance bump is added for low-ink images
            (phone photos with washed-out signatures).
        Returns 'valid' or 'invalid'.
        """
        try:
            student_hash = self.extract_signature_hash(cor_path)
            distance = self.master_hash - student_hash

            # Base threshold for 64-bit pHash
            threshold = 14

            # Adaptive tolerance: if the student image has very few
            # blue pixels the signature is faint (phone photo in bad
            # lighting) — allow a slightly larger distance.
            try:
                img = self._load_image(cor_path)
                roi = self._find_anchor_roi(img)
                mask = self._adaptive_blue_mask(roi)
                ink_ratio = np.count_nonzero(mask) / max(mask.size, 1)
                if ink_ratio < 0.005:
                    # Very faint ink — relax threshold by 3
                    threshold = 17
            except Exception:
                pass  # If the extra check fails, keep base threshold

            return "valid" if distance <= threshold else "invalid"
        except Exception as e:
            raise RuntimeError(f"COR validation failed: {str(e)}")

    # ==========================================
    # CORE TOOL: ACADEMIC SCRAPER (TSU Bridge)
    # ==========================================
    def verify_academic_truth(self, rog_path):
        """Finds QR in ROG, scrapes Bridge, and extracts academic data."""
        # 1. OPEN AND PREPARE PDF
        doc = fitz.open(rog_path)
        if len(doc) == 0:
            raise RuntimeError("ROG PDF is empty")

        page = doc[0]

        # Create a high-resolution image for clear QR scanning
        pix = page.get_pixmap(matrix=fitz.Matrix(3, 3))

        # Convert pixels to a format OpenCV/PyZbar can understand
        img = np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.h, pix.w, pix.n)
        img_bgr = cv2.cvtColor(img, cv2.COLOR_RGB2BGR)

        # 2. DETECT QR CODE
        detected = decode(img_bgr)
        if not detected:
            raise RuntimeError("No QR Code found in ROG")

        qr_link = detected[0].data.decode('utf-8')

        # 3. SCRAPE THE DIGITAL SOURCE (TSU BRIDGE)
        res = requests.get(qr_link, timeout=15)
        res.raise_for_status()

        bridge_pdf = fitz.open(stream=io.BytesIO(res.content), filetype="pdf")
        full_text = "\n".join([p.get_text() for p in bridge_pdf])

        # 4. EXTRACT FIELDS
        # Student Number
        sn_match = re.search(r"(20\d{8})", full_text)
        extracted_student_id = sn_match.group(1) if sn_match else None

        # GWA - try multiple patterns matching TSU ROG format
        gwa = None
        gwa_patterns = [
            r"Grade\s*Point\s*Average\s*[:\-]?\s*(\d+\.\d+)",
            r"General\s*Weighted\s*Average\s*[:\-]?\s*(\d+\.\d+)",
            r"GWA\s*[:\-]?\s*(\d+\.\d+)",
            r"GPA\s*[:\-]?\s*(\d+\.\d+)",
            r"Weighted\s*Average\s*[:\-]?\s*(\d+\.\d+)",
        ]
        for pattern in gwa_patterns:
            gwa_match = re.search(pattern, full_text, re.IGNORECASE | re.MULTILINE)
            if gwa_match:
                gwa = float(gwa_match.group(1))
                break

        # Academic Year - TSU format: "1st Sem. 2025-2026" or "Academic Year : 2025-2026"
        ay_match = re.search(r"(?:Academic\s*Year\s*[:\-]?\s*)?(?:1st|2nd|First|Second)\s*Sem\.?\s*([0-9]{4}\s*-\s*[0-9]{4})", full_text, re.IGNORECASE)
        if not ay_match:
            ay_match = re.search(r"Academic\s*Year\s*[:\-]?\s*([0-9]{4}\s*-\s*[0-9]{4})", full_text, re.IGNORECASE)
        academic_year = ay_match.group(1).replace(' ', '') if ay_match else None

        # Semester - TSU format: "1st Sem." or "2nd Sem." or "1st Semester"
        sem_match = re.search(r"(1st|2nd|First|Second)\s*Sem(?:ester|\.)?", full_text, re.IGNORECASE)
        semester = sem_match.group(0) if sem_match else None

        # 5. DEFICIENCY CHECKS
        deficiencies = []
        if re.search(r"\b(5\.00|FAILED)\b", full_text):
            deficiencies.append("FAILED")
        if re.search(r"\bINC\b", full_text, re.I):
            deficiencies.append("INC")
        if gwa is not None and gwa > 3.0:
            deficiencies.append("LOW GWA")
        if gwa is None:
            # Search for any text near "average" or "gwa" for debugging
            avg_context = ""
            for match in re.finditer(r".{0,40}(average|gwa|weighted).{0,40}", full_text, re.IGNORECASE):
                avg_context += match.group(0).replace('\n', ' ').strip() + " | "
            
            if avg_context:
                deficiencies.append(f"Missing GWA — found related text: {avg_context[:300]}")
            else:
                # Show last 300 chars where GWA typically appears (end of grades)
                tail = full_text[-500:].replace('\n', ' ').strip()
                deficiencies.append(f"Missing GWA — no 'average' or 'GWA' text found in ROG. End of document: {tail[:300]}")
        if extracted_student_id is None:
            deficiencies.append("Missing Student Number")

        return {
            "extracted_student_id": extracted_student_id,
            "gwa": gwa if gwa is not None else 0.0,
            "academic_year": academic_year or "",
            "semester": semester or "",
            "deficiencies": deficiencies,
        }   

    # ==========================================
    # FINAL PIPELINE: FULL VERIFICATION
    # ==========================================
    def run_full_audit(self, cor_path, rog_path, student_id):
        """Run COR + ROG validation and return results as JSON via stdout."""

        # Defaults in case of early failure
        gwa = 0.0
        academic_year = ""
        semester = ""
        cor_status = "invalid"
        rog_status = "invalid"
        verification_status = "error"
        remarks_parts = []

        try:
            # --- Step A: COR Signature Validation ---
            try:
                cor_status = self.validate_cor(cor_path)
            except RuntimeError as e:
                cor_status = "invalid"
                remarks_parts.append(str(e))

            # --- Step B: ROG Academic Verification ---
            try:
                rog_data = self.verify_academic_truth(rog_path)

                gwa = rog_data["gwa"]
                academic_year = rog_data["academic_year"]
                semester = rog_data["semester"]

                # Student ID cross-check
                if rog_data["extracted_student_id"] and rog_data["extracted_student_id"] != student_id:
                    rog_status = "invalid"
                    remarks_parts.append(
                        f"Student ID mismatch — Your Student ID: {student_id}, "
                        f"Extracted from ROG: {rog_data['extracted_student_id']}"
                    )
                elif rog_data["deficiencies"]:
                    rog_status = "invalid"
                    remarks_parts.extend(rog_data["deficiencies"])
                else:
                    rog_status = "valid"

            except RuntimeError as e:
                rog_status = "invalid"
                remarks_parts.append(str(e))

            # --- Step C: Final Verdict ---
            if cor_status == "valid" and rog_status == "valid":
                verification_status = "approved"
            else:
                verification_status = "rejected"

            if verification_status == "approved":
                remarks = "PASSED"
            else:
                if remarks_parts:
                    remarks = "; ".join(remarks_parts)
                else:
                    if cor_status == "invalid":
                        remarks = "Invalid COR registrar signature"
                    elif rog_status == "invalid":
                        remarks = "Invalid ROG verification"
                    else:
                        remarks = "Verification failed"

        except Exception as e:
            verification_status = "error"
            remarks = f"Unexpected error: {str(e)}"

        # --- Step D: Output JSON to stdout for PHP ---
        output_result({
            "student_id": student_id,
            "extracted_student_id": rog_data.get("extracted_student_id") if 'rog_data' in locals() and rog_data else None,
            "gwa": gwa,
            "academic_year": academic_year,
            "semester": semester,
            "cor_status": cor_status,
            "rog_status": rog_status,
            "verification_status": verification_status,
            "remarks": remarks,
        })


# ==========================================
# EXECUTION
# ==========================================
if __name__ == "__main__":
    # --- 1. VALIDATE COMMAND LINE ARGUMENTS ---
    if len(sys.argv) != 4:
        output_result({
            "verification_status": "error",
            "remarks": "Usage: python AQRScrape.py <cor_file_path> <rog_file_path> <student_id>"
        })

    cor_file = sys.argv[1]
    rog_file = sys.argv[2]
    student_id = sys.argv[3]

    # --- 2. VERIFY FILES EXIST ---
    for path in [cor_file, rog_file]:
        if not os.path.exists(path):
            output_result({
                "student_id": student_id,
                "gwa": 0.0,
                "academic_year": "",
                "semester": "",
                "cor_status": "invalid",
                "rog_status": "invalid",
                "verification_status": "error",
                "remarks": f"File not found: {path}",
            })

    # --- 3. MASTER SIGNATURE (loaded once) ---
    # --- 3. MASTER SIGNATURE (loaded once) ---
    BASE_DIR = os.path.dirname(os.path.abspath(__file__))
    master_file = os.path.join(BASE_DIR, "3ry year - 2nd sem - COR (1).jpg")

    if not os.path.exists(master_file):
        output_result({
            "student_id": student_id,
            "gwa": 0.0,
            "academic_year": "",
            "semester": "",
            "cor_status": "invalid",
            "rog_status": "invalid",
            "verification_status": "error",
            "remarks": "Master signature file not found",
        })

    system = ScholarshipVerifier(master_cor_path=master_file)

    # --- 4. RUN THE AUDIT ---
    system.run_full_audit(cor_file, rog_file, student_id)