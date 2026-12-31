<?php

namespace App\Services;

use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\Insurer;
use App\Models\Patient;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Branches;
use App\Support\ImportValues;
use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Bringing lists in from Excel or CSV: patients, services, and the lines of the opening balances.
 *
 *  1. DOWNLOAD a template (headings in your language, an example row, and a notes sheet saying what each column is).
 *  2. UPLOAD the file: nothing is saved yet. Every row is checked by the same rules as typing it in and marked NEW, DUPLICATE (already here, left out) or ERROR (with why).
 *  3. CONFIRM: only the new rows are added, in one go — if anything fails, nothing is added. Every import is written in the audit trail and in the import history.
 *
 * Headings are matched by their words in English or Arabic, in any order; unknown columns are ignored. The file is kept for a day, privately, only so that step 3 uses exactly what was previewed.
 */
class ImportService
{
    public const TYPES = ['patients', 'services', 'opening'];

    /** The screen a person needs in order to import each kind. */
    public const SCREEN = ['patients' => 'patients', 'services' => 'services', 'opening' => 'opening'];

    /** heading words (besides the template's own) that mean each column */
    private const ALIASES = [
        'name' => ['name', 'full name', 'patient name', 'name english', 'english name', 'الاسم', 'اسم المريض', 'الاسم بالانجليزية', 'الاسم بالإنجليزية', 'اسم الخدمة', 'البيان', 'party', 'item', 'patient', 'مريض', 'اسم'],
        'name_ar' => ['name ar', 'arabic name', 'name arabic', 'الاسم بالعربية', 'الاسم العربي', 'اسم عربي'],
        'gender' => ['gender', 'sex', 'الجنس', 'النوع'],
        'phone' => ['phone', 'mobile', 'phone number', 'mobile number', 'tel', 'telephone', 'الهاتف', 'رقم الهاتف', 'الموبايل', 'رقم الموبايل', 'التليفون', 'المحمول'],
        'date_of_birth' => ['date of birth', 'birth date', 'birthdate', 'dob', 'birthday', 'تاريخ الميلاد', 'الميلاد'],
        'national_id' => ['national id', 'id number', 'national number', 'nid', 'الرقم القومي', 'رقم الهوية', 'الرقم القومى'],
        'email' => ['email', 'e-mail', 'email address', 'البريد الالكتروني', 'البريد الإلكتروني', 'البريد'],
        'address' => ['address', 'العنوان'],
        'source' => ['source', 'how they found us', 'how did you find us', 'found us', 'مصدر المعرفة', 'كيف عرفنا', 'المصدر'],
        'insurer' => ['insurer', 'insurance company', 'insurance', 'شركة التأمين', 'التأمين'],
        'member_number' => ['member number', 'insurance number', 'member no', 'membership number', 'رقم العضوية', 'رقم التأمين'],
        'category' => ['category', 'type', 'service type', 'الفئة', 'التصنيف', 'نوع الخدمة'],
        'price' => ['price', 'fee', 'السعر', 'سعر الخدمة'],
        'cost' => ['cost', 'التكلفة'],
        'duration' => ['duration', 'duration minutes', 'minutes', 'length', 'المدة', 'مدة الخدمة'],
        'taxable' => ['taxable', 'vat', 'tax', 'خاضع للضريبة', 'الضريبة'],
        'active' => ['active', 'in use', 'enabled', 'نشط', 'مفعل'],
        'kind' => ['kind', 'section', 'النوع', 'القسم', 'بند'],
        'code' => ['code', 'patient code', 'patient number', 'number', 'رقم المريض', 'كود المريض', 'الكود'],
        'amount' => ['amount', 'balance', 'value', 'المبلغ', 'الرصيد', 'القيمة'],
        'group' => ['group', 'equipment group', 'المجموعة'],
        'accumulated' => ['accumulated', 'accumulated depreciation', 'written off', 'depreciation', 'مجمع الإهلاك', 'الإهلاك', 'مهلك'],
    ];

    // ── what each kind of file has in it ────────────────────────────────

