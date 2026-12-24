<?php

namespace App\Services;

use Illuminate\Support\Collection;

class CombinedResultProcessor
{
    private const RESULT_RULES = ['Average', 'Percentage'];

    private const PASSING_RULES = [
        'Last Exam Pass/Fail',
        'Subject Wise Pass/Fail',
        'Average (Short Code)',
        'Average (Total Marks)',
    ];

    private const ROUNDING_METHODS = [
        'Without Fraction',
        'Always Up',
        'Always Down',
        'At Actual',
    ];

    // Combined-exam method_of_evaluation for the current request (null = not sent / old config).
    private ?string $combinedMethod = null;

    // Combined result rule for the current request (Average / Percentage).
    private ?string $resultRulesCurrent = null;

    public function process(array $payload): array
    {
        $resultRules  = $payload['result_rules'] ?? null;
        $passingRules = $payload['passing_rules'] ?? null;
        $exams        = collect($payload['exams'] ?? [])->sortBy('sequence')->values();
        $gradeRules   = collect($payload['grade_rules'] ?? [])->sortByDesc('from_mark');
        $markConfigs  = $payload['mark_configs'] ?? [];
        $students     = $payload['students'] ?? [];
        $combinedMethod = $payload['method_of_evaluation'] ?? null;

        if (!in_array($resultRules, self::RESULT_RULES, true)) {
            return $this->error('result_rules must be Average or Percentage');
        }

        if (!in_array($passingRules, self::PASSING_RULES, true)) {
            return $this->error('passing_rules must be one of: ' . implode(', ', self::PASSING_RULES));
        }

        if ($combinedMethod !== null && !in_array($combinedMethod, self::ROUNDING_METHODS, true)) {
            return $this->error('method_of_evaluation must be one of: ' . implode(', ', self::ROUNDING_METHODS));
        }

        $this->combinedMethod = $combinedMethod;
        $this->resultRulesCurrent = $resultRules;

        if ($gradeRules->isEmpty()) {
            return $this->error('Grade rules missing');
        }

        if ($exams->isEmpty()) {
            return $this->error('No exams selected for combined result');
        }

        if (empty($students)) {
            return $this->envelope($gradeRules, [], []);
        }

        if ($passingRules === 'Average (Short Code)') {
            $mismatch = $this->findShortCodeMismatch($exams, $students);
            if ($mismatch) {
                return $this->error("Short code mismatch for {$mismatch}: exam codes must match across all selected exams for the Average (Short Code) passing rule.");
            }
        }

        $weights = $this->buildExamWeights($exams, $resultRules);

        $highest = collect();
        $results = [];

        foreach ($students as $student) {
            $row = $this->processStudent($student, $exams, $weights, $passingRules, $gradeRules, $markConfigs);
            $results[] = $row;

            foreach ($row['subjects'] as $subject) {
                $this->updateHighest($highest, $subject);
            }
        }

        return $this->envelope($gradeRules, $highest->values()->toArray(), $results);
    }

    private function envelope(Collection $gradeRules, array $highestMarks, array $results): array
    {
        return [
            'exam_name' => 'Combined Result',
            'has_combined' => true,
            'grade_rules' => $gradeRules->values()->toArray(),
            'highest_marks' => $highestMarks,
            'total_students' => count($results),
            'results' => $results,
        ];
    }

    private function error(string $message): array
    {
        return [
            'exam_name' => 'Combined Result',
            'has_combined' => true,
            'grade_rules' => [],
            'highest_marks' => [],
            'total_students' => 0,
            'results' => [],
            'error' => $message,
        ];
    }

    // ─────────────────────────────────────────────
    // WEIGHTS
    // ─────────────────────────────────────────────

    private function buildExamWeights(Collection $exams, string $resultRules): array
    {
        $weights = [];

        if ($resultRules === 'Percentage') {
            foreach ($exams as $exam) {
                $weights[$exam['exam_id']] = ((float) ($exam['percentage'] ?? 0)) / 100;
            }
            return $weights;
        }

        $count = $exams->count();
        foreach ($exams as $exam) {
            $weights[$exam['exam_id']] = $count > 0 ? 1 / $count : 0;
        }

        return $weights;
    }

    // ─────────────────────────────────────────────
    // SHORT CODE VALIDATION (Average (Short Code) precondition)
    // ─────────────────────────────────────────────

    private function findShortCodeMismatch(Collection $exams, array $students): ?string
    {
        foreach ($students as $student) {
            $perExam = $student['per_exam_results'] ?? [];
            $groups = $this->collectSubjectGroups($exams, $perExam);

            foreach ($groups as $meta) {
                $codeSets = [];

                foreach ($exams as $exam) {
                    $examResult = $perExam[$exam['exam_id']] ?? null;
                    if (!$examResult) continue;

                    if ($meta['is_combined']) {
                        $subj = $this->findSubjectInExam($examResult, $meta['combined_id'], true);
                        $codes = $subj ? array_keys($subj['combined_part_totals'] ?? []) : null;
                    } else {
                        $subj = $this->findSubjectInExam($examResult, $meta['subject_id'], false);
                        $codes = $subj ? array_keys($subj['part_marks'] ?? []) : null;
                    }

                    if ($codes === null) continue;
                    sort($codes);
                    $codeSets[] = implode(',', $codes);
                }

                if (count(array_unique($codeSets)) > 1) {
                    return $meta['is_combined']
                        ? "combined subject {$meta['combined_id']}"
                        : "subject {$meta['subject_id']}";
                }
            }
        }

        return null;
    }

