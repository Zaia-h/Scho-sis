"""
============================================================================
TSU Scholarship Management System — ML Microservice (Graduation Outcome Engine)
============================================================================
Flask-based REST API microservice providing:
    GET  /api/features/<student_id>    — Extract feature vector
    POST /api/predict/<student_id>     — Run prediction + rule-based override
    POST /api/train                    — Retrain model, version, evaluate
    GET  /api/model/info               — Current model metadata
    GET  /analytics                    — Dashboard (renders template)
    GET  /health                       — Health check

Security:
    - API key authentication via X-API-Key header
    - Key stored in environment variable ML_API_KEY
    - Error logging to file

Architecture:
    - Reads from: scholars, academic_history, subject_logs
    - Writes to:  model_predictions, model_registry
    - program_duration pulled from DB (not hardcoded)
============================================================================
"""

import os
import sys
import json
import logging
import datetime
import traceback
from functools import wraps

import numpy as np
import joblib
import mysql.connector
from flask import Flask, render_template, redirect, url_for, request, jsonify

# Scikit-learn imports
from sklearn.ensemble import RandomForestClassifier
from sklearn.model_selection import train_test_split, cross_val_score
from sklearn.metrics import accuracy_score, f1_score, classification_report

# ============================================================================
# Configuration
# ============================================================================

app = Flask(__name__)

# API key from environment (fallback for development only)
API_KEY = os.environ.get('ML_API_KEY', 'tsu-ml-api-key-2026-dev')

# Database configuration
DB_CONFIG = {
    'host':     os.environ.get('DB_HOST', 'localhost'),
    'user':     os.environ.get('DB_USER', 'root'),
    'password': os.environ.get('DB_PASS', ''),
    'database': os.environ.get('DB_NAME', 'users_database'),
}

# Model storage directory
MODEL_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'ml_models')
os.makedirs(MODEL_DIR, exist_ok=True)

# Logging configuration
LOG_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'logs')
os.makedirs(LOG_DIR, exist_ok=True)

logging.basicConfig(
    level=logging.INFO,
    format='%(asctime)s [%(levelname)s] %(name)s: %(message)s',
    handlers=[
        logging.FileHandler(os.path.join(LOG_DIR, 'ml_service.log')),
        logging.StreamHandler(sys.stdout),
    ]
)
logger = logging.getLogger('ml_service')

# Prediction class labels
LABELS = {0: 'At-Risk', 1: 'On-Time Graduate', 2: 'Potential Deans Lister'}
LABEL_TO_INT = {v: k for k, v in LABELS.items()}

# ============================================================================
# Database Helper
# ============================================================================

def get_db():
    """Create a new database connection."""
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        return conn
    except mysql.connector.Error as e:
        logger.error(f"Database connection failed: {e}")
        raise


# ============================================================================
# Authentication Decorator
# ============================================================================

def require_api_key(f):
    """Decorator to enforce API key authentication."""
    @wraps(f)
    def decorated(*args, **kwargs):
        key = request.headers.get('X-API-Key', '')
        if not key or key != API_KEY:
            logger.warning(f"Unauthorized API access attempt from {request.remote_addr}")
            return jsonify({'error': 'Unauthorized', 'message': 'Valid X-API-Key header required'}), 401
        return f(*args, **kwargs)
    return decorated


# ============================================================================
# Model Loader
# ============================================================================

_cached_model = None
_cached_version = None


def load_active_model():
    """Load the currently active model from model_registry."""
    global _cached_model, _cached_version

    try:
        db = get_db()
        cursor = db.cursor(dictionary=True)
        cursor.execute(
            "SELECT model_version, model_path FROM model_registry "
            "WHERE is_active = 1 ORDER BY created_at DESC LIMIT 1"
        )
        row = cursor.fetchone()
        db.close()

        if row and row['model_path'] and os.path.exists(row['model_path']):
            if _cached_version != row['model_version']:
                _cached_model = joblib.load(row['model_path'])
                _cached_version = row['model_version']
                logger.info(f"Loaded model version: {_cached_version}")
            return _cached_model, _cached_version

    except Exception as e:
        logger.warning(f"Could not load model from registry: {e}")

    # Fallback: try legacy model file
    legacy_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'random_forest_model.pkl')
    if os.path.exists(legacy_path):
        if _cached_model is None:
            _cached_model = joblib.load(legacy_path)
            _cached_version = 'legacy-1.0'
            logger.info("Loaded legacy model: random_forest_model.pkl")
        return _cached_model, _cached_version

    return None, None


# ============================================================================
# Feature Extraction Engine
# ============================================================================

