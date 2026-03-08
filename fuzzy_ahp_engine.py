"""
Fuzzy AHP Engine for Scholarship Evaluation System
Implements Triangular Fuzzy Numbers (TFN), pairwise comparison matrices,
normalization functions, and defuzzification methods.
"""

import numpy as np
from typing import Dict, List, Tuple, Optional
from dataclasses import dataclass


@dataclass
class ApplicantData:
    """Data class for applicant information used in Fuzzy AHP evaluation."""
    applicant_id: int
    gwa: float
    household_income: float
    awards_count: int
    is_pwd: bool
    is_indigent: bool = False
    is_indigenous: bool = False
    is_solo_parent_dependent: bool = False


@dataclass
class EvaluationResult:
    """Result of Fuzzy AHP evaluation for an applicant."""
    applicant_id: int
    normalized_scores: Dict[str, float]
    fuzzy_memberships: Dict[str, Dict[str, float]]
    defuzzified_scores: Dict[str, float]
    scholarship_scores: Dict[str, float]
    recommended_scholarship: str
    suitability_score: float
    ranking: List[Tuple[str, float]]


class TriangularFuzzyNumber:
    """
    Triangular Fuzzy Number (TFN) representation.
    A TFN is defined by three values: (l, m, u) where l <= m <= u
    - l: lower bound (most pessimistic value)
    - m: modal value (most likely value)
    - u: upper bound (most optimistic value)
    """
    
    def __init__(self, l: float, m: float, u: float):
        if not (l <= m <= u):
            raise ValueError(f"TFN values must satisfy l <= m <= u, got ({l}, {m}, {u})")
        self.l = l
        self.m = m
        self.u = u
    
    def centroid(self) -> float:
        """Calculate centroid defuzzification: (l + m + u) / 3"""
        return (self.l + self.m + self.u) / 3
    
    def __repr__(self) -> str:
        return f"TFN({self.l}, {self.m}, {self.u})"
    
    def __mul__(self, other):
        """Multiply TFN by scalar or another TFN."""
        if isinstance(other, (int, float)):
            return TriangularFuzzyNumber(self.l * other, self.m * other, self.u * other)
        elif isinstance(other, TriangularFuzzyNumber):
            return TriangularFuzzyNumber(
                self.l * other.l,
                self.m * other.m,
                self.u * other.u
            )
        raise TypeError(f"Cannot multiply TFN with {type(other)}")
    
    def __add__(self, other):
        """Add TFN with another TFN."""
        if isinstance(other, TriangularFuzzyNumber):
            return TriangularFuzzyNumber(
                self.l + other.l,
                self.m + other.m,
                self.u + other.u
            )
        raise TypeError(f"Cannot add TFN with {type(other)}")


