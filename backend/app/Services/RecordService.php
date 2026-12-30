<?php

namespace App\Services;

use App\Http\Requests\RecordRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

abstract class RecordService
{
    protected const MODEL = '';

    public function __construct(public StudentRegister $register) {}

    public function session(): int
    {
        return $this->register->context->required();
    }

    public function spec(string $key): array
    {
        return static::MODEL::definitions()[$key] ?? abort(404);
    }

    public function allow(string $grant): bool
    {
        $policy = $this->register->context->policy;

        return $policy->user()['portal'] === 'staff' && $policy->has($grant);
    }

    public function actions(string $key): array
    {
        [, $grant,,, $mode] = $this->spec($key);
        abort_unless($this->allow($grant.'.view'), 403);

        return array_values(array_filter($mode, fn ($a) => $this->allow($grant.'.'.$a)));
    }

    public function query(string $key)
    {
        $q = static::MODEL::resource($key)->newQuery()->toBase();
        if ($this->spec($key)[3]) {
            $q->where('session_id', $this->session());
        }

        return $q;
    }

    public function students()
    {
        return $this->register->enrolled()->orderBy('s.firstname')->get(['e.id', 's.firstname', 's.lastname', 's.admission_no', 'p.class', 'p.section'])
            ->mapWithKeys(fn ($r) => [$r->id => trim("$r->admission_no · $r->firstname $r->lastname · $r->class $r->section")])->all();
    }

    abstract public function options(string $key): array;

    public function choices(array $fields): array
    {
        $choices = [];
        foreach ($fields as $field) {
            if (isset($field[2])) {
                $choices[$field[2]] ??= $this->options($field[2]);
            }
        }

        return $choices;
    }

    public function index(string $key): array
    {
        $actions = $this->actions($key);
        $fields = $this->spec($key)[2];
        $q = $this->query($key);
        $rows = $q->orderByDesc('id')->get(['id', ...array_keys($fields)]);

        return ['fields' => $fields, 'choices' => $this->choices($fields), 'rows' => $rows, 'actions' => $actions, 'session' => $this->register->context->current()];
    }

    public function ensure(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['record' => $message]);
        }
    }

    public function unused(array $links, int $id): void
    {
        foreach ($links as $table => $column) {
            $this->ensure(! DB::table($table)->where($column, $id)->exists(), 'This record is in use. Preserve its history.');
        }
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        return $data;
    }

    protected function saved(string $key, int $id, array $values): void {}

    public function guard(string $key, object $old, bool $delete): void {}

    public function write(string $key, array $input, ?int $id = null, bool $delete = false): array
    {
        $action = $delete ? 'delete' : ($id !== null ? 'edit' : 'add');
        abort_unless(in_array($action, $this->actions($key), true), 403);

        return DB::transaction(function () use ($input, $key, $id, $delete, $action) {
            $ctx = $this->register->context;
            $ctx->lock();
            [$table,,$fields,$session] = $this->spec($key);
            if ($session || ($this->spec($key)[6] ?? false)) {
                $this->ensure((int) ($input['_session'] ?? 0) === $this->session(), 'Academic session changed. Reload and retry.');
            }
            $old = $id !== null ? $this->query($key)->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            if ($old) {
                $this->guard($key, $old, $delete);
            }
            if ($delete) {
                DB::table($table)->where('id', $id)->delete();
            } else {
                $values = RecordRules::validate($fields, $this->choices($fields), $input);
                if ($session) {
                    $values['session_id'] = $this->session();
                }
                $values = $this->prepare($key, $values, $old);
                foreach ($this->spec($key)[5] ?? [] as $columns) {
                    $q = $this->query($key)->when($old, fn ($q) => $q->where('id', '!=', $old->id));
                    foreach (explode(',', $columns) as $name) {
                        $q->where($name, $values[$name]);
                    }
                    $this->ensure(! $q->exists(), 'An entry with these details already exists.');
                }
                if ($old) {
                    DB::table($table)->where('id', $id)->update($values);
                } else {
                    $id = DB::table($table)->insertGetId($values);
                }
                $this->saved($key, $id, $values);
            }
            $ctx->audit($action,$table,$id);

            return ['id' => $id];
        });
    }
}