def extract_features(student_id: int) -> dict:
    """
    Extract a feature vector for a student from academic_history and subject_logs.

    Features returned:
        - year_level (int)
        - program_duration (int)
        - semesters_completed (int)
        - cumulative_gwa (float)
        - latest_gwa (float)
        - gwa_trend (float) — slope of GWA over semesters
        - total_units (int)
        - failed_subjects (int)
        - inc_subjects (int)
        - dropped_subjects (int)
        - avg_units_per_sem (float)
        - sem_gwas (list) — per-semester GWAs for trend analysis
        - is_graduating (bool)
    """
    db = get_db()
    cursor = db.cursor(dictionary=True)

    # Get scholar info
    cursor.execute(
        "SELECT student_id, year_level, program_duration, course "
        "FROM scholars WHERE student_id = %s",
        (student_id,)
    )
    scholar = cursor.fetchone()
    if not scholar:
        db.close()
        raise ValueError(f"Scholar with student_id={student_id} not found in scholars table")

    year_level = int(scholar['year_level'])
    program_duration = int(scholar['program_duration'])

    # Get academic history (exclude synthetic for GWA calc)
    cursor.execute(
        "SELECT year_level AS ah_year, semester, gwa, units_completed, gwa_source "
        "FROM academic_history "
        "WHERE student_id = %s AND gwa IS NOT NULL AND gwa_source != 'Synthetic' "
        "ORDER BY year_level ASC, FIELD(semester, '1st Semester', '2nd Semester', 'Summer')",
        (student_id,)
    )
    history = cursor.fetchall()

    # Get subject logs for failure analysis
    cursor.execute(
        "SELECT remarks, COUNT(*) as cnt FROM subject_logs "
        "WHERE student_id = %s GROUP BY remarks",
        (student_id,)
    )
    subject_summary = {row['remarks']: int(row['cnt']) for row in cursor.fetchall()}

    # Get total subject count
    cursor.execute(
        "SELECT COUNT(*) as total FROM subject_logs WHERE student_id = %s",
        (student_id,)
    )
    total_subjects = cursor.fetchone()['total']

    db.close()

    # Compute features
    sem_gwas = []
    total_weighted = 0.0
    total_units = 0

    for h in history:
        g = float(h['gwa'])
        u = int(h['units_completed'] or 0)
        sem_gwas.append(g)
        if u > 0:
            total_weighted += g * u
            total_units += u

    cumulative_gwa = round(total_weighted / total_units, 4) if total_units > 0 else 0.0
    latest_gwa = sem_gwas[-1] if sem_gwas else 0.0
    semesters_completed = len(sem_gwas)

    # GWA trend (linear slope)
    gwa_trend = 0.0
    if len(sem_gwas) >= 2:
        x = np.arange(len(sem_gwas))
        coeffs = np.polyfit(x, sem_gwas, 1)
        gwa_trend = round(float(coeffs[0]), 4)

    failed = subject_summary.get('Failed', 0)
    inc = subject_summary.get('INC', 0)
    dropped = subject_summary.get('Dropped', 0)
    avg_units = round(total_units / semesters_completed, 2) if semesters_completed > 0 else 0

    is_graduating = (year_level >= program_duration)

    features = {
        'student_id': student_id,
        'year_level': year_level,
        'program_duration': program_duration,
        'semesters_completed': semesters_completed,
        'cumulative_gwa': cumulative_gwa,
        'latest_gwa': latest_gwa,
        'gwa_trend': gwa_trend,
        'total_units': total_units,
        'failed_subjects': failed,
        'inc_subjects': inc,
        'dropped_subjects': dropped,
        'avg_units_per_sem': avg_units,
        'total_subjects': total_subjects,
        'is_graduating': is_graduating,
        'sem_gwas': sem_gwas,
    }

    return features


def features_to_vector(features: dict) -> list:
    """Convert feature dict to a flat numeric vector for the model."""
    return [
        features['year_level'],
        features['program_duration'],
        features['semesters_completed'],
        features['cumulative_gwa'],
        features['latest_gwa'],
        features['gwa_trend'],
        features['total_units'],
        features['failed_subjects'],
        features['inc_subjects'],
        features['dropped_subjects'],
        features['avg_units_per_sem'],
    ]


FEATURE_NAMES = [
    'year_level', 'program_duration', 'semesters_completed',
    'cumulative_gwa', 'latest_gwa', 'gwa_trend',
    'total_units', 'failed_subjects', 'inc_subjects',
    'dropped_subjects', 'avg_units_per_sem',
]


# ============================================================================
# Rule-Based Override Engine
# ============================================================================

