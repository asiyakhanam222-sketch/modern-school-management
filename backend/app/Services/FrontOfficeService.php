<?php

namespace App\Services;

use App\Models\FrontOfficeRecord;
use Illuminate\Support\Facades\DB;

class FrontOfficeService extends RecordService
{
    protected const MODEL = FrontOfficeRecord::class;

    private const REFERENCES = [
        'purpose' => ['visitors_book' => 'purpose'],
        'complaint-types' => ['complaint' => 'complaint_type'],
        'sources' => ['enquiry' => 'source', 'complaint' => 'source'],
        'references' => ['enquiry' => 'reference'],
    ];

    public function options(string $key): array
    {
        return [];
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        $column = array_key_first($this->spec($key)[2]);
        $data['description'] = $data['description'] ?? '';

        // Legacy records store the reference label itself, not a foreign ID.
        if ($old && $old->$column !== $data[$column]) {
            $this->ensureUnused($key, $old);
        }

        return $data;
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        if ($delete) {
            $this->ensureUnused($key, $old);
        }
    }

    private function ensureUnused(string $key, object $old): void
    {
        $column = array_key_first($this->spec($key)[2]);

        foreach (self::REFERENCES[$key] as $table => $reference) {
            $inUse = DB::table($table)
                ->where($reference, $old->$column)
                ->exists();

            $this->ensure(! $inUse, 'This option is used in existing Front Office history. Preserve its label.');
        }
    }
}
