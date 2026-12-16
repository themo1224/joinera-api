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

    public const MODE_B_UNEXPECTED_CONTROLS = 'mode_b_unexpected_controls';

    public const MODE_B_CONFIRM = 'mode_b_confirm';

    public const MODE_B_SCENE = 'mode_b_scene';

    public const MODE_B_BLOCKER_CLASSIFY = 'mode_b_blocker_classify';

    public const MODE_B_AGENT_DECIDE = 'mode_b_agent_decide';

    public const MODE_B_APPLY_URL = 'mode_b_apply_url';

    public const MODE_B_MAIL_RECEIPT = 'mode_b_mail_receipt';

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
            self::MODE_B_UNEXPECTED_CONTROLS,
            self::MODE_B_CONFIRM,
            self::MODE_B_SCENE,
            self::MODE_B_BLOCKER_CLASSIFY,
            self::MODE_B_AGENT_DECIDE,
            self::MODE_B_APPLY_URL,
            self::MODE_B_MAIL_RECEIPT,
        ];
    }
}
