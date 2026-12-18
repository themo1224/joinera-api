<?php

namespace App\Support;

/**
 * Strip Staff form-replay "Label: value" lines from CV body text.
 * Keeps real prose in Über mich; leaves structured Sonstiges (Führerschein, …) alone.
 */
final class CvBodyFormAnswerStrip
{
    /**
     * Line shape used by Plan 40 / upsertLabeledLines (`Label: value`).
     * Colon only — hyphens in ids like v-0-filter-label-2 must stay in the label.
     */
    private const LABELED_LINE_RE = '/^\s*([^:\n]{2,120}?)\s*:\s*(.+?)\s*$/u';

    private const UEBER_MICH_HEADING_RE = '/^(über\s*mich|ueber\s*mich|about(\s*me)?)\s*$/iu';

    private const OTHER_SECTION_HEADING_RE =
        '/^(berufserfahrung|ausbildung|kenntnisse|sprachen|sonstiges|education|experience|skills|languages|other)\s*$/iu';

    /**
     * Drop "Label: value" form-answer lines; keep prose paragraphs.
     */
    public static function stripLabeledFormAnswerLines(string $text): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $lines = preg_split('/\R/u', $trimmed) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $line = rtrim($line);
            if (trim($line) === '') {
                if ($kept !== [] && end($kept) !== '') {
                    $kept[] = '';
                }

                continue;
            }
            if (self::isLabeledFormAnswerLine($line)) {
                continue;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }

    /**
     * Inside Über mich / About only, strip Label:value lines. Other sections unchanged.
     */
    public static function stripUeberMichLabeledLines(string $cvBody): string
    {
        $trimmed = trim($cvBody);
        if ($trimmed === '') {
            return '';
        }

        $lines = preg_split('/\R/u', $trimmed) ?: [];
        $out = [];
        $inUeberMich = false;
        $ueberMichHasContent = false;

        foreach ($lines as $line) {
            $raw = rtrim($line);
            $t = trim($raw);

            if ($t !== '' && preg_match(self::UEBER_MICH_HEADING_RE, $t) === 1) {
                $inUeberMich = true;
                $ueberMichHasContent = false;
                $out[] = $raw;

                continue;
            }

            if ($t !== '' && preg_match(self::OTHER_SECTION_HEADING_RE, $t) === 1) {
                // Drop empty Über mich heading if nothing remained under it.
                if ($inUeberMich && ! $ueberMichHasContent) {
                    while ($out !== [] && trim((string) end($out)) === '') {
                        array_pop($out);
                    }
                    if ($out !== [] && preg_match(self::UEBER_MICH_HEADING_RE, trim((string) end($out))) === 1) {
                        array_pop($out);
                    }
                    while ($out !== [] && trim((string) end($out)) === '') {
                        array_pop($out);
                    }
                }
                $inUeberMich = false;
                $out[] = $raw;

                continue;
            }

            if ($inUeberMich) {
                if ($t === '') {
                    if ($ueberMichHasContent && ($out === [] || end($out) !== '')) {
                        $out[] = '';
                    }

                    continue;
                }
                if (self::isLabeledFormAnswerLine($raw)) {
                    continue;
                }
                $out[] = $raw;
                $ueberMichHasContent = true;

                continue;
            }

            $out[] = $raw;
        }

        if ($inUeberMich && ! $ueberMichHasContent) {
            while ($out !== [] && trim((string) end($out)) === '') {
                array_pop($out);
            }
            if ($out !== [] && preg_match(self::UEBER_MICH_HEADING_RE, trim((string) end($out))) === 1) {
                array_pop($out);
            }
        }

        return trim(implode("\n", $out));
    }

    public static function isLabeledFormAnswerLine(string $line): bool
    {
        $t = trim($line);
        if ($t === '') {
            return false;
        }

        return preg_match(self::LABELED_LINE_RE, $t) === 1;
    }
}
