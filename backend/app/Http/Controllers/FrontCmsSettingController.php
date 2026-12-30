<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\FrontCmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FrontCmsSettingController extends Controller
{
    private const THEMES = [
        'default' => 'Default',
        'yellow' => 'Yellow',
        'darkgray' => 'Dark Gray',
        'bold_blue' => 'Bold Blue',
        'shadow_white' => 'Shadow White',
        'material_pink' => 'Material Pink',
    ];

    private const TOGGLES = ['is_active_front_cms', 'is_active_sidebar', 'is_active_rtl'];

    private const SOCIAL = [
        'whatsapp_url' => 'WhatsApp',
        'fb_url' => 'Facebook',
        'twitter_url' => 'Twitter',
        'youtube_url' => 'YouTube',
        'google_plus' => 'Google Plus',
        'linkedin_url' => 'LinkedIn',
        'instagram_url' => 'Instagram',
        'pinterest_url' => 'Pinterest',
    ];

    private const TEXT = ['contact_us_email', 'complain_form_email', 'footer_text', 'cookie_consent', 'google_analytics'];

    private const IMAGE_LIMIT = 204800;

    public function __construct(private AcademicContext $context, private AcademicReference $references) {}

    private function can(string $permission): bool
    {
        return $this->context->policy->user()['portal'] === 'staff' && $this->context->policy->has($permission);
    }

    private function school()
    {
        return DB::table('sch_settings')->orderBy('id')->first(['id', 'name', 'lang_id', 'languages']);
    }

    private function languages(?object $school)
    {
        $enabled = json_decode($school?->languages ?? '[]', true);
        $ids = is_array($enabled) ? array_filter($enabled, fn ($id) => is_numeric($id) && (int) $id > 0) : [];

        return DB::table('languages')->whereIn('id', $ids)->orderBy('language')->get(['id', 'language', 'short_code', 'is_rtl']);
    }

    private function revision(?object $row, ?object $school): string
    {
        return hash_hmac('sha256', json_encode([$row, $school], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function validateImage(UploadedFile $file, string $field): void
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $info = @getimagesize($file->getPathname());
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
        if ($field === 'fav_icon') {
            $allowed['ico'] = 'image/x-icon';
        }
        $mime = $info['mime'] ?? '';
        if ($mime === 'image/vnd.microsoft.icon') {
            $mime = 'image/x-icon';
        }
        if (! isset($allowed[$extension]) || $allowed[$extension] !== $mime || ! $info
            || $file->getSize() > self::IMAGE_LIMIT || $info[0] * $info[1] > 20000000) {
            throw ValidationException::withMessages([$field => 'Upload a valid JPG or PNG (ICO for favicon), up to 200 KB.']);
        }
    }

    public function index(): JsonResponse
    {
        abort_unless($this->can('front_cms_setting.view'), 403);
        $rows = DB::table('front_cms_settings')->orderBy('id')->limit(2)->get();
        $row = $rows->first();
        $school = $this->school();
        $languages = $this->languages($school);
        $values = [];
        foreach (array_merge(self::TEXT, array_keys(self::SOCIAL)) as $field) {
            $values[$field] = (string) ($row?->{$field} ?? '');
        }
        foreach (self::TOGGLES as $field) {
            $values[$field] = (bool) ($row?->{$field} ?? false);
        }
        $values['theme'] = isset(self::THEMES[$row?->theme ?? '']) ? $row->theme : 'default';
        $options = json_decode($row?->sidebar_options ?? '[]', true);
        $values['sidebar_options'] = array_values(array_intersect(['news', 'complain'], is_array($options) ? $options : []));
        $values['language_ref'] = $school?->lang_id && $languages->contains('id', $school->lang_id)
            ? $this->references->make('language', $school->lang_id) : '';

        return response()->json([
            'values' => $values,
            'themes' => self::THEMES,
            'social' => self::SOCIAL,
            'languages' => $languages->map(fn ($language) => [
                'value' => $this->references->make('language', $language->id),
                'label' => $language->language,
                'code' => $language->short_code,
                'rtl' => (bool) $language->is_rtl,
            ])->all(),
            'school_name' => $school?->name ?? '',
            'school_configured' => $school !== null,
            'configured' => $row !== null,
            'duplicate' => $rows->count() > 1,
            'can_edit' => $this->can('front_cms_setting.edit') && $rows->count() < 2,
            'can_change_language' => $school !== null && $this->can('general_setting.edit') && $languages->isNotEmpty(),
            'logo' => FrontCmsService::brandingImage($row?->logo),
            'fav_icon' => FrontCmsService::brandingImage($row?->fav_icon),
            'logo_missing' => ! empty($row?->logo) && ! FrontCmsService::brandingImage($row?->logo),
            'favicon_missing' => ! empty($row?->fav_icon) && ! FrontCmsService::brandingImage($row?->fav_icon),
            'revision' => $this->revision($row, $school),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($this->can('front_cms_setting.view') && $this->can('front_cms_setting.edit'), 403);
        $rules = [
            'confirmed' => 'accepted',
            'revision' => 'required|string|size:64',
            'theme' => ['required', Rule::in(array_keys(self::THEMES))],
            'sidebar_options' => 'nullable|string|max:100',
            'language_ref' => 'nullable|string|max:250',
            'contact_us_email' => 'nullable|email:rfc|max:100',
            'complain_form_email' => 'nullable|email:rfc|max:100',
            'footer_text' => 'nullable|string|max:500',
            'cookie_consent' => 'nullable|string|max:255',
            'google_analytics' => 'nullable|string|max:10000',
            'logo' => 'nullable|file|max:200',
            'fav_icon' => 'nullable|file|max:200',
        ];
        foreach (self::TOGGLES as $field) {
            $rules[$field] = 'required|boolean';
        }
        foreach (array_keys(self::SOCIAL) as $field) {
            $rules[$field] = 'nullable|url:http,https|max:'.($field === 'whatsapp_url' ? 255 : 200);
        }
        $data = $request->validate($rules);
        $sidebar = json_decode($data['sidebar_options'] ?? '[]', true);
        if (! is_array($sidebar) || array_values($sidebar) !== $sidebar || count($sidebar) !== count(array_unique($sidebar, SORT_REGULAR))
            || array_filter($sidebar, fn ($value) => ! is_string($value) || ! in_array($value, ['news', 'complain'], true))) {
            throw ValidationException::withMessages(['sidebar_options' => 'Select only the original News and Complaint sidebar options.']);
        }
        foreach (['logo', 'fav_icon'] as $field) {
            if ($request->hasFile($field)) {
                $this->validateImage($request->file($field), $field);
            }
        }
        $stored = [];
        try {
            DB::transaction(function () use ($data, $request, $sidebar, &$stored) {
                $this->context->lock();
                $rows = DB::table('front_cms_settings')->orderBy('id')->lockForUpdate()->get();
                abort_if($rows->count() > 1, 409, 'Duplicate legacy settings require administrator review.');
                $row = $rows->first();
                $school = $this->school();
                abort_unless(hash_equals($this->revision($row, $school), $data['revision']), 409, 'Settings changed. Reload before saving.');
                $analytics = (string) ($data['google_analytics'] ?? '');
                if ($analytics !== (string) ($row?->google_analytics ?? '') && $analytics !== ''
                    && ! preg_match('/^(?:G-[A-Z0-9]{4,20}|UA-\d{4,15}-\d{1,5})$/D', $analytics)) {
                    throw ValidationException::withMessages(['google_analytics' => 'Use a Google Analytics measurement/tracking ID; embedded scripts are not permitted.']);
                }
                $values = ['theme' => $data['theme'], 'sidebar_options' => json_encode($sidebar), 'updated_at' => now()];
                foreach (array_merge(self::TEXT, array_keys(self::SOCIAL)) as $field) {
                    $values[$field] = (string) ($data[$field] ?? '');
                }
                foreach (self::TOGGLES as $field) {
                    $values[$field] = (int) $data[$field];
                }
                if (! empty($data['language_ref'])) {
                    $language = $this->references->resolve('language', $data['language_ref']);
                    abort_unless($school && $this->languages($school)->contains('id', $language), 422, 'Choose an enabled school language.');
                    if ((int) $school->lang_id !== $language) {
                        abort_unless($this->can('general_setting.edit'), 403);
                        DB::table('sch_settings')->where('id', $school->id)->update(['lang_id' => $language]);
                    }
                }
                foreach (['logo', 'fav_icon'] as $field) {
                    if ($request->hasFile($field)) {
                        $file = $request->file($field);
                        $name = Str::uuid().'.'.strtolower($file->getClientOriginalExtension());
                        $path = $file->storeAs('front-cms/branding', $name, 'local');
                        abort_unless($path, 503, 'Unable to store the image.');
                        $stored[] = $path;
                        $values[$field] = $path;
                    }
                }
                if ($row) {
                    DB::table('front_cms_settings')->where('id', $row->id)->update($values);
                    $id = $row->id;
                } else {
                    $id = DB::table('front_cms_settings')->insertGetId($values + ['created_at' => now()]);
                }
                DB::table('logs')->insert([
                    'action' => $row ? 'update' : 'create',
                    'message' => 'System Settings / Front CMS Setting',
                    'record_id' => (string) $id,
                    'user_id' => request()->user()->staff_id,
                    'ip_address' => request()->ip(),
                    'created_at' => today(),
                ]);
            });
        } catch (\Throwable $error) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return response()->json(['message' => 'Front CMS settings saved. Public website release is a separate step.']);
    }
}
