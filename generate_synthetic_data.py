"""
============================================================================
generate_synthetic_data.py — Synthetic Scholar & Academic Data Generator
============================================================================
Generates 100 synthetic scholars with realistic academic profiles for the
TSU Scholarship Management System ML pipeline.

Features:
    - 4-year and 5-year program support
    - Realistic GWA distribution (1.00–5.00) using TSU's grading scale
    - Semester-by-semester progression with realistic trends
    - Subject logs per semester (5–8 subjects each)
    - Three student archetypes: improving, declining, failing
    - Deterministic seed for reproducibility

Output Options:
    --mode mysql   → Direct MySQL INSERT (default)
    --mode csv     → CSV files (scholars.csv, academic_history.csv, subject_logs.csv)
    --mode json    → JSON training dataset (training_data.json)
    --mode all     → All three outputs

Usage:
    python generate_synthetic_data.py --mode mysql
    python generate_synthetic_data.py --mode csv --output-dir ./data
    python generate_synthetic_data.py --mode all

Dependencies:
    pip install mysql-connector-python numpy
============================================================================
"""

import os
import sys
import json
import csv
import argparse
import random
from datetime import datetime
from typing import List, Dict, Tuple

import numpy as np

# ============================================================================
# Configuration
# ============================================================================

NUM_SCHOLARS = 100
SEED = 42

DB_CONFIG = {
    'host':     os.environ.get('DB_HOST', 'localhost'),
    'user':     os.environ.get('DB_USER', 'root'),
    'password': os.environ.get('DB_PASS', ''),
    'database': os.environ.get('DB_NAME', 'users_database'),
}

# TSU Courses with program durations
COURSES = [
    # 4-year programs
    ('BS Computer Science', 4),
    ('BS Information Technology', 4),
    ('BS Accountancy', 4),
    ('BS Business Administration', 4),
    ('BS Nursing', 4),
    ('BS Civil Engineering', 4),
    ('BS Electrical Engineering', 4),
    ('BS Mechanical Engineering', 4),
    ('BS Education', 4),
    ('BS Psychology', 4),
    ('BS Criminology', 4),
    ('BS Agriculture', 4),
    # 5-year programs
    ('BS Architecture', 5),
    ('BS Landscape Architecture', 5),
]

# Common subject codes per year level (simplified)
SUBJECT_POOL = {
    1: ['GEC 1', 'GEC 2', 'GEC 3', 'GEC 4', 'GEC 5', 'GEC 6', 'MATH 1', 'NSCI 1', 'PE 1', 'NSTP 1'],
    2: ['GEC 7', 'GEC 8', 'MATH 2', 'STAT 1', 'PROG 1', 'PROG 2', 'ACCT 1', 'ECON 1', 'PE 2', 'HUM 1'],
    3: ['MAJOR 1', 'MAJOR 2', 'MAJOR 3', 'MAJOR 4', 'ELEC 1', 'ELEC 2', 'RES 1', 'PRAC 1', 'PE 3'],
    4: ['MAJOR 5', 'MAJOR 6', 'MAJOR 7', 'ELEC 3', 'ELEC 4', 'RES 2', 'THESIS 1', 'OJT 1'],
    5: ['MAJOR 8', 'MAJOR 9', 'MAJOR 10', 'DESIGN 1', 'DESIGN 2', 'THESIS 2', 'OJT 2'],
}

# Semesters per academic year
SEMESTERS = ['1st Semester', '2nd Semester']

# Starting academic year
BASE_YEAR = 2022


# ============================================================================
# Student Archetypes
# ============================================================================

