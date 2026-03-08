"""
Scholarship Management System - Flask Application with Fuzzy AHP Evaluation
Uses real 'applications' table and 'scholarship_list' with custom criteria weights.
"""

from flask import Flask, render_template, redirect, request, jsonify, url_for, send_file, send_from_directory, session
from flask_sqlalchemy import SQLAlchemy
from datetime import datetime
from decimal import Decimal
from functools import wraps
import json
import io
import secrets
import hmac
import hashlib
import time
from types import SimpleNamespace
from werkzeug.utils import secure_filename

from sqlalchemy import column

# Import the Fuzzy AHP Engine
from fuzzy_ahp_engine import (
    FuzzyAHPEngine,
    ApplicantData,
    EvaluationResult,
    score_to_percentage
)

# Import the email queue helper (async email via DB queue)
import email_queue_helper

app = Flask(__name__)
app.config['SQLALCHEMY_DATABASE_URI'] = 'mysql+pymysql://root:@localhost/users_database'
app.config['SQLALCHEMY_TRACK_MODIFICATIONS'] = False
app.config['SECRET_KEY'] = 'tsu-scholarship-flask-secret-key-2024'  # Fixed key so sessions persist across restarts
app.config['SESSION_COOKIE_HTTPONLY'] = True  # Prevent XSS access to session cookie
app.config['SESSION_COOKIE_SAMESITE'] = 'Lax'  # CSRF protection
db = SQLAlchemy(app)

# Shared secret for PHP-to-Flask authentication handoff
PHP_HANDOFF_SECRET = 'tsu-php-flask-handoff-secret-2024'

# Initialize Fuzzy AHP Engine
fuzzy_engine = FuzzyAHPEngine()

# Custom Jinja2 filter to parse JSON strings
@app.template_filter('from_json')
def from_json_filter(value):
    """Parse a JSON string into a Python object."""
    if not value:
        return []
    try:
        return json.loads(value)
    except (json.JSONDecodeError, TypeError):
        return []


# ==================== SERVE UPLOADED FILES ====================
import os
UPLOAD_FOLDER = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'uploads')

@app.route('/uploads/<path:filename>')
def serve_upload(filename):
    """Serve uploaded files (photos, documents) from the uploads directory."""
    return send_from_directory(UPLOAD_FOLDER, filename)


# ==================== DATABASE MODELS ====================

class Scholarship(db.Model):
    """Scholarship with custom AHP criteria weights."""
    __tablename__ = "scholarship_list"
    id = db.Column(db.Integer, primary_key=True)
    name = db.Column(db.String(100), nullable=False, unique=True)
    description = db.Column(db.Text)
    amount = db.Column(db.Float, nullable=False)
    slots = db.Column(db.Integer, nullable=False)
    deadline = db.Column(db.Date, nullable=False)
    status = db.Column(db.Text, nullable=False)
    # Criteria weights (must sum to 100)
    weight_gwa = db.Column(db.Integer, nullable=False, default=30)
    weight_income = db.Column(db.Integer, nullable=False, default=30)
    weight_awards = db.Column(db.Integer, nullable=False, default=20)
    weight_pwd = db.Column(db.Integer, nullable=False, default=20)
    custom_weights = db.Column(db.Text, default=None)  # JSON: {"criteria_name": weight_int, ...}
    scholarship_type = db.Column(db.String(50), default='General')

    def get_custom_weights(self):
        """Parse custom_weights JSON. Returns dict or empty dict."""
        if not self.custom_weights:
            return {}
        try:
            return json.loads(self.custom_weights)
        except (json.JSONDecodeError, TypeError):
            return {}

    def get_weights_dict(self):
        """Return weights as 0-1 fractions for the engine."""
        gwa = float(self.weight_gwa or 0)
        income = float(self.weight_income or 0)
        awards = float(self.weight_awards or 0)
        pwd = float(self.weight_pwd or 0)
        total = gwa + income + awards + pwd
        if total <= 0:
            gwa, income, awards, pwd = 30.0, 30.0, 20.0, 20.0
            total = 100.0
        return {
            'gwa': gwa / total,
            'income': income / total,
            'awards': awards / total,
            'pwd': pwd / total,
        }


class Application(db.Model):
    """Real application model (applications table from PHP)."""
    __tablename__ = "applications"

    id = db.Column(db.Integer, primary_key=True)
    student_id = db.Column(db.Integer, nullable=False)
    student_number = db.Column(db.String(50), nullable=False)

    # Special categories
    is_indigent = db.Column(db.Boolean, default=False)
    is_indigenous_group = db.Column(db.Boolean, default=False)
    is_solo_parent_dependent = db.Column(db.Boolean, default=False)
    is_pwd = db.Column(db.Boolean, default=False)

    # Personal
    surname = db.Column(db.String(100), nullable=False)
    firstname = db.Column(db.String(100), nullable=False)
    middlename = db.Column(db.String(100))
    citizenship = db.Column(db.String(100))
    sex = db.Column(db.String(10))
    birthdate = db.Column(db.Date)
    religion = db.Column(db.String(100))
    ms_email = db.Column(db.String(150))
    personal_email = db.Column(db.String(150))
    government_id = db.Column(db.String(80))
    contact_no = db.Column(db.String(30))
    home_address = db.Column(db.Text)
    present_address = db.Column(db.Text)
    zip_code = db.Column(db.String(10))

    # Academic
    college = db.Column(db.String(150))
    course = db.Column(db.String(150))
    gwa = db.Column(db.Numeric(4, 2))

    # Parents
    father_surname = db.Column(db.String(100))
    father_firstname = db.Column(db.String(100))
    father_middlename = db.Column(db.String(100))
    father_age = db.Column(db.Integer)
    father_contact = db.Column(db.String(30))
    father_occupation = db.Column(db.String(150))
    father_monthly_income = db.Column(db.Numeric(12, 2))
    mother_surname = db.Column(db.String(100))
    mother_firstname = db.Column(db.String(100))
    mother_middlename = db.Column(db.String(100))
    mother_age = db.Column(db.Integer)
    mother_contact = db.Column(db.String(30))
    mother_occupation = db.Column(db.String(150))
    mother_monthly_income = db.Column(db.Numeric(12, 2))

    # Family
    living_with_family = db.Column(db.String(10), default='Yes')
    guardian_name = db.Column(db.String(150))
    guardian_contact = db.Column(db.String(30))
    no_of_children_family = db.Column(db.Integer)

    # Education
    elem_school_name = db.Column(db.String(150))
    elem_school_address = db.Column(db.String(255))
    jhs_school_name = db.Column(db.String(150))
    jhs_school_address = db.Column(db.String(255))
    shs_school_name = db.Column(db.String(150))
    shs_school_address = db.Column(db.String(255))
    shs_strand = db.Column(db.String(100))
    shs_average = db.Column(db.Numeric(4, 2))
    shs_year_graduated = db.Column(db.Integer)
    shs_achievements = db.Column(db.Text)

    # Health
    height_cm = db.Column(db.Float)
    weight_kg = db.Column(db.Float)
    blood_type = db.Column(db.String(5))
    early_diseases = db.Column(db.Text)
    serious_accident = db.Column(db.Text)
    physical_handicaps = db.Column(db.Text)
    current_illness = db.Column(db.Text)

    # Status
    status = db.Column(db.String(20), default='Pending')
    submitted_at = db.Column(db.DateTime, default=datetime.utcnow)
    academic_year = db.Column(db.String(20))

    # Fuzzy AHP results
   
    ahp_recommended_scholarship = db.Column(db.String(100))
    ahp_evaluated_at = db.Column(db.DateTime)
    ahp_score = db.Column(db.Numeric(5, 4))
    ahp_score_breakdown = db.Column(db.Text)  # JSON

    # ML Prediction results
    prediction_label = db.Column(db.String(50))
    prediction_score = db.Column(db.Numeric(5, 4))
    predicted_at = db.Column(db.DateTime)

    def full_name(self):
        fn = (self.firstname or '').strip()
        sn = (self.surname or '').strip()
        return f"{fn} {sn}".strip() or f"Student #{self.id}"

    def to_applicant_data(self) -> ApplicantData:
        father_income = float(self.father_monthly_income or 0)
        mother_income = float(self.mother_monthly_income or 0)
        household_income = father_income + mother_income

        awards_count = 0
        if self.shs_achievements:
            achievements = self.shs_achievements
            for sep in [',', ';', '\n']:
                if sep in achievements:
                    awards_count = max(awards_count,
                        len([a for a in achievements.split(sep) if a.strip()]))
            if awards_count == 0 and achievements.strip():
                awards_count = 1

        return ApplicantData(
            applicant_id=self.id,
            gwa=float(self.gwa or 0),
            household_income=household_income,
            awards_count=awards_count,
            is_pwd=bool(self.is_pwd),
            is_indigent=bool(self.is_indigent),
            is_indigenous=bool(self.is_indigenous_group),
            is_solo_parent_dependent=bool(self.is_solo_parent_dependent)
        )


class EvaluationResultDB(db.Model):
    """Stores per-scholarship evaluation scores."""
    __tablename__ = "evaluation_results"
    id = db.Column(db.Integer, primary_key=True)
    application_id = db.Column(db.Integer, nullable=False)
    scholarship_id = db.Column(db.Integer, nullable=False)
    suitability_score = db.Column(db.Numeric(5, 4))
    gwa_score = db.Column(db.Numeric(5, 4))
    income_score = db.Column(db.Numeric(5, 4))
    awards_score = db.Column(db.Numeric(5, 4))
    pwd_score = db.Column(db.Numeric(5, 4))
    evaluated_at = db.Column(db.DateTime, default=datetime.utcnow)


class ApplicationDocument(db.Model):
    """Documents uploaded with an application."""
    __tablename__ = "application_documents"
    id = db.Column(db.Integer, primary_key=True)
    application_id = db.Column(db.Integer, nullable=False)
    document_type = db.Column(db.String(120), nullable=False)
    title = db.Column(db.String(150))
    description = db.Column(db.Text)
    file_name = db.Column(db.String(255), nullable=False)
    file_path = db.Column(db.String(255), nullable=False)
    uploaded_at = db.Column(db.DateTime, default=datetime.utcnow)


class ApplicationSibling(db.Model):
    """Siblings listed in an application."""
    __tablename__ = "application_siblings"
    id = db.Column(db.Integer, primary_key=True)
    application_id = db.Column(db.Integer, nullable=False)
    sibling_name = db.Column(db.String(150), nullable=False)
    sibling_age = db.Column(db.Integer)
    sibling_occupation = db.Column(db.String(150))


class AdminEvaluation(db.Model):
    """Admin manual evaluation ratings per application."""
    __tablename__ = "admin_evaluations"
    id = db.Column(db.Integer, primary_key=True)
    application_id = db.Column(db.Integer, nullable=False, unique=True)
    admin_id = db.Column(db.Integer)
    eval_gwa = db.Column(db.String(20))
    eval_indigency = db.Column(db.String(20))
    eval_pwd = db.Column(db.String(20))
    eval_indigenous = db.Column(db.String(20))
    eval_solo_parent = db.Column(db.String(20))
    eval_awards = db.Column(db.String(20))
    eval_cor = db.Column(db.String(20))
    remarks = db.Column(db.Text)
    evaluated_at = db.Column(db.DateTime, default=datetime.utcnow)


