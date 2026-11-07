<?php

namespace App\Support\Aton;

/**
 * What a certificate page says about its owner: the CSEPPT code, the
 * examinee's name and the examinee number, read from the page text and made
 * safe for use in a filename.
 */
class PageInfo
{
    public const UNKNOWN_CSEPPT = 'UNKNOWN';

    public const UNKNOWN_NAME = 'NO_NAME';

    public const UNKNOWN_EXAM_NO = 'NO_EXAM';

    private const CSEPPT = '/CSC\s*RO\s*VIII[\s\S]*?(\d{8})/';

    private const NAME = '/This\s+certifies\s+that\s+([\p{L}\.\s\-,\']*?)\s+took\s+and\s+passed/u';

    private const EXAM_NO = '/(?:Examinee\s*No\.|CSID\s*No\.)\s*:?\s*(?:\d{4}-\d{2}-)?(\d{6})/m';

    /**
     * @return array{cseppt: string, name: string, exam_no: string}
     */
    public static function parse(string $text): array
    {
        preg_match(self::CSEPPT, $text, $cseppt);
        preg_match(self::NAME, $text, $name);
        preg_match(self::EXAM_NO, $text, $examNo);

        return [
            'cseppt' => self::sanitize($cseppt[1] ?? self::UNKNOWN_CSEPPT),
            'name' => self::sanitize(preg_replace('/\s+/', ' ', trim($name[1] ?? self::UNKNOWN_NAME))),
            'exam_no' => self::sanitize($examNo[1] ?? self::UNKNOWN_EXAM_NO),
        ];
    }

    /**
     * Whether any of the three pieces could not be read from the page.
     *
     * @param  array{cseppt: string, name: string, exam_no: string}  $info
     */
    public static function incomplete(array $info): bool
    {
        return $info['cseppt'] === self::UNKNOWN_CSEPPT || $info['name'] === self::UNKNOWN_NAME || $info['exam_no'] === self::UNKNOWN_EXAM_NO;
    }

    /**
     * Upper case, spaces as underscores, and only letters (accented ones such
     * as Ñ and Í included), digits and underscores kept. Hyphens are dropped,
     * as in the legacy filenames already in use, so a name reads the same
     * before and after the move.
     */
    public static function sanitize(string $value): string
    {
        $value = str_replace(' ', '_', mb_strtoupper($value));
        $value = preg_replace('/[^\p{Lu}0-9_]/u', '', $value);

        return preg_replace('/_+/', '_', $value);
    }
}