    /**
     * @return array<int, array{key: string, required: bool}>
     */
    public static function columns(string $type, ?Company $company = null): array
    {
        $company ??= auth()->user()?->company;
        $c = fn (string $k, bool $r = false) => ['key' => $k, 'required' => $r];

        return match ($type) {
            'patients' => array_values(array_filter([
                $c('name', true), $c('name_ar'), $c('gender', true), $c('phone', true), $c('date_of_birth'), $c('national_id'), $c('email'), $c('address'), $c('source'),
                $company?->hasFeature('insurance') ? $c('insurer') : null, $company?->hasFeature('insurance') ? $c('member_number') : null,
            ])),
            'services' => [$c('name', true), $c('name_ar'), $c('category', true), $c('price', true), $c('cost'), $c('duration'), $c('taxable'), $c('active')],
            'opening'  => [$c('kind', true), $c('name'), $c('code'), $c('phone'), $c('amount'), $c('group'), $c('cost'), $c('accumulated')],
            default    => [],
        };
    }

    /** The heading words that stand for a column, in the template's own words (both languages) and the usual ones. */
    private static function aliasesOf(string $key): array
    {
        return array_unique(array_merge(self::ALIASES[$key] ?? [], [$key, __('ui.im_col_'.$key, [], 'en'), __('ui.im_col_'.$key, [], 'ar')]));
    }

    // ── the template ────────────────────────────────────────────────────

    public static function template(string $type, Company $company, bool $arabic): string
    {
        $cols    = self::columns($type, $company);
        $lang    = $arabic ? 'ar' : 'en';
        $head    = array_map(fn ($c) => [__('ui.im_col_'.$c['key'], [], $lang).($c['required'] ? ' *' : ''), 'h'], $cols);
        $example = self::examples($type, $arabic);

        $data = [$head];
        foreach ($example as $row) {
            $data[] = array_map(fn ($c) => $row[$c['key']] ?? '', $cols);
        }

        $notes = [[[__('ui.im_n_column', [], $lang), 'h'], [__('ui.im_n_needed', [], $lang), 'h'], [__('ui.im_n_what', [], $lang), 'h']]];
        foreach ($cols as $c) {
            $notes[] = [__('ui.im_col_'.$c['key'], [], $lang), $c['required'] ? __('ui.im_n_yes', [], $lang) : __('ui.im_n_no', [], $lang), __('ui.im_note_'.$type.'_'.$c['key'], [], $lang)];
        }
        $notes[] = [];
        $notes[] = [[__('ui.im_n_general', [], $lang), 'b']];
        foreach (['im_n_g1', 'im_n_g2', 'im_n_g3', 'im_n_g4'] as $k) {
            $notes[] = [__('ui.'.$k, [], $lang)];
        }

        return XlsxWriter::build([
            ['name' => __('ui.im_n_data', [], $lang), 'rows' => $data, 'widths' => array_fill(0, count($cols), 22), 'rtl' => $arabic],
            ['name' => __('ui.im_n_notes', [], $lang), 'rows' => $notes, 'widths' => [24, 12, 90], 'rtl' => $arabic],
        ]);
    }