class User(db.Model):
    """User model for authentication (reads from PHP users table)."""
    __tablename__ = "users"
    id = db.Column(db.Integer, primary_key=True)
    name = db.Column(db.String(100), nullable=False)
    email = db.Column(db.String(100), nullable=False, unique=True)
    password = db.Column(db.String(255), nullable=False)
    role = db.Column(db.String(20), default='student')

class Applicants_Information(db.Model):
    __tablename__ = "applicants_information"
    id = db.Column(db.Integer, primary_key=True)
    student_id = db.Column(db.Integer, nullable=False)
    application_id = db.Column(db.Integer, db.ForeignKey('applications.id'), nullable=False) #newly added
    student_number = db.Column(db.String(50), nullable=False)

    # Special categories
    is_indigent = db.Column(db.Boolean, default=False)
    is_indigenous_group = db.Column(db.Boolean, default=False)
    is_solo_parent_dependent = db.Column(db.Boolean, default=False)
    is_pwd = db.Column(db.Boolean, default=False)

    # Personal
    surname = db.Column(db.String(100), nullable=False)
    firstname = db.Column(db.String(100), nullable=False)
    middlename = db.Column(db.String(100))
    citizenship = db.Column(db.String(100))
    sex = db.Column(db.String(10))
    birthdate = db.Column(db.Date)
    religion = db.Column(db.String(100))
    ms_email = db.Column(db.String(150))
    personal_email = db.Column(db.String(150))
    government_id = db.Column(db.String(80))
    contact_no = db.Column(db.String(30))
    home_address = db.Column(db.Text)
    present_address = db.Column(db.Text)
    zip_code = db.Column(db.String(10))

    # Academic
    college = db.Column(db.String(150))
    course = db.Column(db.String(150))
    gwa = db.Column(db.Numeric(4, 2))
    photo_path = db.Column(db.String(255))

    # Parents
    father_surname = db.Column(db.String(100))
    father_firstname = db.Column(db.String(100))
    father_middlename = db.Column(db.String(100))
    father_age = db.Column(db.Integer)
    father_contact = db.Column(db.String(30))
    father_occupation = db.Column(db.String(150))
    father_monthly_income = db.Column(db.Numeric(12, 2))
    mother_surname = db.Column(db.String(100))
    mother_firstname = db.Column(db.String(100))
    mother_middlename = db.Column(db.String(100))
    mother_age = db.Column(db.Integer)
    mother_contact = db.Column(db.String(30))
    mother_occupation = db.Column(db.String(150))
    mother_monthly_income = db.Column(db.Numeric(12, 2))

    # Family
    living_with_family = db.Column(db.String(10), default='Yes')
    guardian_name = db.Column(db.String(150))
    guardian_contact = db.Column(db.String(30))
    no_of_children_family = db.Column(db.Integer)

    # Education
    elem_school_name = db.Column(db.String(150))
    elem_school_address = db.Column(db.String(255))
    jh_school_name= db.Column(db.String(150))
    jh_school_address = db.Column(db.String(255))
    shs_school_name = db.Column(db.String(150))
    shs_school_address = db.Column(db.String(255))
    shs_strand = db.Column(db.String(100))
    shs_average= db.Column(db.Numeric(4, 2))
    shs_year_graduated= db.Column(db.Integer)
    shs_achievements = db.Column(db.Text)

    #Health
    height_cm=db.Column(db.Float)
    weight_kg=db.Column(db.Float)
    blood_type=db.Column(db.String(5))
    early_diseases=db.Column(db.Text)
    serious_accident=db.Column(db.Text)
    physical_handicap=db.Column(db.Text)
    current_illness=db.Column(db.Text)

    ahp_score = db.Column(db.Numeric(5, 4))
    ahp_score_breakdown = db.Column(db.Text)  # JSON

    #married student info
    is_married=db.Column(db.Boolean, default=False)
    spouse_surname=db.Column(db.String(100))
    spouse_firstname=db.Column(db.String(100))
    spouse_middlename=db.Column(db.String(100))
    spouse_address=db.Column(db.String(255))
    spouse_occupation=db.Column(db.String(150))
    children_boys=db.Column(db.Integer)
    children_girls=db.Column(db.Integer)
    eldest_child_age=db.Column(db.Integer)
    means_of_support=db.Column(db.String(255))
    years_married=db.Column(db.Integer)

    #Required docu
    course_description=db.Column(db.String(255))
    year_level=db.Column(db.String(50))
    semester=db.Column(db.String(20))
    cor_file=db.Column(db.String(255))
    gwa_in_rog=db.Column(db.String(20))
    rog_file=db.Column(db.String(255))

    #additional docu optional
    extra_certificates_desc=db.Column(db.String(255))
    extra_certificates_file=db.Column(db.String(255))
    mem_of_indi_file=db.Column(db.String(255))
    add_supp_docu_title=db.Column(db.String(255))
    add_supp_docu_desc=db.Column(db.Text)
    add_supp_docu_file=db.Column(db.String(255))

    #for PWD
    is_pwd=db.Column(db.Boolean, default=False)
    med_cert_file=db.Column(db.String(255))
    pwd_id_file=db.Column(db.String(255))


    # Status
    status = db.Column(db.String(20), default='Pending')
    academic_year = db.Column(db.String(20))  #EDITED
    submitted_at = db.Column(db.DateTime, default=datetime.utcnow)


with app.app_context():
    db.create_all()


# ==================== AUTHENTICATION ====================

def admin_required(f):
    """Decorator to require admin login for routes."""
    @wraps(f)
    def decorated_function(*args, **kwargs):
        if not session.get('admin_logged_in'):
            return redirect(url_for('admin_login'))
        return f(*args, **kwargs)
    return decorated_function


@app.route('/auto_login')
def auto_login():
    """Automatic login via PHP handoff - validates HMAC token."""
    email = request.args.get('email', '')
    name = request.args.get('name', '')
    ts = request.args.get('ts', '0')
    token = request.args.get('token', '')

    # Verify HMAC token
    expected = hmac.new(
        PHP_HANDOFF_SECRET.encode(),
        f"{email}|{ts}".encode(),
        hashlib.sha256
    ).hexdigest()

    # Token must match and be less than 30 seconds old
    if hmac.compare_digest(token, expected) and abs(time.time() - int(ts)) < 30:
        # Verify user exists as admin in database
        user = User.query.filter_by(email=email, role='admin').first()
        if user:
            session['admin_logged_in'] = True
            session['admin_id'] = user.id
            session['admin_name'] = user.name
            session['admin_email'] = user.email
            return redirect(url_for('admin_dashboard'))

    # Fallback to manual login
    return redirect(url_for('admin_login'))


@app.route('/login', methods=['GET', 'POST'])
def admin_login():
    """Admin login page."""
    error = None
    if request.method == 'POST':
        email = request.form.get('email', '').strip()
        password = request.form.get('password', '')
        
        # Find admin user
        user = User.query.filter_by(email=email, role='admin').first()
        
        if user:
            # Check password (supports both bcrypt hash and plain text for legacy)
            import bcrypt
            try:
                if user.password.startswith('$2'):
                    # bcrypt hash
                    if bcrypt.checkpw(password.encode('utf-8'), user.password.encode('utf-8')):
                        session['admin_logged_in'] = True
                        session['admin_id'] = user.id
                        session['admin_name'] = user.name
                        session['admin_email'] = user.email
                        return redirect(url_for('admin_dashboard'))
                else:
                    # Plain text (legacy - should be migrated)
                    if password == user.password:
                        session['admin_logged_in'] = True
                        session['admin_id'] = user.id
                        session['admin_name'] = user.name
                        session['admin_email'] = user.email
                        return redirect(url_for('admin_dashboard'))
            except Exception:
                pass
        
        error = 'Invalid email or password'
    
    return render_template('admin_login.html', error=error)


@app.route('/logout')
def admin_logout():
    """Secure admin logout - clears session and redirects to PHP index."""
    # Clear all session data
    session.clear()
    
    # Redirect to main PHP login page
    return redirect('http://127.0.0.1/ScholarshipManagementSystem/index.php')


@app.route('/api/admin/photo', methods=['GET', 'POST'])
@admin_required
def admin_photo():
    """Upload/load admin profile photo (stored in student_profiles.photo_path)."""
    admin_id = session.get('admin_id')
    if not admin_id:
        return jsonify({'success': False, 'error': 'Unauthorized'}), 401

    if request.method == 'GET':
        row = db.session.execute(
            db.text("SELECT photo_path FROM student_profiles WHERE user_id = :uid LIMIT 1"),
            {'uid': admin_id}
        ).fetchone()
        return jsonify({'success': True, 'photo_path': row[0] if row and row[0] else None})

    file = request.files.get('photo')
    if not file or not file.filename:
        return jsonify({'success': False, 'error': 'No file uploaded'}), 400

    ext = os.path.splitext(file.filename)[1].lower()
    if ext not in ('.jpg', '.jpeg', '.png', '.gif', '.webp'):
        return jsonify({'success': False, 'error': 'Invalid image format'}), 400

    safe_name = secure_filename(f"admin_{admin_id}_{int(time.time())}{ext}")
    save_dir = os.path.join(UPLOAD_FOLDER, 'admin_photos')
    os.makedirs(save_dir, exist_ok=True)
    abs_path = os.path.join(save_dir, safe_name)
    file.save(abs_path)
    rel_path = os.path.join('uploads', 'admin_photos', safe_name).replace('\\', '/')

    existing = db.session.execute(
        db.text("SELECT id FROM student_profiles WHERE user_id = :uid LIMIT 1"),
        {'uid': admin_id}
    ).fetchone()
    if existing:
        db.session.execute(
            db.text("UPDATE student_profiles SET photo_path = :p, updated_at = NOW() WHERE user_id = :uid"),
            {'p': rel_path, 'uid': admin_id}
        )
    else:
        db.session.execute(
            db.text(
                "INSERT INTO student_profiles (user_id, photo_path, created_at, updated_at) "
                "VALUES (:uid, :p, NOW(), NOW())"
            ),
            {'uid': admin_id, 'p': rel_path}
        )
    db.session.commit()

    return jsonify({'success': True, 'photo_path': rel_path})


# ==================== HELPER: Evaluate one application against all scholarships ====================