def apply_rule_override(features: dict, predicted_label: int, probability: float) -> tuple:
    """
    Apply rule-based overrides to the ML prediction.

    Override Rules:
        1. If student is graduating (year_level >= program_duration)
           AND cumulative_gwa <= 3.0 → Force 'On-Time Graduate' (label 1)
        2. If cumulative_gwa <= 1.50 AND no failed subjects → 'Potential Deans Lister' (label 2)
        3. If failed_subjects >= 3 → Force 'At-Risk' (label 0)

    Returns: (final_label: int, override_used: bool, override_reason: str|None)
    """
    gwa = features.get('cumulative_gwa', 5.0)
    failed = features.get('failed_subjects', 0)
    is_grad = features.get('is_graduating', False)

    # Rule 3: Too many failures → At-Risk
    if failed >= 3:
        return 0, True, f"Rule override: {failed} failed subjects detected"

    # Rule 1: Graduating + acceptable GWA → On-Time Graduate
    if is_grad and gwa <= 3.0 and gwa > 0:
        return 1, True, f"Rule override: graduating student (year {features['year_level']}/{features['program_duration']}) with GWA {gwa}"

    # Rule 2: Excellent GWA + no failures → Dean's Lister
    if gwa <= 1.50 and gwa > 0 and failed == 0:
        return 2, True, f"Rule override: outstanding GWA {gwa} with zero failures"

    return predicted_label, False, None


# ============================================================================
# API Endpoints
# ============================================================================

@app.route('/health')
def health():
    """Health check endpoint."""
    model, version = load_active_model()
    return jsonify({
        'status': 'healthy',
        'model_loaded': model is not None,
        'model_version': version,
        'timestamp': datetime.datetime.utcnow().isoformat(),
    })


@app.route('/')
def home():
    """Redirect to analytics dashboard."""
    return redirect(url_for('analytics'))


@app.route('/analytics')
def analytics():
    """
    Dashboard endpoint — renders trend charts and distribution data.
    Compatible with the existing dashboard.html template.
    """
    try:
        db = get_db()
        cursor = db.cursor(dictionary=True)

        # Get scholars with academic history
        cursor.execute(
            "SELECT s.student_id, s.year_level, s.program_duration, s.course "
            "FROM scholars s WHERE s.status = 'Active'"
        )
        scholars = cursor.fetchall()

        # Build per-year GWA trends
        max_years = 5
        year_trends = {i: [] for i in range(1, max_years + 1)}
        counts = {'At-Risk': 0, 'On-Time Graduate': 0, 'Potential Deans Lister': 0}

        model, version = load_active_model()

        for s in scholars:
            sid = s['student_id']
            try:
                feats = extract_features(sid)
                if feats['cumulative_gwa'] > 0:
                    yl = min(int(s['year_level']), max_years)
                    year_trends[yl].append(feats['cumulative_gwa'])

                if model is not None:
                    vec = features_to_vector(feats)
                    pred = int(model.predict([vec])[0])
                    pred, _, _ = apply_rule_override(feats, pred, 0.0)
                    label = LABELS.get(pred, 'At-Risk')
                    if label in counts:
                        counts[label] += 1
            except Exception as e:
                logger.debug(f"Skipping scholar {sid} in analytics: {e}")
                continue

        db.close()

        trend_values = [
            round(sum(year_trends[i]) / len(year_trends[i]), 2) if year_trends[i] else 0
            for i in range(1, max_years + 1)
        ]

        # Feature importance
        feature_importance = []
        if model is not None and hasattr(model, 'feature_importances_'):
            feature_importance = model.feature_importances_.tolist()

        return render_template(
            'dashboard.html',
            trend_values=trend_values,
            feature_labels=json.dumps(FEATURE_NAMES[:len(feature_importance)] if feature_importance else []),
            feature_importance=json.dumps(feature_importance),
            dist_labels=json.dumps(list(counts.keys())),
            dist_values=json.dumps(list(counts.values())),
            model_version=version or 'none',
        )

    except Exception as e:
        logger.error(f"Analytics error: {traceback.format_exc()}")
        return jsonify({'error': str(e)}), 500


# ---- API: Feature Extraction ----

@app.route('/api/features/<int:student_id>', methods=['GET'])
@require_api_key
def api_get_features(student_id):
    """
    GET /api/features/<student_id>
    Extract and return the feature vector for a student.
    """
    try:
        features = extract_features(student_id)
        vector = features_to_vector(features)
        return jsonify({
            'student_id': student_id,
            'features': features,
            'vector': vector,
            'feature_names': FEATURE_NAMES,
        })
    except ValueError as e:
        return jsonify({'error': str(e)}), 404
    except Exception as e:
        logger.error(f"Feature extraction error for student {student_id}: {traceback.format_exc()}")
        return jsonify({'error': 'Internal server error'}), 500