class StudentArchetype:
    """Defines behavioral patterns for synthetic students."""

    # Weights: [improving, stable, declining, failing]
    ARCHETYPE_WEIGHTS = [0.25, 0.35, 0.25, 0.15]
    ARCHETYPES = ['improving', 'stable', 'declining', 'failing']

    @staticmethod
    def get_archetype(rng: np.random.Generator) -> str:
        return rng.choice(
            StudentArchetype.ARCHETYPES,
            p=StudentArchetype.ARCHETYPE_WEIGHTS
        )

    @staticmethod
    def generate_gwa_sequence(
        archetype: str,
        num_semesters: int,
        rng: np.random.Generator
    ) -> List[float]:
        """
        Generate a sequence of semester GWAs based on archetype.

        TSU uses 1.00 (best) to 5.00 (failing).
        Passing threshold: <= 3.00
        Dean's List: <= 1.75
        """
        gwas = []

        if archetype == 'improving':
            # Starts mediocre, improves over time
            base = rng.uniform(2.00, 3.00)
            improvement_rate = rng.uniform(0.05, 0.15)
            for i in range(num_semesters):
                gwa = base - (improvement_rate * i) + rng.normal(0, 0.15)
                gwas.append(max(1.00, min(5.00, round(gwa, 2))))

        elif archetype == 'stable':
            # Consistently good performer
            base = rng.uniform(1.30, 2.20)
            for i in range(num_semesters):
                gwa = base + rng.normal(0, 0.20)
                gwas.append(max(1.00, min(5.00, round(gwa, 2))))

        elif archetype == 'declining':
            # Starts well, gets worse
            base = rng.uniform(1.50, 2.00)
            decline_rate = rng.uniform(0.10, 0.25)
            for i in range(num_semesters):
                gwa = base + (decline_rate * i) + rng.normal(0, 0.15)
                gwas.append(max(1.00, min(5.00, round(gwa, 2))))

        elif archetype == 'failing':
            # Consistently poor, some failing semesters
            base = rng.uniform(3.00, 4.00)
            for i in range(num_semesters):
                gwa = base + rng.normal(0, 0.40)
                gwas.append(max(1.00, min(5.00, round(gwa, 2))))

        return gwas


# ============================================================================
# Grade Generator for Subject Logs
# ============================================================================

def generate_subject_grades(
    target_gwa: float,
    num_subjects: int,
    rng: np.random.Generator
) -> List[Dict]:
    """
    Generate individual subject grades that approximate the target GWA.

    Returns list of dicts with keys: grade, units, remarks
    """
    subjects = []
    grades = []

    for _ in range(num_subjects):
        # Generate grade around target with variance
        grade = target_gwa + rng.normal(0, 0.50)
        grade = max(1.00, min(5.00, round(grade, 2)))
        grades.append(grade)

    # Adjust grades to approximate target GWA
    current_avg = np.mean(grades)
    adjustment = target_gwa - current_avg
    grades = [max(1.00, min(5.00, round(g + adjustment * 0.5, 2))) for g in grades]

    for grade in grades:
        units = rng.choice([2, 3, 3, 3, 3, 5])  # weighted toward 3 units

        if grade > 3.00:
            remarks = 'Failed'
        elif grade == 0 or rng.random() < 0.02:
            if rng.random() < 0.3:
                remarks = 'INC'
                grade = None
            elif rng.random() < 0.1:
                remarks = 'Dropped'
                grade = None
            else:
                remarks = 'Passed'
        else:
            remarks = 'Passed'

        subjects.append({
            'grade': grade,
            'units': int(units),
            'remarks': remarks,
        })

    return subjects


# ============================================================================
# Data Generator
# ============================================================================