def evaluate_application(application: Application) -> dict:
    """
    Run Fuzzy AHP for one application and persist result to:
    - applications
    - applicants_information (matched by application_id)
    """
    applicant_data = application.to_applicant_data()
    normalized = fuzzy_engine.normalize_applicant(applicant_data)
    fuzzy_mem = fuzzy_engine.fuzzify_applicant(normalized)
    defuzzified = fuzzy_engine.defuzzify_all(fuzzy_mem, 'weighted_average')

    scholarships = Scholarship.query.filter_by(status='active').all()
    if not scholarships:
        scholarships = Scholarship.query.all()

    results = []
    for sch in scholarships:
        weights = sch.get_weights_dict()
        score = sum(defuzzified.get(c, 0) * w for c, w in weights.items())
        score = round(max(0.0, min(1.0, score)), 4)

        EvaluationResultDB.query.filter_by(
            application_id=application.id,
            scholarship_id=sch.id
        ).delete()

        db.session.add(EvaluationResultDB(
            application_id=application.id,
            scholarship_id=sch.id,
            suitability_score=score,
            gwa_score=round(defuzzified.get('gwa', 0), 4),
            income_score=round(defuzzified.get('income', 0), 4),
            awards_score=round(defuzzified.get('awards', 0), 4),
            pwd_score=round(defuzzified.get('pwd', 0), 4),
            evaluated_at=datetime.utcnow()
        ))

        results.append({
            'scholarship_id': sch.id,
            'scholarship_name': sch.name,
            'score': score,
            'percentage': score_to_percentage(score),
            'gwa_score': round(defuzzified.get('gwa', 0), 4),
            'income_score': round(defuzzified.get('income', 0), 4),
            'awards_score': round(defuzzified.get('awards', 0), 4),
            'pwd_score': round(defuzzified.get('pwd', 0), 4),
        })

    results.sort(key=lambda r: r['score'], reverse=True)
    best = results[0] if results else None

    application.ahp_recommended_scholarship = best['scholarship_name'] if best else None
    application.ahp_evaluated_at = datetime.utcnow()
    application.ahp_score = best['score'] if best else None
    application.ahp_score_breakdown = json.dumps(results)

    # Mirror score into applicants_information for the same submitted application.
    db.session.execute(
        db.text(
            """
            UPDATE applicants_information
            SET ahp_score = :score,
                ahp_recommended_scholarship = :recommended
            WHERE application_id = :application_id
            """
        ),
        {
            'score': f"{best['score']:.4f}" if best else None,
            'recommended': best['scholarship_name'] if best else None,
            'application_id': application.id,
        }
    )

    db.session.commit()

    try:
        if best:
            email_queue_helper.queue_fuzzy_ahp_result(
                application.id,
                best['score'],
                best['scholarship_name']
            )
    except Exception as eq_err:
        print(f"[email_queue] AHP result email failed for app #{application.id}: {eq_err}")

    return {
        'application_id': application.id,
        'applicant_name': application.full_name(),
        'best_match': best,
        'all_results': results,
        'normalized': {k: round(v, 4) for k, v in normalized.items()},
        'defuzzified': {k: round(v, 4) for k, v in defuzzified.items()},
    }


# ==================== PAGE ROUTES ====================

def _compute_prediction_label(gwa_value):
    """Rule-based ML prediction mirroring app.py's determine_training_label().
    Uses GWA thresholds from the ML engine:
      - GWA > 3.0  → At-Risk
      - GWA ≤ 1.50 → Potential Dean's Lister
      - Otherwise   → On-Time Graduate
    Returns (label_string, confidence_score).
    """
    if gwa_value is None:
        return None, None
    gwa = float(gwa_value)
    if gwa > 3.0:
        # Higher GWA (worse) → higher risk confidence
        conf = min(0.95, 0.60 + (gwa - 3.0) * 0.15)
        return 'At-Risk', round(conf, 4)
    elif gwa <= 1.50:
        # Lower GWA (better) → higher dean's lister confidence
        conf = min(0.95, 0.70 + (1.50 - gwa) * 0.30)
        return "Potential Dean's Lister", round(conf, 4)
    else:
        # Middle range → On-Time Graduate
        conf = round(0.65 + (3.0 - gwa) * 0.10, 4)
        return 'On-Time Graduate', min(0.95, conf)


def _run_ml_predictions(applications):
    """Auto-populate prediction_label for evaluated applications that lack one.
    First tries the ML microservice (app.py at port 5001), falls back to rule-based.
    Returns the number of newly predicted applications.
    """
    import requests as http_requests

    need_prediction = [a for a in applications if a.ahp_score is not None and not a.prediction_label and a.gwa]
    if not need_prediction:
        return 0

    ml_available = False
    try:
        resp = http_requests.get('http://127.0.0.1:5001/api/model/info', timeout=2,
                                 headers={'X-API-Key': 'tsu-ml-api-key-2026-dev'})
        if resp.status_code == 200:
            ml_available = True
    except Exception:
        pass

    count = 0
    for a in need_prediction:
        label, score = None, None

        # Try ML microservice first
        if ml_available:
            try:
                resp = http_requests.post(
                    f'http://127.0.0.1:5001/api/predict/{a.student_id}',
                    timeout=5,
                    headers={'X-API-Key': 'tsu-ml-api-key-2026-dev'}
                )
                if resp.status_code == 200:
                    data = resp.json()
                    label = data.get('prediction', {}).get('label')
                    score = data.get('prediction', {}).get('confidence')
            except Exception:
                pass

        # Fallback to rule-based prediction
        if not label:
            label, score = _compute_prediction_label(a.gwa)

        if label:
            a.prediction_label = label
            a.prediction_score = score
            a.predicted_at = datetime.utcnow()
            count += 1

    if count > 0:
        try:
            db.session.commit()
            # Queue prediction email notifications for newly predicted scholars (async)
            for a in need_prediction:
                if a.prediction_label:
                    try:
                        email_queue_helper.queue_prediction_result(
                            a.id, a.prediction_label, a.prediction_score
                        )
                    except Exception:
                        pass
        except Exception:
            db.session.rollback()

    return count


def _merge_dashboard_applications(base_apps, selected_ay=None):
    """
    Merge Application rows with applicants_information rows for dashboard display.
    Uses applications.id for actions, while preferring applicants_information values
    for displayed student/application fields when available.
    """
    app_ids = [a.id for a in base_apps]
    ai_rows = []

    if app_ids:
        id_csv = ",".join(str(int(i)) for i in app_ids)
        ai_rows.extend(
            db.session.execute(
                db.text(
                    f"""
                    SELECT id, application_id, student_number, surname, firstname, middlename,
                           course, gwa, status, submitted_at, ahp_score, ahp_recommended_scholarship, year_level
                    FROM applicants_information
                    WHERE application_id IN ({id_csv})
                    """
                )
            ).fetchall()
        )

    # Also include applicants_information rows by AY filter so they are visible
    # in Pending/All Applications even if not returned from applications query.
    if selected_ay:
        ai_rows.extend(
            db.session.execute(
                db.text(
                    """
                    SELECT id, application_id, student_number, surname, firstname, middlename,
                           course, gwa, status, submitted_at, ahp_score, ahp_recommended_scholarship, year_level
                    FROM applicants_information
                    WHERE academic_year = :ay
                    """
                ),
                {'ay': selected_ay}
            ).fetchall()
        )
    else:
        ai_rows.extend(
            db.session.execute(
                db.text(
                    """
                    SELECT id, application_id, student_number, surname, firstname, middlename,
                           course, gwa, status, submitted_at, ahp_score, ahp_recommended_scholarship, year_level
                    FROM applicants_information
                    """
                )
            ).fetchall()
        )

    ai_by_app_id = {}
    for ai in ai_rows:
        ai_app_id = ai[1]
        current = ai_by_app_id.get(ai_app_id)
        if current is None:
            ai_by_app_id[ai_app_id] = ai
            continue
        current_ts = current[9] or datetime.min
        ai_ts = ai[9] or datetime.min
        if ai_ts > current_ts or (ai_ts == current_ts and (ai[0] or 0) > (current[0] or 0)):
            ai_by_app_id[ai_app_id] = ai

    merged = []
    base_id_set = set(app_ids)
    for app in base_apps:
        ai = ai_by_app_id.get(app.id)
        row = {
            'id': app.id,
            'application_id': app.id,
            'student_id': app.student_id,
            'student_number': app.student_number,
            'surname': app.surname,
            'firstname': app.firstname,
            'middlename': app.middlename,
            'course': app.course,
            'gwa': app.gwa,
            'status': app.status,
            'submitted_at': app.submitted_at,
            'ahp_score': app.ahp_score,
            'ahp_recommended_scholarship': app.ahp_recommended_scholarship,
            'prediction_label': app.prediction_label,
            'prediction_score': app.prediction_score,
            'year_level': None,
        }

        if ai:
            ai_map = {
                'student_number': ai[2],
                'surname': ai[3],
                'firstname': ai[4],
                'middlename': ai[5],
                'course': ai[6],
                'gwa': ai[7],
                'status': ai[8],
                'submitted_at': ai[9],
                'year_level': ai[12],
            }
            for key, val in ai_map.items():
                if val is None:
                    continue
                if isinstance(val, str) and not val.strip():
                    continue
                row[key] = val

            ai_score = ai[10]
            if ai_score not in (None, ''):
                try:
                    row['ahp_score'] = float(ai_score)
                except (ValueError, TypeError):
                    pass

            rec = ai[11]
            if rec not in (None, ''):
                row['ahp_recommended_scholarship'] = rec

        view = SimpleNamespace(**row)
        view.full_name = lambda v=view: f"{(v.firstname or '').strip()} {(v.surname or '').strip()}".strip() or f"Student #{v.id}"
        merged.append(view)

    # Add ai-only rows that are missing from applications result set.
    for ai_app_id, ai in ai_by_app_id.items():
        if ai_app_id in base_id_set:
            continue
        row = {
            'id': ai_app_id,
            'application_id': ai_app_id,
            'student_id': None,
            'student_number': ai[2],
            'surname': ai[3],
            'firstname': ai[4],
            'middlename': ai[5],
            'course': ai[6],
            'gwa': ai[7],
            'status': ai[8] or 'Pending',
            'submitted_at': ai[9],
            'ahp_score': None,
            'ahp_recommended_scholarship': ai[11],
            'prediction_label': None,
            'prediction_score': None,
            'year_level': ai[12],
        }
        if ai[10] not in (None, ''):
            try:
                row['ahp_score'] = float(ai[10])
            except (ValueError, TypeError):
                row['ahp_score'] = None
        view = SimpleNamespace(**row)
        view.full_name = lambda v=view: f"{(v.firstname or '').strip()} {(v.surname or '').strip()}".strip() or f"Student #{v.id}"
        merged.append(view)

    merged.sort(key=lambda x: x.submitted_at or datetime.min, reverse=True)
    return merged