class FuzzyAHPEngine:
    """
    Fuzzy Analytic Hierarchy Process (AHP) Engine for scholarship evaluation.
    
    This engine implements the complete Fuzzy AHP methodology:
    1. Normalization of raw criteria values
    2. Fuzzification using Triangular Fuzzy Numbers
    3. Aggregation with pairwise comparison weights
    4. Defuzzification to obtain crisp scores
    5. Ranking of scholarships based on suitability
    """
    
    # TFN definitions for linguistic terms
    TFN_DEFINITIONS = {
        'gwa': {
            'Low': TriangularFuzzyNumber(0.0, 0.2, 0.4),
            'Average': TriangularFuzzyNumber(0.3, 0.5, 0.7),
            'Good': TriangularFuzzyNumber(0.6, 0.75, 0.9),
            'Excellent': TriangularFuzzyNumber(0.8, 0.9, 1.0)
        },
        'income': {
            'High': TriangularFuzzyNumber(0.0, 0.2, 0.4),  # High income = low score (need-based)
            'Average': TriangularFuzzyNumber(0.3, 0.5, 0.7),
            'Low': TriangularFuzzyNumber(0.6, 0.75, 0.9),
            'Very_Low': TriangularFuzzyNumber(0.8, 0.9, 1.0)
        },
        'awards': {
            'None': TriangularFuzzyNumber(0.0, 0.0, 0.2),
            'Few': TriangularFuzzyNumber(0.1, 0.33, 0.5),
            'Moderate': TriangularFuzzyNumber(0.4, 0.6, 0.8),
            'Many': TriangularFuzzyNumber(0.7, 0.85, 1.0)
        },
        'pwd': {
            'No': TriangularFuzzyNumber(0.0, 0.0, 0.0),
            'Yes': TriangularFuzzyNumber(0.8, 0.9, 1.0)
        }
    }
    
    # Pairwise comparison matrices for different scholarship types
    # Weights represent relative importance of criteria
    # GWA, Income, PWD, Awards
    SCHOLARSHIP_WEIGHTS = {
        'Merit': {
            'gwa': 0.50,      # Academic performance is most important
            'income': 0.15,   # Less focus on financial need
            'pwd': 0.10,      # Disability consideration
            'awards': 0.25    # Recognition of achievements
        },
        'Financial_Assistance': {
            'gwa': 0.20,      # Basic academic requirement
            'income': 0.50,   # Financial need is primary
            'pwd': 0.20,      # Support for PWD
            'awards': 0.10    # Less emphasis on awards
        },
        'Athletic': {
            'gwa': 0.25,      # Maintain academic standing
            'income': 0.15,   # Some financial consideration
            'pwd': 0.10,      # Disability consideration
            'awards': 0.50    # Sports achievements paramount
        },
        'Special_Program': {
            'gwa': 0.30,      # Good academic standing
            'income': 0.30,   # Balanced financial consideration
            'pwd': 0.25,      # Special consideration for PWD
            'awards': 0.15    # Some achievement recognition
        },
        'General': {
            'gwa': 0.30,      # Balanced approach
            'income': 0.30,   # Balanced approach
            'pwd': 0.20,      # PWD consideration
            'awards': 0.20    # Awards consideration
        }
    }
    #EDITED
    def get_scholarship_weights_from_db():
        from ahpT import db, Scholarship
        weights = {}
        scholarships = Scholarship.query.all()
        for sch in scholarships:
            weights[sch.name] = {
                'gwa': sch.gwa_weight or 0.3,
                'income': sch.income_weight or 0.3,
                'pwd': sch.pwd_weight or 0.2,
                'awards': sch.awards_weight or 0.2
            }
        return weights
    

    
    # Normalization parameters
    GWA_MIN = 1.0    # Best possible GWA (Philippine system: 1.0 is highest)
    GWA_MAX = 5.0    # Lowest passing GWA
    INCOME_MAX = 100000.0  # Maximum monthly household income threshold
    AWARDS_MAX = 10  # Maximum awards count for normalization
    
    def __init__(self, 
                 gwa_min: float = 1.0, 
                 gwa_max: float = 5.0,
                 income_max: float = 100000.0,
                 awards_max: int = 10):
        """
        Initialize the Fuzzy AHP Engine with configurable parameters.
        
        Args:
            gwa_min: Best possible GWA (default 1.0 for Philippine system)
            gwa_max: Lowest passing GWA (default 5.0)
            income_max: Maximum household income for normalization
            awards_max: Maximum awards count for normalization
        """
        self.gwa_min = gwa_min
        self.gwa_max = gwa_max
        self.income_max = income_max
        self.awards_max = awards_max
        
        # Universe of discourse for membership functions
        self.x = np.linspace(0, 1, 101)
    
    # ==================== NORMALIZATION FUNCTIONS ====================
    
    def normalize_gwa(self, gwa: float) -> float:
        """
        Normalize GWA to 0-1 range.
        Higher GWA (lower number in Philippine system) = higher normalized score.
        
        Args:
            gwa: Grade Weighted Average (1.0 to 5.0)
        
        Returns:
            Normalized score (0.0 to 1.0)
        """
        if gwa is None or gwa <= 0:
            return 0.0
        
        # Clamp to valid range
        gwa = max(self.gwa_min, min(self.gwa_max, gwa))
        
        # Inverse normalization: lower GWA number = higher score
        normalized = (self.gwa_max - gwa) / (self.gwa_max - self.gwa_min)
        return max(0.0, min(1.0, normalized))
    
    def normalize_income(self, income: float) -> float:
        """
        Normalize household income to 0-1 range (need-based).
        Lower income = higher normalized score.
        
        Args:
            income: Monthly household income
        
        Returns:
            Normalized score (0.0 to 1.0)
        """
        if income is None or income < 0:
            return 1.0  # No income data = maximum need
        
        # Clamp to valid range
        income = min(income, self.income_max)
        
        # Inverse normalization: lower income = higher score
        normalized = 1.0 - (income / self.income_max)
        return max(0.0, min(1.0, normalized))
    
    def normalize_awards(self, awards_count: int) -> float:
        """
        Normalize awards count to 0-1 range.
        More awards = higher normalized score.
        
        Args:
            awards_count: Number of academic/extracurricular awards
        
        Returns:
            Normalized score (0.0 to 1.0)
        """
        if awards_count is None or awards_count < 0:
            return 0.0
        
        # Clamp to valid range
        awards_count = min(awards_count, self.awards_max)
        
        normalized = awards_count / self.awards_max
        return max(0.0, min(1.0, normalized))
    
    def normalize_pwd(self, is_pwd: bool) -> float:
        """
        Normalize PWD status to 0-1.
        PWD = 1.0, Non-PWD = 0.0
        
        Args:
            is_pwd: Boolean indicating if applicant is a Person With Disability
        
        Returns:
            1.0 if PWD, 0.0 otherwise
        """
        return 1.0 if is_pwd else 0.0
    
    def normalize_applicant(self, applicant: ApplicantData) -> Dict[str, float]:
        """
        Normalize all criteria for an applicant.
        
        Args:
            applicant: ApplicantData object
        
        Returns:
            Dictionary of normalized scores for each criterion
        """
        return {
            'gwa': self.normalize_gwa(applicant.gwa),
            'income': self.normalize_income(applicant.household_income),
            'awards': self.normalize_awards(applicant.awards_count),
            'pwd': self.normalize_pwd(applicant.is_pwd)
        }
    
    # ==================== FUZZIFICATION FUNCTIONS ====================
    
    def triangular_membership(self, x: float, tfn: TriangularFuzzyNumber) -> float:
        """
        Calculate membership degree for a value in a triangular fuzzy set.
        
        Args:
            x: Input value (0-1 normalized)
            tfn: Triangular Fuzzy Number defining the membership function
        
        Returns:
            Membership degree (0.0 to 1.0)
        """
        l, m, u = tfn.l, tfn.m, tfn.u
        
        if x <= l or x >= u:
            return 0.0
        elif l < x <= m:
            if m == l:
                return 1.0
            return (x - l) / (m - l)
        elif m < x < u:
            if u == m:
                return 1.0
            return (u - x) / (u - m)
        else:
            return 0.0
    
    def fuzzify_criterion(self, value: float, criterion: str) -> Dict[str, float]:
        """
        Fuzzify a normalized criterion value using defined TFNs.
        
        Args:
            value: Normalized criterion value (0-1)
            criterion: Name of the criterion ('gwa', 'income', 'awards', 'pwd')
        
        Returns:
            Dictionary mapping linguistic terms to membership degrees
        """
        if criterion not in self.TFN_DEFINITIONS:
            raise ValueError(f"Unknown criterion: {criterion}")
        
        tfn_set = self.TFN_DEFINITIONS[criterion]
        memberships = {}
        
        for term, tfn in tfn_set.items():
            # For PWD, use direct matching
            if criterion == 'pwd':
                if term == 'Yes' and value >= 0.5:
                    memberships[term] = 1.0
                elif term == 'No' and value < 0.5:
                    memberships[term] = 1.0
                else:
                    memberships[term] = 0.0
            else:
                memberships[term] = self.triangular_membership(value, tfn)
        
        return memberships
    
    def fuzzify_applicant(self, normalized_scores: Dict[str, float]) -> Dict[str, Dict[str, float]]:
        """
        Fuzzify all normalized scores for an applicant.
        
        Args:
            normalized_scores: Dictionary of normalized criterion values
        
        Returns:
            Dictionary mapping criteria to their fuzzy memberships
        """
        fuzzy_memberships = {}
        for criterion, value in normalized_scores.items():
            fuzzy_memberships[criterion] = self.fuzzify_criterion(value, criterion)
        return fuzzy_memberships
    
    # ==================== DEFUZZIFICATION FUNCTIONS ====================
    
    def defuzzify_centroid(self, memberships: Dict[str, float], 
                           tfn_set: Dict[str, TriangularFuzzyNumber]) -> float:
        """
        Defuzzify using weighted centroid method.
        
        Args:
            memberships: Dictionary of membership degrees for each linguistic term
            tfn_set: Dictionary of TFNs for the criterion
        
        Returns:
            Crisp defuzzified value (0-1)
        """
        if not memberships or all(m == 0 for m in memberships.values()):
            return 0.0
        
        # Find the linguistic term with highest membership
        best_term = max(memberships, key=memberships.get)
        best_membership = memberships[best_term]
        
        if best_membership == 0:
            return 0.0
        
        # Use centroid of the best matching TFN
        tfn = tfn_set[best_term]
        return tfn.centroid()
    
    def defuzzify_weighted_average(self, memberships: Dict[str, float],
                                    tfn_set: Dict[str, TriangularFuzzyNumber]) -> float:
        """
        Defuzzify using weighted average of centroids.
        
        Args:
            memberships: Dictionary of membership degrees for each linguistic term
            tfn_set: Dictionary of TFNs for the criterion
        
        Returns:
            Crisp defuzzified value (0-1)
        """
        total_weight = sum(memberships.values())
        if total_weight == 0:
            return 0.0
        
        weighted_sum = 0.0
        for term, membership in memberships.items():
            if membership > 0:
                centroid = tfn_set[term].centroid()
                weighted_sum += membership * centroid
        
        return weighted_sum / total_weight
    
    def defuzzify_criterion(self, criterion: str, 
                            memberships: Dict[str, float],
                            method: str = 'centroid') -> float:
        """
        Defuzzify a criterion using specified method.
        
        Args:
            criterion: Name of the criterion
            memberships: Fuzzy membership values
            method: Defuzzification method ('centroid' or 'weighted_average')
        
        Returns:
            Crisp defuzzified score
        """
        tfn_set = self.TFN_DEFINITIONS[criterion]
        
        if method == 'centroid':
            return self.defuzzify_centroid(memberships, tfn_set)
        elif method == 'weighted_average':
            return self.defuzzify_weighted_average(memberships, tfn_set)
        else:
            raise ValueError(f"Unknown defuzzification method: {method}")
    
    def defuzzify_all(self, fuzzy_memberships: Dict[str, Dict[str, float]],
                      method: str = 'weighted_average') -> Dict[str, float]:
        """
        Defuzzify all criteria for an applicant.
        
        Args:
            fuzzy_memberships: Dictionary of fuzzy memberships for each criterion
            method: Defuzzification method
        
        Returns:
            Dictionary of defuzzified scores for each criterion
        """
        defuzzified = {}
        for criterion, memberships in fuzzy_memberships.items():
            defuzzified[criterion] = self.defuzzify_criterion(criterion, memberships, method)
        return defuzzified
    
    # ==================== PAIRWISE COMPARISON MATRIX ====================
    
    def get_pairwise_matrix(self, scholarship_type: str) -> np.ndarray:
        """
        Generate pairwise comparison matrix for a scholarship type.
        
        Args:
            scholarship_type: Type of scholarship
        
        Returns:
            4x4 numpy array representing pairwise comparisons
        """
        if scholarship_type not in self.get_scholarship_weights_from_db():
            scholarship_type = 'General'
        
        weights = self.get_scholarship_weights_from_db()[scholarship_type]
        criteria = ['gwa', 'income', 'pwd', 'awards']
        n = len(criteria)
        
        # Build pairwise comparison matrix from weights
        matrix = np.zeros((n, n))
        for i, c1 in enumerate(criteria):
            for j, c2 in enumerate(criteria):
                if i == j:
                    matrix[i, j] = 1.0
                else:
                    # Ratio of weights
                    matrix[i, j] = weights[c1] / weights[c2] if weights[c2] > 0 else 1.0
        
        return matrix
    
    def check_consistency(self, matrix: np.ndarray) -> Tuple[float, bool]:
        """
        Check consistency ratio of pairwise comparison matrix.
        
        Args:
            matrix: Pairwise comparison matrix
        
        Returns:
            Tuple of (consistency ratio, is_consistent)
        """
        n = matrix.shape[0]
        
        # Calculate eigenvalues
        eigenvalues = np.linalg.eigvals(matrix)
        lambda_max = np.max(np.real(eigenvalues))
        
        # Consistency Index
        ci = (lambda_max - n) / (n - 1) if n > 1 else 0
        
        # Random Index (for n=4)
        ri_table = {1: 0, 2: 0, 3: 0.58, 4: 0.9, 5: 1.12, 6: 1.24, 7: 1.32, 8: 1.41}
        ri = ri_table.get(n, 1.41)
        
        # Consistency Ratio
        cr = ci / ri if ri > 0 else 0
        
        # CR should be less than 0.1 for acceptable consistency
        return cr, cr < 0.1
    
    # ==================== SCORE CALCULATION ====================
    
    def calculate_scholarship_score(self, defuzzified_scores: Dict[str, float],
                                     scholarship_type: str) -> float:
        """
        Calculate weighted score for a specific scholarship type.
        
        Args:
            defuzzified_scores: Defuzzified criterion scores
            scholarship_type: Type of scholarship
        
        Returns:
            Weighted suitability score (0-1)
        """
        if scholarship_type not in self.get_scholarship_weights_from_db():
            scholarship_type = 'General'
        
        weights = self.get_scholarship_weights_from_db()[scholarship_type]
        
        total_score = 0.0
        for criterion, weight in weights.items():
            score = defuzzified_scores.get(criterion, 0.0)
            total_score += score * weight
        
        return round(max(0.0, min(1.0, total_score)), 4)
    
    def calculate_all_scholarship_scores(self, 
                                          defuzzified_scores: Dict[str, float]) -> Dict[str, float]:
        """
        Calculate suitability scores for all scholarship types.
        
        Args:
            defuzzified_scores: Defuzzified criterion scores
        
        Returns:
            Dictionary mapping scholarship types to scores
        """
        scores = {}
        for scholarship_type in self.get_scholarship_weights_from_db().keys():
            scores[scholarship_type] = self.calculate_scholarship_score(
                defuzzified_scores, scholarship_type
            )
        return scores
    
    def rank_scholarships(self, scholarship_scores: Dict[str, float]) -> List[Tuple[str, float]]:
        """
        Rank scholarships by suitability score.
        
        Args:
            scholarship_scores: Dictionary of scholarship scores
        
        Returns:
            List of (scholarship_type, score) tuples sorted by score descending
        """
        return sorted(scholarship_scores.items(), key=lambda x: x[1], reverse=True)
    
    # ==================== MAIN EVALUATION METHOD ====================
    
    def evaluate(self, applicant: ApplicantData, 
                 defuzzification_method: str = 'weighted_average') -> EvaluationResult:
        """
        Perform complete Fuzzy AHP evaluation for an applicant.
        
        Args:
            applicant: ApplicantData object with applicant information
            defuzzification_method: Method for defuzzification
        
        Returns:
            EvaluationResult with complete evaluation details
        """
        # Step 1: Normalize criteria
        normalized_scores = self.normalize_applicant(applicant)
        
        # Step 2: Fuzzify normalized scores
        fuzzy_memberships = self.fuzzify_applicant(normalized_scores)
        
        # Step 3: Defuzzify to get crisp scores
        defuzzified_scores = self.defuzzify_all(fuzzy_memberships, defuzzification_method)
        
        # Step 4: Calculate scores for each scholarship type
        scholarship_scores = self.calculate_all_scholarship_scores(defuzzified_scores)
        
        # Step 5: Rank scholarships
        ranking = self.rank_scholarships(scholarship_scores)
        
        # Step 6: Determine best scholarship and overall score
        recommended_scholarship = ranking[0][0] if ranking else 'General'
        suitability_score = ranking[0][1] if ranking else 0.0
        
        return EvaluationResult(
            applicant_id=applicant.applicant_id,
            normalized_scores=normalized_scores,
            fuzzy_memberships=fuzzy_memberships,
            defuzzified_scores=defuzzified_scores,
            scholarship_scores=scholarship_scores,
            recommended_scholarship=recommended_scholarship,
            suitability_score=suitability_score,
            ranking=ranking
        )
    
    def evaluate_batch(self, applicants: List[ApplicantData]) -> List[EvaluationResult]:
        """
        Evaluate multiple applicants.
        
        Args:
            applicants: List of ApplicantData objects
        
        Returns:
            List of EvaluationResult objects
        """
        return [self.evaluate(applicant) for applicant in applicants]