# ---- API: Prediction ----

@app.route('/api/predict/<int:student_id>', methods=['POST'])
@require_api_key
def api_predict(student_id):
    """
    POST /api/predict/<student_id>
    1. Extract features
    2. Run Random Forest prediction
    3. Apply rule-based override
    4. Store result in model_predictions
    """
    try:
        model, version = load_active_model()
        if model is None:
            return jsonify({'error': 'No trained model available. Run /api/train first.'}), 503

        # Step 1: Extract features
        features = extract_features(student_id)
        vector = features_to_vector(features)

        # Step 2: ML prediction
        raw_pred = int(model.predict([vector])[0])
        probabilities = model.predict_proba([vector])[0].tolist()
        raw_prob = max(probabilities)

        # Step 3: Rule-based override
        final_label, override_used, override_reason = apply_rule_override(
            features, raw_pred, raw_prob
        )

        predicted_label = LABELS[final_label]
        probability_score = probabilities[final_label] if final_label < len(probabilities) else raw_prob

        # Step 4: Store in model_predictions
        db = get_db()
        cursor = db.cursor()
        cursor.execute(
            "INSERT INTO model_predictions "
            "(student_id, predicted_label, probability_score, feature_vector, "
            " override_used, override_reason, model_version) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s)",
            (
                student_id,
                predicted_label,
                round(probability_score, 4),
                json.dumps(features, default=str),
                1 if override_used else 0,
                override_reason,
                version,
            )
        )
        db.commit()
        prediction_id = cursor.lastrowid
        db.close()

        logger.info(
            f"Prediction for student {student_id}: {predicted_label} "
            f"(prob={probability_score:.4f}, override={override_used})"
        )

        return jsonify({
            'prediction_id': prediction_id,
            'student_id': student_id,
            'predicted_label': predicted_label,
            'probability_score': round(probability_score, 4),
            'probabilities': {LABELS[i]: round(p, 4) for i, p in enumerate(probabilities)},
            'override_used': override_used,
            'override_reason': override_reason,
            'model_version': version,
            'features': features,
        })

    except ValueError as e:
        return jsonify({'error': str(e)}), 404
    except Exception as e:
        logger.error(f"Prediction error for student {student_id}: {traceback.format_exc()}")
        return jsonify({'error': 'Internal server error'}), 500


# ---- API: Training ----