@app.route('/')
def admin_dashboard():
    """Main admin dashboard - uses real applications table with academic year filtering."""
    # ---- Academic Year Filtering ----
    # Default to current AY based on calendar (June-May cycle)
    from datetime import date
    today = date.today()
    if today.month >= 6:  # June onwards = start of new AY
        default_ay = f"{today.year}-{today.year + 1}"
    else:
        default_ay = f"{today.year - 1}-{today.year}"

    active_ay = None
    try:
        row = db.session.execute(
            db.text("SELECT setting_value FROM global_settings WHERE setting_key = 'active_academic_year' LIMIT 1")
        ).fetchone()
        if row:
            active_ay = row[0]
    except Exception:
        pass
    selected_ay = request.args.get('ay', active_ay or default_ay)

    # Fetch distinct academic years for dropdown
    ay_rows = []
    try:
        ay_rows = db.session.execute(
            db.text("SELECT DISTINCT academic_year FROM applications WHERE academic_year IS NOT NULL ORDER BY academic_year DESC")
        ).fetchall()
    except Exception:
        pass
    academic_years = [r[0] for r in ay_rows if r[0]]

    
    # Build base query EDIT THIS
    # Always include applications table rows in dashboard lists.
    # AY filtering is still applied when merging applicants_information rows.
    base_applications = Application.query.order_by(Application.submitted_at.desc()).all()


    # if selected_ay:
    #    if selected_ay == "2024-2025":
    #        applications = Applicants_Information.query.order_by(
    #            Applicants_Information.submitted_at.desc()
    #        ).all()
    #    else:
    #        applications = Application.query.filter_by(
    #            academic_year=selected_ay
    #        ).order_by(
    #            Application.submitted_at.desc()
    #        ).all() */
   
    scholarships = Scholarship.query.all()

    # ---- Auto-run ML predictions for evaluated apps without labels ----
    _run_ml_predictions(base_applications)

    # ---- Merge applications + applicants_information for dashboard display ----
    applications = _merge_dashboard_applications(base_applications, selected_ay)
    scholarship_name_map = { (s.name or '').strip().lower(): (s.name or '').strip() for s in scholarships if s.name }
    for a in applications:
        rec = (a.ahp_recommended_scholarship or '').strip()
        if not rec:
            continue
        canonical = scholarship_name_map.get(rec.lower())
        a.ahp_recommended_scholarship = canonical if canonical else None

    # ---- Status counts ----
    pending = [a for a in applications if (a.status or '').lower() == 'pending']
    all_applications = [a for a in applications if (a.status or '').lower() != 'pending']
    scored_apps = [a for a in applications if a.ahp_score is not None]
    evaluated_status = [a for a in applications if (a.status or '').lower() in ('in progress', 'evaluated')]
    accepted = [a for a in applications if (a.status or '').lower() in ('approved', 'accepted')]
    rejected = [a for a in applications if (a.status or '').lower() == 'rejected']

    # ---- Prediction KPIs (now populated by _run_ml_predictions) ----
    at_risk_pred = [a for a in applications if (a.prediction_label or '').lower() == 'at-risk']
    deans_listers = [a for a in applications if (a.prediction_label or '').lower() == "potential dean's lister"]
    on_time_grads = [a for a in applications if (a.prediction_label or '').lower() == 'on-time graduate']

    # ---- Chart Data: Prediction Distribution ----
    not_predicted = [a for a in applications if not a.prediction_label]
    prediction_dist = {
        'labels': ['At-Risk', "On-Time Graduate", "Potential Dean's Lister", 'Not Predicted'],
        'counts': [
            len(at_risk_pred),
            len(on_time_grads),
            len(deans_listers),
            len(not_predicted),
        ]
    }

    # ----- Chart Data: GWA Distribution -----
    gwa_bins = {'1.00-1.50': 0, '1.51-2.00': 0, '2.01-2.50': 0, '2.51-3.00': 0, '3.01+': 0}
    for a in scored_apps:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is None:
            continue
        if gwa <= 1.50:
            gwa_bins['1.00-1.50'] += 1
        elif gwa <= 2.00:
            gwa_bins['1.51-2.00'] += 1
        elif gwa <= 2.50:
            gwa_bins['2.01-2.50'] += 1
        elif gwa <= 3.00:
            gwa_bins['2.51-3.00'] += 1
        else:
            gwa_bins['3.01+'] += 1
    gwa_distribution = {
        'labels': list(gwa_bins.keys()),
        'counts': list(gwa_bins.values())
    }

    # ----- Chart Data: At-Risk Scholars (GWA > 2.5) -----
    at_risk_scholars = []
    for a in scored_apps:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None and gwa > 2.5:
            at_risk_scholars.append({
                'name': a.full_name(),
                'gwa': round(gwa, 2),
                'course': a.course or 'Unknown'
            })
    at_risk_scholars.sort(key=lambda x: x['gwa'], reverse=True)
    at_risk_scholars = at_risk_scholars[:10]

    # ----- Chart Data: Top Performers (GWA <= 1.75, sorted by AHP score) -----
    top_performers = []
    for a in scored_apps:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None and gwa <= 1.75 and a.ahp_score:
            top_performers.append({
                'name': a.full_name(),
                'gwa': round(gwa, 2),
                'score': round(float(a.ahp_score) * 100, 1),
                'course': a.course or 'Unknown'
            })
    top_performers.sort(key=lambda x: x['score'], reverse=True)
    top_performers = top_performers[:10]

    # ----- Chart Data: Scholarship Distribution (Approved by program) -----
    scho_dist = {}
    for a in accepted:
        sname = a.ahp_recommended_scholarship or 'Unassigned'
        scho_dist[sname] = scho_dist.get(sname, 0) + 1
    scholarship_dist = {
        'labels': list(scho_dist.keys()) if scho_dist else ['No Data'],
        'counts': list(scho_dist.values()) if scho_dist else [0]
    }

    # ----- Chart Data: Status by Course (Stacked bar) -----
    status_by_course = {}
    for a in applications:
        c = a.course or 'Unknown'
        s = (a.status or 'Pending').capitalize()
        if c not in status_by_course:
            status_by_course[c] = {}
        status_by_course[c][s] = status_by_course[c].get(s, 0) + 1

    # ----- Analytics Data: GWA by Course -----
    course_gwa = {}
    for a in scored_apps:
        c = a.course or 'Unknown'
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None:
            if c not in course_gwa:
                course_gwa[c] = []
            course_gwa[c].append(gwa)
    gwa_by_course = {
        'labels': list(course_gwa.keys()),
        'averages': [round(sum(v)/len(v), 2) for v in course_gwa.values()]
    }

    # ----- Analytics Data: Prediction by Course -----
    pred_by_course = {}
    for a in applications:
        c = a.course or 'Unknown'
        label = a.prediction_label or 'Not Predicted'
        if c not in pred_by_course:
            pred_by_course[c] = {}
        pred_by_course[c][label] = pred_by_course[c].get(label, 0) + 1

    # ----- Analytics Data: Application Trend -----
    from collections import OrderedDict
    monthly_trend = OrderedDict()
    for a in applications:
        if a.submitted_at:
            key = a.submitted_at.strftime('%Y-%m')
            monthly_trend[key] = monthly_trend.get(key, 0) + 1
    app_trend = {
        'labels': list(monthly_trend.keys()),
        'counts': list(monthly_trend.values())
    }

    # ----- Analytics: Score Distribution (AHP scores histogram) -----
    score_bins = {'0-20%': 0, '21-40%': 0, '41-60%': 0, '61-80%': 0, '81-100%': 0}
    for a in scored_apps:
        if a.ahp_score:
            pct = float(a.ahp_score) * 100
            if pct <= 20:
                score_bins['0-20%'] += 1
            elif pct <= 40:
                score_bins['21-40%'] += 1
            elif pct <= 60:
                score_bins['41-60%'] += 1
            elif pct <= 80:
                score_bins['61-80%'] += 1
            else:
                score_bins['81-100%'] += 1
    score_distribution = {
        'labels': list(score_bins.keys()),
        'counts': list(score_bins.values())
    }

    return render_template('in.html',
        applications=applications,
        all_applications=all_applications,
        scholarships=scholarships,
        pending=pending,
        evaluated=scored_apps,
        scholars=scored_apps,
        total_apps=len(applications),
        pending_count=len(pending),
        evaluated_count=len(evaluated_status),
        approved_count=len(accepted),
        rejected_count=len(rejected),
        total_scho=len(scholarships),
        avg_score=round(sum(float(a.ahp_score or 0) for a in scored_apps) / max(len(scored_apps), 1) * 100),
        gwa_distribution=gwa_distribution,
        at_risk_scholars=at_risk_scholars,
        top_performers=top_performers,
        # AY filtering
        academic_years=academic_years,
        selected_ay=selected_ay,
        active_ay=active_ay or '',
        # Prediction KPIs
        at_risk_count=len(at_risk_pred),
        deans_lister_count=len(deans_listers),
        on_time_grad_count=len(on_time_grads),
        prediction_dist=prediction_dist,
        # Analytics data
        gwa_by_course=gwa_by_course,
        pred_by_course=pred_by_course,
        app_trend=app_trend,
        # New chart data
        scholarship_dist=scholarship_dist,
        status_by_course=status_by_course,
        score_distribution=score_distribution,
    )


# ==================== APPLICANTS DISPLAY ====================

@app.route("/api/applicant/<int:id>")
def get_applicant(id):

    applicant = Applicants_Information.query.get_or_404(id)

    return {
        "id": applicant.id,
        "student_number": applicant.student_number,
        "surname": applicant.surname or "",
        "firstname": applicant.firstname or "",
        "middlename": applicant.middlename or "",
        "course": applicant.course or "",
        "gwa": str(applicant.gwa) if applicant.gwa else "",
        "photo": applicant.photo or "",

        # Documents
        "cor_file": applicant.cor_file or "",
        "rog_file": applicant.rog_file or "",
        "med_cert_file": applicant.med_cert_file or "",
        "pwd_id_file": applicant.pwd_id_file or "",
        "extra_certificates_file": applicant.extra_certificates_file or ""
    }


# ==================== EVALUATE ROUTES ====================

@app.route('/evaluate/<int:application_id>')
def evaluate_single(application_id):
    """Legacy route: open criteria-evaluation screen instead of auto-evaluating."""
    return redirect(url_for('evaluate_review', application_id=application_id))


@app.route('/evaluate_review/<int:application_id>')
@admin_required
def evaluate_review(application_id):
    """Show the full application form with criteria/documents/evaluation table."""
    application = Application.query.get_or_404(application_id)
    documents = ApplicationDocument.query.filter_by(application_id=application_id).all()
    siblings = ApplicationSibling.query.filter_by(application_id=application_id).all()
    existing_eval = AdminEvaluation.query.filter_by(application_id=application_id).first()

    # Get photo from student_profiles via raw SQL (different table structure)
    photo_url = None
    try:
        result = db.session.execute(
            db.text('SELECT photo_path FROM student_profiles WHERE user_id = :uid'),
            {'uid': application.student_id}
        ).fetchone()
        if result and result[0]:
            photo_url = result[0]
    except Exception:
        pass

    return render_template('evaluate_review.html',
        app=application,
        documents=documents,
        siblings=siblings,
        existing=existing_eval,
        photo_url=photo_url,
    )


