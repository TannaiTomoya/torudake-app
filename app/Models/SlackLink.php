<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $updated_at
 * @property string $id
 * @property string $connection_id
 * @property string $membership_id
 * @property string|null $slack_user_id
 * @property string|null $code_digest
 * @property CarbonInterface|null $expires_at
 */
#[Hidden(['code_digest', 'slack_user_id'])]
final class SlackLink extends Model
{
    use HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
