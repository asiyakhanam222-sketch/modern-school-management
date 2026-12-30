<?php

namespace App\Services;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FrontCmsService
{
    public const CONTENT = [
        'events' => ['event', 'events'],
        'gallery' => ['gallery', 'gallery'],
        'news' => ['notice', 'notice'],
        'pages' => ['pages', 'page'],
    ];

    public const MEDIA = 'front_cms_media_gallery';

    public const PROGRAMS = 'front_cms_programs';

    public const PAGES = 'front_cms_pages';

    public const PHOTOS = 'front_cms_program_photos';

    public const MENUS = 'front_cms_menus';

    public const ITEMS = 'front_cms_menu_items';

    public const CATEGORIES = ['standard', 'events', 'notice', 'gallery'];

    public function __construct(public AcademicContext $context, private AcademicReference $refs) {}

    public function can(string $permission): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has($permission);
    }

    public function authorize(string $permission, string $action = 'view'): void
    {
        abort_unless($this->can($permission.'.view') && $this->can($permission.'.'.$action), 403);
    }

    public function actions(string $permission): array
    {
        return array_values(array_filter(['add', 'edit', 'delete'], fn ($action) => $this->can($permission.'.'.$action)));
    }

    public function mediaAccess(): void
    {
        abort_unless(collect(['event', 'gallery', 'notice', 'pages', 'media_manager', 'banner_images'])->contains(fn ($p) => $this->can($p.'.view')), 403);
    }

    public function ref(string $kind, int $id): string
    {
        return $this->refs->make('cms-'.$kind, $id);
    }

    public function id(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('cms-'.$kind, $ref);
    }

    public function permission(string $kind): string
    {
        abort_unless(isset(self::CONTENT[$kind]), 404);

        return self::CONTENT[$kind][0];
    }

    public function contentTable(string $kind): string
    {
        $this->permission($kind);

        return $kind === 'pages' ? self::PAGES : self::PROGRAMS;
    }

    public function contentQuery(string $kind): Builder
    {
        $table = $this->contentTable($kind);
        $query = DB::table($table);
        if ($kind !== 'pages') {
            $query->where('type', self::CONTENT[$kind][1]);
        }

        return $query;
    }

    public function findContent(string $kind, mixed $ref): object
    {
        return $this->contentQuery($kind)->where('id', $this->id($kind, $ref))->firstOrFail();
    }

    public function uniqueSlug(string $table, string $title, ?int $exclude = null): string
    {
        $base = Str::limit(Str::slug($title), 150, '') ?: 'content';
        $slug = $base;
        $counter = 1;
        while (DB::table($table)->where('slug', $slug)->when($exclude, fn ($q) => $q->where('id', '!=', $exclude))->exists()) {
            $slug = $base.'-'.++$counter;
        }

        return $slug;
    }

    public function media(mixed $ref): object
    {
        return DB::table(self::MEDIA)->where('id', $this->id('media', $ref))->firstOrFail();
    }

    public function image(mixed $ref): object
    {
        $media = $this->media($ref);
        abort_unless($this->isImage($media), 422, 'Choose an image file.');

        return $media;
    }

    public function isImage(object $media): bool
    {
        return in_array($media->file_type, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'], true);
    }

    public function mediaPath(object $media): string
    {
        return (string) $media->dir_path.(string) $media->img_name;
    }

    public function mediaRecord(object $media): array
    {
        return [
            'ref' => $this->ref('media', $media->id),
            'name' => (string) ($media->image ?: $media->vid_title ?: $media->img_name),
            'type' => (string) $media->file_type,
            'size' => (int) $media->file_size,
            'video_url' => $this->videoUrl((string) $media->vid_url),
            'is_image' => $this->isImage($media),
            'created_at' => $media->created_at,
        ];
    }

    public function videoUrl(string $input): ?string
    {
        $url = parse_url(trim($input));
        if (! is_array($url) || ! in_array($url['scheme'] ?? '', ['https', 'http'], true)) {
            return null;
        }
        $host = strtolower($url['host'] ?? '');
        $path = trim($url['path'] ?? '', '/');
        $video = '';
        if ($host === 'youtu.be') {
            $video = $path;
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'www.youtube-nocookie.com'], true)) {
            parse_str($url['query'] ?? '', $query);
            $video = $path === 'watch' ? ($query['v'] ?? '') : (preg_match('#^(?:embed|shorts)/([A-Za-z0-9_-]+)$#D', $path, $m) ? $m[1] : '');
        }

        return is_string($video) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $video)
            ? 'https://www.youtube.com/watch?v='.$video : null;
    }

    public function mediaByPath(?string $path, bool $imagesOnly = true): ?object
    {
        if (! $path) {
            return null;
        }
        $filename = basename(str_replace('\\', '/', (string) (parse_url($path, PHP_URL_PATH) ?: $path)));
        $row = DB::table(self::MEDIA)->where('img_name', $filename)->first();

        return $row && (! $imagesOnly || $this->isImage($row)) ? $row : null;
    }

    public function contentRecord(string $kind, object $row): array
    {
        $feature = $this->mediaByPath($row->feature_image);
        $images = $kind === 'pages' ? [] : DB::table(self::PHOTOS.' as p')
            ->join(self::MEDIA.' as m', 'm.id', '=', 'p.media_gallery_id')
            ->where('p.program_id', $row->id)->orderBy('p.id')->get(['m.*'])
            ->map(fn ($m) => $this->mediaRecord($m))->all();

        $description = $this->sanitize((string) $row->description);
        $embedded = [];
        preg_match_all('/data-media-ref="([A-Za-z0-9_-]+)"/', $description, $matches);
        foreach (array_unique($matches[1] ?? []) as $ref) {
            try {
                $embedded[] = $this->mediaRecord($this->media($ref));
            } catch (HttpException|RecordNotFoundException) {
                // Keep text when historical media is unavailable.
            }
        }

        return [
            'ref' => $this->ref($kind, $row->id),
            'title' => (string) $row->title,
            'slug' => (string) $row->slug,
            'url' => (string) $row->url,
            'description' => $description,
            'embedded' => $embedded,
            'meta_title' => (string) $row->meta_title,
            'meta_keyword' => (string) $row->meta_keyword,
            'meta_description' => (string) $row->meta_description,
            'sidebar' => (bool) $row->sidebar,
            'feature' => $feature ? $this->mediaRecord($feature) : null,
            'feature_missing' => ! $feature && ! empty($row->feature_image),
            'images' => $images,
            'category' => $kind === 'pages' ? (DB::table('front_cms_page_contents')->where('page_id', $row->id)->value('content_type') ?: 'standard') : null,
            'event_start' => $row->event_start ?? null,
            'event_end' => $row->event_end ?? null,
            'event_venue' => $row->event_venue ?? null,
            'date' => $row->date ?? null,
            'protected' => $kind === 'pages' && ($row->page_type === 'system' || (bool) $row->is_homepage),
            'publish' => (bool) $row->publish,
            'created_at' => $row->created_at,
        ];
    }

    // Strict allowlist: scripts, active elements, remote images, CSS and event attributes are not persisted.
    // Rich text keeps common formatting, links and explicitly selected local media references.
    public function sanitize(string $html): string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $body = $doc->getElementsByTagName('body')->item(0);
            if (! $body) {
                return '';
            }
            $allowed = ['p', 'div', 'span', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'hr', 'a', 'img', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'pre', 'code', 'sub', 'sup', 'figure', 'figcaption'];
            $blocked = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'video', 'audio', 'link', 'meta', 'base'];
            $walk = function (\DOMNode $node) use (&$walk, $allowed, $blocked): void {
                foreach (iterator_to_array($node->childNodes) as $child) {
                    if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                        $node->removeChild($child);

                        continue;
                    }
                    if (! $child instanceof \DOMElement) {
                        continue;
                    }
                    $tag = strtolower($child->tagName);
                    if (in_array($tag, $blocked, true)) {
                        $node->removeChild($child);

                        continue;
                    }
                    $walk($child);
                    if (! in_array($tag, $allowed, true)) {
                        while ($child->firstChild) {
                            $node->insertBefore($child->firstChild, $child);
                        }
                        $node->removeChild($child);

                        continue;
                    }
                    if (in_array($tag, ['a', 'img'], true) && ! $child->hasAttribute('data-media-ref')) {
                        $path = $child->getAttribute($tag === 'img' ? 'src' : 'href');
                        if (str_contains($path, 'uploads/gallery/') || str_contains($path, 'front-cms/media/')) {
                            $media = $this->mediaByPath($path, $tag === 'img');
                            if ($media) {
                                $child->setAttribute('data-media-ref', $this->ref('media', $media->id));
                            }
                        }
                    }
                    foreach (iterator_to_array($child->attributes) as $attribute) {
                        $key = strtolower($attribute->name);
                        $value = trim($attribute->value);
                        $ok = $tag === 'a' && $key === 'href' && preg_match('#^https?://#i', $value) && filter_var($value, FILTER_VALIDATE_URL);
                        $ok = $ok || ($tag === 'img' && $key === 'alt');
                        $ok = $ok || (in_array($tag, ['img', 'a'], true) && $key === 'data-media-ref' && preg_match('/^[A-Za-z0-9_-]{20,250}$/D', $value));
                        $ok = $ok || (in_array($tag, ['td', 'th'], true) && in_array($key, ['rowspan', 'colspan'], true) && ctype_digit($value) && (int) $value <= 20);
                        if (! $ok) {
                            $child->removeAttributeNode($attribute);
                        }
                    }
                    if ($tag === 'a') {
                        $child->setAttribute('rel', 'noopener noreferrer');
                    }
                }
            };
            $walk($body);
            $result = '';
            foreach ($body->childNodes as $node) {
                $result .= $doc->saveHTML($node);
            }

            return trim($result);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function page(Builder $query, int $requested, callable $map, int $size = 24): array
    {
        $total = (clone $query)->count();
        $last = max(1, (int) ceil($total / $size));
        $page = min($last, $requested);

        return ['rows' => $query->forPage($page, $size)->get()->map($map)->all(), 'total' => $total, 'page' => $page, 'last_page' => $last];
    }

    public function validateUpload(UploadedFile $file): string
    {
        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower($file->getClientOriginalExtension());
        $permitted = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z', 'bz', 'bz2', 'mp4', 'mpeg', 'mpg', 'webm', 'ogg', 'wmv', '3gp', 'avi', 'asf', 'f4v', 'mov', 'mp3', 'wav'];
        $validMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'application/pdf', 'text/plain', 'text/csv', 'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/x-zip', 'application/x-rar', 'application/vnd.rar', 'application/x-7z-compressed', 'application/x-bzip', 'application/x-bzip2', 'video/mp4', 'video/mpeg', 'video/webm', 'video/ogg', 'video/x-ms-wmv', 'video/3gpp', 'video/x-msvideo', 'video/x-ms-asf', 'video/x-f4v', 'video/quicktime', 'audio/mpeg', 'audio/wav', 'audio/x-wav'];
        $settings = DB::table('filetypes')->first();
        $limit = min(50 * 1024 * 1024, (int) (($settings->file_size ?? 0) ?: 20 * 1024 * 1024));
        $allowedExtensions = array_filter(array_map(fn ($x) => ltrim(strtolower(trim($x)), '.'), explode(',', ($settings->file_extension ?? '').','.($settings->image_extension ?? ''))));
        $allowedMimes = array_filter(array_map(fn ($x) => strtolower(trim($x)), explode(',', ($settings->file_mime ?? '').','.($settings->image_mime ?? ''))));
        if (! $file->isValid() || ! in_array($ext, $permitted, true) || ! in_array($mime, $validMimes, true)
            || ($allowedExtensions && ! in_array($ext, $allowedExtensions, true))
            || ($allowedMimes && ! in_array($mime, $allowedMimes, true)) || $file->getSize() > $limit
            || (str_starts_with($mime, 'image/') && ! @getimagesize($file->getPathname()))) {
            throw ValidationException::withMessages(['files' => 'Unsupported file type or size. Check school file-type settings.']);
        }

        return $mime;
    }

    public static function brandingImage(?string $path): ?string
    {
        $path = ltrim((string) $path, './');
        if (! preg_match('#^(front-cms/branding|uploads/school_content/logo)/([A-Za-z0-9._ -]+)$#D', $path, $parts)
            || in_array($parts[2], ['.', '..'], true)) {
            return null;
        }
        $roots = $parts[1] === 'front-cms/branding'
            ? [Storage::disk('local')->path($parts[1])]
            : [base_path('../smart_school_src/'.$parts[1]), base_path('../../smart_school_src/smart_school_src/'.$parts[1])];
        foreach ($roots as $root) {
            $base = realpath($root);
            $file = $base ? realpath($base.DIRECTORY_SEPARATOR.$parts[2]) : false;
            if (! $file || dirname($file) !== $base || ! is_file($file) || filesize($file) > 204800) {
                continue;
            }
            $info = @getimagesize($file);
            if ($info && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/x-icon', 'image/vnd.microsoft.icon'], true)) {
                return 'data:'.$info['mime'].';base64,'.base64_encode(file_get_contents($file));
            }
        }

        return null;
    }

    public function assetPath(object $media): ?string
    {
        $name = (string) $media->img_name;
        if (! preg_match('/^[A-Za-z0-9._ -]+$/D', $name) || in_array($name, ['.', '..'], true)) {
            return null;
        }
        $path = 'front-cms/media/'.$name;
        if ($media->dir_path === 'front-cms/media/' && Storage::disk('local')->exists($path)) {
            $base = realpath(Storage::disk('local')->path('front-cms/media'));
            $file = realpath(Storage::disk('local')->path($path));

            return $file && dirname($file) === $base && is_file($file) ? $file : null;
        }
        $directory = match (trim((string) $media->dir_path, '/')) {
            'uploads/gallery/media' => 'uploads/gallery/media',
            'uploads/gallery/youtube_video' => 'uploads/gallery/youtube_video',
            default => null,
        };
        if (! $directory) {
            return null;
        }
        $base = realpath(base_path('../../smart_school_src/smart_school_src/'.$directory)) ?: realpath(base_path('../smart_school_src/'.$directory));
        $file = $base ? realpath($base.DIRECTORY_SEPARATOR.$name) : false;

        return $file && dirname($file) === $base && is_file($file) ? $file : null;
    }
}