@app.route('/api/evaluate_review/<int:application_id>')
@admin_required
def api_evaluate_review(application_id):
    """JSON API: return full application data for the evaluation modal."""
    application = Application.query.get_or_404(application_id)
    documents = ApplicationDocument.query.filter_by(application_id=application_id).all()
    siblings = ApplicationSibling.query.filter_by(application_id=application_id).all()
    existing_eval = AdminEvaluation.query.filter_by(application_id=application_id).first()

    # Get photo from student_profiles
    photo_url = None
    try:
        result = db.session.execute(
            db.text('SELECT photo_path FROM student_profiles WHERE user_id = :uid'),
            {'uid': application.student_id}
        ).fetchone()
        if result and result[0]:
            photo_url = result[0]
    except Exception:
        pass

    # Build documents by type from application_documents table
    docs_by_type = {}
    for doc in documents:
        dt = doc.document_type
        if dt not in docs_by_type:
            docs_by_type[dt] = []
        docs_by_type[dt].append({
            'file_name': doc.file_name,
            'file_path': doc.file_path,
        })

    # Also pull inline document files from applicants_information as fallback
    try:
        ai = db.session.execute(
            db.text('''SELECT cor_file, rog_file, med_cert_file, pwd_id_file,
                       extra_certificates_file, mem_of_indi_file,
                       add_supp_docu_file, add_supp_docu_title
                       FROM applicants_information
                       WHERE application_id = :aid LIMIT 1'''),
            {'aid': application_id}
        ).fetchone()
        if ai:
            inline_map = [
                (ai[0], 'COR', 'Certificate of Registration'),
                (ai[1], 'ROG', 'Record of Grades'),
                (ai[2], 'PWD Medical Certificate', 'Medical Certificate'),
                (ai[3], 'PWD ID', 'PWD ID'),
                (ai[4], 'Extracurricular Certificates', 'Extracurricular Certificates'),
                (ai[5], 'Indigenous Group Proof', 'Membership of Indigenous Group'),
                (ai[6], 'Additional Supporting Document', ai[7] or 'Supporting Document'),
            ]
            for file_path, doc_type, label in inline_map:
                if file_path and doc_type not in docs_by_type:
                    docs_by_type[doc_type] = [{'file_name': label, 'file_path': file_path}]
    except Exception:
        pass

    return jsonify({
        'success': True,
        'application': {
            'id': application.id,
            'student_id': application.student_id,
            'student_number': application.student_number,
            'full_name': application.full_name(),
            'surname': application.surname or '',
            'firstname': application.firstname or '',
            'middlename': application.middlename or '',
            'citizenship': application.citizenship or '',
            'sex': application.sex or '',
            'birthdate': application.birthdate.strftime('%Y-%m-%d') if application.birthdate else '',
            'religion': application.religion or '',
            'ms_email': application.ms_email or '',
            'personal_email': application.personal_email or '',
            'government_id': application.government_id or '',
            'contact_no': application.contact_no or '',
            'home_address': application.home_address or '',
            'present_address': application.present_address or '',
            'zip_code': application.zip_code or '',
            'college': application.college or '',
            'course': application.course or '',
            'gwa': str(application.gwa) if application.gwa else '',
            'is_indigent': bool(application.is_indigent),
            'is_indigenous_group': bool(application.is_indigenous_group),
            'is_solo_parent_dependent': bool(application.is_solo_parent_dependent),
            'is_pwd': bool(application.is_pwd),
            'father_surname': application.father_surname or '',
            'father_firstname': application.father_firstname or '',
            'father_middlename': application.father_middlename or '',
            'father_age': application.father_age or '',
            'father_contact': application.father_contact or '',
            'father_occupation': application.father_occupation or '',
            'father_monthly_income': str(application.father_monthly_income) if application.father_monthly_income else '',
            'mother_surname': application.mother_surname or '',
            'mother_firstname': application.mother_firstname or '',
            'mother_middlename': application.mother_middlename or '',
            'mother_age': application.mother_age or '',
            'mother_contact': application.mother_contact or '',
            'mother_occupation': application.mother_occupation or '',
            'mother_monthly_income': str(application.mother_monthly_income) if application.mother_monthly_income else '',
            'living_with_family': application.living_with_family or 'Yes',
            'guardian_name': application.guardian_name or '',
            'guardian_contact': application.guardian_contact or '',
            'no_of_children_family': application.no_of_children_family or '',
            'shs_achievements': application.shs_achievements or '',
            'elem_school_name': application.elem_school_name or '',
            'elem_school_address': application.elem_school_address or '',
            'jhs_school_name': application.jhs_school_name or '',
            'jhs_school_address': application.jhs_school_address or '',
            'shs_school_name': application.shs_school_name or '',
            'shs_school_address': application.shs_school_address or '',
            'shs_strand': application.shs_strand or '',
            'shs_average': str(application.shs_average) if application.shs_average else '',
            'shs_year_graduated': str(application.shs_year_graduated) if application.shs_year_graduated else '',
            'height_cm': str(application.height_cm) if application.height_cm else '',
            'weight_kg': str(application.weight_kg) if application.weight_kg else '',
            'blood_type': application.blood_type or '',
            'early_diseases': application.early_diseases or '',
            'serious_accident': application.serious_accident or '',
            'physical_handicaps': application.physical_handicaps or '',
            'current_illness': application.current_illness or '',
        },
        'photo_url': photo_url,
        'documents': docs_by_type,
        'siblings': [{'name': s.sibling_name, 'age': s.sibling_age or '', 'occupation': s.sibling_occupation or ''} for s in siblings],
        'existing_eval': {
            'eval_gwa': existing_eval.eval_gwa or '',
            'eval_indigency': existing_eval.eval_indigency or '',
            'eval_pwd': existing_eval.eval_pwd or '',
            'eval_indigenous': existing_eval.eval_indigenous or '',
            'eval_solo_parent': existing_eval.eval_solo_parent or '',
            'eval_awards': existing_eval.eval_awards or '',
            'eval_cor': existing_eval.eval_cor or '',
            'remarks': existing_eval.remarks or '',
        } if existing_eval else None,
    })


@app.route('/evaluate_review/<int:application_id>/submit', methods=['POST'])
@admin_required
def submit_evaluation(application_id):
    """Save admin evaluation ratings for an application."""
    application = Application.query.get_or_404(application_id) 

    existing = AdminEvaluation.query.filter_by(application_id=application_id).first()
    if existing:
        existing.eval_gwa = request.form.get('eval_gwa', '')
        existing.eval_indigency = request.form.get('eval_indigency', '')
        existing.eval_pwd = request.form.get('eval_pwd', '')
        existing.eval_indigenous = request.form.get('eval_indigenous', '')
        existing.eval_solo_parent = request.form.get('eval_solo_parent', '')
        existing.eval_awards = request.form.get('eval_awards', '')
        existing.eval_cor = request.form.get('eval_cor', '')
        existing.remarks = request.form.get('remarks', '')
        existing.admin_id = session.get('admin_id')
        existing.evaluated_at = datetime.utcnow()
    else:
        new_eval = AdminEvaluation(
            application_id=application_id,
            admin_id=session.get('admin_id'),
            eval_gwa=request.form.get('eval_gwa', ''),
            eval_indigency=request.form.get('eval_indigency', ''),
            eval_pwd=request.form.get('eval_pwd', ''),
            eval_indigenous=request.form.get('eval_indigenous', ''),
            eval_solo_parent=request.form.get('eval_solo_parent', ''),
            eval_awards=request.form.get('eval_awards', ''),
            eval_cor=request.form.get('eval_cor', ''),
            remarks=request.form.get('remarks', ''),
        )
        db.session.add(new_eval)

    # Run AHP only after admin criteria has been submitted.
    ahp_computed = False
    try:
        evaluate_application(application)
        ahp_computed = True
    except Exception:
        ahp_computed = False

    # Move application out of Pending only when AHP evaluation succeeds.
    if ahp_computed:
        # DB enum supports: Pending, In Progress, Approved, Rejected.
        # Use "In Progress" as the persisted evaluated state.
        application.status = 'In Progress'
        db.session.execute(
            db.text(
                """
                UPDATE applicants_information
                SET status = 'In Progress'
                WHERE application_id = :application_id
                """
            ),
            {'application_id': application_id}
        )

    db.session.commit()

    # Return JSON if requested via AJAX
    if request.headers.get('X-Requested-With') == 'XMLHttpRequest':
        return jsonify({
            'success': True,
            'message': 'Evaluation saved successfully.',
            'application_id': application_id,
            'status': application.status,
            'status_label': 'Evaluated' if application.status == 'In Progress' else application.status,
        })

    return redirect('/')


@app.route('/evaluate/batch', methods=['POST'])
def evaluate_batch():
    """Evaluate only applications that already have admin criteria evaluation."""
    pending = Application.query.filter_by(status='Pending').all()
    for application in pending:
        try:
            existing_eval = AdminEvaluation.query.filter_by(application_id=application.id).first()
            if not existing_eval:
                continue
            evaluate_application(application)
        except Exception:
            pass
    return redirect('/')


@app.route('/decision/<int:id>/<action>', methods=['POST'])
def decision(id, action):
    application = Application.query.get_or_404(id)
    if action == 'accept':
        application.status = 'Approved'
    elif action == 'reject':
        application.status = 'Rejected'
    else:
        application.status = 'Pending'

    # Keep applicants_information status in sync for dashboard merge views.
    db.session.execute(
        db.text(
            """
            UPDATE applicants_information
            SET status = :status
            WHERE application_id = :application_id
            """
        ),
        {'status': application.status, 'application_id': id}
    )
    db.session.commit()

    # Queue approved / rejected email notification (async)
    try:
        if action == 'accept':
            scholarship_name = application.ahp_recommended_scholarship or ''
            email_queue_helper.queue_application_approved(id, scholarship_name)
        elif action == 'reject':
            email_queue_helper.queue_application_rejected(id)
    except Exception as eq_err:
        print(f"[email_queue] Decision email failed for app #{id}: {eq_err}")

    if request.headers.get('X-Requested-With') == 'XMLHttpRequest':
        return jsonify({
            'success': True,
            'application_id': id,
            'status': application.status,
            'status_label': 'Evaluated' if application.status == 'In Progress' else application.status,
        })
    return redirect('/')


# ==================== SCHOLARSHIP CRUD ====================

@app.route('/add_scholarship', methods=['POST'])
def add_scholarship():
    try:
        name = request.form.get('name', '').strip()
        if not name:
            return redirect('/')

        description = request.form.get('description', '')
        status = request.form.get('status', 'active').strip() or 'active'

        # Safe int conversion — fall back to 0
        try:
            amount = int(request.form.get('amount', 0) or 0)
        except (ValueError, TypeError):
            amount = 0

        try:
            slots = int(request.form.get('slots', 0) or 0)
        except (ValueError, TypeError):
            slots = 0

        # Safe deadline parsing
        deadline_str = request.form.get('deadline', '').strip()
        if deadline_str:
            deadline = datetime.strptime(deadline_str, '%Y-%m-%d').date()
        else:
            deadline = datetime.utcnow().date()

        # Safe weight parsing
        try:
            w_gwa = int(request.form.get('weight_gwa', 30) or 30)
        except (ValueError, TypeError):
            w_gwa = 30
        try:
            w_income = int(request.form.get('weight_income', 30) or 30)
        except (ValueError, TypeError):
            w_income = 30
        try:
            w_awards = int(request.form.get('weight_awards', 20) or 20)
        except (ValueError, TypeError):
            w_awards = 20
        try:
            w_pwd = int(request.form.get('weight_pwd', 20) or 20)
        except (ValueError, TypeError):
            w_pwd = 20

        # Parse custom weights JSON from hidden input
        custom_weights_str = request.form.get('custom_weights', '{}').strip()
        try:
            custom_weights = json.loads(custom_weights_str) if custom_weights_str else {}
            # Validate: all values must be ints
            custom_weights = {k.strip(): int(v) for k, v in custom_weights.items() if k.strip()}
        except (json.JSONDecodeError, TypeError, ValueError):
            custom_weights = {}

        # Validate total = 100
        total_weight = w_gwa + w_income + w_awards + w_pwd + sum(custom_weights.values())
        if total_weight != 100:
            return redirect('/')  # Reject if not 100%

        # Check for duplicate name
        existing = Scholarship.query.filter_by(name=name).first()
        if existing:
            return redirect('/')

        new_sch = Scholarship(
            name=name,
            description=description,
            amount=amount,
            slots=slots,
            deadline=deadline,
            status=status,
            weight_gwa=w_gwa,
            weight_income=w_income,
            weight_awards=w_awards,
            weight_pwd=w_pwd,
            custom_weights=json.dumps(custom_weights) if custom_weights else None,
        )
        db.session.add(new_sch)
        db.session.commit()
    except Exception:
        db.session.rollback()
    return redirect('/')


