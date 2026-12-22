<?php

namespace App\Services;

/**
 * Merit ranking for combined exam results.
 * Ranks by total_mark_with_additional_assessment when present, otherwise by total_mark_with_optional.
 */
class CombinedMeritProcessor extends BaseMeritProcessor
{
    protected function meritTotal(array $student): ?float
    {
        if (isset($student['total_mark_with_additional_assessment'])) {
            return $this->toFloat($student['total_mark_with_additional_assessment']);
        }

        return parent::meritTotal($student);
    }
}
