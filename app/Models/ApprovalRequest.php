<?php

namespace App\Models;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\TargetType;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Satu dokumen yang diajukan ke Pusat Persetujuan. */
class ApprovalRequest extends Model
{
    protected $fillable = [
        'nomor', 'jenis_dokumen', 'subject_type', 'subject_id', 'nomor_dokumen', 'judul', 'ringkasan',
        'unit_pengaju', 'tautan', 'status', 'tahap_aktif', 'approval_flow_id', 'flow_versi', 'pengaju_id',
        'submitted_at', 'decided_at',
    ];

    protected $casts = [
        'jenis_dokumen' => JenisDokumen::class,
        'status' => ApprovalStatus::class,
        'tahap_aktif' => 'integer',
        'flow_versi' => 'integer',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class)->orderBy('urutan');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(ApprovalRequestTarget::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ApprovalRequestLog::class)->orderBy('id');
    }

    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pengaju_id');
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlow::class, 'approval_flow_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** Tahap yang sedang menunggu keputusan menargetkan pengguna ini (peran atau namanya). */
    public function scopeAwaiting(Builder $query, User $user): Builder
    {
        return $query->where('status', ApprovalStatus::Menunggu->value)
            ->where(fn (Builder $q) => $q->whereNull('pengaju_id')->orWhere('pengaju_id', '!=', $user->id))
            ->whereExists(fn (QueryBuilder $t) => self::targetQuery($t, $user)
                ->whereColumn('approval_request_targets.urutan', 'approval_requests.tahap_aktif'));
    }

    /** Pengajuan yang boleh dilihat: admin semua; selain itu pengaju, penyetuju di tahap mana pun, atau yang pernah bertindak. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === UserRole::Admin) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->where('pengaju_id', $user->id)
            ->orWhereExists(fn (QueryBuilder $t) => self::targetQuery($t, $user))
            ->orWhereExists(fn (QueryBuilder $l) => $l->selectRaw('1')->from('approval_request_logs')
                ->whereColumn('approval_request_logs.approval_request_id', 'approval_requests.id')
                ->where('approval_request_logs.user_id', $user->id)));
    }

    private static function targetQuery(QueryBuilder $t, User $user): QueryBuilder
    {
        return $t->selectRaw('1')->from('approval_request_targets')
            ->whereColumn('approval_request_targets.approval_request_id', 'approval_requests.id')
            ->where(fn (QueryBuilder $w) => $w
                ->where(fn (QueryBuilder $p) => $p->where('target_type', TargetType::Peran->value)
                    ->where('target_value', (string) $user->role?->value))
                ->orWhere(fn (QueryBuilder $p) => $p->where('target_type', TargetType::Pengguna->value)
                    ->where('target_value', (string) $user->id)));
    }

    /** Pengguna ini penyetuju tahap yang sedang aktif. */
    public function isActiveApprover(User $user): bool
    {
        return $this->status === ApprovalStatus::Menunggu
            && $this->pengaju_id !== $user->id
            && self::query()->whereKey($this->id)->awaiting($user)->exists();
    }
}