@app.route('/api/train', methods=['POST'])
@require_api_key
def api_train():
    """
    POST /api/train
    Train a new Random Forest model using current data.
    Steps:
        1. Extract feature vectors for all active scholars
        2. Determine labels using existing model_predictions or rules
        3. Train/test split (80/20)
        4. 5-fold cross validation
        5. Compute accuracy and F1 score
        6. Save model, register in model_registry
    """
    try:
        db = get_db()
        cursor = db.cursor(dictionary=True)

        # Get all active scholars
        cursor.execute("SELECT student_id FROM scholars WHERE status = 'Active'")
        scholar_ids = [r['student_id'] for r in cursor.fetchall()]
        db.close()

        if len(scholar_ids) < 10:
            return jsonify({
                'error': 'Insufficient data',
                'message': f'Need at least 10 scholars, found {len(scholar_ids)}'
            }), 400

        # Build dataset
        X, y = [], []
        skipped = 0

        for sid in scholar_ids:
            try:
                feats = extract_features(sid)
                if feats['semesters_completed'] == 0:
                    skipped += 1
                    continue

                vec = features_to_vector(feats)
                label = determine_training_label(feats)
                X.append(vec)
                y.append(label)
            except Exception as e:
                logger.debug(f"Skipping scholar {sid} in training: {e}")
                skipped += 1
                continue

        if len(X) < 10:
            return jsonify({
                'error': 'Insufficient training data',
                'message': f'Only {len(X)} valid samples after filtering (need 10+)'
            }), 400

        X = np.array(X)
        y = np.array(y)

        # Train/test split
        X_train, X_test, y_train, y_test = train_test_split(
            X, y, test_size=0.2, random_state=42, stratify=y if len(set(y)) > 1 else None
        )

        # Train Random Forest
        clf = RandomForestClassifier(
            n_estimators=100,
            max_depth=10,
            min_samples_split=5,
            min_samples_leaf=2,
            random_state=42,
            n_jobs=-1,
            class_weight='balanced',
        )
        clf.fit(X_train, y_train)

        # Evaluate
        y_pred = clf.predict(X_test)
        acc = round(accuracy_score(y_test, y_pred), 4)
        f1 = round(f1_score(y_test, y_pred, average='weighted', zero_division=0), 4)

        # Cross validation
        cv_scores = cross_val_score(clf, X, y, cv=min(5, len(X)), scoring='accuracy')
        cv_mean = round(float(cv_scores.mean()), 4)

        # Version the model
        version = datetime.datetime.utcnow().strftime('v%Y%m%d_%H%M%S')
        model_path = os.path.join(MODEL_DIR, f'rf_model_{version}.pkl')
        joblib.dump(clf, model_path)

        # Register in database
        hyperparams = json.dumps({
            'n_estimators': 100,
            'max_depth': 10,
            'min_samples_split': 5,
            'min_samples_leaf': 2,
            'class_weight': 'balanced',
        })

        db = get_db()
        cursor = db.cursor()

        # Deactivate previous models
        cursor.execute("UPDATE model_registry SET is_active = 0 WHERE is_active = 1")

        # Insert new model
        cursor.execute(
            "INSERT INTO model_registry "
            "(model_version, accuracy, f1_score, dataset_size, hyperparameters, model_path, is_active) "
            "VALUES (%s, %s, %s, %s, %s, %s, 1)",
            (version, acc, f1, len(X), hyperparams, model_path)
        )
        db.commit()
        db.close()

        # Reload cached model
        global _cached_model, _cached_version
        _cached_model = clf
        _cached_version = version

        report = classification_report(y_test, y_pred, target_names=[LABELS[i] for i in sorted(set(y))], output_dict=True, zero_division=0)

        logger.info(f"Model trained: {version}, accuracy={acc}, f1={f1}, dataset_size={len(X)}")

        return jsonify({
            'model_version': version,
            'accuracy': acc,
            'f1_score': f1,
            'cv_mean_accuracy': cv_mean,
            'dataset_size': len(X),
            'test_size': len(X_test),
            'skipped_scholars': skipped,
            'class_report': report,
            'feature_importance': dict(zip(FEATURE_NAMES, clf.feature_importances_.tolist())),
            'model_path': model_path,
        })

    except Exception as e:
        logger.error(f"Training error: {traceback.format_exc()}")
        return jsonify({'error': 'Training failed', 'message': str(e)}), 500


def determine_training_label(features: dict) -> int:
    """
    Assign a training label based on academic features (ground truth heuristic).

    Labels:
        0 = At-Risk:              GWA > 3.0 OR failed subjects >= 2
        1 = On-Time Graduate:     GWA <= 3.0 AND > 1.5
        2 = Potential Deans Lister: GWA <= 1.50 AND no failures
    """
    gwa = features.get('cumulative_gwa', 5.0)
    failed = features.get('failed_subjects', 0)

    if gwa <= 0:
        return 0  # no data → at-risk

    if failed >= 2 or gwa > 3.0:
        return 0  # At-Risk

    if gwa <= 1.50 and failed == 0:
        return 2  # Potential Dean's Lister

    return 1  # On-Time Graduate


# ---- API: Model Info ----

@app.route('/api/model/info', methods=['GET'])
@require_api_key
def api_model_info():
    """GET /api/model/info — Return metadata for the active model."""
    try:
        db = get_db()
        cursor = db.cursor(dictionary=True)
        cursor.execute(
            "SELECT * FROM model_registry WHERE is_active = 1 ORDER BY created_at DESC LIMIT 1"
        )
        row = cursor.fetchone()

        # Also get prediction stats
        cursor.execute(
            "SELECT predicted_label, COUNT(*) as cnt "
            "FROM model_predictions GROUP BY predicted_label"
        )
        pred_stats = {r['predicted_label']: r['cnt'] for r in cursor.fetchall()}
        db.close()

        if row:
            return jsonify({
                'model_version': row['model_version'],
                'accuracy': float(row['accuracy']) if row['accuracy'] else None,
                'f1_score': float(row['f1_score']) if row['f1_score'] else None,
                'dataset_size': row['dataset_size'],
                'created_at': str(row['created_at']),
                'model_path': row['model_path'],
                'prediction_stats': pred_stats,
            })
        else:
            return jsonify({'model_version': None, 'message': 'No model registered'})

    except Exception as e:
        logger.error(f"Model info error: {traceback.format_exc()}")
        return jsonify({'error': 'Internal server error'}), 500


# ============================================================================
# Entry Point
# ============================================================================

if __name__ == '__main__':
    logger.info("Starting ML Microservice on port 5001")
    app.run(debug=True, host='0.0.0.0', port=5001)