@app.route('/update/<int:id>', methods=['POST'])
def update_scholarship(id):
    sch = Scholarship.query.get_or_404(id)
    sch.name = request.form["name"]
    sch.description = request.form["description"]
    sch.amount = request.form["amount"]
    sch.slots = request.form["slots"]
    sch.deadline = request.form["deadline"]
    sch.status = request.form["status"]
    sch.weight_gwa = int(request.form.get('weight_gwa', sch.weight_gwa))
    sch.weight_income = int(request.form.get('weight_income', sch.weight_income))
    sch.weight_awards = int(request.form.get('weight_awards', sch.weight_awards))
    sch.weight_pwd = int(request.form.get('weight_pwd', sch.weight_pwd))

    # Parse custom weights
    custom_weights_str = request.form.get('custom_weights', '').strip()
    try:
        custom_weights = json.loads(custom_weights_str) if custom_weights_str else {}
        custom_weights = {k.strip(): int(v) for k, v in custom_weights.items() if k.strip()}
    except (json.JSONDecodeError, TypeError, ValueError):
        custom_weights = {}
    sch.custom_weights = json.dumps(custom_weights) if custom_weights else None

    db.session.commit()
    return redirect('/')


@app.route('/delete/<int:id>', methods=['POST'])
def delete_scholarship(id):
    sch = Scholarship.query.get_or_404(id)
    db.session.delete(sch)
    db.session.commit()
    return redirect('/')


# ==================== JSON API ENDPOINTS ====================

@app.route('/api/evaluate/<int:application_id>', methods=['GET', 'POST'])
def api_evaluate(application_id):
    """JSON API: evaluate a single application after admin criteria submission."""
    try:
        application = Application.query.get_or_404(application_id)
        existing_eval = AdminEvaluation.query.filter_by(application_id=application_id).first()
        if not existing_eval:
            return jsonify({
                'success': False,
                'error': 'Admin criteria evaluation is required before AHP computation.'
            }), 403
        result = evaluate_application(application)
        return jsonify({'success': True, **result})
    except Exception as e:
        return jsonify({'success': False, 'error': str(e)}), 500
   

   #edited



@app.route('/api/evaluate/batch', methods=['POST'])
def api_evaluate_batch():
    """JSON API: batch evaluate only apps with saved admin criteria evaluation."""
    try:
        data = request.get_json() or {}
        ids = data.get('application_ids', [])
        status_filter = data.get('status_filter', 'Pending')

        if ids:
            apps = Application.query.filter(Application.id.in_(ids)).all()
        else:
            if status_filter.lower() == 'all':
                apps = Application.query.all()
            else:
                apps = Application.query.filter_by(status=status_filter).all()

        results = []
        for application in apps:
            try:
                existing_eval = AdminEvaluation.query.filter_by(application_id=application.id).first()
                if not existing_eval:
                    results.append({
                        'application_id': application.id,
                        'success': False,
                        'error': 'Admin criteria evaluation is required before AHP computation.'
                    })
                    continue
                r = evaluate_application(application)
                results.append({**r, 'success': True})
            except Exception as e:
                results.append({
                    'application_id': application.id,
                    'success': False, 'error': str(e)
                })

        return jsonify({
            'success': True,
            'total_evaluated': len(results),
            'results': results
        })
    except Exception as e:
        return jsonify({'success': False, 'error': str(e)}), 500


@app.route('/api/application/<int:application_id>/scores', methods=['GET'])
def api_application_scores(application_id):
    """Get detailed score breakdown for an application."""
    try:
        application = Application.query.get_or_404(application_id)
        breakdown = json.loads(application.ahp_score_breakdown) \
            if application.ahp_score_breakdown else []
        return jsonify({
            'success': True,
            'application_id': application_id,
            'applicant_name': application.full_name(),
            'gwa': float(application.gwa or 0),
            'ahp_score': float(application.ahp_score) if application.ahp_score else None,
            'recommended': application.ahp_recommended_scholarship,
            'breakdown': breakdown,
        })
    except Exception as e:
        return jsonify({'success': False, 'error': str(e)}), 500


@app.route('/api/scholarships', methods=['GET'])
def api_get_scholarships():
    """Get all scholarships with weights."""
    schs = Scholarship.query.all()
    return jsonify({
        'success': True,
        'scholarships': [{
            'id': s.id,
            'name': s.name,
            'description': s.description,
            'amount': s.amount,
            'slots': s.slots,
            'deadline': str(s.deadline),
            'status': s.status,
            'weights': {
                'gwa': s.weight_gwa,
                'income': s.weight_income,
                'awards': s.weight_awards,
                'pwd': s.weight_pwd,
            }
        } for s in schs]
    })


# ==================== EXPORT ROUTES ====================

@app.route('/export/excel', methods=['GET', 'POST'])
def export_excel():
    """Export evaluated applications to Excel using openpyxl."""
    from openpyxl import Workbook
    from openpyxl.styles import Font, PatternFill, Alignment, Border, Side

    # If called via POST with a set of IDs, limit the export to those.
    if request.method == 'POST':
        ids_str = request.form.get('ids', '')
        id_list = [int(x) for x in ids_str.split(',') if x.strip().isdigit()]
        if id_list:
            applications = Application.query.filter(
                Application.ahp_score.isnot(None),
                Application.id.in_(id_list)
            ).order_by(Application.ahp_score.desc()).all()
        else:
            applications = []
    else:
        applications = Application.query.filter(Application.ahp_score.isnot(None)).order_by(
            Application.ahp_score.desc()).all()

    wb = Workbook()
    ws = wb.active
    ws.title = "Scholarship Report"

    # Title row
    ws.merge_cells('A1:H1')
    ws['A1'] = 'TSU Scholarship Management System - Evaluation Report'
    ws['A1'].font = Font(bold=True, size=14, color='FFFFFF')
    ws['A1'].fill = PatternFill(start_color='800000', end_color='800000', fill_type='solid')
    ws['A1'].alignment = Alignment(horizontal='center')

    ws.merge_cells('A2:H2')
    ws['A2'] = f'Generated: {datetime.now().strftime("%Y-%m-%d %H:%M")}'
    ws['A2'].alignment = Alignment(horizontal='center')
    ws['A2'].font = Font(size=10, italic=True)

    # Header row
    headers = ['ID', 'Student Name', 'Student #', 'Course', 'GWA',
               'AHP Score (%)', 'Recommended Scholarship', 'Status']

    header_fill = PatternFill(start_color='D9534F', end_color='D9534F', fill_type='solid')
    header_font = Font(bold=True, color='FFFFFF', size=11)
    thin_border = Border(
        left=Side(style='thin'), right=Side(style='thin'),
        top=Side(style='thin'), bottom=Side(style='thin'))

    for col, h in enumerate(headers, 1):
        cell = ws.cell(row=4, column=col, value=h)
        cell.font = header_font
        cell.fill = header_fill
        cell.alignment = Alignment(horizontal='center')
        cell.border = thin_border

    # Data rows
    for row_idx, app in enumerate(applications, 5):
        data = [
            app.id,
            app.full_name(),
            app.student_number,
            app.course or '',
            float(app.gwa) if app.gwa else 0,
            round(float(app.ahp_score) * 100, 1) if app.ahp_score else 0,
            app.ahp_recommended_scholarship or '',
            app.status or 'Pending',
        ]
        for col, val in enumerate(data, 1):
            cell = ws.cell(row=row_idx, column=col, value=val)
            cell.border = thin_border
            cell.alignment = Alignment(horizontal='center')

    # Column widths
    widths = [6, 25, 15, 20, 8, 15, 30, 12]
    for i, w in enumerate(widths, 1):
        ws.column_dimensions[chr(64 + i)].width = w

    output = io.BytesIO()
    wb.save(output)
    output.seek(0)

    return send_file(
        output,
        mimetype='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        as_attachment=True,
        download_name=f'scholarship_report_{datetime.now().strftime("%Y%m%d")}.xlsx'
    )


@app.route('/export/pdf', methods=['GET', 'POST'])
def export_pdf():
    """Export evaluated applications to PDF using reportlab."""
    from reportlab.lib.pagesizes import landscape, A4
    from reportlab.lib import colors
    from reportlab.platypus import SimpleDocTemplate, Table, TableStyle, Paragraph, Spacer
    from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
    from reportlab.lib.units import inch

    # If called via POST with a set of IDs, limit the export to those.
    if request.method == 'POST':
        ids_str = request.form.get('ids', '')
        id_list = [int(x) for x in ids_str.split(',') if x.strip().isdigit()]
        if id_list:
            applications = Application.query.filter(
                Application.ahp_score.isnot(None),
                Application.id.in_(id_list)
            ).order_by(Application.ahp_score.desc()).all()
        else:
            applications = []
    else:
        applications = Application.query.filter(Application.ahp_score.isnot(None)).order_by(
            Application.ahp_score.desc()).all()

    output = io.BytesIO()
    doc = SimpleDocTemplate(output, pagesize=landscape(A4),
                            topMargin=0.5*inch, bottomMargin=0.5*inch)

    styles = getSampleStyleSheet()
    title_style = ParagraphStyle(
        'CustomTitle', parent=styles['Title'],
        fontSize=16, textColor=colors.HexColor('#800000'),
        spaceAfter=6)
    subtitle_style = ParagraphStyle(
        'CustomSubtitle', parent=styles['Normal'],
        fontSize=10, textColor=colors.grey, spaceAfter=12)

    elements = []
    elements.append(Paragraph('TSU Scholarship Management System', title_style))
    elements.append(Paragraph('Evaluation Report', title_style))
    elements.append(Paragraph(
        f'Generated: {datetime.now().strftime("%Y-%m-%d %H:%M")} | Total: {len(applications)} evaluated applicants',
        subtitle_style))
    elements.append(Spacer(1, 12))

    # Table data
    data = [['#', 'Student Name', 'Student #', 'Course', 'GWA',
             'AHP Score', 'Recommended', 'Status']]

    for a in applications:
        data.append([
            str(a.id),
            a.full_name(),
            a.student_number,
            a.course or '-',
            str(float(a.gwa)) if a.gwa else '-',
            f"{round(float(a.ahp_score) * 100, 1)}%" if a.ahp_score else '-',
            a.ahp_recommended_scholarship or '-',
            a.status or 'Pending',
        ])

    col_widths = [0.4*inch, 1.8*inch, 1.0*inch, 1.5*inch, 0.6*inch,
                  1.0*inch, 2.0*inch, 0.9*inch]

    table = Table(data, colWidths=col_widths, repeatRows=1)
    table.setStyle(TableStyle([
        ('BACKGROUND', (0, 0), (-1, 0), colors.HexColor('#800000')),
        ('TEXTCOLOR', (0, 0), (-1, 0), colors.white),
        ('FONTNAME', (0, 0), (-1, 0), 'Helvetica-Bold'),
        ('FONTSIZE', (0, 0), (-1, 0), 9),
        ('FONTSIZE', (0, 1), (-1, -1), 8),
        ('ALIGN', (0, 0), (-1, -1), 'CENTER'),
        ('ALIGN', (1, 1), (1, -1), 'LEFT'),
        ('VALIGN', (0, 0), (-1, -1), 'MIDDLE'),
        ('GRID', (0, 0), (-1, -1), 0.5, colors.grey),
        ('ROWBACKGROUNDS', (0, 1), (-1, -1), [colors.white, colors.HexColor('#FFF5F5')]),
        ('TOPPADDING', (0, 0), (-1, -1), 4),
        ('BOTTOMPADDING', (0, 0), (-1, -1), 4),
    ]))

    elements.append(table)
    doc.build(elements)
    output.seek(0)

    return send_file(
        output,
        mimetype='application/pdf',
        as_attachment=True,
        download_name=f'scholarship_report_{datetime.now().strftime("%Y%m%d")}.pdf'
    )


