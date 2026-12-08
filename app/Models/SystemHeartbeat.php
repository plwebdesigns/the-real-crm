<?php

namespace App\Models;

use Database\Factories\SystemHeartbeatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SystemHeartbeat extends Model
{
    /** @use HasFactory<SystemHeartbeatFactory> */
    use HasFactory;

    public const Scheduler = 'scheduler';

    public const QueueWorker = 'queue_worker';

    public const QueueJob = 'queue_job';

    public const Reminders = 'reminders';

    public const MailSent = 'mail_sent';

    public const StatusOk = 'ok';

    public const StatusFailed = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'recorded_at',
        'status',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'meta' => 'array',
        ];
    }
}
