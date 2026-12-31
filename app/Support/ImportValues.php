<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Reading the cells of an imported file the way a person means them — written once, checked against the hand-worked sheet tests/Fixtures/import_cases.json. No database.
 *
 *  · A number may have thousands commas, Arabic or Persian digits, spaces, or a comma as the decimal mark when it is plainly one ("12,5").
 *  · A date may be a real Excel date (a serial number), "2026-11-02", or day first: "02/11/2026", "2-11-2026", "2.11.2026". Day comes first, never month first.
 *  · A phone number keeps its digits; a number a spreadsheet turned into a plain number (1012345678) is shown without ".0" or an exponent.
 *  · Words are understood in English and Arabic: M/male/ذكر, yes/نعم, "consultation"/كشف …; anything else is "not understood" (null), never guessed.
 */
final class ImportValues
{
    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.', '٬' => ','];

    /** Latin digits for Arabic and Persian ones. */
    public static function latin(string $v): string
    {
        return strtr($v, self::DIGITS);
    }

    /** Trimmed text; whole numbers without ".0"; nothing (null) when blank. */
    public static function text($v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v) || is_int($v)) {
            $v = self::plain($v);
        }

        $t = Str::trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', (string) $v)) ?? '');

        return $t === '' ? null : $t;
    }

    /** A number written out in full: 1012345678.0 → "1012345678"; 1.5 → "1.5"; 1.0E+9 → "1000000000". */
    private static function plain($n): string
    {
        $n = (float) $n;

        return floor($n) == $n && abs($n) < 1e15 ? number_format($n, 0, '', '') : rtrim(rtrim(sprintf('%.10F', $n), '0'), '.');
    }

    /** @return float|null  null when it is not a number */
    public static function number($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v) ? (float) $v : null;
        }

        $s = str_replace([' ', "\u{00A0}"], '', self::latin(trim((string) $v)));
        $s = preg_replace('/^(EGP|SAR|USD|AED|LE|ج\.م|جنيه)|(EGP|SAR|USD|AED|LE|ج\.م|جنيه)$/iu', '', $s) ?? $s;

        if ($s === '' || ! preg_match('/^[+-]?[\d.,]+$/', $s)) {
            return null;
        }

        if (str_contains($s, ',') && str_contains($s, '.')) {
            // the last mark is the decimal one: 1,234.50 or 1.234,50
            $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(',', '.', str_replace('.', '', $s)) : str_replace(',', '', $s);
        } elseif (substr_count($s, ',') === 1 && preg_match('/,\d{1,2}$/', $s)) {
            $s = str_replace(',', '.', $s);                                   // 12,5 or 12,50: a decimal comma
        } else {
            $s = str_replace(',', '', $s);                                    // 1,250 or 1,250,000: thousands
        }

        return is_numeric($s) ? (float) $s : null;
    }

    /** @return string|null  'Y-m-d', or null when it is not a real date */
    public static function date($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{5}(\.\d+)?$/', trim($v)))) {
            $serial = (float) $v;

            return $serial >= 20000 && $serial <= 80000 ? (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int) floor($serial).' days')->format('Y-m-d') : null;
        }

        $s = self::latin(trim((string) $v));
        $s = trim(preg_replace('/[T\s]+\d{1,2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', '', $s) ?? $s);

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) && $y >= 1900 && $y <= 2200 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** A phone number: digits (and a leading +), spaces, dashes and brackets taken out. */
    public static function phone($v): ?string
    {
        $t = self::text($v);
        if ($t === null) {
            return null;
        }
        $t = self::latin($t);
        $plus = str_starts_with($t, '+') ? '+' : '';
        $digits = preg_replace('/\D+/', '', $t) ?? '';

        return $digits === '' ? null : $plus.$digits;
    }

    /** @return string|null 'M' | 'F' */
    public static function gender($v): ?string
    {
        return match (self::word($v)) {
            'm', 'male', 'man', 'boy', 'ذكر', 'ذكور', 'رجل', 'ولد' => 'M',
            'f', 'female', 'woman', 'girl', 'انثى', 'أنثى', 'انثي', 'أنثي', 'اناث', 'إناث', 'امراة', 'امرأة', 'بنت' => 'F',
            default => null,
        };
    }

    /** @return bool|null  null when there is a value but it is not understood; $default when blank */
    public static function bool($v, ?bool $default = null): ?bool
    {
        $w = self::word($v);

        return match (true) {
            $w === null => $default,
            in_array($w, ['yes', 'y', 'true', '1', 'on', 'نعم', 'ايوه', 'أيوه', 'صح'], true) => true,
            in_array($w, ['no', 'n', 'false', '0', 'off', 'لا', 'خطأ'], true) => false,
            default => null,
        };
    }

    /** @return string|null a service category code */
    public static function category($v): ?string
    {
        return match (self::word($v)) {
            'cons', 'consultation', 'consultations', 'كشف', 'كشوفات', 'استشارة' => 'cons',
            'proc', 'procedure', 'procedures', 'اجراء', 'إجراء', 'اجراءات', 'إجراءات' => 'proc',
            'dent', 'dental', 'dentistry', 'اسنان', 'أسنان', 'الأسنان', 'الاسنان' => 'dent',
            'derm', 'skin', 'dermatology', 'dermatology & aesthetics', 'جلدية', 'جلد', 'الجلدية والتجميل' => 'derm',
            'lab', 'laboratory', 'معمل', 'المعمل', 'تحاليل', 'مختبر' => 'lab',
            'rad', 'radiology', 'imaging', 'xray', 'اشعة', 'أشعة', 'الأشعة', 'الاشعة' => 'rad',
            'vac', 'vaccine', 'vaccines', 'vaccination', 'تطعيم', 'تطعيمات', 'التطعيمات', 'لقاح', 'لقاحات' => 'vac',
            default => null,
        };
    }

    /** @return string|null how a patient found the clinic (one of Patient::SOURCES) */
    public static function source($v): ?string
    {
        return match (self::word($v)) {
            'walkin', 'walk-in', 'walk in', 'walked in', 'حضور مباشر', 'مباشر', 'مرور' => 'walkin',
            'referral', 'referred', 'توصية', 'ترشيح' => 'referral',
            'facebook', 'fb', 'فيسبوك' => 'facebook',
            'google', 'جوجل', 'قوقل' => 'google',
            'insurance_list', 'insurance list', 'insurance', 'قائمة التأمين', 'تأمين' => 'insurance_list',
            default => null,
        };
    }

    /** The kind of an opening-balance row. @return string|null owing | advance | insurer | supplier | equipment */
    public static function openingKind($v): ?string
    {
        return match (self::word($v)) {
            'owing', 'patient owes', 'patients owing', 'owes', 'مدين', 'مستحق على مريض', 'مريض مدين' => 'owing',
            'advance', 'advances', 'patient advance', 'prepaid', 'دفعة مقدمة', 'مقدم', 'سلفة مريض' => 'advance',
            'insurer', 'insurance', 'insurer owes', 'شركة تأمين', 'تأمين' => 'insurer',
            'supplier', 'we owe', 'supplier owed', 'مورد', 'مستحق لمورد' => 'supplier',
            'equipment', 'asset', 'أجهزة', 'اجهزة', 'معدات' => 'equipment',
            default => null,
        };
    }

    /** The group of a piece of equipment. @return string|null medical | furniture */
    public static function equipmentGroup($v): ?string
    {
        return match (self::word($v)) {
            null => 'medical',
            'medical', 'medical equipment', 'طبي', 'أجهزة طبية', 'اجهزة طبية' => 'medical',
            'furniture', 'it', 'furniture & it', 'furniture and it', 'اثاث', 'أثاث', 'أثاث وحاسب', 'اثاث وحاسب' => 'furniture',
            default => null,
        };
    }

    /** A word for matching: trimmed, lower case, one space between words, no dots at the end. */
    public static function word($v): ?string
    {
        $t = self::text($v);

        return $t === null ? null : mb_strtolower(rtrim(self::latin($t), '.'));
    }

    /** What a column heading is matched by: letters and digits only, lower case. "Date of birth", "date_of_birth *" and "DATE OF BIRTH" are one and the same. */
    public static function header($v): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) self::text($v))) ?? '';
    }
}
