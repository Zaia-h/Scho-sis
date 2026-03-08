"""
Email Queue Helper — Python-side email queue integration (Enterprise).

Inserts rows directly into the `email_queue` table so the PHP cron processor
(cron_email_processor.php) can pick them up asynchronously.

Enterprise features:
  - Duplicate prevention via (student_id, trigger_event, term_id) UNIQUE constraint
  - Header injection prevention on subject lines
  - Prediction once-per-semester dedup via prediction_email_log table
  - Term ID auto-detection from global_settings

Uses the same DB connection settings as ahpT.py (pymysql → users_database).
"""

import pymysql
import re
import html
from datetime import datetime


# ---------- DB settings (mirror ahpT.py) ----------
_DB_CONFIG = {
    'host': 'localhost',
    'user': 'root',
    'password': '',
    'database': 'users_database',
    'charset': 'utf8mb4',
    'cursorclass': pymysql.cursors.DictCursor,
}


def _get_connection():
    """Open a fresh pymysql connection (auto-commit on by default)."""
    return pymysql.connect(**_DB_CONFIG)


def _esc(val):
    """HTML-escape a value for safe template rendering."""
    if val is None:
        return ''
    return html.escape(str(val))


def _sanitize_subject(subject):
    """Strip CR/LF from subject to prevent email header injection."""
    if not subject:
        return ''
    return re.sub(r'[\r\n]', '', str(subject))


def _get_current_term_id(conn=None):
    """
    Build a term identifier from global_settings.
    Returns 'YYYY-YYYY_semester' or a calendar-based fallback.
    """
    close_conn = False
    if conn is None:
        conn = _get_connection()
        close_conn = True
    try:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT setting_value FROM global_settings WHERE setting_key = 'active_academic_year' LIMIT 1"
            )
            ay_row = cur.fetchone()
            cur.execute(
                "SELECT setting_value FROM global_settings WHERE setting_key = 'active_semester' LIMIT 1"
            )
            sem_row = cur.fetchone()
            if ay_row and sem_row:
                return f"{ay_row['setting_value']}_{sem_row['setting_value']}"
    except Exception:
        pass
    finally:
        if close_conn:
            conn.close()

    # Calendar-based fallback
    now = datetime.now()
    month = now.month
    year = now.year
    if month >= 8:
        ay = f"{year}-{year + 1}"
        sem = "1st Semester"
    elif month >= 1 and month <= 5:
        ay = f"{year - 1}-{year}"
        sem = "2nd Semester"
    else:
        ay = f"{year - 1}-{year}"
        sem = "Summer"
    return f"{ay}_{sem}"


def _get_student_id(application_id, conn=None):
    """Return the student_id for an application, or None."""
    close_conn = False
    if conn is None:
        conn = _get_connection()
        close_conn = True
    try:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT student_id FROM applications WHERE id = %s LIMIT 1",
                (application_id,)
            )
            row = cur.fetchone()
            if row:
                return row.get('student_id')
    except Exception:
        pass
    finally:
        if close_conn:
            conn.close()
    return None


# -------------------- Low-level queue insert --------------------

def queue_email(recipient_email, subject, body_html,
                trigger_event='general', reference_id=None, priority=5,
                student_id=None, term_id=None):
    """
    Insert a row into email_queue with duplicate prevention.
    Returns the new queue id or None on failure / duplicate.
    """
    if not recipient_email or '@' not in recipient_email:
        return None

    # Sanitize subject against header injection
    subject = _sanitize_subject(subject)

    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            # ── Duplicate prevention ──
            if student_id and trigger_event and trigger_event != 'general':
                eff_term = term_id or _get_current_term_id(conn)
                cur.execute(
                    """SELECT id FROM email_queue
                       WHERE student_id = %s AND trigger_event = %s AND term_id = %s
                         AND status IN ('pending', 'processing', 'sent')
                       LIMIT 1""",
                    (student_id, trigger_event, eff_term)
                )
                if cur.fetchone():
                    print(f"[email_queue] DUPLICATE skipped: student={student_id}, "
                          f"trigger={trigger_event}, term={eff_term}")
                    return None
            else:
                eff_term = term_id

            cur.execute(
                """INSERT INTO email_queue
                   (recipient_email, subject, body, trigger_event, reference_id,
                    priority, status, student_id, term_id, created_at)
                   VALUES (%s, %s, %s, %s, %s, %s, 'pending', %s, %s, NOW())""",
                (recipient_email, subject, body_html, trigger_event,
                 reference_id, priority, student_id, eff_term)
            )
            conn.commit()
            return cur.lastrowid
    except pymysql.err.IntegrityError as e:
        if e.args[0] == 1062:
            print(f"[email_queue] DUPLICATE constraint: {e}")
            return None
        print(f"[email_queue] IntegrityError: {e}")
        return None
    except Exception as e:
        print(f"[email_queue] ERROR inserting email: {e}")
        return None
    finally:
        conn.close()


# -------------------- Template renderer --------------------

