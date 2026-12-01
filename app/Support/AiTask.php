<?php

namespace App\Support;

/**
 * Named LLM tasks for RoutedLlmClient chains.
 */
final class AiTask
{
    public const ANALYZE_DOCUMENTS = 'analyze_documents';

    public const RESIDUAL_LLM = 'residual_llm';

    public const GENERATE_COVER_LETTER = 'generate_cover_letter';

    public const GENERATE_CV_TEXT = 'generate_cv_text';

    public const MODE_B_STEP_NAV = 'mode_b_step_nav';

    public const MODE_B_FORM_MAP = 'mode_b_form_map';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::ANALYZE_DOCUMENTS,
            self::RESIDUAL_LLM,
            self::GENERATE_COVER_LETTER,
            self::GENERATE_CV_TEXT,
            self::MODE_B_STEP_NAV,
            self::MODE_B_FORM_MAP,
        ];
    }
}
