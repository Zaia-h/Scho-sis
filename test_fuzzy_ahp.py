"""
Test suite for Fuzzy AHP Engine
Tests normalization, fuzzification, defuzzification, and score calculation.
"""

import unittest
from fuzzy_ahp_engine import (
    FuzzyAHPEngine,
    ApplicantData,
    EvaluationResult,
    TriangularFuzzyNumber,
    score_to_percentage
)


class TestTriangularFuzzyNumber(unittest.TestCase):
    """Tests for the TriangularFuzzyNumber class."""
    
    def test_tfn_creation(self):
        """Test TFN can be created with valid values."""
        tfn = TriangularFuzzyNumber(0.2, 0.5, 0.8)
        self.assertEqual(tfn.l, 0.2)
        self.assertEqual(tfn.m, 0.5)
        self.assertEqual(tfn.u, 0.8)
    
    def test_tfn_invalid_values(self):
        """Test TFN raises error for invalid values (l > m or m > u)."""
        with self.assertRaises(ValueError):
            TriangularFuzzyNumber(0.8, 0.5, 0.2)
    
    def test_tfn_centroid(self):
        """Test centroid calculation."""
        tfn = TriangularFuzzyNumber(0.2, 0.5, 0.8)
        expected = (0.2 + 0.5 + 0.8) / 3
        self.assertAlmostEqual(tfn.centroid(), expected, places=4)
    
    def test_tfn_multiplication_scalar(self):
        """Test TFN multiplication by scalar."""
        tfn = TriangularFuzzyNumber(0.2, 0.5, 0.8)
        result = tfn * 2
        self.assertEqual(result.l, 0.4)
        self.assertEqual(result.m, 1.0)
        self.assertEqual(result.u, 1.6)


class TestNormalization(unittest.TestCase):
    """Tests for normalization functions."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_normalize_gwa_best(self):
        """Test GWA normalization for best grade (1.0)."""
        # GWA 1.0 should give highest normalized score
        normalized = self.engine.normalize_gwa(1.0)
        self.assertAlmostEqual(normalized, 1.0, places=4)
    
    def test_normalize_gwa_worst(self):
        """Test GWA normalization for worst grade (5.0)."""
        # GWA 5.0 should give lowest normalized score
        normalized = self.engine.normalize_gwa(5.0)
        self.assertAlmostEqual(normalized, 0.0, places=4)
    
    def test_normalize_gwa_middle(self):
        """Test GWA normalization for middle grade."""
        # GWA 3.0 should give middle normalized score
        normalized = self.engine.normalize_gwa(3.0)
        self.assertAlmostEqual(normalized, 0.5, places=4)
    
    def test_normalize_gwa_higher_is_better(self):
        """Test that higher GWA (lower number) gives higher score."""
        gwa_high = self.engine.normalize_gwa(1.5)  # Excellent student
        gwa_low = self.engine.normalize_gwa(3.5)   # Average student
        self.assertGreater(gwa_high, gwa_low)
    
    def test_normalize_income_zero(self):
        """Test income normalization for zero income (max need)."""
        normalized = self.engine.normalize_income(0)
        self.assertAlmostEqual(normalized, 1.0, places=4)
    
    def test_normalize_income_max(self):
        """Test income normalization for max income (no need)."""
        normalized = self.engine.normalize_income(100000)
        self.assertAlmostEqual(normalized, 0.0, places=4)
    
    def test_normalize_income_lower_is_better(self):
        """Test that lower income gives higher score (need-based)."""
        income_low = self.engine.normalize_income(10000)
        income_high = self.engine.normalize_income(80000)
        self.assertGreater(income_low, income_high)
    
    def test_normalize_awards_none(self):
        """Test awards normalization for zero awards."""
        normalized = self.engine.normalize_awards(0)
        self.assertAlmostEqual(normalized, 0.0, places=4)
    
    def test_normalize_awards_max(self):
        """Test awards normalization for max awards."""
        normalized = self.engine.normalize_awards(10)
        self.assertAlmostEqual(normalized, 1.0, places=4)
    
    def test_normalize_pwd_true(self):
        """Test PWD normalization for PWD applicant."""
        normalized = self.engine.normalize_pwd(True)
        self.assertAlmostEqual(normalized, 1.0, places=4)
    
    def test_normalize_pwd_false(self):
        """Test PWD normalization for non-PWD applicant."""
        normalized = self.engine.normalize_pwd(False)
        self.assertAlmostEqual(normalized, 0.0, places=4)


class TestFuzzification(unittest.TestCase):
    """Tests for fuzzification functions."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_fuzzify_gwa_excellent(self):
        """Test fuzzification for excellent GWA score."""
        # Normalized score of 0.9 should have high membership in 'Excellent'
        memberships = self.engine.fuzzify_criterion(0.9, 'gwa')
        self.assertIn('Excellent', memberships)
        self.assertGreater(memberships['Excellent'], 0.5)
    
    def test_fuzzify_gwa_low(self):
        """Test fuzzification for low GWA score."""
        # Normalized score of 0.2 should have high membership in 'Low'
        memberships = self.engine.fuzzify_criterion(0.2, 'gwa')
        self.assertIn('Low', memberships)
    
    def test_fuzzify_all_criteria(self):
        """Test that all criteria can be fuzzified."""
        normalized = {
            'gwa': 0.8,
            'income': 0.7,
            'awards': 0.5,
            'pwd': 1.0
        }
        fuzzy = self.engine.fuzzify_applicant(normalized)
        
        self.assertIn('gwa', fuzzy)
        self.assertIn('income', fuzzy)
        self.assertIn('awards', fuzzy)
        self.assertIn('pwd', fuzzy)


