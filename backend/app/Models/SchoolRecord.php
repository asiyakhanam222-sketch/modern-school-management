<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

abstract class SchoolRecord extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    abstract public static function definitions(): array;

    public static function resource(string $key): static
    {
        $spec = static::definitions()[$key] ?? abort(404);

        return (new static)->setTable($spec[0]);
    }
}