    // ─────────────────────────────────────────────
    // PER STUDENT
    // ─────────────────────────────────────────────

    private function processStudent(
        array $student,
        Collection $exams,
        array $weights,
        string $passingRules,
        Collection $gradeRules,
        array $markConfigs
    ): array {
        $perExam = $student['per_exam_results'] ?? [];

        $missingExams = [];
        foreach ($exams as $exam) {
            if (empty($perExam[$exam['exam_id']])) {
                $missingExams[] = $exam['exam_id'];
            }
        }

        if (!empty($missingExams)) {
            return $this->buildMissingExamResult($student, $exams, $perExam, $missingExams, $gradeRules);
        }

        $lastExam = $exams->last();
        $lastExamPassed = ($perExam[$lastExam['exam_id']]['result_status'] ?? 'Fail') === 'Pass';

        $subjectGroups = $this->collectSubjectGroups($exams, $perExam);

        $subjects = [];
        $failedSubjectCount = 0;
        $anySubjectFailedAcrossExams = false;
        $totalMark = 0.0;        // total without 4th subject
        $optionalMark = 0.0;     // 4th subject mark, added only to the total with 4th
        $optionalGpBonus = 0.0;  // 4th subject grade point above 2.00 (ResultCalculator's GPA-with-optional bonus)
        $totalGP = 0.0;
        $requiredTotal = 0.0;    // summed pass requirement of the countable subjects (Average (Total Marks))
        $subjectCount = 0;

        foreach ($subjectGroups as $meta) {
            $computed = $meta['is_combined']
                ? $this->processCombinedSubjectAcrossExams($meta, $exams, $perExam, $weights, $passingRules, $gradeRules)
                : $this->processSingleSubjectAcrossExams($meta, $exams, $perExam, $weights, $passingRules, $gradeRules, $markConfigs);

            $subjects[] = array_merge($computed['row'], [
                'is_uncountable' => $meta['is_uncountable'],
                'only_add_to_total' => $meta['only_add_to_total'],
                'is_optional' => $meta['is_optional'],
            ]);

            // Uncountable: listed on the sheet only; not in pass/fail, GPA or any total.
            if ($meta['is_uncountable']) {
                continue;
            }

            // Only-add-to-total: counts in the total without 4th, but not in pass/fail or GPA.
            if ($meta['only_add_to_total']) {
                $totalMark += $computed['final_mark'] ?? 0;
                continue;
            }

            // 4th (optional) subject: never fails the student; adds only to the total with 4th.
            if ($meta['is_optional']) {
                // GPA with 4th subject: the 4th subject's grade point above 2.00 is added (only when it has a grade point).
                $optGp = (float) ($computed['grade_point'] ?? 0);
                if ($optGp > 0) {
                    $optionalGpBonus += max(0, $optGp - 2.00);
                }

                if ($passingRules === 'Average (Total Marks)') {
                    // Bonus worked out per exam (each exam's own 4th-subject bonus), combined with the exam weights.
                    $optionalMark += $this->optionalBonusAcrossExams($meta, $exams, $perExam, $weights, $markConfigs);
                } elseif ($computed['is_pass'] ?? false) {
                    // Other rules: failed 4th subject adds nothing; a passed one adds marks above 40% of the combined row.
                    $optionalMark += $this->optionalBonusMark(
                        (float) ($computed['final_mark'] ?? 0),
                        $markConfigs[$meta['subject_id']] ?? []
                    );
                }
                continue;
            }

            if (!$computed['is_pass']) {
                $failedSubjectCount++;
            }
            if ($computed['any_exam_subject_failed']) {
                $anySubjectFailedAcrossExams = true;
            }

            $totalMark += $computed['final_mark'] ?? 0;
            $totalGP += $computed['grade_point'] ?? 0;
            $subjectCount++;
            $requiredTotal += $this->weightedRequirementAcrossExams($meta, $exams, $perExam, $weights);
        }

        $resultStatus = match ($passingRules) {
            'Last Exam Pass/Fail' => $lastExamPassed ? 'Pass' : 'Fail',
            'Subject Wise Pass/Fail' => ($anySubjectFailedAcrossExams || $failedSubjectCount > 0) ? 'Fail' : 'Pass',
            // Only the total marks decide: the countable total must reach the summed pass requirement.
            'Average (Total Marks)' => round2($totalMark) + 0.0001 >= round2($requiredTotal) ? 'Pass' : 'Fail',
            default => $failedSubjectCount > 0 ? 'Fail' : 'Pass',
        };

        $gpa = $subjectCount > 0 ? round($totalGP / $subjectCount, 2) : 0.0;

        // Average rule: GPA is the average of the exam GPAs (each unrounded), not the Grand Final subject grades.
        if ($this->resultRulesCurrent === 'Average') {
            $examAvg = $this->examAverageGpa($exams, $perExam);
            if ($examAvg !== null) {
                $gpa = round($examAvg, 2);
            }
        }
        $totalMark = round2($totalMark);
        // Attendance-assessment + co-curricular marks come per student from the payload. They are added to
        // the total with additional assessment only; they never affect pass/fail, GPA or subjects.
        $assessmentAttendanceMark = round2((float) ($student['assessment_attendance_mark'] ?? 0));
        $cocurricularMark = round2((float) ($student['cocurricular_mark'] ?? 0));
        // Assessment marks are not part of total_mark_with_optional; they are added only in total_mark_with_additional_assessment.
        $totalMarkWithOptional = round2($totalMark + $optionalMark);

        // Per-exam totals with additional assessment (4th subject included, uncountable excluded).
        // Grand Final total with additional assessment = per-exam values combined with the exam weights.
        // Assessment affects these totals only; GPA and letter grade are not affected.
        $additionsTotal = $assessmentAttendanceMark + $cocurricularMark;
        $examTotals = [];
        $semesterTotals = [];
        $grandWithAdditional = 0.0;
        foreach ($exams as $exam) {
            $examResult = $perExam[$exam['exam_id']] ?? null;
            if (!$examResult) continue;

            // Sum of countable subject marks (optional subject at full marks) - used for the Grand Final total.
            $subjectSum = 0.0;
            foreach (($examResult['subjects'] ?? []) as $examSubject) {
                if ($examSubject['is_uncountable'] ?? false) continue;
                $subjectSum += (float) ($examSubject['final_mark'] ?? 0);
            }

            // Per-exam total uses the exam's own total (optional subject counts only its marks above pass mark),
            // falling back to the subject sum when the exam result has no total.
            $examTotal = isset($examResult['total_mark_with_optional'])
                ? (float) $examResult['total_mark_with_optional']
                : $subjectSum;

            // Co-curricular marks of THIS exam only (items tagged with exam_id). Falls back to the
            // student's combined co-curricular mark when the items carry no exam_id.
            $examCocurricular = $cocurricularMark;
            $taggedItems = array_filter($student['cocurricular'] ?? [], fn($item) => isset($item['exam_id']));
            if ($taggedItems) {
                $examCocurricular = round2(array_sum(array_map(
                    fn($item) => (float) ($item['obtained_mark'] ?? 0),
                    array_filter($taggedItems, fn($item) => (int) $item['exam_id'] === (int) $exam['exam_id'])
                )));
            }
            $examWithAdditional = round2($examTotal + $assessmentAttendanceMark + $examCocurricular);
            $grandExamWithAdditional = round2($subjectSum + $additionsTotal);
            $examTotals[] = [
                'exam_id' => $exam['exam_id'],
                'exam_name' => $exam['exam_name'] ?? null,
                'sequence' => $exam['sequence'] ?? null,
                'result' => array_merge($examResult, [
                    'total_mark' => round2($examTotal),
                    'total_mark_with_additional_assessment' => $examWithAdditional,
                ]),
            ];
            $semesterTotals[] = [
                'exam_id' => $exam['exam_id'],
                'exam_name' => $exam['exam_name'] ?? null,
                'sequence' => $exam['sequence'] ?? null,
                'total_mark' => round2($examTotal),
                'total_mark_with_additional_assessment' => $examWithAdditional,
            ];
            $grandWithAdditional += $grandExamWithAdditional * ($weights[$exam['exam_id']] ?? 0);
        }
        $letterGrade = $this->gpaToLetterGrade($gpa, $gradeRules);

        // GPA with 4th subject (ResultCalculator rule): base GPA + 4th-subject bonus / subject count, capped at the max grade point.
        $baseGpa = $this->resultRulesCurrent === 'Average' && isset($examAvg) && $examAvg !== null
            ? $examAvg
            : ($subjectCount > 0 ? $totalGP / $subjectCount : 0.0);
        $maxGradePoint = (float) collect($gradeRules)->max('grade_point');
        $gpaWithOptional = $subjectCount > 0
            ? min(round($baseGpa + $optionalGpBonus / $subjectCount, 2), $maxGradePoint)
            : 0.0;
        $letterWithOptional = $this->gpaToLetterGrade($gpaWithOptional, $gradeRules);

        // A failed student always shows GPA 0 and letter F, whatever the subject-level average.
        if ($resultStatus === 'Fail') {
            $gpa = 0.0;
            $letterGrade = $this->failGrade($gradeRules);
            $gpaWithOptional = 0.0;
            $letterWithOptional = $letterGrade;
        }

        return [
            'student_id' => $student['student_id'] ?? null,
            'student_name' => $student['student_name'] ?? 'N/A',
            'roll' => $student['roll'] ?? null,
            'subjects' => $subjects,
            'total_mark_without_optional' => $totalMark,
            'gpa_without_optional' => format2($gpa),
            'letter_grade_without_optional' => $letterGrade,
            'total_mark_with_optional' => $totalMarkWithOptional,
            'total_mark_with_additional_assessment' => $examTotals ? round2($totalMarkWithOptional + $additionsTotal) : null,
            'per_exam_results' => $examTotals,
            'semester_totals' => $semesterTotals,
            'assessment_attendance_mark' => $assessmentAttendanceMark,
            'cocurricular_mark' => $cocurricularMark,
            'assessment_attendance' => $student['assessment_attendance'] ?? null,
            'cocurricular' => $student['cocurricular'] ?? [],
            'gpa_with_optional' => format2($gpaWithOptional),
            'letter_grade_with_optional' => $letterWithOptional,
            'result_status' => $resultStatus,
            'failed_subject_count' => $failedSubjectCount,
            'combination_meta' => ['missing_in_exams' => []],
        ];
    }

