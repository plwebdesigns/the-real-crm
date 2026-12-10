<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class FailedJob extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'connection',
        'queue',
        'payload',
        'exception',
        'failed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'failed_at' => 'datetime',
        ];
    }

    public function jobClass(): string
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $name = $payload['displayName'] ?? null;

        if (! is_string($name) || $name === '') {
            return 'Unknown job';
        }

        return class_basename($name);
    }

    public function exceptionSummary(): string
    {
        $line = Str::of((string) $this->exception)->before("\n")->trim()->toString();

        return $line !== '' ? $line : 'No exception message';
    }
}
