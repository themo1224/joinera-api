<?php

namespace Tests\Unit;

use App\Enums\ApplyAttemptKind;
use App\Support\ModeBFailureCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModeBFailureCatalogTest extends TestCase
{
    #[DataProvider('knownCodesProvider')]
    public function test_known_codes_have_staff_labels(string $code, string $expectSnippet): void
    {
        $mapped = ModeBFailureCatalog::resolve($code, ApplyAttemptKind::HardFail);

        $this->assertSame($code, $mapped['code']);
        $this->assertStringContainsString($expectSnippet, $mapped['labelEn']);
        $this->assertNotSame('', $mapped['labelDe']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function knownCodesProvider(): array
    {
        return [
            'captcha' => ['captcha', 'Captcha'],
            'login_wall' => ['login_wall', 'account login'],
            'missing_company_apply_url' => ['missing_company_apply_url', 'No company apply page'],
            'board_only_apply_url' => ['board_only_apply_url', 'board-only'],
            'homepage_only_apply_url' => ['homepage_only_apply_url', 'homepage only'],
            'weak_company_apply_url' => ['weak_company_apply_url', 'too weak'],
            'search_results_apply_url' => ['search_results_apply_url', 'search/index'],
            'static_download_apply_url' => ['static_download_apply_url', 'brochure/PDF'],
            'apply_url_not_found' => ['apply_url_not_found', 'not found'],
            'profile_incomplete' => ['profile_incomplete', 'missing required apply'],
            'mailbox_not_ready' => ['mailbox_not_ready', 'GMX apply mailbox'],
            'confirmation_not_found' => ['confirmation_not_found', 'thank-you'],
            'empty_document_upload' => ['empty_document_upload', 'not accepted on a present form slot'],
            'missing_artifacts' => ['missing_artifacts', 'CV or cover letter'],
            'worker_timeout' => ['worker_timeout', 'browser worker timed out'],
            'navigation_timeout' => ['navigation_timeout', 'navigation timeout'],
            'captcha_solver_retryable' => ['captcha_solver_retryable', 'Captcha solver'],
            'captcha_solver_timeout' => ['captcha_solver_timeout', 'solver timed out'],
            'captcha_solver_unavailable' => ['captcha_solver_unavailable', 'service unavailable'],
            'captcha_solver_http_error' => ['captcha_solver_http_error', 'HTTP error'],
            'captcha_solver_invalid_response' => ['captcha_solver_invalid_response', 'invalid response'],
            'softgarden_personal_incomplete' => ['softgarden_personal_incomplete', 'personal step incomplete'],
            'softgarden_cv_not_ready' => ['softgarden_cv_not_ready', 'CV not accepted'],
            'softgarden_waiting_letzten' => ['softgarden_waiting_letzten', 'next-step CTA'],
        ];
    }

    public function test_missing_info_lists_field_labels(): void
    {
        $mapped = ModeBFailureCatalog::resolve(
            'missing_info:Telefon|Zeugnis',
            ApplyAttemptKind::HardFail,
        );

        $this->assertSame('missing_info', $mapped['code']);
        $this->assertStringStartsWith('Need:', $mapped['labelEn']);
        $this->assertStringContainsString('Telefon', $mapped['labelEn']);
        $this->assertStringContainsString('Zeugnis', $mapped['labelEn']);
        $this->assertTrue($mapped['needsHelp']);
    }

    public function test_missing_info_block_kind_needs_help(): void
    {
        $mapped = ModeBFailureCatalog::forBlockKind('missing_info');

        $this->assertSame('missing_info', $mapped['code']);
        $this->assertTrue($mapped['needsHelp']);
        $this->assertSame('block', $mapped['severity']);
    }

    public function test_block_kinds_need_help(): void
    {
        $mapped = ModeBFailureCatalog::forBlockKind('cookie_wall');

        $this->assertSame('cookie_wall', $mapped['code']);
        $this->assertTrue($mapped['needsHelp']);
        $this->assertSame('block', $mapped['severity']);
    }
}