    private function buildMissingExamResult(array $student, Collection $exams, array $perExam, array $missingExams, Collection $gradeRules): array
    {
        $subjectGroups = $this->collectSubjectGroups($exams, $perExam);

        $subjects = [];
        foreach ($subjectGroups as $meta) {
            $subjects[] = $meta['is_combined']
                ? [
                    'combined_id' => $meta['combined_id'],
                    'combined_name' => $meta['combined_name'],
                    'is_combined' => true,
                    'final_mark' => null,
                    'combined_status' => 'Fail',
                ]
                : [
                    'subject_id' => $meta['subject_id'],
                    'subject_name' => $meta['subject_name'],
                    'is_combined' => false,
                    'final_mark' => null,
                    'grade' => $this->failGrade($gradeRules),
                    'is_pass' => false,
                ];
        }

        return [
            'student_id' => $student['student_id'] ?? null,
            'student_name' => $student['student_name'] ?? 'N/A',
            'roll' => $student['roll'] ?? null,
            'subjects' => $subjects,
            'total_mark_without_optional' => null,
            'gpa_without_optional' => format2(0),
            'letter_grade_without_optional' => $this->failGrade($gradeRules),
            'total_mark_with_optional' => null,
            'gpa_with_optional' => format2(0),
            'letter_grade_with_optional' => $this->failGrade($gradeRules),
            'result_status' => 'Fail',
            'failed_subject_count' => count($subjects),
            'combination_meta' => [
                'missing_in_exams' => $missingExams,
                'reason' => 'no_result_in_exam_' . implode('_', $missingExams),
            ],
        ];
    }