def generate_all_data(rng: np.random.Generator) -> Tuple[List, List, List]:
    """
    Generate scholars, academic_history, and subject_logs data.

    Returns: (scholars, history_rows, subject_rows)
    """
    scholars = []
    history_rows = []
    subject_rows = []

    first_names = [
        'Juan', 'Maria', 'Jose', 'Ana', 'Pedro', 'Rosa', 'Carlo', 'Angela',
        'Miguel', 'Sofia', 'Rafael', 'Isabel', 'Antonio', 'Carmela', 'Diego',
        'Patricia', 'Ernesto', 'Gloria', 'Fernando', 'Teresa', 'Gabriel',
        'Lucia', 'Roberto', 'Elena', 'Marco', 'Diana', 'Victor', 'Irene',
        'Luis', 'Carmen', 'Julio', 'Fatima', 'Eduardo', 'Bianca', 'Ricardo',
        'Jasmine', 'Alejandro', 'Nicole', 'Enrique', 'Christine', 'Arturo',
        'Stephanie', 'Leonardo', 'Katherine', 'Manuel', 'Rosario', 'Sergio',
        'Angelica', 'Raymond', 'Maricel',
    ]
    last_names = [
        'Santos', 'Reyes', 'Cruz', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza',
        'Torres', 'Villanueva', 'Ramos', 'Gonzales', 'Dela Cruz', 'Castro',
        'Flores', 'Rivera', 'Aquino', 'Navarro', 'Fernandez', 'Lopez', 'Diaz',
        'Mercado', 'Pascual', 'Miranda', 'Salazar', 'Aguilar', 'Perez',
        'Gutierrez', 'De Leon', 'Soriano', 'Manalo', 'Salvador', 'Domingo',
        'Espiritu', 'Corpuz', 'Lim', 'Tan', 'Velasco', 'Morales', 'David',
        'Santiago',
    ]

    for sid in range(1, NUM_SCHOLARS + 1):
        # Pick random course
        course, duration = rng.choice(COURSES)

        # Random year level (distribution weighted toward lower years)
        year_weights = [0.30, 0.30, 0.25, 0.15]
        if duration == 5:
            year_weights = [0.25, 0.25, 0.25, 0.15, 0.10]
        year_level = rng.choice(range(1, duration + 1), p=year_weights)

        # Generate name
        fname = rng.choice(first_names)
        lname = rng.choice(last_names)
        name = f"{fname} {lname}"

        student_number = f"TSU-{2022 + rng.integers(0, 4):04d}-{sid:05d}"

        archetype = StudentArchetype.get_archetype(rng)

        # Number of completed semesters (up to current year level × 2)
        max_sems = year_level * 2
        completed_sems = rng.integers(max(1, max_sems - 1), max_sems + 1)

        # Generate GWA sequence
        gwas = StudentArchetype.generate_gwa_sequence(archetype, completed_sems, rng)

        # Determine status
        latest_gwa = gwas[-1] if gwas else 3.0
        if latest_gwa > 3.5:
            status = 'Inactive'
        elif year_level >= duration and latest_gwa <= 3.0:
            status = 'Graduated'
        else:
            status = 'Active'

        scholar = {
            'student_id': sid,
            'student_number': student_number,
            'name': name,
            'course': course,
            'program_duration': duration,
            'year_level': year_level,
            'status': status,
            '_archetype': archetype,
        }
        scholars.append(scholar)

        # Generate academic_history & subject_logs for completed semesters
        sem_idx = 0
        for yr in range(1, year_level + 1):
            for sem_name in SEMESTERS:
                if sem_idx >= len(gwas):
                    break

                ay_start = BASE_YEAR + (yr - 1)
                academic_year = f"{ay_start}-{ay_start + 1}"
                gwa = gwas[sem_idx]

                # Units completed for this semester
                num_subjects = rng.integers(5, 9)
                subjects = generate_subject_grades(gwa, num_subjects, rng)

                total_units = sum(s['units'] for s in subjects if s['remarks'] in ('Passed',))
                if total_units == 0:
                    total_units = sum(s['units'] for s in subjects)

                # Recompute GWA from actual subject grades
                graded = [(s['grade'], s['units']) for s in subjects if s['grade'] is not None]
                actual_gwa = gwa
                if graded:
                    weighted = sum(g * u for g, u in graded)
                    total_u = sum(u for _, u in graded)
                    if total_u > 0:
                        actual_gwa = round(weighted / total_u, 2)

                # Determine gwa_source
                if rng.random() < 0.70:
                    gwa_source = 'Verified'
                elif rng.random() < 0.50:
                    gwa_source = 'Self-Reported'
                else:
                    gwa_source = 'Synthetic'

                history_rows.append({
                    'student_id': sid,
                    'academic_year': academic_year,
                    'semester': sem_name,
                    'year_level': yr,
                    'gwa': actual_gwa,
                    'gwa_source': gwa_source,
                    'units_completed': total_units,
                    'status': 'Completed',
                })

                # Subject logs
                available_subjects = SUBJECT_POOL.get(yr, SUBJECT_POOL[4])
                chosen_codes = rng.choice(
                    available_subjects,
                    size=min(num_subjects, len(available_subjects)),
                    replace=False
                ).tolist()

                # Pad with generic codes if needed
                while len(chosen_codes) < num_subjects:
                    chosen_codes.append(f"ELEC-{rng.integers(100, 999)}")

                for i, subj in enumerate(subjects):
                    subject_rows.append({
                        'student_id': sid,
                        'academic_year': academic_year,
                        'semester': sem_name,
                        'subject_code': chosen_codes[i] if i < len(chosen_codes) else f"SUBJ-{i}",
                        'grade': subj['grade'],
                        'units': subj['units'],
                        'remarks': subj['remarks'],
                    })

                sem_idx += 1

        # Fill remaining skeleton semesters with NULL gwa
        for yr in range(1, duration + 1):
            for sem_name in SEMESTERS:
                ay_start = BASE_YEAR + (yr - 1)
                academic_year = f"{ay_start}-{ay_start + 1}"

                # Check if already generated
                exists = any(
                    h['student_id'] == sid and h['academic_year'] == academic_year and h['semester'] == sem_name
                    for h in history_rows
                )
                if not exists:
                    history_rows.append({
                        'student_id': sid,
                        'academic_year': academic_year,
                        'semester': sem_name,
                        'year_level': yr,
                        'gwa': None,
                        'gwa_source': None,
                        'units_completed': None,
                        'status': 'Pending',
                    })

    return scholars, history_rows, subject_rows


