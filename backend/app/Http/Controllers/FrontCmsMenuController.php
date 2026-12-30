<?php

namespace App\Http\Controllers;

use App\Services\FrontCmsService as Cms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FrontCmsMenuController extends Controller
{
    public function __construct(private Cms $cms) {}

    private function menu(mixed $ref): object
    {
        return DB::table(Cms::MENUS)->where('id', $this->cms->id('menu', $ref))->firstOrFail();
    }

    private function item(int $menu, mixed $ref): object
    {
        return DB::table(Cms::ITEMS)->where('menu_id', $menu)->where('id', $this->cms->id('item', $ref))->firstOrFail();
    }

    public function index(Request $request): JsonResponse
    {
        $this->cms->authorize('menus');
        $menus = DB::table(Cms::MENUS)->orderBy('id')->get();
        $active = $request->filled('menu') ? $this->menu($request->query('menu')) : ($menus->firstWhere('slug', 'main-menu') ?? $menus->first());
        $groups = $menus->map(fn ($row) => [
            'ref' => $this->cms->ref('menu', $row->id), 'name' => $row->menu,
            'description' => $row->description, 'protected' => $row->slug === 'main-menu' || $row->content_type === 'system',
        ])->all();
        $items = $active ? DB::table(Cms::ITEMS.' as i')->leftJoin(Cms::PAGES.' as p', 'p.id', '=', 'i.page_id')
            ->where('i.menu_id', $active->id)->orderBy('i.weight')->orderBy('i.id')->get(['i.*', 'p.title as page_title', 'p.url as page_url'])
            ->map(fn ($row) => [
                'ref' => $this->cms->ref('item', $row->id), 'name' => $row->menu,
                'parent_ref' => $row->parent_id ? $this->cms->ref('item', $row->parent_id) : null,
                'page_ref' => $row->page_id ? $this->cms->ref('pages', $row->page_id) : null,
                'external' => (bool) $row->ext_url, 'external_url' => $row->ext_url_link,
                'open_new_tab' => (bool) $row->open_new_tab,
                'page_title' => $row->page_title, 'page_url' => $row->page_url,
            ])->all() : [];
        $pages = DB::table(Cms::PAGES)->orderBy('title')->get(['id', 'title', 'slug'])->map(fn ($row) => ['ref' => $this->cms->ref('pages', $row->id), 'name' => $row->title])->all();

        return response()->json(['groups' => $groups, 'active' => $active ? $this->cms->ref('menu', $active->id) : null, 'rows' => $items,
            'pages' => $pages, 'actions' => $this->cms->actions('menus'), 'total' => count($items)]);
    }

    public function saveMenu(Request $request): JsonResponse
    {
        $this->cms->authorize('menus', $request->filled('ref') ? 'edit' : 'add');
        $input = $request->validate(['confirmed' => 'accepted', 'name' => 'required|string|max:100', 'description' => 'nullable|string|max:4000']);
        $old = $request->filled('ref') ? $this->menu($request->query('ref')) : null;
        $id = DB::transaction(function () use ($old, $input) {
            $this->cms->context->lock();
            abort_if(DB::table(Cms::MENUS)->where('menu', $input['name'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists(), 422, 'A menu with this name already exists.');
            $data = ['menu' => $input['name'], 'description' => $input['description'] ?? ''];
            if ($old) {
                DB::table(Cms::MENUS)->where('id', $old->id)->update($data);
                $id = $old->id;
            } else {
                $data += ['slug' => $this->cms->uniqueSlug(Cms::MENUS, $input['name']), 'ext_url' => '', 'ext_url_link' => '', 'content_type' => 'manual', 'publish' => 0];
                $id = DB::table(Cms::MENUS)->insertGetId($data);
            }
            $this->cms->context->audit($old ? 'update' : 'create', 'Front CMS menu', $id);

            return $id;
        });

        return response()->json(['message' => 'Menu saved.', 'ref' => $this->cms->ref('menu', $id)]);
    }

    public function deleteMenu(Request $request): JsonResponse
    {
        $this->cms->authorize('menus', 'delete');
        $request->validate(['confirmed' => 'accepted']);
        $row = $this->menu($request->query('ref'));
        DB::transaction(function () use ($row) {
            $this->cms->context->lock();
            abort_if($row->slug === 'main-menu' || $row->content_type === 'system', 422, 'System menus cannot be removed.');
            abort_if(DB::table(Cms::ITEMS)->where('menu_id', $row->id)->exists(), 422, 'Remove the menu items first.');
            DB::table(Cms::MENUS)->where('id', $row->id)->delete();
            $this->cms->context->audit('delete', 'Front CMS menu', $row->id);
        });

        return response()->json(['message' => 'Menu removed.']);
    }

    public function saveItem(Request $request): JsonResponse
    {
        $this->cms->authorize('menus', $request->filled('ref') ? 'edit' : 'add');
        $input = $request->validate(['confirmed' => 'accepted', 'menu_ref' => 'required|string', 'name' => 'required|string|max:100',
            'parent_ref' => 'nullable|string', 'page_ref' => 'nullable|string', 'external' => 'required|boolean',
            'external_url' => 'nullable|string|max:2000', 'open_new_tab' => 'required|boolean']);
        $menu = $this->menu($input['menu_ref']);
        $old = $request->filled('ref') ? $this->item($menu->id, $request->query('ref')) : null;
        $parent = ! empty($input['parent_ref']) ? $this->item($menu->id, $input['parent_ref']) : null;
        if ($parent) {
            abort_if($parent->parent_id || ($old && ($parent->id === $old->id || DB::table(Cms::ITEMS)->where('menu_id', $menu->id)->where('parent_id', $old->id)->exists())), 422, 'Choose a top-level parent; nested levels must not exceed two.');
        }
        $page = 0;
        $external = '';
        if ($input['external']) {
            $external = trim($input['external_url'] ?? '');
            if (! preg_match('#^https?://#i', $external) || ! filter_var($external, FILTER_VALIDATE_URL)) {
                throw ValidationException::withMessages(['external_url' => 'Enter a valid HTTP or HTTPS URL.']);
            }
        } elseif (! empty($input['page_ref'])) {
            $page = $this->cms->id('pages', $input['page_ref']);
            abort_unless(DB::table(Cms::PAGES)->where('id', $page)->exists(), 404);
        }
        $id = DB::transaction(function () use ($menu, $old, $parent, $input, $page, $external) {
            $this->cms->context->lock();
            $data = ['menu_id' => $menu->id, 'menu' => $input['name'], 'parent_id' => $parent?->id ?? 0,
                'page_id' => $page, 'ext_url' => (int) $input['external'], 'ext_url_link' => $external,
                'open_new_tab' => (int) $input['open_new_tab']];
            if ($old) {
                DB::table(Cms::ITEMS)->where('id', $old->id)->update($data);
                $id = $old->id;
            } else {
                $data += ['slug' => $this->cms->uniqueSlug(Cms::ITEMS, $input['name']),
                    'weight' => (int) DB::table(Cms::ITEMS)->where('menu_id', $menu->id)->max('weight') + 1];
                $id = DB::table(Cms::ITEMS)->insertGetId($data);
            }
            $this->cms->context->audit($old ? 'update' : 'create', 'Front CMS menu item', $id);

            return $id;
        });

        return response()->json(['message' => 'Menu item saved.', 'ref' => $this->cms->ref('item', $id)]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->cms->authorize('menus', 'edit');
        $input = $request->validate(['confirmed' => 'accepted', 'menu_ref' => 'required|string', 'rows' => 'required|array|max:300',
            'rows.*.ref' => 'required|string|distinct', 'rows.*.parent_ref' => 'nullable|string']);
        $menu = $this->menu($input['menu_ref']);
        DB::transaction(function () use ($menu, $input) {
            $this->cms->context->lock();
            $existing = DB::table(Cms::ITEMS)->where('menu_id', $menu->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $ids = [];
            $parents = [];
            foreach ($input['rows'] as $row) {
                $id = $this->cms->id('item', $row['ref']);
                $parent = ! empty($row['parent_ref']) ? $this->cms->id('item', $row['parent_ref']) : 0;
                abort_unless(in_array($id, $existing, true) && ($parent === 0 || in_array($parent, $existing, true)), 422, 'Invalid menu order.');
                $ids[] = $id;
                $parents[$id] = $parent;
            }
            abort_unless(count($ids) === count($existing) && count(array_unique($ids)) === count($existing), 422, 'Include every menu item.');
            foreach ($parents as $id => $parent) {
                abort_if($parent === $id || ($parent && ($parents[$parent] ?? -1) !== 0), 422, 'Invalid submenu hierarchy.');
            }
            foreach ($ids as $index => $id) {
                DB::table(Cms::ITEMS)->where('id', $id)->where('menu_id', $menu->id)->update(['weight' => $index + 1, 'parent_id' => $parents[$id]]);
            }
            $this->cms->context->audit('update', 'Front CMS menu order', $menu->id);
        });

        return response()->json(['message' => 'Menu order saved.']);
    }

    public function deleteItem(Request $request): JsonResponse
    {
        $this->cms->authorize('menus', 'delete');
        $request->validate(['confirmed' => 'accepted', 'menu_ref' => 'required|string']);
        $menu = $this->menu($request->input('menu_ref'));
        $item = $this->item($menu->id, $request->query('ref'));
        DB::transaction(function () use ($menu, $item) {
            $this->cms->context->lock();
            DB::table(Cms::ITEMS)->where('menu_id', $menu->id)->where('parent_id', $item->id)->update(['parent_id' => 0]);
            DB::table(Cms::ITEMS)->where('id', $item->id)->where('menu_id', $menu->id)->delete();
            $this->cms->context->audit('delete', 'Front CMS menu item', $item->id);
        });

        return response()->json(['message' => 'Menu item removed. Any children remain in the menu.']);
    }
}