    // ─────────────────────────────────────────────
    // SUBJECT GROUPING
    // ─────────────────────────────────────────────

    private function collectSubjectGroups(Collection $exams, array $perExam): array
    {
        $groups = [];

        foreach ($exams as $exam) {
            $examResult = $perExam[$exam['exam_id']] ?? null;
            if (!$examResult) continue;

            foreach (($examResult['subjects'] ?? []) as $subject) {
                if ($subject['is_combined'] ?? false) {
                    $key = 'combined_' . $subject['combined_id'];
                    $groups[$key] ??= [
                        'is_combined' => true,
                        'combined_id' => $subject['combined_id'],
                        'combined_name' => $subject['combined_name'] ?? ($subject['combined_subject_name'] ?? null),
                        'is_uncountable' => false,
                        'only_add_to_total' => false,
                        'is_optional' => false,
                    ];

                    foreach (['is_uncountable', 'only_add_to_total', 'is_optional'] as $flag) {
                        if ($subject[$flag] ?? false) {
                            $groups[$key][$flag] = true;
                        }
                    }
                } else {
                    $key = 'subject_' . $subject['subject_id'];
                    $groups[$key] ??= [
                        'is_combined' => false,
                        'subject_id' => $subject['subject_id'],
                        'subject_name' => $subject['subject_name'] ?? null,
                        'is_uncountable' => false,
                        'only_add_to_total' => false,
                        'is_optional' => false,
                    ];

                    // A flag set in any exam applies to the subject for the whole combined result.
                    foreach (['is_uncountable', 'only_add_to_total', 'is_optional'] as $flag) {
                        if ($subject[$flag] ?? false) {
                            $groups[$key][$flag] = true;
                        }
                    }
                }
            }
        }

        return $groups;
    }

    private function findSubjectInExam(?array $examResult, $id, bool $combined): ?array
    {
        if (!$examResult) return null;

        foreach (($examResult['subjects'] ?? []) as $subject) {
            $isCombined = $subject['is_combined'] ?? false;
            if ($combined && $isCombined && (string) ($subject['combined_id'] ?? '') === (string) $id) {
                return $subject;
            }
            if (!$combined && !$isCombined && (string) ($subject['subject_id'] ?? '') === (string) $id) {
                return $subject;
            }
        }

        return null;
    }

    // ─────────────────────────────────────────────
    // SINGLE SUBJECT — weighted across exams
    // ─────────────────────────────────────────────