# ==================== TERM MANAGEMENT & ANALYTICS API ====================

@app.route('/api/term/archive', methods=['POST'])
@admin_required
def archive_term():
    """Archive current term stats and optionally advance to next term."""
    try:
        # Read current term settings
        active_ay = db.session.execute(
            db.text("SELECT setting_value FROM global_settings WHERE setting_key = 'active_academic_year' LIMIT 1")
        ).fetchone()
        active_sem = db.session.execute(
            db.text("SELECT setting_value FROM global_settings WHERE setting_key = 'active_semester' LIMIT 1")
        ).fetchone()

        ay = active_ay[0] if active_ay else '2024-2025'
        sem = active_sem[0] if active_sem else '1st Semester'

        # Compute snapshot
        apps = Application.query.filter_by(academic_year=ay).all()
        approved = len([a for a in apps if (a.status or '').lower() in ('approved', 'accepted')])
        rejected = len([a for a in apps if (a.status or '').lower() == 'rejected'])

        snapshot = {
            'total_applications': len(apps),
            'pending': len([a for a in apps if (a.status or '').lower() == 'pending']),
            'evaluated': len([a for a in apps if a.ahp_score is not None]),
            'approved': approved,
            'rejected': rejected,
            'avg_gwa': round(sum(float(a.gwa or 0) for a in apps if a.gwa) / max(len([a for a in apps if a.gwa]), 1), 2),
        }

        # Insert archive row
        db.session.execute(
            db.text("""INSERT INTO archived_terms
                (academic_year, semester, archived_by, total_applications, total_approved, total_rejected, snapshot_json)
                VALUES (:ay, :sem, :admin, :total, :approved, :rejected, :snapshot)"""),
            {
                'ay': ay, 'sem': sem,
                'admin': session.get('admin_id'),
                'total': len(apps), 'approved': approved, 'rejected': rejected,
                'snapshot': json.dumps(snapshot)
            }
        )

        # Advance term if requested
        data = request.get_json(silent=True) or {}
        if data.get('advance', False):
            # Simple semester advancement: 1st -> 2nd -> Summer -> next AY 1st
            if '1st' in sem:
                next_sem = '2nd Semester'
                next_ay = ay
            elif '2nd' in sem:
                next_sem = 'Summer'
                next_ay = ay
            else:
                next_sem = '1st Semester'
                # Advance AY: 2024-2025 -> 2025-2026
                parts = ay.split('-')
                next_ay = f"{int(parts[0])+1}-{int(parts[1])+1}"

            db.session.execute(db.text(
                "UPDATE global_settings SET setting_value = :v WHERE setting_key = 'active_academic_year'"
            ), {'v': next_ay})
            db.session.execute(db.text(
                "UPDATE global_settings SET setting_value = :v WHERE setting_key = 'active_semester'"
            ), {'v': next_sem})
            db.session.execute(db.text(
                "UPDATE global_settings SET setting_value = :v WHERE setting_key = 'active_term'"
            ), {'v': f"{next_ay} {next_sem}"})

        db.session.commit()

        # Queue term archived batch email notifications (async)
        try:
            email_queue_helper.queue_term_archived_batch(ay, sem, len(apps), approved)
        except Exception as eq_err:
            print(f"[email_queue] Term archived batch email failed: {eq_err}")

        return jsonify({'success': True, 'message': 'Term archived successfully.', 'snapshot': snapshot})
    except Exception as e:
        db.session.rollback()
        return jsonify({'success': False, 'error': str(e)}), 500


@app.route('/api/analytics/data')
@admin_required
def analytics_data():
    """Return analytics chart data as JSON (for AJAX refresh on AY filter)."""
    selected_ay = request.args.get('ay', '')

    if selected_ay:
        base_apps = Application.query.filter_by(academic_year=selected_ay).all()
    else:
        base_apps = Application.query.all()

    

    # Auto-run ML predictions for any missing labels
    _run_ml_predictions(base_apps)
    apps = _merge_dashboard_applications(base_apps, selected_ay)

    evaluated = [a for a in apps if a.ahp_score is not None]
    accepted = [a for a in apps if (a.status or '').lower() in ('approved', 'accepted')]

    # GWA Distribution
    gwa_bins = {'1.00-1.50': 0, '1.51-2.00': 0, '2.01-2.50': 0, '2.51-3.00': 0, '3.01+': 0}
    for a in evaluated:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is None:
            continue
        if gwa <= 1.50:
            gwa_bins['1.00-1.50'] += 1
        elif gwa <= 2.00:
            gwa_bins['1.51-2.00'] += 1
        elif gwa <= 2.50:
            gwa_bins['2.01-2.50'] += 1
        elif gwa <= 3.00:
            gwa_bins['2.51-3.00'] += 1
        else:
            gwa_bins['3.01+'] += 1

    # Prediction by course
    pred_by_course = {}
    for a in apps:
        c = a.course or 'Unknown'
        label = a.prediction_label or 'Not Predicted'
        if c not in pred_by_course:
            pred_by_course[c] = {}
        pred_by_course[c][label] = pred_by_course[c].get(label, 0) + 1

    # GWA by course
    course_gwa = {}
    for a in evaluated:
        c = a.course or 'Unknown'
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None:
            if c not in course_gwa:
                course_gwa[c] = []
            course_gwa[c].append(gwa)

    # Application trend
    from collections import OrderedDict
    monthly = OrderedDict()
    for a in apps:
        if a.submitted_at:
            key = a.submitted_at.strftime('%Y-%m')
            monthly[key] = monthly.get(key, 0) + 1

    # At-Risk Scholars (GWA > 2.5)
    at_risk_scholars = []
    for a in evaluated:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None and gwa > 2.5:
            at_risk_scholars.append({
                'name': a.full_name(),
                'gwa': round(gwa, 2),
                'course': a.course or 'Unknown'
            })
    at_risk_scholars.sort(key=lambda x: x['gwa'], reverse=True)
    at_risk_scholars = at_risk_scholars[:10]

    # Top Performers (GWA <= 1.75)
    top_performers = []
    for a in evaluated:
        gwa = float(a.gwa) if a.gwa else None
        if gwa is not None and gwa <= 1.75 and a.ahp_score:
            top_performers.append({
                'name': a.full_name(),
                'gwa': round(gwa, 2),
                'score': round(float(a.ahp_score) * 100, 1),
                'course': a.course or 'Unknown'
            })
    top_performers.sort(key=lambda x: x['score'], reverse=True)
    top_performers = top_performers[:10]

    # Scholarship distribution
    scho_dist = {}
    for a in accepted:
        sname = a.ahp_recommended_scholarship or 'Unassigned'
        scho_dist[sname] = scho_dist.get(sname, 0) + 1

    # Score distribution (AHP)
    score_bins = {'0-20%': 0, '21-40%': 0, '41-60%': 0, '61-80%': 0, '81-100%': 0}
    for a in evaluated:
        if a.ahp_score:
            pct = float(a.ahp_score) * 100
            if pct <= 20:
                score_bins['0-20%'] += 1
            elif pct <= 40:
                score_bins['21-40%'] += 1
            elif pct <= 60:
                score_bins['41-60%'] += 1
            elif pct <= 80:
                score_bins['61-80%'] += 1
            else:
                score_bins['81-100%'] += 1

    # Status by course
    status_by_course = {}
    for a in apps:
        c = a.course or 'Unknown'
        s = _status_label(a.status)
        if c not in status_by_course:
            status_by_course[c] = {}
        status_by_course[c][s] = status_by_course[c].get(s, 0) + 1

    return jsonify({
        'success': True,
        'gwa_distribution': {'labels': list(gwa_bins.keys()), 'counts': list(gwa_bins.values())},
        'gwa_by_course': {'labels': list(course_gwa.keys()), 'averages': [round(sum(v)/len(v), 2) for v in course_gwa.values()]},
        'pred_by_course': pred_by_course,
        'app_trend': {'labels': list(monthly.keys()), 'counts': list(monthly.values())},
        'at_risk_scholars': at_risk_scholars,
        'top_performers': top_performers,
        'scholarship_dist': {
            'labels': list(scho_dist.keys()) if scho_dist else ['No Data'],
            'counts': list(scho_dist.values()) if scho_dist else [0]
        },
        'score_distribution': {'labels': list(score_bins.keys()), 'counts': list(score_bins.values())},
        'status_by_course': status_by_course,
        'prediction_dist': {
            'labels': ['At-Risk', "On-Time Graduate", "Potential Dean's Lister", 'Not Predicted'],
            'counts': [
                len([a for a in apps if (a.prediction_label or '').lower() == 'at-risk']),
                len([a for a in apps if (a.prediction_label or '').lower() == 'on-time graduate']),
                len([a for a in apps if (a.prediction_label or '').lower() == "potential dean's lister"]),
                len([a for a in apps if not a.prediction_label]),
            ]
        },
        'kpis': {
            'total_apps': len(apps),
            'pending': len([a for a in apps if (a.status or '').lower() == 'pending']),
            'evaluated': len([a for a in apps if a.ahp_score is not None]),
            'approved': len([a for a in apps if (a.status or '').lower() in ('approved', 'accepted')]),
            'rejected': len([a for a in apps if (a.status or '').lower() == 'rejected']),
            'at_risk': len([a for a in apps if (a.prediction_label or '').lower() == 'at-risk']),
            'deans_listers': len([a for a in apps if (a.prediction_label or '').lower() == "potential dean's lister"]),
            'on_time_grads': len([a for a in apps if (a.prediction_label or '').lower() == 'on-time graduate']),
            'total_scholarships': len(Scholarship.query.all()),
            'avg_score': round(sum(float(a.ahp_score or 0) for a in evaluated) / max(len(evaluated), 1) * 100),
        }
    })


