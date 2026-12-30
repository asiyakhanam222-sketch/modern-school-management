<?php

namespace App\Http\Controllers;

use App\Services\FrontCmsService as Cms;
use App\Services\LoginChallenge;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PublicSchoolWebsiteController extends Controller
{
    public function __construct(private Cms $cms) {}

    private function settings(): object
    {
        $settings = DB::table('front_cms_settings')->limit(2)->get();
        abort_unless($settings->count() === 1 && (bool) $settings->first()->is_active_front_cms, 404);

        return $settings->first();
    }

    private function published(string $kind): Builder
    {
        return $this->cms->contentQuery($kind)->where($this->cms->contentTable($kind).'.publish', '1')
            ->where(fn ($query) => $query->whereNull($this->cms->contentTable($kind).'.publish_date')->orWhere($this->cms->contentTable($kind).'.publish_date', '<=', today()->toDateString()));
    }

    private function selected(string $kind, string $slug): object
    {
        abort_unless(isset(Cms::CONTENT[$kind]), 404);

        return $this->published($kind)->where('slug', $slug)->firstOrFail();
    }

    private function assetUrl(string $kind, string $slug, string $ref): string
    {
        return '/api/public-school/asset?'.http_build_query(compact('kind', 'slug', 'ref'));
    }

    private function assetRecord(string $kind, string $slug, array $media): array
    {
        return [
            'name' => $media['name'],
            'image' => $media['is_image'],
            'url' => $media['video_url'] ?: $this->assetUrl($kind, $slug, $media['ref']),
        ];
    }

    private function content(string $kind, object $row): array
    {
        $record = $this->cms->contentRecord($kind, $row);
        $slug = $record['slug'];
        $embedded = array_column($record['embedded'], null, 'ref');
        $html = preg_replace_callback('/<(a|img)\\b[^>]*data-media-ref="([A-Za-z0-9_-]+)"[^>]*>/i', function ($match) use ($kind, $slug, $embedded) {
            $media = $embedded[$match[2]] ?? null;
            if (! $media || ($match[1] === 'img' && ! $media['is_image'])) {
                return $match[1] === 'img' ? '' : '<a>';
            }
            $url = htmlspecialchars($this->assetRecord($kind, $slug, $media)['url'], ENT_QUOTES, 'UTF-8');
            if ($match[1] === 'img') {
                return '<img loading="lazy" alt="'.htmlspecialchars($media['name'], ENT_QUOTES, 'UTF-8').'" src="'.$url.'">';
            }

            return '<a rel="noopener noreferrer" href="'.$url.'">';
        }, $record['description']);

        return [
            'kind' => $kind,
            'title' => $record['title'],
            'slug' => $slug,
            'description' => preg_replace('/\\[form-builder:[^\\]]+\\]/', '', $html),
            'form' => $kind === 'pages' ? $this->formType($row) : null,
            'meta_title' => $record['meta_title'],
            'meta_description' => $record['meta_description'],
            'sidebar' => $record['sidebar'],
            'category' => $record['category'],
            'feature' => $record['feature'] ? $this->assetRecord($kind, $slug, $record['feature']) : null,
            'images' => array_map(fn ($media) => $this->assetRecord($kind, $slug, $media), $record['images']),
            'date' => $record['date'],
            'event_start' => $record['event_start'],
            'event_end' => $record['event_end'],
            'event_venue' => $record['event_venue'],
        ];
    }

    private function bannerMedia()
    {
        return DB::table(Cms::PHOTOS.' as p')->join(Cms::PROGRAMS.' as b', 'b.id', '=', 'p.program_id')
            ->join(Cms::MEDIA.' as m', 'm.id', '=', 'p.media_gallery_id')->where('b.type', 'banner')
            ->orderBy('p.id')->get(['m.*'])->filter(fn ($media) => $this->cms->isImage($media))->unique('id');
    }

    private function menu(): array
    {
        $menu = DB::table(Cms::MENUS)->where('slug', 'main-menu')->first();
        if (! $menu) {
            return [];
        }
        $pages = $this->published('pages')->get(['id', 'slug', 'is_homepage'])->keyBy('id');
        $items = DB::table(Cms::ITEMS)->where('menu_id', $menu->id)->orderBy('weight')->orderBy('id')->get();
        $link = function ($item) use ($pages): ?array {
            $url = null;
            if ($item->ext_url && preg_match('#^https?://#i', (string) $item->ext_url_link) && filter_var($item->ext_url_link, FILTER_VALIDATE_URL)) {
                $url = $item->ext_url_link;
            } elseif (! $item->ext_url && ($page = $pages->get($item->page_id))) {
                $url = $page->is_homepage ? '/website' : '/website?page='.rawurlencode($page->slug);
            }
            if (! $url && ($item->ext_url || $item->page_id)) {
                return null;
            }

            return ['label' => (string) $item->menu, 'url' => $url, 'new_tab' => (bool) $item->open_new_tab];
        };
        $result = [];
        foreach ($items->filter(fn ($item) => ! $item->parent_id) as $item) {
            $parent = $link($item);
            if (! $parent) {
                continue;
            }
            $children = $items->where('parent_id', $item->id)->map($link)->filter(fn ($child) => $child && $child['url'])->values()->all();
            if ($parent['url'] || $children) {
                $result[] = $parent + ['children' => $children];
            }
        }

        return $result;
    }

    private function summary(string $kind, object $row): array
    {
        $feature = $this->cms->mediaByPath($row->feature_image);

        return [
            'kind' => $kind,
            'slug' => (string) $row->slug,
            'title' => (string) $row->title,
            'excerpt' => Str::limit(trim(strip_tags($this->cms->sanitize((string) $row->description))), 180),
            'feature' => $feature ? $this->assetRecord($kind, $row->slug, $this->cms->mediaRecord($feature)) : null,
            'date' => $row->date ?? $row->event_start ?? null,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $settings = $this->settings();
        $input = $request->validate(['page' => 'nullable|string|max:200', 'read' => 'nullable|string|max:255', 'kind' => 'nullable|in:events,gallery,news', 'p' => 'nullable|integer|min:1|max:10000']);
        abort_if(! empty($input['read']) && (empty($input['kind']) || ! empty($input['page'])), 404);
        $school = DB::table('sch_settings')->orderBy('id')->first(['name', 'address', 'email', 'phone', 'online_admission']);
        $home = $this->published('pages')->where('is_homepage', 1)->orderBy('id')->first();
        if (! $home) {
            $menuId = DB::table(Cms::MENUS)->where('slug', 'main-menu')->value('id');
            if ($menuId) {
                $home = $this->published('pages')->join(Cms::ITEMS.' as item', 'item.page_id', '=', Cms::PAGES.'.id')
                    ->where('item.menu_id', $menuId)->where(fn ($query) => $query->whereNull('item.parent_id')->orWhere('item.parent_id', 0))
                    ->where(fn ($query) => $query->whereNull('item.ext_url')->orWhere('item.ext_url', '0')->orWhere('item.ext_url', ''))
                    ->orderBy('item.weight')->orderBy('item.id')->first([Cms::PAGES.'.*']);
            }
        }
        $kind = 'pages';
        $row = $home;
        if (! empty($input['page'])) {
            $row = $this->selected('pages', $input['page']);
        } elseif (! empty($input['read'])) {
            $kind = $input['kind'];
            $row = $this->selected($kind, $input['read']);
        }
        $page = $row ? $this->content($kind, $row) : null;
        $isHome = empty($input['page']) && empty($input['read']);
        $category = match ($page['category'] ?? '') {
            'events' => 'events',
            'notice' => 'news',
            'gallery' => 'gallery',
            default => null,
        };
        $list = null;
        if ($category) {
            $query = $this->published($category)->orderByDesc('created_at')->orderByDesc('id');
            if ($category === 'events') {
                $query->whereDate('event_start', '<=', today())->whereDate('event_end', '>=', today());
            }
            $list = $this->cms->page($query, (int) ($input['p'] ?? 1), fn ($item) => $this->summary($category, $item), 12);
        }
        $social = [];
        foreach (['whatsapp_url' => 'WhatsApp', 'fb_url' => 'Facebook', 'twitter_url' => 'X', 'youtube_url' => 'YouTube', 'linkedin_url' => 'LinkedIn', 'instagram_url' => 'Instagram', 'pinterest_url' => 'Pinterest'] as $field => $label) {
            $url = (string) $settings->{$field};
            if (preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
                $social[] = compact('label', 'url');
            }
        }
        $sidebarOptions = json_decode($settings->sidebar_options ?? '[]', true);
        $showSidebar = $isHome ? (bool) $settings->is_active_sidebar : (bool) ($page['sidebar'] ?? false);
        $news = $showSidebar && is_array($sidebarOptions) && in_array('news', $sidebarOptions, true)
            ? $this->published('news')->orderByDesc('date')->limit(5)->get()->map(fn ($item) => $this->summary('news', $item))->all() : [];

        return response()->json([
            'school' => ['name' => (string) ($school?->name ?: 'School website'), 'address' => (string) $school?->address, 'email' => (string) $school?->email, 'phone' => (string) $school?->phone, 'admission' => (bool) $school?->online_admission],
            'theme' => (string) $settings->theme,
            'logo' => Cms::brandingImage($settings->logo),
            'favicon' => Cms::brandingImage($settings->fav_icon),
            'rtl' => (bool) $settings->is_active_rtl,
            'footer' => (string) $settings->footer_text,
            'cookie_notice' => (string) $settings->cookie_consent,
            'social' => $social,
            'menu' => $this->menu(),
            'page' => $page,
            'is_home' => $isHome,
            'banners' => $isHome ? $this->bannerMedia()->map(fn ($media) => $this->assetRecord('banner', 'home', $this->cms->mediaRecord($media)))->values()->all() : [],
            'news' => $news,
            'list' => $list,
        ]);
    }

    private function formType(object $page): ?string
    {
        if (! preg_match('/\[form-builder:(contact_us|complain)\]/', (string) $page->description, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function publicForm(Request $request): array
    {
        $this->settings();
        $input = $request->validate(['slug' => 'required|string|max:200', 'form' => 'required|in:contact_us,complain']);
        $page = $this->selected('pages', $input['slug']);
        abort_unless($this->formType($page) === $input['form'], 404);

        return $input;
    }

    public function formChallenge(Request $request, LoginChallenge $challenge): JsonResponse
    {
        $input = $this->publicForm($request);
        $nonce = bin2hex(random_bytes(24));
        $request->session()->put('public-school-form.'.$input['form'], ['nonce' => $nonce, 'slug' => $input['slug'], 'expires' => now()->addMinutes(20)->timestamp]);

        return response()->json(['nonce' => $nonce, 'captcha' => $challenge->issue($request, $input['form'])['image']]);
    }

    public function submitForm(Request $request, LoginChallenge $challenge): JsonResponse
    {
        $input = $this->publicForm($request);
        $type = $input['form'];
        $validated = $request->validate([
            'nonce' => 'required|string|size:48',
            'name' => 'required|string|max:100|regex:/\A(?=.*\p{L})[\p{L}\p{M} .\x{27}\x{2019}\x{2D}]+\z/u',
            'email' => 'required|email:rfc|max:100',
            'subject' => $type === 'contact_us' ? 'required|string|max:255' : 'nullable',
            'contact_no' => $type === 'complain' ? 'required|string|digits:10' : 'nullable',
            'description' => 'nullable|string|max:4000',
            'confirmed' => 'accepted',
        ]);
        $state = $request->session()->get('public-school-form.'.$type);
        abort_unless($state && $state['expires'] >= now()->timestamp && $state['slug'] === $input['slug'] && hash_equals($state['nonce'], $validated['nonce']), 409, 'This form expired or was already submitted. Reload and try again.');
        $challenge->verify($request, $type);
        $description = strip_tags($validated['description'] ?? '');
        $name = strip_tags($validated['name']);
        DB::transaction(function () use ($validated, $type, $description, $name) {
            $this->settings();
            if ($type === 'contact_us') {
                DB::table('visitors_book')->insert([
                    'source' => 'Online', 'name' => $name, 'email' => $validated['email'],
                    'purpose' => strip_tags($validated['subject']), 'date' => today()->toDateString(),
                    'note' => $description.' (Sent from online front site)', 'contact' => '',
                    'id_proof' => '', 'no_of_people' => 0, 'in_time' => '', 'out_time' => '',
                    'image' => '', 'meeting_with' => '',
                ]);
            } else {
                DB::table('complaint')->insert([
                    'complaint_type' => 'General', 'source' => 'Online', 'name' => $name,
                    'email' => $validated['email'], 'contact' => strip_tags($validated['contact_no']),
                    'date' => today()->toDateString(), 'description' => $description,
                    'action_taken' => '', 'assigned' => '', 'note' => '', 'image' => '',
                ]);
            }
        });
        $request->session()->forget('public-school-form.'.$type);

        return response()->json(['message' => $type === 'complain' ? 'Your complaint has been recorded.' : 'Your enquiry has been recorded.']);
    }

    public function asset(Request $request)
    {
        $this->settings();
        $input = $request->validate(['kind' => 'required|in:banner,pages,events,gallery,news', 'slug' => 'required|string|max:255', 'ref' => 'required|string|max:250']);
        $ref = $input['ref'];
        if ($input['kind'] === 'banner') {
            $media = $this->bannerMedia()->first(fn ($media) => $this->cms->ref('media', $media->id) === $ref);
        } else {
            $row = $this->selected($input['kind'], $input['slug']);
            $record = $this->cms->contentRecord($input['kind'], $row);
            $allowed = collect(array_merge($record['images'], $record['embedded'], $record['feature'] ? [$record['feature']] : []));
            abort_unless($allowed->contains('ref', $ref), 404);
            try {
                $media = $this->cms->media($ref);
            } catch (HttpException|RecordNotFoundException) {
                abort(404);
            }
        }
        abort_unless($media, 404);
        $path = $this->cms->assetPath($media);
        abort_unless($path, 404);
        $mime = mime_content_type($path);
        $inline = $this->cms->isImage($media) && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'], true);
        $headers = ['Content-Type' => $inline ? $mime : 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

        return $inline ? response()->file($path, $headers) : response()->download($path, basename($path), $headers);
    }
}