    private function processSingleSubjectAcrossExams(
        array $meta,
        Collection $exams,
        array $perExam,
        array $weights,
        string $passingRules,
        Collection $gradeRules,
        array $markConfigs
    ): array {
        $subjectId = $meta['subject_id'];
        $config = $markConfigs[$subjectId] ?? [];

        $weightedParts = [];
        $weightedExamFinal = 0.0; // each exam's own final_mark, weighted (the Grand Final total)
        $anyExamSubjectFailed = false;

        // Last Exam Pass/Fail: the last exam's result for this subject decides pass/fail.
        $lastExam = $exams->last();
        $lastSubject = $this->findSubjectInExam($perExam[$lastExam['exam_id']] ?? null, $subjectId, false);
        $lastExamSubjectFailed = $lastSubject !== null
            && (($lastSubject['grade'] ?? null) === $this->failGrade($gradeRules)
                || ($lastSubject['is_pass'] ?? true) === false);

        foreach ($exams as $exam) {
            $weight = $weights[$exam['exam_id']] ?? 0;
            $examSubject = $this->findSubjectInExam($perExam[$exam['exam_id']] ?? null, $subjectId, false);
            if (!$examSubject) continue;

            if (($examSubject['grade'] ?? null) === $this->failGrade($gradeRules)) {
                $anyExamSubjectFailed = true;
            }

            $weightedExamFinal += ((float) ($examSubject['final_mark'] ?? 0)) * $weight;

            foreach (($examSubject['part_marks'] ?? []) as $code => $mark) {
                $weightedParts[$code] = ($weightedParts[$code] ?? 0) + ((float) $mark * $weight);
            }
        }

        foreach ($weightedParts as $code => $val) {
            $weightedParts[$code] = round2($val);
        }

        $convertedMark = 0.0;
        $totalMaxConverted = 0.0;
        $method = '';
        $codePassStatus = [];
        // Converted marks/max of the is_overall group only (e.g. T.CQ + CQ). Tracked separately from
        // the subject totals because "Overall pass mark (%)" is a threshold on that group, not on
        // the subject — see the overall check below.
        $overallCalc = 0.0;
        $overallMaxScoped = 0.0;
        $hasOverallGroup = false;

        foreach ($weightedParts as $code => $obtained) {
            // Per-code method (mark_configs) wins; else the combined-exam method; else 'At Actual'.
            $method = $config['method_of_evaluation'][$code] ?? $this->combinedMethod ?? 'At Actual';
            $conversion = (float) ($config['conversion'][$code] ?? 100) / 100.0;
            $totalPart = (float) ($config['total_marks'][$code] ?? 0);
            $passMark = (float) ($config['pass_marks'][$code] ?? 0);

            $converted = round2(roundMark($obtained * $conversion, $method));
            $maxConverted = round2(roundMark($totalPart * $conversion, $method));

            $convertedMark += $converted;
            $totalMaxConverted += $maxConverted;

            if (!empty($config['is_overall'][$code])) {
                $hasOverallGroup = true;
                $overallCalc += $converted;
                $overallMaxScoped += $maxConverted;
            }

            $codePassStatus[$code] = $obtained >= $passMark;
        }

        // Total = weighted sum of each exam's final_mark (as the percentage rule requires), then the
        // rounding method. Re-deriving it from raw part marks re-applied conversion and gave wrong totals.
        $roundingMethod = $method !== '' ? $method : ($this->combinedMethod ?? 'At Actual');
        $finalMark = round2(roundMark(round2($weightedExamFinal), $roundingMethod));
        $totalMaxConverted = round2($totalMaxConverted);

        $rawPercentage = $totalMaxConverted > 0 ? round(($finalMark / $totalMaxConverted) * 100, 2) : 0;
        $gradePoint = $this->getGradePoint($rawPercentage, $gradeRules);
        $grade = $this->getGrade($rawPercentage, $gradeRules);

        // overall_required is a percentage ("Overall pass mark (%)") and it applies to the codes
        // flagged is_overall, NOT to the subject as a whole — the same rule ExamMarkCalculator
        // applies per exam. Scoping it to the subject let a student pass the combined exam on a
        // group they failed in every source exam: averaged T.CQ+CQ of 11.10 against a 16.50 group
        // requirement, while the 36.80 subject total cleared a subject-wide 33.00.
        $overallRequiredPercentage = (float) ($config['overall_required'] ?? 0);
        $overallRequired = null;
        $overallObtained = null;
        $overallPass = true;

        if ($overallRequiredPercentage > 0) {
            if ($hasOverallGroup) {
                $overallObtained = round2($overallCalc);
                $overallRequired = round2(($overallRequiredPercentage / 100) * round2($overallMaxScoped));
            } else {
                // Payload carries no is_overall flags (pre-fix backend, or a config with none set):
                // fall back to the previous subject-wide check rather than dropping it entirely.
                $overallObtained = $finalMark;
                $overallRequired = round2(($overallRequiredPercentage / 100) * $totalMaxConverted);
            }

            $overallPass = $overallObtained >= $overallRequired;
        }

        // Pass/fail is decided purely by the selected passing_rules check; the letter grade is a
        // separate percentage-based lookup and does not gate status either direction — except that
        // a failed subject always displays grade F for GPA consistency on the mark sheet.
        $isPass = match ($passingRules) {
            'Average (Short Code)' => !in_array(false, $codePassStatus, true) && $overallPass,
            'Subject Wise Pass/Fail' => !$anyExamSubjectFailed,
            'Last Exam Pass/Fail' => !$lastExamSubjectFailed,
            // Only the subject's total mark has to reach the pass mark (overall_required % of its full marks).
            'Average (Total Marks)' => $overallRequiredPercentage > 0
                ? round2($finalMark) >= round2(($overallRequiredPercentage / 100) * $totalMaxConverted)
                : true,
            default => $overallPass,
        };

        // A subject graded with the fail grade (grade point 0) is a fail, whatever the pass rule says.
        if ($grade === $this->failGrade($gradeRules)) {
            $isPass = false;
        }

        if (!$isPass) {
            $grade = $this->failGrade($gradeRules);
            $gradePoint = 0.0;
        }

        $row = [
            'subject_id' => $subjectId,
            'subject_name' => $meta['subject_name'],
            'is_combined' => false,
            'final_mark' => $finalMark,
            'part_marks' => $weightedParts,
            'grade' => $grade,
            'grade_point' => format2($gradePoint),
            'is_pass' => $isPass,
        ];

        if ($passingRules === 'Average (Short Code)') {
            $row['code_pass_status'] = $codePassStatus;
        }

        // Stored so a disputed result can be explained from the saved row alone, without
        // re-deriving the group from mark_configs. 'scoped' false means the payload carried no
        // is_overall flags and the subject-wide fallback was used.
        if ($overallRequired !== null) {
            $row['overall_check'] = [
                'obtained' => $overallObtained,
                'required' => $overallRequired,
                'scoped' => $hasOverallGroup,
            ];
        }

        return [
            'row' => $row,
            'is_pass' => $isPass,
            'any_exam_subject_failed' => $anyExamSubjectFailed,
            'final_mark' => $finalMark,
            'grade_point' => $gradePoint,
        ];
    }

