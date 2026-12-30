<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PrintBranding
{
    public const TYPES = [
        'student_receipt' => 'Fees Receipt',
        'staff_payslip' => 'Payslip',
        'online_admission_receipt' => 'Online Admission Receipt',
        'online_exam' => 'Online Exam',
        'general_purpose' => 'General Purpose',
        'email' => 'Email',
    ];

    public const MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];

    public function __construct(private FrontCmsService $html) {}

    public function safeFooter(?string $footer): string
    {
        return $this->html->sanitize($footer ?: '');
    }

    public function filePath(string $type, ?string $name): ?string
    {
        if (! isset(self::TYPES[$type]) || ! $name || ! preg_match('/^[A-Za-z0-9._ -]+$/D', $name) || in_array($name, ['.', '..'], true)) {
            return null;
        }

        $directory = 'print-header-footer/'.$type;
        $disk = Storage::disk('local');
        $local = $disk->path($directory.'/'.$name);
        $localRoot = realpath($disk->path($directory));
        if ($localRoot && ($file = realpath($local)) && dirname($file) === $localRoot && is_file($file)) {
            return $file;
        }

        foreach ([base_path('../smart_school_src'), base_path('../../smart_school_src/smart_school_src')] as $root) {
            $base = realpath($root.'/uploads/print_headerfooter/'.$type);
            $file = $base ? realpath($base.DIRECTORY_SEPARATOR.$name) : false;
            if ($file && dirname($file) === $base && is_file($file)) {
                return $file;
            }
        }

        return null;
    }

    public function imageData(string $type, ?string $name): ?string
    {
        $file = $this->filePath($type, $name);
        if (! $file || filesize($file) > 5 * 1024 * 1024) {
            return null;
        }
        $image = @getimagesize($file);
        if (! $image || ! in_array($image['mime'], self::MIME_TYPES, true) || $image[0] * $image[1] > 20000000) {
            return null;
        }

        return 'data:'.$image['mime'].';base64,'.base64_encode(file_get_contents($file));
    }

    public function template(string $type): array
    {
        $row = DB::table('print_headerfooter')->where('print_type', $type)->orderBy('id')->first();

        return [
            'header' => $this->imageData($type, $row?->header_image),
            'footer' => $this->safeFooter($row?->footer_content),
        ];
    }
}
