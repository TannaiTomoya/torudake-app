<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 担当者は表示用。担当を変えても会社とボードは変わらない。
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $slack_source_id
 * @property string|null $repair_event_id
 * @property string $board
 * @property string $kind
 * @property string $title
 * @property string|null $notes
 * @property string|null $next_step
 * @property string|null $assignee
 * @property Carbon|null $due_date
 * @property string $status
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Hidden(['repair_event_id', 'slack_source_id'])]
class OfficeTask extends Model
{
    use HasUuids, SoftDeletes;

    /** @var array<string, string|int> */
    protected $attributes = [
        'status' => 'todo',
        'version' => 1,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