# ============================================================================
# Output: MySQL Direct Insert
# ============================================================================

def insert_to_mysql(scholars, history_rows, subject_rows):
    """Insert generated data directly into MySQL."""
    import mysql.connector

    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()

    print(f"Inserting {len(scholars)} scholars...")
    for s in scholars:
        cursor.execute(
            "INSERT IGNORE INTO scholars "
            "(student_id, student_number, name, course, program_duration, year_level, status) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s)",
            (s['student_id'], s['student_number'], s['name'], s['course'],
             s['program_duration'], s['year_level'], s['status'])
        )

    print(f"Inserting {len(history_rows)} academic_history rows...")
    for h in history_rows:
        cursor.execute(
            "INSERT IGNORE INTO academic_history "
            "(student_id, academic_year, semester, year_level, gwa, gwa_source, units_completed, status) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s, %s)",
            (h['student_id'], h['academic_year'], h['semester'], h['year_level'],
             h['gwa'], h['gwa_source'], h['units_completed'], h['status'])
        )

    print(f"Inserting {len(subject_rows)} subject_logs rows...")
    for sl in subject_rows:
        cursor.execute(
            "INSERT INTO subject_logs "
            "(student_id, academic_year, semester, subject_code, grade, units, remarks) "
            "VALUES (%s, %s, %s, %s, %s, %s, %s)",
            (sl['student_id'], sl['academic_year'], sl['semester'], sl['subject_code'],
             sl['grade'], sl['units'], sl['remarks'])
        )

    conn.commit()
    cursor.close()
    conn.close()
    print("MySQL insert complete.")


# ============================================================================
# Output: CSV
# ============================================================================

def export_to_csv(scholars, history_rows, subject_rows, output_dir: str):
    """Export generated data to CSV files."""
    os.makedirs(output_dir, exist_ok=True)

    # Scholars CSV
    scholars_path = os.path.join(output_dir, 'scholars.csv')
    with open(scholars_path, 'w', newline='', encoding='utf-8') as f:
        cols = ['student_id', 'student_number', 'name', 'course', 'program_duration', 'year_level', 'status']
        writer = csv.DictWriter(f, fieldnames=cols, extrasaction='ignore')
        writer.writeheader()
        writer.writerows(scholars)
    print(f"Written: {scholars_path}")

    # Academic History CSV
    history_path = os.path.join(output_dir, 'academic_history.csv')
    with open(history_path, 'w', newline='', encoding='utf-8') as f:
        cols = ['student_id', 'academic_year', 'semester', 'year_level', 'gwa', 'gwa_source', 'units_completed', 'status']
        writer = csv.DictWriter(f, fieldnames=cols)
        writer.writeheader()
        writer.writerows(history_rows)
    print(f"Written: {history_path}")

    # Subject Logs CSV
    subjects_path = os.path.join(output_dir, 'subject_logs.csv')
    with open(subjects_path, 'w', newline='', encoding='utf-8') as f:
        cols = ['student_id', 'academic_year', 'semester', 'subject_code', 'grade', 'units', 'remarks']
        writer = csv.DictWriter(f, fieldnames=cols)
        writer.writeheader()
        writer.writerows(subject_rows)
    print(f"Written: {subjects_path}")


# ============================================================================
# Output: JSON Training Dataset
# ============================================================================

