<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\PrintBranding;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PrintHeaderFooterController extends Controller
{
    public function __construct(private AcademicContext $context, private PrintBranding $branding) {}

    private function can(string $action): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('print_header_footer.'.$action);
    }

    private function revision(?object $row): string
    {
        return hash_hmac('sha256', json_encode($row, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function limits(): array
    {
        $settings = DB::table('filetypes')->orderBy('id')->first();
        $extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
        $mimes = PrintBranding::MIME_TYPES;
        $configuredExtensions = array_filter(array_map(fn ($value) => ltrim(strtolower(trim($value)), '.'), explode(',', $settings->image_extension ?? '')));
        $configuredMimes = array_filter(array_map(fn ($value) => strtolower(trim($value)), explode(',', $settings->image_mime ?? '')));

        return [
            'extensions' => array_values($configuredExtensions ? array_intersect($extensions, $configuredExtensions) : $extensions),
            'mimes' => array_values($configuredMimes ? array_intersect($mimes, $configuredMimes) : $mimes),
            'max_bytes' => min(5 * 1024 * 1024, max(1, (int) (($settings?->image_size ?? 0) ?: 5 * 1024 * 1024))),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($this->can('view'), 403);
        $type = $request->validate(['type' => ['nullable', Rule::in(array_keys(PrintBranding::TYPES))]])['type'] ?? 'student_receipt';
        $rows = DB::table('print_headerfooter')->whereIn('print_type', array_keys(PrintBranding::TYPES))->orderBy('id')->get()->groupBy('print_type');
        $matches = $rows->get($type, collect());
        $row = $matches->first();

        return response()->json([
            'templates' => collect(PrintBranding::TYPES)->map(fn ($label, $key) => [
                'type' => $key,
                'label' => $label,
                'configured' => ! empty($rows->get($key)?->first()?->header_image),
            ])->values()->all(),
            'type' => $type,
            'header' => $this->branding->imageData($type, $row?->header_image),
            'has_header' => ! empty($row?->header_image),
            'footer' => $this->branding->safeFooter($row?->footer_content),
            'revision' => $this->revision($row),
            'duplicate' => $matches->count() > 1,
            'can_edit' => $this->can('edit') && $matches->count() < 2,
            'limits' => $this->limits(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($this->can('view') && $this->can('edit'), 403);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(PrintBranding::TYPES))],
            'revision' => 'required|string|size:64',
            'confirmed' => 'accepted',
            'footer' => 'present|nullable|string|max:30000',
            'header_image' => 'nullable|file|max:5120',
        ]);
        $type = $data['type'];
        $file = $request->file('header_image');
        if ($file) {
            $limits = $this->limits();
            $extension = strtolower($file->getClientOriginalExtension());
            $image = @getimagesize($file->getPathname());
            if (! $image || ! in_array($extension, $limits['extensions'], true)
                || ! in_array($image['mime'], $limits['mimes'], true)
                || ! in_array($file->getMimeType(), $limits['mimes'], true)
                || $file->getSize() > $limits['max_bytes'] || $image[0] * $image[1] > 20000000) {
                throw ValidationException::withMessages(['header_image' => 'Choose a valid school-approved raster image within the size limit.']);
            }
        }
        $stored = null;
        try {
            DB::transaction(function () use ($data, $file, $type, &$stored) {
                $this->context->lock();
                $rows = DB::table('print_headerfooter')->where('print_type', $type)->orderBy('id')->lockForUpdate()->get();
                abort_if($rows->count() > 1, 409, 'Duplicate legacy templates require administrator review.');
                $row = $rows->first();
                abort_unless(hash_equals($this->revision($row), $data['revision']), 409, 'Template changed. Reload before saving.');
                if (! $file && ! $this->branding->imageData($type, $row?->header_image)) {
                    throw ValidationException::withMessages(['header_image' => 'A readable header image is required.']);
                }
                $values = [
                    'footer_content' => $this->branding->safeFooter($data['footer'] ?? ''),
                    'created_by' => request()->user()->staff_id,
                    'updated_at' => now(),
                ];
                if ($file) {
                    $name = Str::uuid().'.'.strtolower($file->getClientOriginalExtension());
                    $stored = $file->storeAs('print-header-footer/'.$type, $name, 'local');
                    abort_unless($stored, 503, 'Unable to store header image.');
                    $values['header_image'] = $name;
                }
                if ($row) {
                    DB::table('print_headerfooter')->where('id', $row->id)->update($values);
                    $id = $row->id;
                } else {
                    $id = DB::table('print_headerfooter')->insertGetId($values + ['print_type' => $type, 'created_at' => now(), 'entry_date' => now()]);
                }
                DB::table('logs')->insert([
                    'action' => $row ? 'update' : 'create',
                    'message' => 'System Settings / Print Header Footer',
                    'record_id' => (string) $id,
                    'user_id' => request()->user()->staff_id,
                    'ip_address' => request()->ip(),
                    'created_at' => today(),
                ]);
            });
        } catch (\Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $error;
        }

        return response()->json(['message' => 'Print template saved successfully.']);
    }

    public function outputBranding(Request $request): JsonResponse
    {
        $permissions = [
            'student_receipt' => ['collect_fees.view', 'search_fees_payment.view'],
            'staff_payslip' => ['staff_payroll.view'],
            'online_admission_receipt' => ['online_admission.view'],
        ];
        $type = $request->validate(['type' => ['required', Rule::in(array_keys($permissions))]])['type'];
        abort_unless($this->context->policy->user()['portal'] === 'staff'
            && collect($permissions[$type])->contains(fn ($permission) => $this->context->policy->has($permission)), 403);

        return response()->json($this->branding->template($type))->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request)
    {
        abort_unless($this->can('view'), 403);
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(PrintBranding::TYPES))]])['type'];
        $template = $this->branding->template($type);
        $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        $pdf->setPaper('A4');
        $header = $template['header'] ? '<img style="width:100%;height:auto" src="'.e($template['header']).'">' : '';
        $pdf->loadHtml('<html><meta charset="UTF-8"><body>'.$header.'<h1>'.e(PrintBranding::TYPES[$type]).'</h1><p>Template preview only. No school record is issued.</p><hr>'.$template['footer'].'</body></html>', 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="print-template-preview.pdf"']);
    }
}
