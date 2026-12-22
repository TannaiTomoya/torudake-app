<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $created_at
 * @property string $id
 * @property string $company_id
 * @property string $app_id
 * @property string $team_id
 * @property string $bot_user_id
 * @property string $bot_token
 * @property string $signing_secret
 */
#[Hidden(['bot_token', 'signing_secret'])]
final class SlackConnection extends Model
{
    use HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['bot_token' => 'encrypted', 'signing_secret' => 'encrypted'];
    }
}
