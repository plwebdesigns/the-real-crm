<?php

namespace App\Support\Ops;

final class HealthStatus
{
    public const Ok = 'ok';

    public const Warn = 'warn';

    public const Fail = 'fail';

    public function __construct(
        public string $key,
        public string $label,
        public string $status,
        public string $summary,
    ) {}

    public function failed(): bool
    {
        return $this->status === self::Fail;
    }

    /**
     * @return array{key: string, label: string, status: string, summary: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'status' => $this->status,
            'summary' => $this->summary,
        ];
    }
}