def render_template(template_name, placeholders: dict) -> str:
    """
    Load an HTML template from the email_templates/ directory,
    replace {{key}} with escaped values, strip unreplaced placeholders.
    """
    import os
    template_dir = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'email_templates')
    template_path = os.path.join(template_dir, template_name)
    if not os.path.isfile(template_path):
        print(f"[email_queue] Template not found: {template_path}")
        return ''

    with open(template_path, 'r', encoding='utf-8') as f:
        html_content = f.read()

    # Always inject current_year
    placeholders.setdefault('current_year', str(datetime.now().year))

    for key, val in placeholders.items():
        html_content = html_content.replace('{{' + key + '}}', _esc(val))

    # Strip any remaining unreplaced placeholders
    html_content = re.sub(r'\{\{[a-zA-Z0-9_]+\}\}', '', html_content)
    return html_content


# -------------------- Helper to fetch student email --------------------

def _get_student_email(application_id):
    """Return the best email for a student from the applications table."""
    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT personal_email, ms_email FROM applications WHERE id = %s LIMIT 1",
                (application_id,)
            )
            row = cur.fetchone()
            if row:
                return row.get('personal_email') or row.get('ms_email') or None
    except Exception:
        pass
    finally:
        conn.close()
    return None


def _get_student_name(application_id):
    """Return 'Firstname Surname' for an application."""
    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT firstname, surname FROM applications WHERE id = %s LIMIT 1",
                (application_id,)
            )
            row = cur.fetchone()
            if row:
                return f"{row.get('firstname', '')} {row.get('surname', '')}".strip()
    except Exception:
        pass
    finally:
        conn.close()
    return 'Scholar'


# ==================== TRIGGER-SPECIFIC HELPERS ====================

def queue_application_approved(application_id, scholarship_name=''):
    """Queue approval notification email."""
    email = _get_student_email(application_id)
    if not email:
        return None

    name = _get_student_name(application_id)
    sid = _get_student_id(application_id)
    tid = _get_current_term_id()

    body = render_template('application_status.html', {
        'student_name': name,
        'status': 'Approved',
        'status_color': '#27ae60',
        'status_message': f'Congratulations! Your scholarship application has been approved'
                          f'{" for " + scholarship_name if scholarship_name else ""}. '
                          f'Please check the student portal for next steps.',
        'scholarship_name': scholarship_name or 'N/A',
        'course': '',
        'action_text': 'View My Scholarship',
    })
    return queue_email(email,
                       'Scholarship Application Approved — TSU',
                       body,
                       trigger_event='application_approved',
                       reference_id=str(application_id),
                       priority=1,
                       student_id=sid,
                       term_id=tid)


def queue_application_rejected(application_id, reason=''):
    """Queue rejection notification email."""
    email = _get_student_email(application_id)
    if not email:
        return None

    name = _get_student_name(application_id)
    sid = _get_student_id(application_id)
    tid = _get_current_term_id()

    body = render_template('application_status.html', {
        'student_name': name,
        'status': 'Rejected',
        'status_color': '#e74c3c',
        'status_message': f'We regret to inform you that your scholarship application was not approved.'
                          f'{" Reason: " + reason if reason else ""} '
                          f'Please contact the Scholarship Office for further details.',
        'scholarship_name': '',
        'course': '',
        'action_text': 'View Details',
    })
    return queue_email(email,
                       'Scholarship Application Status Update — TSU',
                       body,
                       trigger_event='application_rejected',
                       reference_id=str(application_id),
                       priority=2,
                       student_id=sid,
                       term_id=tid)


def queue_fuzzy_ahp_result(application_id, ahp_score, recommended_scholarship=''):
    """Queue Fuzzy AHP evaluation result email."""
    email = _get_student_email(application_id)
    if not email:
        return None

    name = _get_student_name(application_id)
    sid = _get_student_id(application_id)
    tid = _get_current_term_id()

    # Get GWA and course
    gwa = ''
    course = ''
    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT gwa, course FROM applications WHERE id = %s LIMIT 1", (application_id,))
            row = cur.fetchone()
            if row:
                gwa = str(row.get('gwa', ''))
                course = row.get('course', '')
    except Exception:
        pass
    finally:
        conn.close()

    body = render_template('fuzzy_ahp_result.html', {
        'student_name': name,
        'ahp_score': str(round(float(ahp_score), 4)) if ahp_score else 'N/A',
        'recommended_scholarship': recommended_scholarship or 'Pending review',
        'course': course,
        'gwa': gwa,
    })
    return queue_email(email,
                       'Fuzzy AHP Evaluation Result — TSU Scholarship',
                       body,
                       trigger_event='fuzzy_ahp_result',
                       reference_id=str(application_id),
                       priority=3,
                       student_id=sid,
                       term_id=tid)