def export_to_json(scholars, history_rows, subject_rows, output_dir: str):
    """Export as JSON training dataset with feature vectors and labels."""
    os.makedirs(output_dir, exist_ok=True)

    # Build per-student features
    training_data = []

    for s in scholars:
        sid = s['student_id']

        # Get this student's completed history
        student_history = [
            h for h in history_rows
            if h['student_id'] == sid and h['gwa'] is not None and h['gwa_source'] != 'Synthetic'
        ]
        student_subjects = [sl for sl in subject_rows if sl['student_id'] == sid]

        if not student_history:
            continue

        sem_gwas = [float(h['gwa']) for h in student_history]
        total_units = sum(int(h['units_completed'] or 0) for h in student_history)

        # Compute weighted GWA
        weighted = sum(float(h['gwa']) * int(h['units_completed'] or 0) for h in student_history)
        cum_gwa = round(weighted / total_units, 4) if total_units > 0 else 0.0

        # Subject analysis
        failed = sum(1 for sl in student_subjects if sl['remarks'] == 'Failed')
        inc = sum(1 for sl in student_subjects if sl['remarks'] == 'INC')
        dropped = sum(1 for sl in student_subjects if sl['remarks'] == 'Dropped')

        # GWA trend
        gwa_trend = 0.0
        if len(sem_gwas) >= 2:
            x = np.arange(len(sem_gwas))
            coeffs = np.polyfit(x, sem_gwas, 1)
            gwa_trend = round(float(coeffs[0]), 4)

        sems_completed = len(student_history)
        avg_units = round(total_units / sems_completed, 2) if sems_completed > 0 else 0

        # Determine label
        if cum_gwa <= 0:
            label = 0
        elif failed >= 2 or cum_gwa > 3.0:
            label = 0  # At-Risk
        elif cum_gwa <= 1.50 and failed == 0:
            label = 2  # Potential Dean's Lister
        else:
            label = 1  # On-Time Graduate

        label_name = {0: 'At-Risk', 1: 'On-Time Graduate', 2: 'Potential Deans Lister'}[label]

        training_data.append({
            'student_id': sid,
            'student_number': s['student_number'],
            'name': s['name'],
            'course': s['course'],
            'archetype': s.get('_archetype', 'unknown'),
            'features': {
                'year_level': s['year_level'],
                'program_duration': s['program_duration'],
                'semesters_completed': sems_completed,
                'cumulative_gwa': cum_gwa,
                'latest_gwa': sem_gwas[-1] if sem_gwas else 0,
                'gwa_trend': gwa_trend,
                'total_units': total_units,
                'failed_subjects': failed,
                'inc_subjects': inc,
                'dropped_subjects': dropped,
                'avg_units_per_sem': avg_units,
            },
            'vector': [
                s['year_level'], s['program_duration'], sems_completed,
                cum_gwa, sem_gwas[-1] if sem_gwas else 0, gwa_trend,
                total_units, failed, inc, dropped, avg_units,
            ],
            'label': label,
            'label_name': label_name,
        })

    output_path = os.path.join(output_dir, 'training_data.json')
    with open(output_path, 'w', encoding='utf-8') as f:
        json.dump({
            'generated_at': datetime.utcnow().isoformat(),
            'num_samples': len(training_data),
            'feature_names': [
                'year_level', 'program_duration', 'semesters_completed',
                'cumulative_gwa', 'latest_gwa', 'gwa_trend',
                'total_units', 'failed_subjects', 'inc_subjects',
                'dropped_subjects', 'avg_units_per_sem',
            ],
            'label_map': {0: 'At-Risk', 1: 'On-Time Graduate', 2: 'Potential Deans Lister'},
            'data': training_data,
        }, f, indent=2, default=str)

    print(f"Written: {output_path}")

    # Print distribution
    from collections import Counter
    dist = Counter(d['label_name'] for d in training_data)
    print(f"\nLabel distribution:")
    for label, count in sorted(dist.items()):
        print(f"  {label}: {count} ({count/len(training_data)*100:.1f}%)")


# ============================================================================
# Entry Point
# ============================================================================

def main():
    parser = argparse.ArgumentParser(description='Generate synthetic scholar data for ML training')
    parser.add_argument(
        '--mode', choices=['mysql', 'csv', 'json', 'all'],
        default='mysql', help='Output mode (default: mysql)'
    )
    parser.add_argument(
        '--output-dir', default='./synthetic_data',
        help='Output directory for CSV/JSON files (default: ./synthetic_data)'
    )
    parser.add_argument(
        '--count', type=int, default=NUM_SCHOLARS,
        help=f'Number of scholars to generate (default: {NUM_SCHOLARS})'
    )
    parser.add_argument(
        '--seed', type=int, default=SEED,
        help=f'Random seed for reproducibility (default: {SEED})'
    )
    args = parser.parse_args()

    global NUM_SCHOLARS
    NUM_SCHOLARS = args.count

    rng = np.random.default_rng(args.seed)
    random.seed(args.seed)

    print(f"Generating data for {NUM_SCHOLARS} scholars (seed={args.seed})...")
    scholars, history_rows, subject_rows = generate_all_data(rng)

    print(f"Generated: {len(scholars)} scholars, {len(history_rows)} history rows, {len(subject_rows)} subject logs")

    if args.mode in ('mysql', 'all'):
        print("\n--- MySQL Insert ---")
        insert_to_mysql(scholars, history_rows, subject_rows)

    if args.mode in ('csv', 'all'):
        print("\n--- CSV Export ---")
        export_to_csv(scholars, history_rows, subject_rows, args.output_dir)

    if args.mode in ('json', 'all'):
        print("\n--- JSON Export ---")
        export_to_json(scholars, history_rows, subject_rows, args.output_dir)

    print("\nDone!")


if __name__ == '__main__':
    main()
