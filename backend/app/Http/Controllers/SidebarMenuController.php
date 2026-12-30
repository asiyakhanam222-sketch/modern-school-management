<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SidebarMenuController extends Controller
{
    private const GROUP = 'sidebar_menus';

    private const ITEM = 'sidebar_sub_menus';

    private const SETTINGS = 27;

    public function __construct(private AcademicContext $context) {}

    private function staff(): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff', 403);
    }

    private function authorizeSettings(): void
    {
        $this->staff();
        abort_unless($this->context->policy->has('sidebar_menu.view'), 403);
    }

    private function reference(): array
    {
        return json_decode(file_get_contents(database_path('seeders/sidebar-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function catalog(): array
    {
        $reference = $this->reference();
        $result = [];
        foreach ($reference as $table => $rows) {
            $current = DB::table($table)->whereIn('id', array_column($rows, 'id'))->get()->keyBy('id');
            $result[$table] = collect($rows)->map(function ($source) use ($current, $table) {
                $existing = $current->get($source['id']);
                $matching = ! $existing || ($existing->lang_key === $source['lang_key']
                    && ($table === self::GROUP || (int) $existing->sidebar_menu_id === $source['sidebar_menu_id']));
                $row = $matching && $existing ? (array) $existing : $source;

                return [
                    'id' => (int) $source['id'],
                    'label' => $row['menu'],
                    'original_label' => $source['menu'],
                    'label_override' => $row['menu'] !== $source['menu'] ? $row['menu'] : null,
                    'level' => (int) $row['level'],
                    'visible' => (bool) $row['is_active'] && ($table === self::ITEM || (bool) $row['sidebar_display']),
                    'original_active' => (bool) $source['is_active'],
                    'group_id' => $table === self::ITEM ? (int) $source['sidebar_menu_id'] : null,
                    'legacy_path' => $table === self::ITEM ? $source['url'] : null,
                    'lang_key' => $source['lang_key'],
                    'icon' => $table === self::GROUP ? $source['icon'] : null,
                    'conflict' => ! $matching,
                ];
            })->sortBy([['level', 'asc'], ['id', 'asc']])->values()->all();
        }

        return $result;
    }

    public function index(): JsonResponse
    {
        $this->authorizeSettings();
        $catalog = $this->catalog();
        $reference = $this->reference();

        return response()->json([
            'groups' => $catalog[self::GROUP],
            'items' => $catalog[self::ITEM],
            'unmapped_groups' => DB::table(self::GROUP)->whereNotIn('id', array_column($reference[self::GROUP], 'id'))->count(),
            'unmapped_items' => DB::table(self::ITEM)->whereNotIn('id', array_column($reference[self::ITEM], 'id'))->count(),
        ]);
    }

    public function navigation(): JsonResponse
    {
        $this->staff();
        $catalog = $this->catalog();
        $map = function ($row) {
            return [
                'id' => $row['id'], 'label' => $row['label_override'],
                'level' => $row['level'], 'visible' => $row['visible'],
            ];
        };

        return response()->json(['groups' => array_map($map, $catalog[self::GROUP]), 'items' => array_map($map, $catalog[self::ITEM])]);
    }

    private function sourceRow(array $reference, string $table, int $id): array
    {
        $source = collect($reference[$table])->firstWhere('id', $id);
        if (! $source) {
            throw ValidationException::withMessages(['id' => 'This menu is not a recognized legacy module.']);
        }
        $existing = DB::table($table)->where('id', $id)->lockForUpdate()->first();
        if ($existing && ($existing->lang_key !== $source['lang_key']
            || ($table === self::ITEM && (int) $existing->sidebar_menu_id !== $source['sidebar_menu_id']))) {
            abort(409, 'This imported menu conflicts with its original reference. No changes were made.');
        }

        return [$source, $existing];
    }

    private function writeRow(string $table, array $source, ?object $existing, array $changes): void
    {
        if ($table === self::ITEM && ! DB::table(self::GROUP)->where('id', $source['sidebar_menu_id'])->exists()) {
            [$parent, $parentExisting] = $this->sourceRow($this->reference(), self::GROUP, $source['sidebar_menu_id']);
            $this->writeRow(self::GROUP, $parent, $parentExisting, []);
        }
        if ($existing) {
            DB::table($table)->where('id', $source['id'])->update($changes + ['updated_at' => now()]);
        } else {
            DB::table($table)->insert(array_replace($source, $changes, ['created_at' => now(), 'updated_at' => now()]));
        }
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'kind' => 'required|in:group,item',
            'id' => 'required|integer|min:1',
            'label' => 'nullable|string|max:100',
            'visible' => 'nullable|boolean',
            'confirmed' => 'required|accepted',
        ]);
        $table = $data['kind'] === 'group' ? self::GROUP : self::ITEM;
        DB::transaction(function () use ($data, $table) {
            $this->context->lock();
            [$source, $existing] = $this->sourceRow($this->reference(), $table, $data['id']);
            $changes = [];
            if (isset($data['label'])) {
                $changes['menu'] = trim(strip_tags($data['label']));
                if ($changes['menu'] === '') {
                    throw ValidationException::withMessages(['label' => 'Enter a menu name.']);
                }
            }
            if (array_key_exists('visible', $data)) {
                if ($table !== self::GROUP || ($data['id'] === self::SETTINGS && ! $data['visible'])) {
                    throw ValidationException::withMessages(['visible' => 'System Settings must remain reachable; submenu activation follows the original modules.']);
                }
                $changes['sidebar_display'] = (int) $data['visible'];
            }
            if (! $changes) {
                throw ValidationException::withMessages(['label' => 'Choose a menu change.']);
            }
            $this->writeRow($table, $source, $existing, $changes);
            $this->context->audit('update', 'Sidebar menu / '.$data['kind'], $data['id']);
        });

        return response()->json(['message' => 'Sidebar menu saved.']);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'kind' => 'required|in:group,item',
            'group_id' => 'nullable|integer|min:1',
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'required|integer|distinct|min:1',
            'confirmed' => 'required|accepted',
        ]);
        $table = $data['kind'] === 'group' ? self::GROUP : self::ITEM;
        DB::transaction(function () use ($data, $table) {
            $this->context->lock();
            $reference = $this->reference();
            $rows = collect($reference[$table]);
            if ($table === self::ITEM) {
                $rows = $rows->where('sidebar_menu_id', $data['group_id'] ?? 0);
            }
            $expected = $rows->pluck('id')->sort()->values()->all();
            $ids = array_map('intval', $data['ids']);
            $sorted = $ids;
            sort($sorted);
            if ($expected !== $sorted) {
                throw ValidationException::withMessages(['ids' => 'Reorder all original entries within the same menu.']);
            }
            foreach ($ids as $position => $id) {
                [$source, $existing] = $this->sourceRow($reference, $table, $id);
                $this->writeRow($table, $source, $existing, ['level' => $position + 1]);
            }
            $this->context->audit('update', 'Sidebar menu order / '.$data['kind'], $data['group_id'] ?? 0);
        });

        return response()->json(['message' => 'Sidebar order saved.']);
    }
}