    private static function examples(string $type, bool $arabic): array
    {
        return match ($type) {
            'patients' => $arabic
                ? [['name' => 'Sara Adel', 'name_ar' => 'سارة عادل', 'gender' => 'أنثى', 'phone' => '01001234567', 'date_of_birth' => '1990-05-21', 'national_id' => '29005211234567', 'email' => 'sara@example.com', 'address' => 'المعادي، القاهرة', 'source' => 'جوجل'],
                   ['name' => 'Omar Said', 'name_ar' => 'عمر سعيد', 'gender' => 'ذكر', 'phone' => '01112345678', 'date_of_birth' => '1984-11-02', 'source' => 'توصية']]
                : [['name' => 'Sara Adel', 'name_ar' => 'سارة عادل', 'gender' => 'F', 'phone' => '01001234567', 'date_of_birth' => '1990-05-21', 'national_id' => '29005211234567', 'email' => 'sara@example.com', 'address' => 'Maadi, Cairo', 'source' => 'Google'],
                   ['name' => 'Omar Said', 'name_ar' => 'عمر سعيد', 'gender' => 'M', 'phone' => '01112345678', 'date_of_birth' => '1984-11-02', 'source' => 'Referral']],
            'services' => $arabic
                ? [['name' => 'Consultation', 'name_ar' => 'كشف', 'category' => 'كشف', 'price' => 300, 'cost' => 80, 'duration' => 20, 'taxable' => 'لا', 'active' => 'نعم'], ['name' => 'Complete blood count', 'name_ar' => 'صورة دم كاملة', 'category' => 'معمل', 'price' => 120, 'duration' => 15]]
                : [['name' => 'Consultation', 'name_ar' => 'كشف', 'category' => 'Consultation', 'price' => 300, 'cost' => 80, 'duration' => 20, 'taxable' => 'No', 'active' => 'Yes'], ['name' => 'Complete blood count', 'name_ar' => 'صورة دم كاملة', 'category' => 'Laboratory', 'price' => 120, 'duration' => 15]],
            'opening' => $arabic
                ? [['kind' => 'مدين', 'code' => 'P-00012', 'amount' => 450], ['kind' => 'دفعة مقدمة', 'name' => 'سارة عادل', 'phone' => '01001234567', 'amount' => 200], ['kind' => 'شركة تأمين', 'name' => 'MedNet', 'amount' => 18000], ['kind' => 'مورد', 'name' => 'MedSupply', 'amount' => 6500],
                   ['kind' => 'أجهزة', 'name' => 'جهاز سونار', 'group' => 'أجهزة طبية', 'cost' => 120000, 'accumulated' => 40000]]
                : [['kind' => 'Owing', 'code' => 'P-00012', 'amount' => 450], ['kind' => 'Advance', 'name' => 'Sara Adel', 'phone' => '01001234567', 'amount' => 200], ['kind' => 'Insurer', 'name' => 'MedNet', 'amount' => 18000], ['kind' => 'Supplier', 'name' => 'MedSupply', 'amount' => 6500],
                   ['kind' => 'Equipment', 'name' => 'Ultrasound machine', 'group' => 'Medical', 'cost' => 120000, 'accumulated' => 40000]],
            default => [],
        };
    }

    // ── keeping an uploaded file until it is confirmed ──────────────────

    /** Keep the uploaded file privately for a day; the token is how the next step finds it. */
    public static function keep(UploadedFile $file, User $by): string
    {
        $dir = "imports/{$by->company_id}";
        foreach (Storage::disk('local')->files($dir) as $old) {
            Storage::disk('local')->lastModified($old) < now()->subDay()->getTimestamp() && Storage::disk('local')->delete($old);
        }

        $token = bin2hex(random_bytes(16));
        $ext   = strtolower($file->getClientOriginalExtension()) ?: 'csv';
        Storage::disk('local')->putFileAs($dir, $file, "{$token}.{$ext}");
        Cache::put('import:'.$by->company_id.':'.$token, mb_substr($file->getClientOriginalName(), 0, 200), now()->addDay());

        return $token;
    }

