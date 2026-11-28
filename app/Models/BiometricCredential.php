<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A phone enrolled for fingerprint sign-in. See the migration for why only the
 * secret's hash and the account's token version are kept.
 *
 * @property int $id
 * @property int $user_id
 * @property string $device_id
 * @property string $secret_hash
 * @property int $token_version
 * @property Carbon|null $last_used_at
 */
final class BiometricCredential extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return [
            'token_version' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Constant-time check of a presented secret against the stored hash. */
    public function matches(string $secret): bool
    {
        return hash_equals($this->secret_hash, self::hashSecret($secret));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