class TestDefuzzification(unittest.TestCase):
    """Tests for defuzzification functions."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_defuzzify_returns_valid_score(self):
        """Test that defuzzification returns a score between 0 and 1."""
        memberships = {'Low': 0.2, 'Average': 0.5, 'Good': 0.8, 'Excellent': 0.3}
        score = self.engine.defuzzify_criterion('gwa', memberships)
        self.assertGreaterEqual(score, 0.0)
        self.assertLessEqual(score, 1.0)
    
    def test_defuzzify_empty_memberships(self):
        """Test that empty memberships return 0."""
        score = self.engine.defuzzify_criterion('gwa', {})
        self.assertEqual(score, 0.0)


class TestScoreCalculation(unittest.TestCase):
    """Tests for scholarship score calculation."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_scores_in_valid_range(self):
        """Test that all application scores are between 0 and 1."""
        applicant = ApplicantData(
            applicant_id=1,
            gwa=2.0,
            household_income=30000,
            awards_count=3,
            is_pwd=False
        )
        result = self.engine.evaluate(applicant)
        
        self.assertGreaterEqual(result.suitability_score, 0.0)
        self.assertLessEqual(result.suitability_score, 1.0)
        
        for score in result.scholarship_scores.values():
            self.assertGreaterEqual(score, 0.0)
            self.assertLessEqual(score, 1.0)
    
    def test_better_gwa_gives_higher_score(self):
        """Test that students with better GWA get higher scores (all else equal)."""
        # Create two applicants with different GWA but same other criteria
        applicant_good_gwa = ApplicantData(
            applicant_id=1,
            gwa=1.5,  # Excellent GWA
            household_income=50000,
            awards_count=2,
            is_pwd=False
        )
        applicant_poor_gwa = ApplicantData(
            applicant_id=2,
            gwa=3.5,  # Poor GWA
            household_income=50000,
            awards_count=2,
            is_pwd=False
        )
        
        result_good = self.engine.evaluate(applicant_good_gwa)
        result_poor = self.engine.evaluate(applicant_poor_gwa)
        
        # For Merit scholarship, better GWA should give higher score
        self.assertGreater(
            result_good.scholarship_scores['Merit'],
            result_poor.scholarship_scores['Merit']
        )
    
    def test_lower_income_gives_higher_financial_score(self):
        """Test that students with lower income get higher scores (need-based)."""
        applicant_low_income = ApplicantData(
            applicant_id=1,
            gwa=2.5,
            household_income=15000,  # Low income
            awards_count=1,
            is_pwd=False
        )
        applicant_high_income = ApplicantData(
            applicant_id=2,
            gwa=2.5,
            household_income=80000,  # High income
            awards_count=1,
            is_pwd=False
        )
        
        result_low = self.engine.evaluate(applicant_low_income)
        result_high = self.engine.evaluate(applicant_high_income)
        
        # For Financial Assistance, lower income should give higher score
        self.assertGreater(
            result_low.scholarship_scores['Financial_Assistance'],
            result_high.scholarship_scores['Financial_Assistance']
        )
    
    def test_ranking_is_sorted(self):
        """Test that scholarship ranking is properly sorted descending."""
        applicant = ApplicantData(
            applicant_id=1,
            gwa=2.0,
            household_income=40000,
            awards_count=5,
            is_pwd=False
        )
        result = self.engine.evaluate(applicant)
        
        # Check ranking is sorted descending by score
        scores = [score for _, score in result.ranking]
        self.assertEqual(scores, sorted(scores, reverse=True))
    
    def test_recommended_scholarship_is_top_ranking(self):
        """Test that recommended scholarship is the top-ranked one."""
        applicant = ApplicantData(
            applicant_id=1,
            gwa=1.5,
            household_income=20000,
            awards_count=4,
            is_pwd=True
        )
        result = self.engine.evaluate(applicant)
        
        top_scholarship = result.ranking[0][0]
        self.assertEqual(result.recommended_scholarship, top_scholarship)