def _status_label(status_value):
    s = (status_value or '').strip().lower()
    if s in ('in progress', 'evaluated'):
        return 'Evaluated'
    if s in ('approved', 'accepted'):
        return 'Approved'
    if s == 'rejected':
        return 'Rejected'
    return 'Pending'


def _matches_gwa_bin(gwa, label):
    if gwa is None:
        return False
    if label == '1.00-1.50':
        return gwa <= 1.50
    if label == '1.51-2.00':
        return 1.50 < gwa <= 2.00
    if label == '2.01-2.50':
        return 2.00 < gwa <= 2.50
    if label == '2.51-3.00':
        return 2.50 < gwa <= 3.00
    if label == '3.01+':
        return gwa > 3.00
    return False


def _matches_score_bin(score, label):
    if score is None:
        return False
    pct = score * 100
    if label == '0-20%':
        return pct <= 20
    if label == '21-40%':
        return 20 < pct <= 40
    if label == '41-60%':
        return 40 < pct <= 60
    if label == '61-80%':
        return 60 < pct <= 80
    if label == '81-100%':
        return pct > 80
    return False


@app.route('/api/analytics/drilldown')
@admin_required
def analytics_drilldown():
    """Return detailed records for a clicked analytics chart segment."""
    chart = (request.args.get('chart') or '').strip()
    label = (request.args.get('label') or '').strip()
    dataset = (request.args.get('dataset') or '').strip()
    selected_ay = (request.args.get('ay') or '').strip()

    if selected_ay:
        base_apps = Application.query.filter_by(academic_year=selected_ay).all()
    else:
        base_apps = Application.query.all()

    _run_ml_predictions(base_apps)
    apps = _merge_dashboard_applications(base_apps, selected_ay or None)

    def to_row(a, detail_label='', detail_value='', detail_extra=''):
        return {
            'application_id': a.id,
            'student_number': a.student_number or str(a.id),
            'name': a.full_name(),
            'course': a.course or 'Unknown',
            'year_level': getattr(a, 'year_level', None) or '-',
            'predicted_outcome': a.prediction_label or _status_label(a.status),
            'status': _status_label(a.status),
            'detail_label': detail_label,
            'detail_value': detail_value,
            'detail_extra': detail_extra,
        }

    all_click = (label.lower() in ('', '__all__', 'all'))
    filtered = []
    for a in apps:
        gwa = float(a.gwa) if getattr(a, 'gwa', None) else None
        score = float(a.ahp_score) if getattr(a, 'ahp_score', None) else None
        pred = a.prediction_label or 'Not Predicted'
        status_label = _status_label(a.status)
        month_label = a.submitted_at.strftime('%Y-%m') if getattr(a, 'submitted_at', None) else ''

        match = False
        if chart == 'gwa_distribution':
            match = (score is not None) if all_click else (_matches_gwa_bin(gwa, label) and score is not None)
        elif chart == 'app_trend':
            match = bool(getattr(a, 'submitted_at', None)) if all_click else (month_label == label)
        elif chart == 'gwa_by_course':
            match = (score is not None) if all_click else ((a.course or 'Unknown') == label and score is not None)
        elif chart == 'pred_by_course':
            if all_click:
                match = True
            elif dataset == 'Not Predicted':
                match = (a.course or 'Unknown') == label and not a.prediction_label
            else:
                match = (a.course or 'Unknown') == label and pred == dataset
        elif chart == 'at_risk':
            match = (gwa is not None and gwa > 2.5 and score is not None) if all_click else (gwa is not None and gwa > 2.5 and a.full_name() == label)
        elif chart == 'top_performers':
            match = (gwa is not None and gwa <= 1.75 and score is not None) if all_click else (gwa is not None and gwa <= 1.75 and score is not None and a.full_name() == label)
        elif chart == 'score_distribution':
            match = (score is not None) if all_click else _matches_score_bin(score, label)
        elif chart == 'status_by_course':
            match = True if all_click else ((a.course or 'Unknown') == label and status_label == dataset)

        if match:
            if chart == 'gwa_distribution':
                filtered.append(to_row(
                    a,
                    'GWA',
                    f"{gwa:.2f}" if gwa is not None else '-',
                    f"Range: {label}" if not all_click else ''
                ))
            elif chart == 'app_trend':
                filtered.append(to_row(
                    a,
                    'Submitted Month',
                    month_label or '-',
                    f"Date: {a.submitted_at.strftime('%Y-%m-%d')}" if getattr(a, 'submitted_at', None) else ''
                ))
            elif chart == 'gwa_by_course':
                filtered.append(to_row(
                    a,
                    'GWA',
                    f"{gwa:.2f}" if gwa is not None else '-',
                    'Course Average Contributor'
                ))
            elif chart == 'pred_by_course':
                filtered.append(to_row(
                    a,
                    'Prediction',
                    pred,
                    f"Status: {status_label}"
                ))
            elif chart == 'at_risk':
                filtered.append(to_row(
                    a,
                    'Risk Flag',
                    'At-Risk',
                    f"GWA: {gwa:.2f}" if gwa is not None else ''
                ))
            elif chart == 'top_performers':
                filtered.append(to_row(
                    a,
                    'AHP Score',
                    f"{(score * 100):.1f}%" if score is not None else '-',
                    f"GWA: {gwa:.2f}" if gwa is not None else ''
                ))
            elif chart == 'score_distribution':
                filtered.append(to_row(
                    a,
                    'AHP Score',
                    f"{(score * 100):.1f}%" if score is not None else '-',
                    f"Range: {label}" if not all_click else ''
                ))
            elif chart == 'status_by_course':
                filtered.append(to_row(
                    a,
                    'Application Status',
                    status_label,
                    f"Prediction: {pred}"
                ))
            else:
                filtered.append(to_row(a))

    return jsonify({
        'success': True,
        'chart': chart,
        'label': label,
        'dataset': dataset,
        'count': len(filtered),
        'rows': filtered,
    })


@app.route('/api/term/history')
@admin_required
def term_history():
    """Return archived terms history."""
    try:
        rows = db.session.execute(
            db.text("SELECT id, academic_year, semester, archived_at, total_applications, total_approved, total_rejected, snapshot_json FROM archived_terms ORDER BY archived_at DESC")
        ).fetchall()
        return jsonify({
            'success': True,
            'archives': [{
                'id': r[0], 'academic_year': r[1], 'semester': r[2],
                'archived_at': r[3].strftime('%Y-%m-%d %H:%M') if r[3] else '',
                'total_applications': r[4], 'total_approved': r[5], 'total_rejected': r[6],
                'snapshot': json.loads(r[7]) if r[7] else {}
            } for r in rows]
        })
    except Exception as e:
        return jsonify({'success': False, 'error': str(e)}), 500


# ==================== EMAIL SYSTEM API ====================

@app.route('/api/email/stats')
@admin_required
def email_stats():
    """Return email queue status counts."""
    try:
        rows = db.session.execute(
            db.text("SELECT status, COUNT(*) as cnt FROM email_queue GROUP BY status")
        ).fetchall()
        counts = {r[0]: r[1] for r in rows}
        return jsonify({
            'sent': counts.get('sent', 0),
            'pending': counts.get('pending', 0),
            'processing': counts.get('processing', 0),
            'failed': counts.get('failed', 0),
            'total': sum(counts.values())
        })
    except Exception as e:
        return jsonify({'error': str(e)}), 500


@app.route('/api/email/queue')
@admin_required
def email_queue_list():
    """Return paginated email queue rows."""
    try:
        page = int(request.args.get('page', 1))
        limit = min(int(request.args.get('limit', 15)), 100)
        status_filter = request.args.get('status', '')
        offset = (page - 1) * limit

        where = ""
        params = {}
        if status_filter:
            where = "WHERE status = :status"
            params['status'] = status_filter

        # Total count
        count_row = db.session.execute(
            db.text(f"SELECT COUNT(*) FROM email_queue {where}"), params
        ).fetchone()
        total = count_row[0] if count_row else 0
        total_pages = max(1, (total + limit - 1) // limit)

        rows = db.session.execute(
            db.text(f"""SELECT id, recipient_email, subject, trigger_event, status,
                              retry_count, created_at, processed_at
                       FROM email_queue {where}
                       ORDER BY created_at DESC
                       LIMIT :limit OFFSET :offset"""),
            {**params, 'limit': limit, 'offset': offset}
        ).fetchall()

        return jsonify({
            'page': page,
            'total_pages': total_pages,
            'total': total,
            'rows': [{
                'id': r[0],
                'recipient_email': r[1] or '',
                'subject': r[2] or '',
                'trigger_event': r[3] or '',
                'status': r[4] or '',
                'retry_count': r[5] or 0,
                'created_at': r[6].strftime('%Y-%m-%d %H:%M') if r[6] else '',
                'processed_at': r[7].strftime('%Y-%m-%d %H:%M') if r[7] else ''
            } for r in rows]
        })
    except Exception as e:
        return jsonify({'error': str(e)}), 500


@app.route('/api/email/retry/<int:email_id>', methods=['POST'])
@admin_required
def email_retry(email_id):
    """Retry a failed email by resetting its status to pending."""
    try:
        result = db.session.execute(
            db.text("""UPDATE email_queue
                       SET status = 'pending', retry_count = 0,
                           next_retry_at = NULL, processed_at = NULL
                       WHERE id = :id AND status = 'failed'"""),
            {'id': email_id}
        )
        db.session.commit()
        if result.rowcount > 0:
            return jsonify({'success': True, 'message': 'Email queued for retry'})
        else:
            return jsonify({'success': False, 'error': 'Email not found or not in failed status'}), 404
    except Exception as e:
        db.session.rollback()
        return jsonify({'success': False, 'error': str(e)}), 500


@app.route('/api/email/logs')
@admin_required
def email_logs_list():
    """Return paginated email delivery logs."""
    try:
        page = int(request.args.get('page', 1))
        limit = min(int(request.args.get('limit', 15)), 100)
        offset = (page - 1) * limit

        count_row = db.session.execute(
            db.text("SELECT COUNT(*) FROM email_logs")
        ).fetchone()
        total = count_row[0] if count_row else 0
        total_pages = max(1, (total + limit - 1) // limit)

        rows = db.session.execute(
            db.text("""SELECT id, recipient_email, subject, trigger_event, status,
                              response, created_at
                       FROM email_logs
                       ORDER BY created_at DESC
                       LIMIT :limit OFFSET :offset"""),
            {'limit': limit, 'offset': offset}
        ).fetchall()

        return jsonify({
            'page': page,
            'total_pages': total_pages,
            'total': total,
            'rows': [{
                'id': r[0],
                'recipient_email': r[1] or '',
                'subject': r[2] or '',
                'trigger_event': r[3] or '',
                'status': r[4] or '',
                'error_message': r[5] or '',
                'sent_at': r[6].strftime('%Y-%m-%d %H:%M') if r[6] else ''  # created_at mapped as sent_at for UI
            } for r in rows]
        })
    except Exception as e:
        return jsonify({'error': str(e)}), 500


if __name__ == "__main__":
    app.run(host='0.0.0.0', port=5000, debug=True)