    /** @return array{path: string, ext: string, name: string}|null */
    public static function find(User $by, ?string $token): ?array
    {
        if (! $token || ! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        foreach (['xlsx', 'xlsm', 'csv', 'txt'] as $ext) {
            $rel = "imports/{$by->company_id}/{$token}.{$ext}";
            if (Storage::disk('local')->exists($rel)) {
                return ['path' => Storage::disk('local')->path($rel), 'ext' => $ext, 'name' => (string) Cache::get('import:'.$by->company_id.':'.$token, "import.{$ext}"), 'relative' => $rel];
            }
        }

        return null;
    }

    public static function forget(array $file): void
    {
        Storage::disk('local')->delete($file['relative']);
    }

    // ── reading and checking ────────────────────────────────────────────

    /**
     * Check a file without saving anything.
     *
     * @return array{fatal: ?string, missing: array<int, string>, ignored: array<int, string>, rows: array<int, array<string, mixed>>, counts: array{new: int, duplicate: int, error: int, total: int}}
     */
    public static function analyze(string $type, User $user, string $path, string $ext): array
    {
        $out = ['fatal' => null, 'missing' => [], 'ignored' => [], 'rows' => [], 'counts' => ['new' => 0, 'duplicate' => 0, 'error' => 0, 'total' => 0]];

        try {
            $read = SpreadsheetReader::read($path, $ext);
        } catch (\InvalidArgumentException $e) {
            return ['fatal' => $e->getMessage()] + $out;
        }

        if ($read['truncated']) {
            return ['fatal' => 'too_many'] + $out;
        }

        $rows = $read['rows'];
        if (count($rows) < 2) {
            return ['fatal' => 'empty'] + $out;
        }

        // which column of the file is which
        $cols    = self::columns($type, $user->company);
        $firstNo = array_key_first($rows);
        $map     = [];
        foreach ($rows[$firstNo] as $i => $heading) {
            $h = ImportValues::header($heading);
            foreach ($cols as $c) {
                if (! isset($map[$c['key']]) && in_array($h, array_map(fn ($a) => ImportValues::header($a), self::aliasesOf($c['key'])), true)) {
                    $map[$c['key']] = $i;

                    continue 2;
                }
            }
            $h !== '' && $out['ignored'][] = (string) ImportValues::text($heading);
        }

        $out['missing'] = array_values(array_map(fn ($c) => $c['key'], array_filter($cols, fn ($c) => $c['required'] && ! isset($map[$c['key']]))));
        // a patient needs a name in one language at least: "name" may be absent if the Arabic name is there
        if ($type === 'patients' && in_array('name', $out['missing'], true) && isset($map['name_ar'])) {
            $out['missing'] = array_values(array_diff($out['missing'], ['name']));
        }
        if ($out['missing']) {
            return ['fatal' => 'missing_columns'] + $out;
        }

        $ctx = self::context($type, $user);
        unset($rows[$firstNo]);

        foreach ($rows as $line => $cells) {
            $get = fn (string $k) => isset($map[$k]) ? ($cells[$map[$k]] ?? null) : null;
            $row = match ($type) {
                'patients' => self::patientRow($get, $user, $ctx),
                'services' => self::serviceRow($get, $user, $ctx),
                default    => self::openingRow($get, $ctx),
            };
            $row['line'] = $line;
            $out['rows'][] = $row;
            $out['counts'][$row['status']]++;
            $out['counts']['total']++;
        }

        return $out;
    }

    /** What the rows are checked against: what is already there. */
    private static function context(string $type, User $user): array
    {
        $ctx = ['seen' => []];

        if ($type === 'patients') {
            $ctx['phones']   = Patient::query()->whereNotNull('phone_normal')->pluck('id', 'phone_normal')->all();
            $ctx['ids']      = Patient::query()->whereNotNull('national_id')->pluck('id', 'national_id')->all();
            $ctx['insurers'] = Insurer::query()->get(['id', 'name', 'type', 'is_active'])->mapWithKeys(fn ($i) => [mb_strtolower(trim($i->name)) => $i])->all();
        } elseif ($type === 'services') {
            $ctx['names'] = Service::query()->pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower(trim($n)) => $id])->all();
        } else {
            $ctx['patients']  = Patient::query()->get(['id', 'code', 'name', 'name_ar', 'phone_normal']);
            $ctx['insurers']  = Insurer::query()->get(['id', 'name', 'name_ar']);
            $ctx['suppliers'] = Supplier::query()->get(['id', 'name', 'name_ar']);
        }