class TestBatchEvaluation(unittest.TestCase):
    """Tests for batch evaluation functionality."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_batch_evaluation(self):
        """Test evaluating multiple applicants at once."""
        applicants = [
            ApplicantData(applicant_id=1, gwa=1.5, household_income=20000, awards_count=5, is_pwd=False),
            ApplicantData(applicant_id=2, gwa=2.5, household_income=40000, awards_count=2, is_pwd=True),
            ApplicantData(applicant_id=3, gwa=3.5, household_income=60000, awards_count=0, is_pwd=False)
        ]
        
        results = self.engine.evaluate_batch(applicants)
        
        self.assertEqual(len(results), 3)
        for result in results:
            self.assertIsInstance(result, EvaluationResult)


class TestScoreConversion(unittest.TestCase):
    """Tests for score to percentage conversion."""
    
    def test_score_to_percentage(self):
        """Test conversion of 0-1 score to percentage."""
        self.assertEqual(score_to_percentage(0.0), 0)
        self.assertEqual(score_to_percentage(0.5), 50)
        self.assertEqual(score_to_percentage(1.0), 100)
        self.assertEqual(score_to_percentage(0.755), 76)  # Rounded


class TestEdgeCases(unittest.TestCase):
    """Tests for edge cases and boundary conditions."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_zero_values(self):
        """Test handling of zero/null values."""
        applicant = ApplicantData(
            applicant_id=1,
            gwa=0,  # Invalid GWA
            household_income=0,
            awards_count=0,
            is_pwd=False
        )
        result = self.engine.evaluate(applicant)
        
        # Should still produce valid result
        self.assertGreaterEqual(result.suitability_score, 0.0)
        self.assertLessEqual(result.suitability_score, 1.0)
    
    def test_extreme_values(self):
        """Test handling of extreme values."""
        applicant = ApplicantData(
            applicant_id=1,
            gwa=1.0,  # Perfect GWA
            household_income=0,  # No income
            awards_count=100,  # Many awards (will be clamped)
            is_pwd=True
        )
        result = self.engine.evaluate(applicant)
        
        # Should still produce valid result in range
        self.assertGreaterEqual(result.suitability_score, 0.0)
        self.assertLessEqual(result.suitability_score, 1.0)


class TestNoRuntimeErrors(unittest.TestCase):
    """Tests that the algorithm runs without errors on various inputs."""
    
    def setUp(self):
        self.engine = FuzzyAHPEngine()
    
    def test_algorithm_runs_without_errors(self):
        """Test algorithm completes without exceptions for various inputs."""
        test_cases = [
            {'gwa': 1.0, 'income': 0, 'awards': 0, 'pwd': False},
            {'gwa': 5.0, 'income': 100000, 'awards': 10, 'pwd': True},
            {'gwa': 2.5, 'income': 50000, 'awards': 5, 'pwd': False},
            {'gwa': 1.75, 'income': 25000, 'awards': 3, 'pwd': True},
        ]
        
        for i, tc in enumerate(test_cases):
            with self.subTest(test_case=i):
                applicant = ApplicantData(
                    applicant_id=i,
                    gwa=tc['gwa'],
                    household_income=tc['income'],
                    awards_count=tc['awards'],
                    is_pwd=tc['pwd']
                )
                try:
                    result = self.engine.evaluate(applicant)
                    self.assertIsNotNone(result)
                    self.assertIsNotNone(result.recommended_scholarship)
                    self.assertIsNotNone(result.suitability_score)
                except Exception as e:
                    self.fail(f"Algorithm raised exception for test case {i}: {e}")


if __name__ == '__main__':
    # Run tests with verbose output
    unittest.main(verbosity=2)