def queue_prediction_result(application_id, prediction_label, confidence):
    """
    Queue ML prediction notification email.
    Enforces once-per-semester via prediction_email_log table.
    """
    email = _get_student_email(application_id)
    if not email:
        return None

    name = _get_student_name(application_id)
    sid = _get_student_id(application_id)
    tid = _get_current_term_id()

    # ── Once-per-semester dedup via prediction_email_log ──
    if sid:
        conn = _get_connection()
        try:
            # Parse term_id into academic_year and semester
            parts = (tid or '').split('_', 1)
            ay = parts[0] if len(parts) > 0 else ''
            sem = parts[1] if len(parts) > 1 else ''
            with conn.cursor() as cur:
                cur.execute(
                    """SELECT id FROM prediction_email_log
                       WHERE student_id = %s AND academic_year = %s AND semester = %s
                       LIMIT 1""",
                    (sid, ay, sem)
                )
                if cur.fetchone():
                    print(f"[email_queue] Prediction email already sent this semester: "
                          f"student={sid}, ay={ay}, sem={sem}")
                    return None
        except Exception as e:
            print(f"[email_queue] prediction_email_log check error: {e}")
        finally:
            conn.close()

    # Get GWA and course
    gwa = ''
    course = ''
    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT gwa, course FROM applications WHERE id = %s LIMIT 1", (application_id,))
            row = cur.fetchone()
            if row:
                gwa = str(row.get('gwa', ''))
                course = row.get('course', '')
    except Exception:
        pass
    finally:
        conn.close()

    # Determine color and advice
    label_lower = (prediction_label or '').lower()
    if 'at-risk' in label_lower or 'at risk' in label_lower:
        color = '#e74c3c'
        advice = ('Your academic performance suggests potential challenges ahead. '
                  'We strongly recommend meeting with your academic adviser and '
                  'taking advantage of tutoring services available at the university.')
        prio = 1
    elif 'dean' in label_lower:
        color = '#27ae60'
        advice = ("Excellent work! You're on track for Dean's List recognition. "
                  "Keep up the outstanding academic performance.")
        prio = 4
    else:
        color = '#3498db'
        advice = ('You are progressing well toward timely graduation. '
                  'Continue maintaining your current performance level.')
        prio = 4

    conf_pct = str(round(float(confidence) * 100, 1)) if confidence else 'N/A'

    body = render_template('prediction_notification.html', {
        'student_name': name,
        'prediction_label': prediction_label or 'N/A',
        'prediction_color': color,
        'confidence': conf_pct,
        'advice': advice,
        'course': course,
        'gwa': gwa,
    })
    result = queue_email(email,
                         f'Academic Performance Prediction: {prediction_label} — TSU',
                         body,
                         trigger_event='prediction_result',
                         reference_id=str(application_id),
                         priority=prio,
                         student_id=sid,
                         term_id=tid)

    # ── Log successful queue into prediction_email_log ──
    if result and sid:
        conn = _get_connection()
        try:
            parts = (tid or '').split('_', 1)
            ay = parts[0] if len(parts) > 0 else ''
            sem = parts[1] if len(parts) > 1 else ''
            with conn.cursor() as cur:
                cur.execute(
                    """INSERT IGNORE INTO prediction_email_log
                       (student_id, application_id, prediction_label, academic_year, semester)
                       VALUES (%s, %s, %s, %s, %s)""",
                    (sid, application_id, prediction_label, ay, sem)
                )
                conn.commit()
        except Exception as e:
            print(f"[email_queue] prediction_email_log insert error: {e}")
        finally:
            conn.close()

    return result


def queue_term_archived_batch(academic_year, semester, total_apps, total_approved):
    """
    Queue a batch notification to all scholars that the term has been archived.
    Sends one summary email to each scholar with a personal_email for that AY.
    Uses student_id + term_id for dedup.
    """
    term_id = f"{academic_year}_{semester}"
    conn = _get_connection()
    try:
        with conn.cursor() as cur:
            cur.execute(
                """SELECT id, student_id, firstname, surname, personal_email, ms_email
                   FROM applications
                   WHERE academic_year = %s AND personal_email IS NOT NULL AND personal_email != ''""",
                (academic_year,)
            )
            rows = cur.fetchall()

        for row in rows:
            email = row.get('personal_email') or row.get('ms_email')
            if not email or '@' not in email:
                continue
            name = f"{row.get('firstname', '')} {row.get('surname', '')}".strip() or 'Scholar'
            sid = row.get('student_id')
            body = render_template('application_status.html', {
                'student_name': name,
                'status': 'Term Archived',
                'status_color': '#7f8c8d',
                'status_message': (
                    f'The academic term {semester} {academic_year} has been archived. '
                    f'Total applications: {total_apps}. Total approved: {total_approved}. '
                    f'Please check the portal for your updated records.'
                ),
                'scholarship_name': f'{semester} {academic_year}',
                'course': '',
                'action_text': 'Go to Portal',
            })
            queue_email(email,
                        f'Term Archived: {semester} {academic_year} — TSU Scholarship',
                        body,
                        trigger_event='term_archived',
                        reference_id=None,
                        priority=8,
                        student_id=sid,
                        term_id=term_id)
    except Exception as e:
        print(f"[email_queue] ERROR queuing term archived batch: {e}")
    finally:
        conn.close()