    // ─────────────────────────────────────────────
    // COMBINED SUBJECT (pair) — weighted across exams
    // ─────────────────────────────────────────────

    private function processCombinedSubjectAcrossExams(
        array $meta,
        Collection $exams,
        array $perExam,
        array $weights,
        string $passingRules,
        Collection $gradeRules
    ): array {
        $combinedId = $meta['combined_id'];

        // Parts (e.g. Bangla 1st/2nd) have their own mark_configs that this payload doesn't carry,
        // so we can't re-run conversion here. Per spec: reuse each exam's already-computed final_mark
        // for the total, and separately weight combined_part_totals (raw, pre-conversion) only for
        // the per-code pass check — the two are on different scales and are not summed together.
        $weightedFinalMark = 0.0;
        $weightedPartTotals = [];
        $weightedPassRequirements = [];
        $weightedMaxMark = 0.0;
        $anyExamSubjectFailed = false;

        // is_overall group (e.g. T.CQ + CQ across both papers), on the converted-mark scale.
        // ResultCalculator resolves it per exam; here it is only weighted, since this payload
        // carries no mark_configs for the constituent papers.
        $weightedOverallObtained = 0.0;
        $weightedOverallRequired = 0.0;
        $hasOverallGroup = false;

        // Last Exam Pass/Fail: the last exam's result for this combined subject decides pass/fail.
        $lastExam = $exams->last();
        $lastCombined = $this->findSubjectInExam($perExam[$lastExam['exam_id']] ?? null, $combinedId, true);
        $lastExamSubjectFailed = $lastCombined !== null && ($lastCombined['combined_status'] ?? null) === 'Fail';

        $partsData = []; // keyed by constituent subject_id (e.g. Bangla 1st / Bangla 2nd)

        foreach ($exams as $exam) {
            $weight = $weights[$exam['exam_id']] ?? 0;
            $examCombined = $this->findSubjectInExam($perExam[$exam['exam_id']] ?? null, $combinedId, true);
            if (!$examCombined) continue;

            if (($examCombined['combined_status'] ?? null) === 'Fail') {
                $anyExamSubjectFailed = true;
            }

            $weightedFinalMark += ((float) ($examCombined['final_mark'] ?? 0)) * $weight;

            foreach (($examCombined['combined_part_totals'] ?? []) as $code => $mark) {
                $weightedPartTotals[$code] = ($weightedPartTotals[$code] ?? 0) + ((float) $mark * $weight);
            }
            foreach (($examCombined['combined_pass_requirements'] ?? []) as $code => $req) {
                $weightedPassRequirements[$code] = ($weightedPassRequirements[$code] ?? 0) + ((float) $req * $weight);
            }

            // Null/absent when no code is flagged is_overall, or when the stored result predates
            // the field — in both cases the overall check is skipped rather than guessed at.
            if (($examCombined['combined_overall_required'] ?? null) !== null) {
                $hasOverallGroup = true;
                $weightedOverallObtained += ((float) ($examCombined['combined_overall_obtained'] ?? 0)) * $weight;
                $weightedOverallRequired += ((float) $examCombined['combined_overall_required']) * $weight;
            }

            $weightedMaxMark += ((float) ($examCombined['total_max_mark'] ?? 0)) * $weight;

            // Subject-wise breakdown (e.g. Bangla 1st, Bangla 2nd) — no mark_configs for these
            // parts, so just weight-average each exam's already-computed part-level values.
            foreach (($examCombined['parts'] ?? []) as $part) {
                $partId = $part['subject_id'] ?? null;
                if ($partId === null) continue;

                $partsData[$partId] ??= [
                    'subject_id' => $partId,
                    'subject_name' => $part['subject_name'] ?? null,
                    'final_mark' => 0.0,
                    'exam_mark' => 0.0,
                    'grade_point' => 0.0,
                    'part_marks' => [],
                ];

                $partsData[$partId]['final_mark'] += ((float) ($part['final_mark'] ?? 0)) * $weight;
                $partsData[$partId]['exam_mark'] += ((float) ($part['exam_mark'] ?? 0)) * $weight;
                $partsData[$partId]['grade_point'] += ((float) ($part['grade_point'] ?? 0)) * $weight;

                foreach (($part['part_marks'] ?? []) as $code => $mark) {
                    $partsData[$partId]['part_marks'][$code] = ($partsData[$partId]['part_marks'][$code] ?? 0) + ((float) $mark * $weight);
                }
            }
        }

        foreach ($weightedPartTotals as $code => $val) {
            $weightedPartTotals[$code] = round2($val);
        }
        foreach ($weightedPassRequirements as $code => $val) {
            $weightedPassRequirements[$code] = round2($val);
        }

        $parts = [];
        foreach ($partsData as $part) {
            $partGradePoint = round($part['grade_point'], 2);
            $partPartMarks = [];
            foreach ($part['part_marks'] as $code => $val) {
                $partPartMarks[$code] = round2($val);
            }

            $parts[] = [
                'subject_id' => $part['subject_id'],
                'subject_name' => $part['subject_name'],
                'exam_mark' => round2($part['exam_mark']),
                'final_mark' => round2($part['final_mark']),
                'part_marks' => $partPartMarks,
                'grade' => $this->gpaToLetterGrade($partGradePoint, $gradeRules),
                'grade_point' => format2($partGradePoint),
            ];
        }

        $finalMark = round2($weightedFinalMark);
        $weightedMaxMark = round2($weightedMaxMark);

        $rawPercentage = $weightedMaxMark > 0 ? round(($finalMark / $weightedMaxMark) * 100, 2) : 0;
        $gradePoint = $this->getGradePoint($rawPercentage, $gradeRules);
        $grade = $this->getGrade($rawPercentage, $gradeRules);

        $codePassStatus = [];
        foreach ($weightedPartTotals as $code => $obtained) {
            $codePassStatus[$code] = $obtained >= ($weightedPassRequirements[$code] ?? 0);
        }

        // The is_overall group must also clear its threshold, exactly as in the single-subject path.
        // Both sides are weighted with the same exam weights, so an identical per-exam requirement
        // weights back to itself.
        $overallObtained = $hasOverallGroup ? round2($weightedOverallObtained) : null;
        $overallRequired = $hasOverallGroup ? round2($weightedOverallRequired) : null;
        $overallPass = !$hasOverallGroup || $overallObtained >= $overallRequired;

        // Pass/fail is decided purely by the selected passing_rules check; the letter grade is a
        // separate percentage-based lookup and does not gate status either direction — except that
        // a failed subject always displays grade F for GPA consistency on the mark sheet.
        $isPass = match ($passingRules) {
            'Subject Wise Pass/Fail' => !$anyExamSubjectFailed,
            // Only the combined total (raw, averaged across exams) has to reach the combined pass mark.
            'Average (Total Marks)' => array_sum($weightedPartTotals) >= array_sum($weightedPassRequirements)
                && $overallPass,
            'Last Exam Pass/Fail' => !$lastExamSubjectFailed,
            default => !in_array(false, $codePassStatus, true) && $overallPass, // Average (Short Code)
        };

        // A combined subject graded with the fail grade (grade point 0) is a fail, whatever the pass rule says.
        if ($grade === $this->failGrade($gradeRules)) {
            $isPass = false;
        }

        if (!$isPass) {
            $grade = $this->failGrade($gradeRules);
            $gradePoint = 0.0;
        }

        $row = [
            'combined_id' => $combinedId,
            'combined_name' => $meta['combined_name'],
            'is_combined' => true,
            'final_mark' => $finalMark,
            'combined_part_totals' => $weightedPartTotals,
            'combined_grade' => $grade,
            'combined_grade_point' => format2($gradePoint),
            'combined_status' => $isPass ? 'Pass' : 'Fail',
            'parts' => $parts,
        ];

        if ($passingRules === 'Average (Short Code)') {
            $row['code_pass_status'] = $codePassStatus;
        }

        if ($hasOverallGroup) {
            $row['overall_check'] = [
                'obtained' => $overallObtained,
                'required' => $overallRequired,
                'scoped' => true,
            ];
        }

        return [
            'row' => $row,
            'is_pass' => $isPass,
            'any_exam_subject_failed' => $anyExamSubjectFailed,
            'final_mark' => $finalMark,
            'grade_point' => $gradePoint,
        ];
    }