        return $ctx;
    }

    private static function err(array &$errors, string $code, string $col): void
    {
        $errors[] = ['e' => $code, 'col' => $col];
    }

    private static function patientRow(\Closure $get, User $user, array &$ctx): array
    {
        $errors = [];
        $name   = ImportValues::text($get('name'));
        $nameAr = ImportValues::text($get('name_ar'));
        $gender = ImportValues::gender($get('gender'));
        $phone  = ImportValues::phone($get('phone'));
        $dobRaw = ImportValues::text($get('date_of_birth'));
        $dob    = ImportValues::date($get('date_of_birth'));
        $email  = ImportValues::text($get('email'));
        $source = ImportValues::text($get('source'));
        $insurerName = ImportValues::text($get('insurer'));

        $name === null && $nameAr === null && self::err($errors, 'required', 'name');
        foreach (['name' => $name, 'name_ar' => $nameAr] as $k => $v) {
            $v !== null && mb_strlen($v) > 150 && self::err($errors, 'too_long', $k);
        }
        ImportValues::text($get('gender')) === null ? self::err($errors, 'required', 'gender') : ($gender === null && self::err($errors, 'invalid', 'gender'));
        if ($phone === null) {
            self::err($errors, ImportValues::text($get('phone')) === null ? 'required' : 'invalid', 'phone');
        } elseif (strlen(ltrim($phone, '+')) < 6 || strlen($phone) > 20) {
            self::err($errors, 'invalid', 'phone');
        }
        if ($dobRaw !== null && ($dob === null || $dob > today()->toDateString())) {
            self::err($errors, 'invalid', 'date_of_birth');
        }
        $email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL) && self::err($errors, 'invalid', 'email');
        $sourceCode = $source === null ? null : ImportValues::source($source);
        $source !== null && $sourceCode === null && self::err($errors, 'invalid', 'source');

        $insurerId = null;
        $payer     = 'cash';
        if ($insurerName !== null) {
            if (! $user->company->hasFeature('insurance')) {
                self::err($errors, 'no_insurance', 'insurer');
            } elseif (! isset($ctx['insurers'][mb_strtolower($insurerName)])) {
                self::err($errors, 'not_found', 'insurer');
            } elseif (! $ctx['insurers'][mb_strtolower($insurerName)]->is_active) {
                self::err($errors, 'switched_off', 'insurer');
            } else {
                $insurerId = $ctx['insurers'][mb_strtolower($insurerName)]->id;
                $payer     = $ctx['insurers'][mb_strtolower($insurerName)]->type;             // an insurance company or a corporate client
            }
        }

        $nid = ImportValues::text($get('national_id'));
        $data = [
            'name' => $name, 'name_ar' => $nameAr, 'gender' => $gender, 'phone' => $phone, 'phone_normal' => $phone ? Patient::normalizePhone($phone) : null, 'date_of_birth' => $dob,
            'email' => $email, 'national_id' => $nid !== null ? mb_substr($nid, 0, 40) : null, 'source' => $sourceCode, 'address' => ($a = ImportValues::text($get('address'))) !== null ? mb_substr($a, 0, 255) : null,
            'payer_type' => $payer, 'insurer_id' => $insurerId, 'insurer_name' => $insurerName && $insurerId ? $ctx['insurers'][mb_strtolower($insurerName)]->name : null,
            'member_number' => $payer !== 'cash' ? (($m = ImportValues::text($get('member_number'))) !== null ? mb_substr($m, 0, 60) : null) : null,
        ];

        if ($errors) {
            return ['status' => 'error', 'data' => $data, 'errors' => $errors, 'note' => null];
        }

        // is this person already here, or earlier in the same file?
        $note = null;
        if (isset($ctx['phones'][$data['phone_normal']])) {
            $note = 'phone_exists';
        } elseif ($data['national_id'] && isset($ctx['ids'][$data['national_id']])) {
            $note = 'id_exists';
        } elseif (isset($ctx['seen']['p:'.$data['phone_normal']])) {
            $note = 'phone_in_file';
        } elseif ($data['national_id'] && isset($ctx['seen']['n:'.$data['national_id']])) {
            $note = 'id_in_file';
        }
        $ctx['seen']['p:'.$data['phone_normal']] = true;
        $data['national_id'] && $ctx['seen']['n:'.$data['national_id']] = true;

        return ['status' => $note ? 'duplicate' : 'new', 'data' => $data, 'errors' => [], 'note' => $note];
    }

    private static function serviceRow(\Closure $get, User $user, array &$ctx): array
    {
        $errors = [];
        $name   = ImportValues::text($get('name'));
        $cat    = ImportValues::category($get('category'));
        $price  = ImportValues::number($get('price'));
        $cost   = ImportValues::number($get('cost'));
        $durRaw = $get('duration');
        $dur    = ImportValues::number($durRaw);
        $tax    = ImportValues::bool($get('taxable'), false);
        $active = ImportValues::bool($get('active'), true);

        $name === null ? self::err($errors, 'required', 'name') : (mb_strlen($name) > 150 && self::err($errors, 'too_long', 'name'));
        ImportValues::text($get('category')) === null ? self::err($errors, 'required', 'category') : ($cat === null && self::err($errors, 'invalid', 'category'));
        ImportValues::text($get('price')) === null ? self::err($errors, 'required', 'price') : (($price === null || $price < 0 || $price > 9999999) && self::err($errors, 'invalid', 'price'));
        ImportValues::text($get('cost')) !== null && ($cost === null || $cost < 0 || $cost > 9999999) && self::err($errors, 'invalid', 'cost');
        if (ImportValues::text($durRaw) !== null && ($dur === null || $dur != (int) $dur || $dur < 5 || $dur > 480)) {
            self::err($errors, 'invalid', 'duration');
        }
        $tax === null && self::err($errors, 'invalid', 'taxable');
        $active === null && self::err($errors, 'invalid', 'active');

        $data = [
            'name' => $name, 'name_ar' => ($ar = ImportValues::text($get('name_ar'))) !== null ? mb_substr($ar, 0, 150) : null, 'category' => $cat, 'price' => $price, 'cost' => $cost,
            'duration_minutes' => $dur !== null ? (int) $dur : 20, 'taxable' => $user->company->hasFeature('vat') && (bool) $tax, 'is_active' => (bool) $active,
        ];

        if ($errors) {
            return ['status' => 'error', 'data' => $data, 'errors' => $errors, 'note' => null];
        }

        $key  = mb_strtolower($name);
        $note = isset($ctx['names'][$key]) ? 'name_exists' : (isset($ctx['seen'][$key]) ? 'name_in_file' : null);
        $ctx['seen'][$key] = true;

        return ['status' => $note ? 'duplicate' : 'new', 'data' => $data, 'errors' => [], 'note' => $note];
    }

    private static function openingRow(\Closure $get, array $ctx): array
    {
        $errors = [];
        $kind   = ImportValues::openingKind($get('kind'));
        $name   = ImportValues::text($get('name'));
        $amount = ImportValues::number($get('amount'));
        $data   = ['kind' => $kind];

        $kind === null && self::err($errors, ImportValues::text($get('kind')) === null ? 'required' : 'invalid', 'kind');

        if (in_array($kind, ['owing', 'advance', 'insurer', 'supplier'], true)) {
            ($amount === null || $amount <= 0) && self::err($errors, ImportValues::text($get('amount')) === null ? 'required' : 'invalid', 'amount');
            $data['amount'] = $amount !== null ? round($amount, 2) : null;
        }

        if (in_array($kind, ['owing', 'advance'], true)) {
            $by    = ImportValues::text($get('code')) !== null ? 'code' : (ImportValues::text($get('phone')) !== null ? 'phone' : 'name');
            $phone = ImportValues::phone($get('phone'));
            // a phone that cannot be read is never passed over for the name: two people may have the same one
            $found = $by === 'phone' && $phone === null ? 'invalid' : self::findPatient($ctx['patients'], ImportValues::text($get('code')), $phone, $name);
            if (is_string($found)) {
                self::err($errors, $found, $by);
            } else {
                $data['patient'] = ['id' => $found->id, 'name' => $found->name, 'name_ar' => $found->name_ar, 'code' => $found->code];
            }
        } elseif (in_array($kind, ['insurer', 'supplier'], true)) {
            $list = $kind === 'insurer' ? $ctx['insurers'] : $ctx['suppliers'];
            $hit  = $name === null ? null : $list->first(fn ($x) => mb_strtolower(trim($x->name)) === mb_strtolower($name) || ($x->name_ar && mb_strtolower(trim($x->name_ar)) === mb_strtolower($name)));
            $name === null ? self::err($errors, 'required', 'name') : ($hit === null && self::err($errors, 'not_found', 'name'));
            $hit && $data['id'] = $hit->id;
            $hit && $data['name'] = $hit->name;
        } elseif ($kind === 'equipment') {
            $cost = ImportValues::number($get('cost'));
            $acc  = ImportValues::number($get('accumulated'));
            $grp  = ImportValues::equipmentGroup($get('group'));
            $name === null && self::err($errors, 'required', 'name');
            ($cost === null || $cost <= 0) && self::err($errors, ImportValues::text($get('cost')) === null ? 'required' : 'invalid', 'cost');
            $grp === null && self::err($errors, 'invalid', 'group');
            $acc === null && ImportValues::text($get('accumulated')) !== null && self::err($errors, 'invalid', 'accumulated');      // words are never taken for a zero
            $acc ??= 0.0;
            ($acc < 0 || ($cost !== null && $acc > $cost)) && self::err($errors, 'invalid', 'accumulated');
            $data += ['name' => $name, 'group' => $grp, 'cost' => $cost !== null ? round($cost, 2) : null, 'accumulated' => round($acc, 2)];
        }

        return ['status' => $errors ? 'error' : 'new', 'data' => $data, 'errors' => $errors, 'note' => null];
    }

    /** By patient number, else by phone, else by exact name (when only one person has it). @return object|string  a patient, or 'not_found' | 'ambiguous' */
    private static function findPatient($patients, ?string $code, ?string $phone, ?string $name)
    {
        if ($code !== null) {
            return $patients->first(fn ($p) => mb_strtolower($p->code) === mb_strtolower($code)) ?? 'not_found';
        }
        if ($phone !== null) {
            $n = Patient::normalizePhone($phone);
            $hits = $patients->filter(fn ($p) => $p->phone_normal === $n);

            return $hits->count() === 1 ? $hits->first() : ($hits->isEmpty() ? 'not_found' : 'ambiguous');
        }
        if ($name !== null) {
            $hits = $patients->filter(fn ($p) => mb_strtolower(trim((string) $p->name)) === mb_strtolower($name) || mb_strtolower(trim((string) $p->name_ar)) === mb_strtolower($name));

            return $hits->count() === 1 ? $hits->first() : ($hits->isEmpty() ? 'not_found' : 'ambiguous');
        }

        return 'not_found';
    }

    // ── adding what was previewed ───────────────────────────────────────

    /** Add the new rows (patients or services), all or nothing. */
    public static function commit(string $type, User $user, array $analysis, string $filename): ImportBatch
    {
        $new = array_values(array_filter($analysis['rows'], fn ($r) => $r['status'] === 'new'));

        return DB::transaction(function () use ($type, $user, $analysis, $filename, $new) {
            foreach ($new as $row) {
                $d = $row['data'];

                if ($type === 'patients') {
                    [$seq, $code] = Patient::nextNumber($user->company_id);
                    $patient = Patient::create($d + ['company_id' => $user->company_id, 'branch_id' => Branches::current() ?: $user->branch_id, 'seq' => $seq, 'code' => $code, 'created_by' => $user->id]);
                    PatientPayerService::open($patient, $d, $user);
                } else {
                    [$seq, $code] = Service::nextNumber($user->company_id);
                    Service::create($d + ['company_id' => $user->company_id, 'seq' => $seq, 'code' => $code, 'created_by' => $user->id]);
                }
            }

            $batch = ImportBatch::create([
                'company_id' => $user->company_id, 'type' => $type, 'filename' => mb_substr($filename, 0, 255), 'rows_total' => $analysis['counts']['total'], 'rows_added' => count($new),
                'rows_duplicate' => $analysis['counts']['duplicate'], 'rows_error' => $analysis['counts']['error'], 'created_by' => $user->id,
            ]);

            Audit::record('import.'.$type, "Imported {$batch->rows_added} {$type} from {$filename}", $batch, ['added' => $batch->rows_added, 'duplicates' => $batch->rows_duplicate, 'errors' => $batch->rows_error]);

            return $batch;
        });
    }

    /**
     * The lines of an opening-balance file, ready to put on the opening-balances screen (nothing is saved here).
     *
     * @return array{owing: array, advances: array, insurers: array, suppliers: array, equipment: array, skipped: int}
     */
    public static function prefill(array $analysis): array
    {
        $out = ['owing' => [], 'advances' => [], 'insurers' => [], 'suppliers' => [], 'equipment' => [], 'skipped' => 0];

        foreach ($analysis['rows'] as $r) {
            if ($r['status'] !== 'new') {
                $out['skipped']++;

                continue;
            }
            $d = $r['data'];
            match ($d['kind']) {
                'owing'     => $out['owing'][]     = ['patient' => $d['patient'], 'amount' => $d['amount']],
                'advance'   => $out['advances'][]  = ['patient' => $d['patient'], 'amount' => $d['amount']],
                'insurer'   => $out['insurers'][]  = ['id' => $d['id'], 'amount' => $d['amount']],
                'supplier'  => $out['suppliers'][] = ['id' => $d['id'], 'amount' => $d['amount']],
                'equipment' => $out['equipment'][] = ['name' => $d['name'], 'group' => $d['group'], 'cost' => $d['cost'], 'accumulated' => $d['accumulated']],
            };
        }

        return $out;
    }
}
