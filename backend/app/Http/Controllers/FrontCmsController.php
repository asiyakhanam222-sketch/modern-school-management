<?php

namespace App\Http\Controllers;

use App\Services\FrontCmsService as Cms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FrontCmsController extends Controller
{
    public function __construct(private Cms $cms) {}

    public function contents(Request $request, string $kind): JsonResponse
    {
        $permission = $this->cms->permission($kind);
        $this->cms->authorize($permission);
        $input = $request->validate(['q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000']);
        $query = $this->cms->contentQuery($kind);
        if (! empty($input['q'])) {
            $query->where('title', 'like', '%'.$input['q'].'%');
        }

        return response()->json($this->cms->page($query->orderByDesc('id'), (int) ($input['page'] ?? 1), fn ($row) => $this->cms->contentRecord($kind, $row))
            + ['actions' => $this->cms->actions($permission)]);
    }

    public function saveContent(Request $request, string $kind): JsonResponse
    {
        $permission = $this->cms->permission($kind);
        $this->cms->authorize($permission, $request->filled('ref') ? 'edit' : 'add');
        $input = $request->validate([
            'confirmed' => 'accepted',
            'title' => 'required|string|max:200',
            'description' => 'required|string|max:60000',
            'meta_title' => 'nullable|string|max:250',
            'meta_keyword' => 'nullable|string|max:2000',
            'meta_description' => 'nullable|string|max:4000',
            'sidebar' => 'required|boolean',
            'publish' => 'sometimes|boolean',
            'feature_ref' => 'nullable|string|max:250',
            'remove_feature' => 'nullable|boolean',
            'category' => $kind === 'pages' ? 'required|in:standard,events,notice,gallery' : 'nullable',
            'event_start' => $kind === 'events' ? 'required|date_format:Y-m-d' : 'nullable',
            'event_end' => $kind === 'events' ? 'required|date_format:Y-m-d|after_or_equal:event_start' : 'nullable',
            'event_venue' => 'nullable|string|max:1000',
            'date' => $kind === 'news' ? 'required|date_format:Y-m-d' : 'nullable',
            'media_refs' => 'nullable|array|max:100',
            'media_refs.*' => 'distinct|required|string|max:250',
        ]);

        $old = $request->filled('ref') ? $this->cms->findContent($kind, $request->query('ref')) : null;
        $description = $this->cms->sanitize($input['description']);
        if (! trim(strip_tags($description)) && ! str_contains($description, '<img')) {
            throw ValidationException::withMessages(['description' => 'Enter a description.']);
        }
        $data = [
            'title' => $input['title'],
            'description' => $description,
            'meta_title' => $input['meta_title'] ?? '',
            'meta_keyword' => $input['meta_keyword'] ?? '',
            'meta_description' => $input['meta_description'] ?? '',
            'sidebar' => (int) $input['sidebar'],
        ];
        if (array_key_exists('publish', $input)) {
            $data['publish'] = (int) $input['publish'];
            $data['publish_date'] = $input['publish'] ? ($old?->publish_date ?: today()->toDateString()) : null;
        }
        if (! empty($input['feature_ref'])) {
            $data['feature_image'] = $this->cms->mediaPath($this->cms->image($input['feature_ref']));
        } elseif (! $old || ! empty($input['remove_feature'])) {
            $data['feature_image'] = '';
        }
        if ($kind === 'events') {
            $data += ['event_start' => $input['event_start'], 'event_end' => $input['event_end'], 'event_venue' => $input['event_venue'] ?? ''];
        } elseif ($kind === 'news') {
            $data['date'] = $input['date'];
        }
        $mediaIds = [];
        if (in_array($kind, ['events', 'gallery'], true) && array_key_exists('media_refs', $input)) {
            $mediaIds = array_map(fn ($ref) => $this->cms->image($ref)->id, $input['media_refs'] ?? []);
        }
        $id = DB::transaction(function () use ($kind, $input, $old, $data, $mediaIds) {
            $this->cms->context->lock();
            $table = $this->cms->contentTable($kind);
            $data['slug'] = $this->cms->uniqueSlug($table, $data['title'], $old?->id);
            $data['url'] = ($kind === 'pages' ? 'page/' : 'read/').$data['slug'];
            if ($old && $kind === 'pages' && ($old->page_type === 'system' || $old->is_homepage)) {
                $data['slug'] = $old->slug;
                $data['url'] = $old->url;
            }
            if ($old) {
                $id = $old->id;
                DB::table($table)->where('id', $id)->update($data);
            } else {
                $data['type'] = Cms::CONTENT[$kind][1];
                $data['is_active'] = 'no';
                $data['publish'] ??= 0;
                if ($kind === 'pages') {
                    $data['page_type'] = 'manual';
                    $data['is_homepage'] = 0;
                }
                $id = DB::table($table)->insertGetId($data);
            }
            if ($kind === 'pages') {
                DB::table('front_cms_page_contents')->where('page_id', $id)->delete();
                if ($input['category'] !== 'standard') {
                    DB::table('front_cms_page_contents')->insert(['page_id' => $id, 'content_type' => $input['category']]);
                }
            } elseif (in_array($kind, ['events', 'gallery'], true) && array_key_exists('media_refs', $input)) {
                DB::table(Cms::PHOTOS)->where('program_id', $id)->delete();
                foreach ($mediaIds as $mediaId) {
                    DB::table(Cms::PHOTOS)->insert(['program_id' => $id, 'media_gallery_id' => $mediaId]);
                }
            }
            $this->cms->context->audit($old ? 'update' : 'create', 'Front CMS '.$kind, $id);

            return $id;
        });

        return response()->json(['message' => 'Content saved successfully.', 'ref' => $this->cms->ref($kind, $id)]);
    }

    public function deleteContent(Request $request, string $kind): JsonResponse
    {
        $this->cms->authorize($this->cms->permission($kind), 'delete');
        $request->validate(['confirmed' => 'accepted']);
        $row = $this->cms->findContent($kind, $request->query('ref'));
        DB::transaction(function () use ($kind, $row) {
            $this->cms->context->lock();
            if ($kind === 'pages') {
                abort_if($row->page_type === 'system' || (bool) $row->is_homepage, 422, 'System and home pages cannot be deleted.');
                abort_if(DB::table(Cms::ITEMS)->where('page_id', $row->id)->exists(), 422, 'Remove this page from its menus first.');
                DB::table('front_cms_page_contents')->where('page_id', $row->id)->delete();
            } else {
                DB::table(Cms::PHOTOS)->where('program_id', $row->id)->delete();
            }
            $this->cms->contentQuery($kind)->where('id', $row->id)->delete();
            $this->cms->context->audit('delete', 'Front CMS '.$kind, $row->id);
        });

        return response()->json(['message' => 'Content deleted.']);
    }

    public function media(Request $request): JsonResponse
    {
        if ($request->boolean('picker')) {
            $this->cms->mediaAccess();
        } else {
            $this->cms->authorize('media_manager');
        }
        $input = $request->validate(['q' => 'nullable|string|max:150', 'type' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:10000']);
        $query = DB::table(Cms::MEDIA);
        if (! empty($input['q'])) {
            $query->where(fn ($q) => $q->where('img_name', 'like', '%'.$input['q'].'%')->orWhere('image', 'like', '%'.$input['q'].'%')->orWhere('vid_title', 'like', '%'.$input['q'].'%'));
        }
        if (! empty($input['type'])) {
            $query->where('file_type', 'like', $input['type'].'%');
        }

        return response()->json($this->cms->page($query->orderByDesc('id'), (int) ($input['page'] ?? 1), fn ($row) => $this->cms->mediaRecord($row))
            + ['actions' => $this->cms->can('media_manager.view') ? $this->cms->actions('media_manager') : []]);
    }

    public function upload(Request $request): JsonResponse
    {
        $this->cms->authorize('media_manager', 'add');
        $request->validate(['confirmed' => 'accepted', 'files' => 'required|array|min:1|max:15', 'files.*' => 'required|file|max:51200']);
        $files = $request->file('files');
        $mimes = array_map(fn ($file) => $this->cms->validateUpload($file), $files);
        $paths = [];
        try {
            $refs = DB::transaction(function () use ($files, $mimes, &$paths) {
                $this->cms->context->lock();
                $refs = [];
                foreach ($files as $i => $file) {
                    $filename = Str::uuid().'.'.strtolower($file->getClientOriginalExtension());
                    $path = $file->storeAs('front-cms/media', $filename, 'local');
                    abort_unless($path, 500, 'Upload could not be saved.');
                    $paths[] = $path;
                    $id = DB::table(Cms::MEDIA)->insertGetId([
                        'image' => Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 250, ''),
                        'img_name' => $filename, 'dir_path' => 'front-cms/media/',
                        'thumb_name' => '', 'thumb_path' => '',
                        'file_type' => $mimes[$i], 'file_size' => (string) $file->getSize(), 'vid_url' => '', 'vid_title' => '',
                    ]);
                    $this->cms->context->audit('create', 'Front CMS media', $id);
                    $refs[] = $this->cms->ref('media', $id);
                }

                return $refs;
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($paths);
            throw $error;
        }

        return response()->json(['refs' => $refs, 'message' => count($refs).' file(s) uploaded.']);
    }

    public function addVideo(Request $request): JsonResponse
    {
        $this->cms->authorize('media_manager', 'add');
        $input = $request->validate(['confirmed' => 'accepted', 'video_url' => 'required|string|max:1000', 'title' => 'nullable|string|max:250']);
        $url = $this->cms->videoUrl($input['video_url']);
        abort_unless($url, 422, 'Enter a valid YouTube video URL.');
        $id = DB::transaction(function () use ($input, $url) {
            $this->cms->context->lock();
            $id = DB::table(Cms::MEDIA)->insertGetId([
                'image' => '', 'img_name' => '', 'dir_path' => '', 'thumb_name' => '', 'thumb_path' => '',
                'file_type' => 'video', 'file_size' => '0', 'vid_url' => $url, 'vid_title' => $input['title'] ?? 'YouTube video',
            ]);
            $this->cms->context->audit('create', 'Front CMS video', $id);

            return $id;
        });

        return response()->json(['message' => 'Video added.', 'ref' => $this->cms->ref('media', $id)]);
    }

    public function file(Request $request)
    {
        $this->cms->mediaAccess();
        $row = $this->cms->media($request->query('ref'));
        $path = $this->cms->assetPath($row);
        abort_unless($path, 404);
        $type = mime_content_type($path);
        $inline = $this->cms->isImage($row) && in_array($type, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'], true);
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) ($row->image ?: $row->img_name))) ?: 'media';
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Content-Type' => $inline ? $type : 'application/octet-stream'];
        if ($inline && ! $request->boolean('download')) {
            return response()->file($path, $headers);
        }

        return response()->download($path, $name, $headers);
    }

    public function deleteMedia(Request $request): JsonResponse
    {
        $this->cms->authorize('media_manager', 'delete');
        $request->validate(['confirmed' => 'accepted']);
        $row = $this->cms->media($request->query('ref'));
        DB::transaction(function () use ($row) {
            $this->cms->context->lock();
            $linked = DB::table(Cms::PHOTOS)->where('media_gallery_id', $row->id)->exists();
            foreach ([Cms::PROGRAMS, Cms::PAGES] as $table) {
                $linked = $linked || DB::table($table)->where('description', 'like', '%'.$this->cms->ref('media', $row->id).'%')
                    ->when($row->img_name, fn ($q) => $q->orWhere('feature_image', 'like', '%'.$row->img_name)->orWhere('description', 'like', '%'.$row->img_name.'%'))
                    ->when($row->vid_url, fn ($q) => $q->orWhere('description', 'like', '%'.$row->vid_url.'%'))->exists();
            }
            abort_if($linked, 422, 'This file is used by content or a banner. Remove those links first.');
            DB::table(Cms::MEDIA)->where('id', $row->id)->delete();
            $this->cms->context->audit('delete', 'Front CMS media', $row->id);
        });
        if ($row->dir_path === 'front-cms/media/' && preg_match('/^[A-Za-z0-9._-]+$/D', (string) $row->img_name)) {
            Storage::disk('local')->delete('front-cms/media/'.$row->img_name);
        }

        return response()->json(['message' => 'Media removed.']);
    }

    public function banners(): JsonResponse
    {
        $this->cms->authorize('banner_images');
        $rows = DB::table(Cms::PHOTOS.' as p')->join(Cms::PROGRAMS.' as b', 'b.id', '=', 'p.program_id')
            ->join(Cms::MEDIA.' as m', 'm.id', '=', 'p.media_gallery_id')->where('b.type', 'banner')
            ->orderBy('p.id')->get(['m.*'])->map(fn ($row) => $this->cms->mediaRecord($row))->all();

        return response()->json(['rows' => $rows, 'total' => count($rows), 'actions' => $this->cms->actions('banner_images')]);
    }

    public function addBanner(Request $request): JsonResponse
    {
        $this->cms->authorize('banner_images', 'add');
        $input = $request->validate(['confirmed' => 'accepted', 'media_refs' => 'required|array|min:1|max:20', 'media_refs.*' => 'required|string|distinct']);
        DB::transaction(function () use ($input) {
            $this->cms->context->lock();
            $id = DB::table(Cms::PROGRAMS)->where('type', 'banner')->orderBy('id')->value('id');
            if (! $id) {
                $id = DB::table(Cms::PROGRAMS)->insertGetId([
                    'type' => 'banner', 'title' => 'Banner Images', 'slug' => 'banner-images',
                    'feature_image' => '', 'meta_title' => '', 'meta_description' => '', 'meta_keyword' => '',
                ]);
            }
            foreach ($input['media_refs'] as $ref) {
                $media = $this->cms->image($ref);
                DB::table(Cms::PHOTOS)->updateOrInsert(['program_id' => $id, 'media_gallery_id' => $media->id], []);
            }
            $this->cms->context->audit('update', 'Front CMS banner', $id);
        });

        return response()->json(['message' => 'Banner images added.']);
    }

    public function removeBanner(Request $request): JsonResponse
    {
        $this->cms->authorize('banner_images', 'delete');
        $request->validate(['confirmed' => 'accepted']);
        $row = $this->cms->image($request->query('ref'));
        DB::transaction(function () use ($row) {
            $this->cms->context->lock();
            $count = DB::table(Cms::PHOTOS)->whereIn('program_id', DB::table(Cms::PROGRAMS)->where('type', 'banner')->select('id'))->where('media_gallery_id', $row->id)->delete();
            abort_unless($count, 404);
            $this->cms->context->audit('delete', 'Front CMS banner image', $row->id);
        });

        return response()->json(['message' => 'Banner image removed from the banner.']);
    }
}