    // ─────────────────────────────────────────────
    // HIGHEST MARKS
    // ─────────────────────────────────────────────

    private function updateHighest(Collection $collection, array $subject): void
    {
        $mark = $subject['final_mark'] ?? null;
        if ($mark === null) return;

        if ($subject['is_combined'] ?? false) {
            $id = $subject['combined_id'] ?? null;
            if ($id === null) return;
            $key = "combined_{$id}";
            $name = $subject['combined_name'] ?? null;
        } else {
            $id = $subject['subject_id'] ?? null;
            if ($id === null) return;
            $key = (string) $id;
            $name = $subject['subject_name'] ?? null;
        }

        $current = $collection->get($key);
        if ($current === null || $mark > $current['highest_mark']) {
            $collection->put($key, [
                'subject_id' => $id,
                'subject_name' => $name,
                'highest_mark' => $mark,
            ]);
        }
    }

    /**
     * Average of each exam's own GPA. Each exam GPA is the mean of its countable subject grade points
     * (uncountable, optional and only-add-to-total rows are left out), kept unrounded.
     */
    private function examAverageGpa(Collection $exams, array $perExam): ?float
    {
        $examGpas = [];

        foreach ($exams as $exam) {
            $examResult = $perExam[$exam['exam_id']] ?? null;
            if (!$examResult) continue;

            $sum = 0.0;
            $count = 0;
            foreach (($examResult['subjects'] ?? []) as $subject) {
                if (($subject['is_uncountable'] ?? false) || ($subject['is_optional'] ?? false) || ($subject['only_add_to_total'] ?? false)) {
                    continue;
                }
                $gp = ($subject['is_combined'] ?? false) ? ($subject['combined_grade_point'] ?? 0) : ($subject['grade_point'] ?? 0);
                $sum += (float) $gp;
                $count++;
            }

            if ($count > 0) {
                $examGpas[] = $sum / $count;
            }
        }

        return $examGpas ? array_sum($examGpas) / count($examGpas) : null;
    }

    // ─────────────────────────────────────────────
    // GRADE LOOKUP (mirrors ResultCalculator::getGradePoint/getGrade/gpaToLetterGrade)
    // ─────────────────────────────────────────────

