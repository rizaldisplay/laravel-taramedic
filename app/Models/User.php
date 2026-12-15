<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject; // [BARU] Import interface JWTSubject

#[Fillable([
    'username',
    'name',
    'email',
    'phone_number',
    'phone_verified',
    'phone_verified_at',
    'password',
    'role',
    'sdmk_id',
    'two_factor_enabled',
    'is_active',
    'profesi',
    'jabatan',
    'unit_kerja_id',
    'nonaktif_at',
    'nonaktif_by',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements JWTSubject // [BARU] Implementasikan JWTSubject
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        // Mengembalikan primary key dari user (biasanya 'id')
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return ['role' => $this->role?->value];
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'phone_verified' => 'boolean',
            'two_factor_enabled' => 'boolean',
            'is_active' => 'boolean',
            'nonaktif_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Panel NAVA membuat pengguna tanpa username; turunkan dari email agar unik.
        static::creating(function (User $user): void {
            if (blank($user->username)) {
                $base = Str::of((string) $user->email)->before('@')->slug('_')->limit(40, '')->value() ?: 'user';
                $username = $base;

                for ($i = 2; static::query()->where('username', $username)->exists(); $i++) {
                    $username = "{$base}{$i}";
                }

                $user->username = $username;
            }
        });
    }

    public function hasRole(UserRole|string ...$roles): bool
    {
        $values = array_map(fn (UserRole|string $role) => $role instanceof UserRole ? $role->value : $role, $roles);

        return $this->role !== null && in_array($this->role->value, $values, true);
    }

    /** Akun nonaktif tidak bisa login dan token lamanya ditolak (EnsureAccountActive). Null = data lama = aktif. */
    public function isActive(): bool
    {
        return $this->is_active !== false;
    }

    /** Penempatan staf: satu unit dari master Unit/Poli (tabel polis). */
    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(Poli::class, 'unit_kerja_id');
    }

    public function createdQueueTickets(): HasMany
    {
        return $this->hasMany(QueueTicket::class, 'created_by_user_id');
    }

    public function handledQueueTickets(): HasMany
    {
        return $this->hasMany(QueueTicket::class, 'handled_by_user_id');
    }

    public function queueCalls(): HasMany
    {
        return $this->hasMany(QueueCall::class);
    }
}