# ==================== DATABASE HELPER FUNCTIONS ====================

def create_applicant_from_db_row(row: dict) -> ApplicantData:
    """
    Create ApplicantData from database row dictionary.
    
    Args:
        row: Dictionary containing database row data
    
    Returns:
        ApplicantData object
    """
    # Calculate household income from father and mother income
    father_income = row.get('father_monthly_income') or 0
    mother_income = row.get('mother_monthly_income') or 0
    household_income = float(father_income) + float(mother_income)
    
    # Count awards from achievements field (parse comma-separated or count words)
    achievements = row.get('shs_achievements') or ''
    awards_count = 0
    if achievements:
        # Count based on commas, semicolons, or newlines
        separators = [',', ';', '\n']
        for sep in separators:
            if sep in achievements:
                awards_count = max(awards_count, len([a for a in achievements.split(sep) if a.strip()]))
        if awards_count == 0 and achievements.strip():
            awards_count = 1  # At least one achievement if field is not empty
    
    return ApplicantData(
        applicant_id=row.get('id', 0),
        gwa=float(row.get('gwa') or 0),
        household_income=household_income,
        awards_count=awards_count,
        is_pwd=bool(row.get('is_pwd', 0)),
        is_indigent=bool(row.get('is_indigent', 0)),
        is_indigenous=bool(row.get('is_indigenous_group', 0)),
        is_solo_parent_dependent=bool(row.get('is_solo_parent_dependent', 0))
    )