    /**
     * The letter used for a failed result: the zero-point grade (lowest grade point) from the
     * institute's own grade table, so names such as "F", "Rasib" or a localized label come from
     * the table. The 'result' field is not used: its values differ between schools and madrasahs.
     */
    private function failGrade(Collection $gradeRules): string
    {
        // Both checks: the row marked result = "Fail" (schools), otherwise the zero-point row (madrasahs
        // and any table without that marker).
        $rule = $gradeRules->firstWhere('result', 'Fail')
            ?? $gradeRules->sortBy(fn($r) => (float) $r['grade_point'])->first();

        return (string) $rule['grade'];
    }

    /**
     * A subject's pass requirement as a weighted total across the exams: the combined pass requirements
     * for a combined subject, or the overall_check requirement for a single subject. Uncountable and
     * optional subjects are not counted.
     */
    private function weightedRequirementAcrossExams(array $meta, Collection $exams, array $perExam, array $weights): float
    {
        if (($meta['is_uncountable'] ?? false) || ($meta['is_optional'] ?? false) || ($meta['only_add_to_total'] ?? false)) {
            return 0.0;
        }

        $requirement = 0.0;
        foreach ($exams as $exam) {
            $weight = $weights[$exam['exam_id']] ?? 0;
            $examResult = $perExam[$exam['exam_id']] ?? null;
            if ($meta['is_combined']) {
                $row = $this->findSubjectInExam($examResult, $meta['combined_id'], true);
                $required = array_sum(array_map('floatval', $row['combined_pass_requirements'] ?? []));
            } else {
                $row = $this->findSubjectInExam($examResult, $meta['subject_id'], false);
                $required = (float) ($row['overall_check']['required'] ?? 0);
            }
            $requirement += $required * $weight;
        }

        return $requirement;
    }

    /**
     * Optional (4th) subject bonus for a combined result: each exam's own bonus (only where that exam's
     * 4th subject is passed), combined with the exam weights, as the combined totals are.
     */
    private function optionalBonusAcrossExams(array $meta, Collection $exams, array $perExam, array $weights, array $markConfigs): float
    {
        $config = $markConfigs[$meta['subject_id']] ?? [];
        $bonus = 0.0;
        foreach ($exams as $exam) {
            $examResult = $perExam[$exam['exam_id']] ?? null;
            $weight = $weights[$exam['exam_id']] ?? 0;

            // Preferred: the exam's own bonus as ResultCalculator computed it (total with 4th − total without 4th).
            if (isset($examResult['total_mark_with_optional'], $examResult['total_mark_without_optional'])) {
                $examBonus = (float) $examResult['total_mark_with_optional'] - (float) $examResult['total_mark_without_optional'];
                $bonus += $weight * max(0, $examBonus);
                continue;
            }

            // Fallback: the 4th subject's own row, counted when its grade point is above 0 (as ResultCalculator).
            $subject = $this->findSubjectInExam($examResult, $meta['subject_id'], false);
            if (!$subject || (float) ($subject['grade_point'] ?? 0) <= 0) continue;

            $bonus += $weight * $this->optionalBonusMark((float) ($subject['final_mark'] ?? 0), $config);
        }

        return round2($bonus);
    }

    /**
     * Marks of the 4th (optional) subject that count in the total with 4th: final mark minus 40% of the
     * subject's converted full marks, rounded with the subject's method (same rule as ResultCalculator).
     */
    private function optionalBonusMark(float $finalMark, array $config): float
    {
        $fullMark = collect($config['total_marks'] ?? [])
            ->map(fn ($mark, $code) => (float) $mark * (($config['conversion'][$code] ?? 100) / 100))
            ->sum();
        $threshold = $fullMark > 0 ? $fullMark * 0.40 : 0;
        $method = collect($config['method_of_evaluation'] ?? [])->first() ?? 'At Actual';

        return round2(roundMark(max(0, $finalMark - $threshold), $method));
    }

    private function gpaToLetterGrade($gpa, Collection $gradeRules): string
    {
        foreach ($gradeRules->sortByDesc('grade_point') as $rule) {
            if ($gpa >= $rule['grade_point']) {
                return $rule['grade'];
            }
        }
        return $this->failGrade($gradeRules);
    }

    private function getGradePoint($percentage, $gradeRules)
    {
        $rule = $this->matchGradeRule($percentage, $gradeRules);
        return $rule ? $rule['grade_point'] : 0.0;
    }

    private function getGrade($percentage, $gradeRules)
    {
        $rule = $this->matchGradeRule($percentage, $gradeRules);
        return $rule ? $rule['grade'] : $this->failGrade($gradeRules);
    }

    /**
     * The grade table can leave gaps between bands (e.g. 59.00 to 60.00), so a percentage such as
     * 59.5 matches no band. Such a percentage takes the band whose from_mark it has reached.
     */
    private function matchGradeRule($percentage, Collection $gradeRules): ?array
    {
        foreach ($gradeRules as $rule) {
            if ($percentage >= (float) $rule['from_mark'] && $percentage <= (float) $rule['to_mark']) {
                return $rule;
            }
        }

        return $gradeRules
            ->filter(fn($rule) => $percentage >= (float) $rule['from_mark'])
            ->sortByDesc(fn($rule) => (float) $rule['from_mark'])
            ->first();
    }
}