def score_to_percentage(score: float) -> int:
    """
    Convert 0-1 score to percentage integer.
    
    Args:
        score: Float score between 0 and 1
    
    Returns:
        Integer percentage (0-100)
    """
    return round(score * 100)


# ==================== EXAMPLE USAGE ====================

if __name__ == '__main__':
    # Example usage
    engine = FuzzyAHPEngine()
    
    # Create sample applicant
    sample_applicant = ApplicantData(
        applicant_id=1,
        gwa=1.5,              # Excellent GWA
        household_income=25000,  # Low-middle income
        awards_count=3,        # Some awards
        is_pwd=False
    )
    
    # Evaluate
    result = engine.evaluate(sample_applicant)
    
    print(f"Applicant ID: {result.applicant_id}")
    print(f"\nNormalized Scores:")
    for criterion, score in result.normalized_scores.items():
        print(f"  {criterion}: {score:.4f}")
    
    print(f"\nDefuzzified Scores:")
    for criterion, score in result.defuzzified_scores.items():
        print(f"  {criterion}: {score:.4f}")
    
    print(f"\nScholarship Scores:")
    for scholarship, score in result.scholarship_scores.items():
        print(f"  {scholarship}: {score:.4f}")
    
    print(f"\nRanking:")
    for i, (scholarship, score) in enumerate(result.ranking, 1):
        print(f"  {i}. {scholarship}: {score:.4f}")
    
    print(f"\nRecommended Scholarship: {result.recommended_scholarship}")
    print(f"Suitability Score: {result.suitability_score:.4f} ({score_to_percentage(result.suitability_score)}%)")
